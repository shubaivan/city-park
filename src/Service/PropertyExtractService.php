<?php

namespace App\Service;

use App\Entity\Account;
use App\Entity\PropertyExtract;
use App\Entity\TelegramUser;
use App\Repository\PropertyExtractRepository;
use App\Service\ActionLog\AdminActionJournal;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;

/**
 * «📄 Витяг»: who may upload an extract for which object, and the upload itself.
 *
 * The rules, in the order they are checked:
 *
 * - **Only somebody linked to the object.** A resident's objects are the one they are
 *   linked to and, unless they are a tenant, the rest of the owner group — the same reading
 *   as the debt notices and the per-object vote (`OwnerGroupService`). A tenant uploads for
 *   the flat they rent and nothing else.
 * - **Once.** An object that already has an extract refuses another from the bot, whoever
 *   uploaded the first one. Replacing and deleting are the panel's (`$replace`).
 * - **PDF, JPG or PNG up to 10 MB**, checked on the bytes (`PropertyExtractRules`).
 *
 * Every upload, replacement and deletion is a «Журнал дій» row.
 */
class PropertyExtractService
{
    public const SAVED = 'saved';
    public const REPLACED = 'replaced';
    public const ALREADY = 'already';
    public const FORBIDDEN = 'forbidden';
    public const TOO_BIG = 'too_big';
    public const BAD_TYPE = 'bad_type';
    public const FAILED = 'failed';

    public function __construct(
        private PropertyExtractRepository $extracts,
        private PropertyExtractStore $store,
        private OwnerGroupService $ownerGroups,
        private EntityManagerInterface $em,
        private AdminActionJournal $journal,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * The objects this resident may upload an extract for, their own first.
     *
     * @return Account[]
     */
    public function objectsFor(?Account $account, ?TelegramUser $user): array
    {
        if (!$account instanceof Account || !$user instanceof TelegramUser) {
            return [];
        }

        if (!$user->owesForTheFlat()) {
            return [$account];
        }

        return [$account, ...$this->ownerGroups->siblings($account)];
    }

    public function mayUpload(?Account $account, ?TelegramUser $user, Account $object): bool
    {
        foreach ($this->objectsFor($account, $user) as $candidate) {
            if ($candidate->getId() !== null && $candidate->getId() === $object->getId()) {
                return true;
            }
        }

        return false;
    }

    public function forAccount(Account $account): ?PropertyExtract
    {
        return $this->extracts->forAccount($account);
    }

    /**
     * @param Account[] $accounts
     * @return array<int, PropertyExtract>
     */
    public function forAccounts(array $accounts): array
    {
        return $this->extracts->forAccounts($accounts);
    }

    /** Absolute path of the file behind this extract, or null when it is missing on disk. */
    public function path(PropertyExtract $extract): ?string
    {
        return $this->store->path($extract->getStoredName());
    }

    /**
     * A resident's upload from the bot. The permission is checked here as well as on the
     * button: a callback can be replayed long after somebody was unlinked.
     */
    public function uploadFromBot(Account $ownAccount, TelegramUser $user, Account $object, string $tmpPath, string $originalName): string
    {
        if (!$this->mayUpload($ownAccount, $user, $object)) {
            return self::FORBIDDEN;
        }

        return $this->store($object, $tmpPath, $originalName, $user, null, false);
    }

    /** The administrator's upload: a first one, or a replacement for a mistake. */
    public function uploadFromAdmin(Account $object, string $tmpPath, string $originalName, string $adminLogin): string
    {
        return $this->store($object, $tmpPath, $originalName, null, $adminLogin, true);
    }

    public function delete(PropertyExtract $extract): void
    {
        $account = $extract->getAccount();
        $storedName = $extract->getStoredName();
        $summary = sprintf(
            '%s: видалено витяг «%s» (завантажив %s, %s)',
            $account?->getPlaceLabel() ?? '—',
            $extract->getOriginalName(),
            $extract->getUploaderLabel(),
            $extract->getUploadedAt()->format('d.m.Y'),
        );
        $sha = $extract->getSha256();
        $extractId = $extract->getId();

        $this->em->remove($extract);
        $this->em->flush();
        $this->store->remove($storedName);

        $this->journal->record([
            'summary' => $summary,
            'target_type' => 'property_extract',
            'target_id' => $extractId,
            'account_id' => $account?->getId(),
            'changes' => ['extract_sha256' => [$sha, null]],
        ]);
    }

    private function store(Account $object, string $tmpPath, string $originalName, ?TelegramUser $user, ?string $adminLogin, bool $replace): string
    {
        $size = is_file($tmpPath) ? (int)filesize($tmpPath) : 0;

        if ($size <= 0) {
            return self::FAILED;
        }

        if ($size > PropertyExtractRules::MAX_BYTES) {
            return self::TOO_BIG;
        }

        $mime = PropertyExtractRules::sniff($tmpPath);

        if ($mime === null) {
            return self::BAD_TYPE;
        }

        $existing = $this->extracts->forAccount($object);

        if ($existing !== null && !$replace) {
            return self::ALREADY;
        }

        $sha256 = (string)hash_file('sha256', $tmpPath);
        $originalName = self::cleanName($originalName, PropertyExtractRules::ALLOWED[$mime]);

        try {
            $storedName = $this->store->save($tmpPath, (int)$object->getId(), PropertyExtractRules::ALLOWED[$mime]);
        } catch (\Throwable $e) {
            $this->logger->error('extract not stored', ['account_id' => $object->getId(), 'error' => $e->getMessage()]);

            return self::FAILED;
        }

        $oldStoredName = $existing?->getStoredName();
        $oldSha = $existing?->getSha256();
        $extract = $existing ?? new PropertyExtract($object);
        $extract->setFile($storedName, $originalName, $mime, $size, $sha256, $user, $adminLogin);

        try {
            if ($existing === null) {
                $this->em->persist($extract);
            }

            $this->em->flush();
        } catch (UniqueConstraintViolationException) {
            // Two people of one flat pressing at the same moment: the first one won.
            $this->store->remove($storedName);

            return self::ALREADY;
        } catch (\Throwable $e) {
            $this->store->remove($storedName);
            $this->logger->error('extract row not saved', ['account_id' => $object->getId(), 'error' => $e->getMessage()]);

            return self::FAILED;
        }

        if ($oldStoredName !== null && $oldStoredName !== $storedName) {
            $this->store->remove($oldStoredName);
        }

        $this->journal->record([
            'summary' => sprintf(
                '%s: %s витяг «%s» (%s, %s)',
                $object->getPlaceLabel(),
                $existing !== null ? 'замінено' : 'завантажено',
                $originalName,
                strtoupper(PropertyExtractRules::ALLOWED[$mime]),
                PropertyExtractRules::humanSize($size),
            ),
            'target_type' => 'property_extract',
            'target_id' => $extract->getId(),
            'account_id' => $object->getId(),
            'user_id' => $user?->getId(),
            'changes' => ['extract_sha256' => [$oldSha, $sha256]],
        ]);

        return $existing !== null ? self::REPLACED : self::SAVED;
    }

    /** The sender's file name without any path, with the right extension. */
    private static function cleanName(string $name, string $extension): string
    {
        $name = trim(str_replace(["\0", '/', '\\'], ' ', $name));
        $name = preg_replace('/[\x00-\x1F\x7F]/u', '', $name) ?? '';

        if ($name === '') {
            $name = 'vytyah';
        }

        $current = strtolower(pathinfo($name, PATHINFO_EXTENSION));

        if ($current !== $extension && !($extension === 'jpg' && $current === 'jpeg')) {
            $name .= '.' . $extension;
        }

        return mb_substr($name, -255);
    }
}
