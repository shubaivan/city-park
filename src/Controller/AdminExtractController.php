<?php

namespace App\Controller;

use App\Entity\Account;
use App\Repository\AccountRepository;
use App\Service\PropertyExtractRules;
use App\Service\PropertyExtractService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * «📄 Витяг» in the panel: view, download, upload, replace and delete an object's extract.
 *
 * **ROLE_ADMIN only, twice over.** The object card is readable by the complaints role, and
 * `^/admin/objects` GET is open to it in security.yaml; an extract is somebody's personal
 * document and has nothing to do with repairs. So security.yaml carries its own rule for
 * these paths ahead of that one, and the attribute below holds even if the rules are
 * reordered.
 *
 * The file is streamed from the private store with its own type, `nosniff` and no caching —
 * it never gets a URL of its own under public/.
 */
#[IsGranted('ROLE_ADMIN')]
class AdminExtractController extends AbstractController
{
    #[Route('/admin/objects/{id}/extract', name: 'app_admin_object_extract', requirements: ['id' => '\d+'], methods: [Request::METHOD_GET])]
    public function show(int $id, Request $request, AccountRepository $accounts, PropertyExtractService $extracts): Response
    {
        $account = $accounts->find($id);
        $extract = $account instanceof Account ? $extracts->forAccount($account) : null;
        $path = $extract !== null ? $extracts->path($extract) : null;

        if ($extract === null || $path === null) {
            throw $this->createNotFoundException('Витягу немає');
        }

        $response = new BinaryFileResponse($path);
        $response->headers->set('Content-Type', $extract->getMimeType());
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('Cache-Control', 'private, no-store');
        $response->setContentDisposition(
            $request->query->getBoolean('download') ? ResponseHeaderBag::DISPOSITION_ATTACHMENT : ResponseHeaderBag::DISPOSITION_INLINE,
            $extract->getOriginalName(),
            self::asciiFallback($extract->getOriginalName(), $extract->getStoredName()),
        );

        return $response;
    }

    #[Route('/admin/objects/{id}/extract', name: 'app_admin_object_extract_upload', requirements: ['id' => '\d+'], methods: [Request::METHOD_POST])]
    public function upload(int $id, Request $request, AccountRepository $accounts, PropertyExtractService $extracts): Response
    {
        $account = $accounts->find($id);

        if (!$account instanceof Account) {
            throw $this->createNotFoundException('Немає такого об’єкта');
        }

        $file = $request->files->get('file');

        // Past PHP's post_max_size the whole body is dropped, token included — say what
        // happened rather than «сторінка застаріла».
        if (!$file instanceof UploadedFile && $request->request->count() === 0 && (int)$request->server->get('CONTENT_LENGTH') > 0) {
            $this->addFlash('error', 'Файл завеликий для сервера. Максимум — 10 МБ.');

            return $this->redirectToRoute('app_admin_object', ['id' => $id]);
        }

        if (!$this->isCsrfTokenValid('extract-' . $id, (string)$request->request->get('_token'))) {
            $this->addFlash('error', 'Сторінка застаріла — оновіть її і спробуйте ще раз. Нічого не змінено.');

            return $this->redirectToRoute('app_admin_object', ['id' => $id]);
        }

        if (!$file instanceof UploadedFile || !$file->isValid()) {
            $this->addFlash('error', $file instanceof UploadedFile && in_array($file->getError(), [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)
                ? 'Файл завеликий для сервера. Максимум — 10 МБ.'
                : 'Файл не отримано — оберіть його ще раз.');

            return $this->redirectToRoute('app_admin_object', ['id' => $id]);
        }

        if ($extracts->forAccount($account) !== null && !$request->request->getBoolean('confirm_replace')) {
            $this->addFlash('error', 'Витяг уже є. Щоб замінити, поставте позначку «Так, замінити».');

            return $this->redirectToRoute('app_admin_object', ['id' => $id]);
        }

        $result = $extracts->uploadFromAdmin(
            $account,
            $file->getPathname(),
            $file->getClientOriginalName(),
            (string)$this->getUser()?->getUserIdentifier(),
        );

        match ($result) {
            PropertyExtractService::SAVED => $this->addFlash('notice', 'Витяг завантажено.'),
            PropertyExtractService::REPLACED => $this->addFlash('notice', 'Витяг замінено.'),
            PropertyExtractService::TOO_BIG => $this->addFlash('error', 'Файл більший за ' . PropertyExtractRules::humanSize(PropertyExtractRules::MAX_BYTES) . '.'),
            PropertyExtractService::BAD_TYPE => $this->addFlash('error', 'Підходить лише PDF, JPG або PNG.'),
            default => $this->addFlash('error', 'Не вдалося зберегти файл.'),
        };

        return $this->redirectToRoute('app_admin_object', ['id' => $id]);
    }

    #[Route('/admin/objects/{id}/extract/delete', name: 'app_admin_object_extract_delete', requirements: ['id' => '\d+'], methods: [Request::METHOD_POST])]
    public function delete(int $id, Request $request, AccountRepository $accounts, PropertyExtractService $extracts): Response
    {
        $account = $accounts->find($id);
        $extract = $account instanceof Account ? $extracts->forAccount($account) : null;

        if ($extract === null) {
            $this->addFlash('error', 'Витягу вже немає.');

            return $this->redirectToRoute('app_admin_object', ['id' => $id]);
        }

        if (!$this->isCsrfTokenValid('extract-' . $id, (string)$request->request->get('_token'))) {
            $this->addFlash('error', 'Сторінка застаріла — оновіть її і спробуйте ще раз. Нічого не змінено.');

            return $this->redirectToRoute('app_admin_object', ['id' => $id]);
        }

        $extracts->delete($extract);
        $this->addFlash('notice', 'Витяг видалено. Мешканці об’єкта можуть завантажити новий у боті.');

        return $this->redirectToRoute('app_admin_object', ['id' => $id]);
    }

    /** `filename=` must be ASCII; the Ukrainian name rides in `filename*`. */
    private static function asciiFallback(string $name, string $storedName): string
    {
        return preg_match('/^[A-Za-z0-9 ._-]+\.[A-Za-z0-9]+$/', $name) === 1
            ? $name
            : 'vytyah.' . pathinfo($storedName, PATHINFO_EXTENSION);
    }
}
