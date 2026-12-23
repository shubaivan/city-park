<?php

namespace App\Controller;

use App\Entity\Account;
use App\Entity\PropertyExtract;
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
 * «📄 Витяг» in the panel: view, download, upload and delete an object's extracts.
 *
 * Every upload here is a new version — the newest is the current extract, the older ones
 * stay downloadable — so a wrong file never overwrites a real one. Uploads come from the
 * object card and from the resident card, where the admin links people to objects; the
 * latter passes `return_user` to come back to it.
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
    #[Route('/admin/objects/{id}/extract/{version}', name: 'app_admin_object_extract_version', requirements: ['id' => '\d+', 'version' => '\d+'], methods: [Request::METHOD_GET])]
    public function show(int $id, Request $request, AccountRepository $accounts, PropertyExtractService $extracts, ?int $version = null): Response
    {
        $account = $accounts->find($id);
        $extract = $account instanceof Account ? self::pick($extracts, $account, $version) : null;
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

        $back = $this->back($id, $request);
        $file = $request->files->get('file');

        // Past PHP's post_max_size the whole body is dropped, token included — say what
        // happened rather than «сторінка застаріла».
        if (!$file instanceof UploadedFile && $request->request->count() === 0 && (int)$request->server->get('CONTENT_LENGTH') > 0) {
            $this->addFlash('error', 'Файл завеликий для сервера. Максимум — 10 МБ.');

            return $back;
        }

        if (!$this->isCsrfTokenValid('extract-' . $id, (string)$request->request->get('_token'))) {
            $this->addFlash('error', 'Сторінка застаріла — оновіть її і спробуйте ще раз. Нічого не змінено.');

            return $back;
        }

        if (!$file instanceof UploadedFile || !$file->isValid()) {
            $this->addFlash('error', $file instanceof UploadedFile && in_array($file->getError(), [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)
                ? 'Файл завеликий для сервера. Максимум — 10 МБ.'
                : 'Файл не отримано — оберіть його ще раз.');

            return $back;
        }

        $result = $extracts->uploadFromAdmin(
            $account,
            $file->getPathname(),
            $file->getClientOriginalName(),
            (string)$this->getUser()?->getUserIdentifier(),
        );

        match ($result) {
            PropertyExtractService::SAVED => $this->addFlash('notice', $account->getPlaceLabel() . ': витяг завантажено. Попередні версії збережено.'),
            PropertyExtractService::TOO_BIG => $this->addFlash('error', 'Файл більший за ' . PropertyExtractRules::humanSize(PropertyExtractRules::MAX_BYTES) . '.'),
            PropertyExtractService::BAD_TYPE => $this->addFlash('error', 'Підходить лише PDF, JPG або PNG.'),
            default => $this->addFlash('error', 'Не вдалося зберегти файл.'),
        };

        return $back;
    }

    #[Route('/admin/objects/{id}/extract/delete', name: 'app_admin_object_extract_delete', requirements: ['id' => '\d+'], methods: [Request::METHOD_POST])]
    public function delete(int $id, Request $request, AccountRepository $accounts, PropertyExtractService $extracts): Response
    {
        $account = $accounts->find($id);
        $extract = $account instanceof Account ? self::pick($extracts, $account, $request->request->getInt('version')) : null;

        if ($extract === null) {
            $this->addFlash('error', 'Цієї версії витягу вже немає.');

            return $this->redirectToRoute('app_admin_object', ['id' => $id]);
        }

        if (!$this->isCsrfTokenValid('extract-' . $id, (string)$request->request->get('_token'))) {
            $this->addFlash('error', 'Сторінка застаріла — оновіть її і спробуйте ще раз. Нічого не змінено.');

            return $this->redirectToRoute('app_admin_object', ['id' => $id]);
        }

        $extracts->delete($extract);
        $this->addFlash('notice', 'Версію витягу видалено.');

        return $this->redirectToRoute('app_admin_object', ['id' => $id]);
    }

    /** The current extract, or one version of this object's history. */
    private static function pick(PropertyExtractService $extracts, Account $account, ?int $version): ?PropertyExtract
    {
        if ($version === null) {
            return $extracts->forAccount($account);
        }

        foreach ($extracts->historyFor($account) as $extract) {
            if ($extract->getId() === $version) {
                return $extract;
            }
        }

        return null;
    }

    /** Back to the resident card the upload came from, or to the object card. */
    private function back(int $id, Request $request): Response
    {
        $userId = $request->request->getInt('return_user');

        return $userId > 0
            ? $this->redirectToRoute('app_admin_resident', ['id' => $userId, '_fragment' => 'extract'])
            : $this->redirectToRoute('app_admin_object', ['id' => $id, '_fragment' => 'extract']);
    }

    /** `filename=` must be ASCII; the Ukrainian name rides in `filename*`. */
    private static function asciiFallback(string $name, string $storedName): string
    {
        return preg_match('/^[A-Za-z0-9 ._-]+\.[A-Za-z0-9]+$/', $name) === 1
            ? $name
            : 'vytyah.' . pathinfo($storedName, PATHINFO_EXTENSION);
    }
}
