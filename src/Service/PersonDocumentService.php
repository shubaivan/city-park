<?php

namespace App\Service;

use App\Entity\PersonDocument;
use App\Entity\TelegramUser;
use App\Repository\PersonDocumentRepository;
use App\Service\ActionLog\AdminActionJournal;
use Doctrine\ORM\EntityManagerInterface;

/**
 * A person's documents in the panel: same checks and private store as «📄 Витяг»
 * (PDF/JPG/PNG up to 12 MB, judged on the bytes), every upload and delete journalled.
 */
class PersonDocumentService
{
    public const SAVED = 'saved';
    public const TOO_BIG = 'too_big';
    public const BAD_TYPE = 'bad_type';
    public const FAILED = 'failed';

    public function __construct(
        private PersonDocumentRepository $documents,
        private EntityManagerInterface $em,
        private AdminActionJournal $journal,
        private PropertyExtractStore $personDocsStore,
    ) {
    }

    /** @return PersonDocument[] */
    public function forPerson(TelegramUser $person): array
    {
        return $this->documents->forPerson($person);
    }

    public function find(TelegramUser $person, int $id): ?PersonDocument
    {
        $document = $this->documents->find($id);

        return $document instanceof PersonDocument && $document->getPerson()->getId() === $person->getId() ? $document : null;
    }

    public function path(PersonDocument $document): ?string
    {
        return $this->personDocsStore->path($document->getStoredName());
    }

    /** Why this file cannot be stored, or null when it can. */
    public static function problem(string $tmpPath): ?string
    {
        $size = is_file($tmpPath) ? (int)filesize($tmpPath) : 0;

        return match (true) {
            $size <= 0 => self::FAILED,
            $size > PropertyExtractRules::MAX_BYTES => self::TOO_BIG,
            PropertyExtractRules::sniff($tmpPath) === null => self::BAD_TYPE,
            default => null,
        };
    }

    public function upload(TelegramUser $person, string $type, string $tmpPath, string $originalName, string $admin): string
    {
        if (!isset(PersonDocument::TYPES[$type])) {
            return self::BAD_TYPE;
        }

        $problem = self::problem($tmpPath);

        if ($problem !== null) {
            return $problem;
        }

        $mime = (string)PropertyExtractRules::sniff($tmpPath);
        $extension = PropertyExtractRules::ALLOWED[$mime];
        $size = (int)filesize($tmpPath);
        $storedName = $this->personDocsStore->save($tmpPath, (int)$person->getId(), $extension);
        $name = trim(basename(str_replace('\\', '/', $originalName))) ?: $type . '.' . $extension;

        $document = (new PersonDocument($person, $type))
            ->setFile($storedName, $name, $mime, $size, (string)hash_file('sha256', $tmpPath), $admin);

        try {
            $this->em->persist($document);
            $this->em->flush();
        } catch (\Throwable $e) {
            $this->personDocsStore->remove($storedName);

            throw $e;
        }

        $this->journal->record([
            'actor' => $admin,
            'summary' => sprintf('%s: завантажено документ «%s» (%s, %s)', $person->getDisplayName(), $document->getTypeLabel(), strtoupper($extension), PropertyExtractRules::humanSize($size)),
            'target_type' => 'person_document',
            'target_id' => $document->getId(),
            'user_id' => $person->getId(),
            'account_id' => $person->getAccount()?->getId(),
        ]);

        return self::SAVED;
    }

    public function delete(PersonDocument $document, string $admin): void
    {
        $person = $document->getPerson();
        $summary = sprintf('%s: видалено документ «%s» від %s', $person->getDisplayName(), $document->getTypeLabel(), $document->getUploadedAt()->format('d.m.Y'));
        $id = $document->getId();
        $storedName = $document->getStoredName();

        $this->em->remove($document);
        $this->em->flush();
        $this->personDocsStore->remove($storedName);

        $this->journal->record([
            'actor' => $admin,
            'summary' => $summary,
            'target_type' => 'person_document',
            'target_id' => $id,
            'user_id' => $person->getId(),
            'account_id' => $person->getAccount()?->getId(),
        ]);
    }
}
