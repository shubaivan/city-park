<?php

namespace App\Controller;

use App\Entity\PersonDocument;
use App\Entity\TelegramUser;
use App\Repository\TelegramUserRepository;
use App\Service\PersonDocumentService;
use App\Service\PropertyExtractRules;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * «🪪 Документи особи» on the resident card: passports, ROLE_ADMIN only (security.yaml has
 * its own rule ahead of the complaints role's GET on /admin/users; the attribute holds if
 * the rules are reordered). Streamed from the private store, `nosniff`, never cached.
 */
#[IsGranted('ROLE_ADMIN')]
class AdminPersonDocumentController extends AbstractController
{
    #[Route('/admin/users/{id}/docs/{doc}', name: 'app_admin_person_doc', requirements: ['id' => '\d+', 'doc' => '\d+'], methods: [Request::METHOD_GET])]
    public function show(int $id, int $doc, Request $request, TelegramUserRepository $users, PersonDocumentService $documents): Response
    {
        $person = $users->find($id);
        $document = $person instanceof TelegramUser ? $documents->find($person, $doc) : null;
        $path = $document !== null ? $documents->path($document) : null;

        if ($document === null || $path === null) {
            throw $this->createNotFoundException('Документа немає');
        }

        $response = new BinaryFileResponse($path);
        $response->headers->set('Content-Type', $document->getMimeType());
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('Cache-Control', 'private, no-store');
        $response->setContentDisposition(
            $request->query->getBoolean('download') ? ResponseHeaderBag::DISPOSITION_ATTACHMENT : ResponseHeaderBag::DISPOSITION_INLINE,
            $document->getOriginalName(),
            $document->getType() . '.' . pathinfo($document->getStoredName(), PATHINFO_EXTENSION),
        );

        return $response;
    }

    #[Route('/admin/users/{id}/docs', name: 'app_admin_person_doc_upload', requirements: ['id' => '\d+'], methods: [Request::METHOD_POST])]
    public function upload(int $id, Request $request, TelegramUserRepository $users, PersonDocumentService $documents): Response
    {
        $person = $users->find($id);

        if (!$person instanceof TelegramUser) {
            throw $this->createNotFoundException('Немає такого мешканця');
        }

        $file = $request->files->get('file');

        if (!$this->isCsrfTokenValid('person-doc-' . $id, (string)$request->request->get('_token'))) {
            $this->addFlash('error', 'Сторінка застаріла або файл завеликий — оновіть її і спробуйте ще раз. Нічого не змінено.');

            return $this->back($id);
        }

        if (!$file instanceof UploadedFile || !$file->isValid()) {
            $this->addFlash('error', 'Файл не отримано — оберіть його ще раз (до 12 МБ).');

            return $this->back($id);
        }

        $result = $documents->upload(
            $person,
            (string)$request->request->get('type', PersonDocument::TYPE_PASSPORT),
            $file->getPathname(),
            $file->getClientOriginalName(),
            (string)$this->getUser()?->getUserIdentifier(),
        );

        match ($result) {
            PersonDocumentService::SAVED => $this->addFlash('notice', 'Документ збережено.'),
            PersonDocumentService::TOO_BIG => $this->addFlash('error', 'Файл більший за ' . PropertyExtractRules::humanSize(PropertyExtractRules::MAX_BYTES) . '.'),
            PersonDocumentService::BAD_TYPE => $this->addFlash('error', 'Підходить лише PDF, JPG або PNG.'),
            default => $this->addFlash('error', 'Не вдалося зберегти файл.'),
        };

        return $this->back($id);
    }

    #[Route('/admin/users/{id}/docs/{doc}/delete', name: 'app_admin_person_doc_delete', requirements: ['id' => '\d+', 'doc' => '\d+'], methods: [Request::METHOD_POST])]
    public function delete(int $id, int $doc, Request $request, TelegramUserRepository $users, PersonDocumentService $documents): Response
    {
        $person = $users->find($id);
        $document = $person instanceof TelegramUser ? $documents->find($person, $doc) : null;

        if ($document === null) {
            $this->addFlash('error', 'Цього документа вже немає.');
        } elseif (!$this->isCsrfTokenValid('person-doc-' . $id, (string)$request->request->get('_token'))) {
            $this->addFlash('error', 'Сторінка застаріла — оновіть її і спробуйте ще раз. Нічого не змінено.');
        } else {
            $documents->delete($document, (string)$this->getUser()?->getUserIdentifier());
            $this->addFlash('notice', 'Документ видалено.');
        }

        return $this->back($id);
    }

    private function back(int $id): Response
    {
        return $this->redirectToRoute('app_admin_resident', ['id' => $id, '_fragment' => 'docs']);
    }
}
