<?php

namespace App\Service;

use App\Entity\PersonDocument;
use App\Entity\TelegramUser;
use App\Repository\PersonDocumentRepository;
use App\Service\ActionLog\AdminActionJournal;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;

/**
 * A person's documents in the panel: same checks and private store as «📄 Витяг»
 * (PDF/JPG/PNG up to 12 MB, judged on the bytes), every upload and delete journalled.
 *
 * We keep them only while the person is linked to an object (promised publicly, 24.12.2026):
 * `purgeFor()` runs on every unlink and on a declined or expired owner request, and
 * `person-doc:purge-unlinked` sweeps whatever is left nightly. Those entries name nobody.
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
        private ?LoggerInterface $logger = null,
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

    /**
     * Every document of a person who is no longer linked: files and rows. The journal and the
     * log carry ids and types only — no name, no file name.
     *
     * @return int how many were deleted
     */
    public function purgeFor(TelegramUser $person, string $actor, string $why): int
    {
        $deleted = 0;

        foreach ($this->documents->forPerson($person) as $document) {
            $id = $document->getId();
            $label = $document->getTypeLabel();
            $storedName = $document->getStoredName();

            $this->em->remove($document);
            $this->em->flush();
            $this->personDocsStore->remove($storedName);
            ++$deleted;

            $this->journal->record([
                'actor' => $actor,
                'summary' => sprintf('Мешканець #%d: видалено документ «%s» (%s)', (int)$person->getId(), $label, $why),
                'target_type' => 'person_document',
                'target_id' => $id,
                'user_id' => $person->getId(),
            ]);
            $this->logger?->info('person document purged', ['document_id' => $id, 'user_id' => $person->getId(), 'type' => $document->getType(), 'why' => $why]);
        }

        return $deleted;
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
