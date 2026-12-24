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
 * - **Only the owner.** An extract proves ownership, so only a resident whose role is
 *   «Власник» uploads one — for the object they are linked to and the rest of its owner
 *   group (`OwnerGroupService`). Family, tenants and anybody without a role see the status
 *   of their object and «Витяг завантажує власник» (Иван, 24.12.2026). The role is set by
 *   the accountant in the panel.
 * - **Once, from the bot.** An object that already has an extract refuses another from the
 *   bot, whoever uploaded the first one.
 * - **As often as needed, from the panel — and nothing is overwritten.** Every panel upload
 *   is a new version; the newest is the current extract, the older ones stay as history.
 *   Only an explicit delete removes a file.
 * - **PDF, JPG or PNG up to 12 MB**, checked on the bytes (`PropertyExtractRules`).
 *
 * Every upload and deletion is a «Журнал дій» row.
 */
class PropertyExtractService
{
    public const SAVED = 'saved';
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

        if (!self::uploadsExtracts($user)) {
            return [$account];
        }

        return [$account, ...$this->ownerGroups->siblings($account)];
    }

    public function mayUpload(?Account $account, ?TelegramUser $user, Account $object): bool
    {
        if (!self::uploadsExtracts($user)) {
            return false;
        }

        foreach ($this->objectsFor($account, $user) as $candidate) {
            if ($candidate->getId() !== null && $candidate->getId() === $object->getId()) {
                return true;
            }
        }

        return false;
    }

    public static function uploadsExtracts(?TelegramUser $user): bool
    {
        return $user instanceof TelegramUser && $user->getRole() === TelegramUser::ROLE_OWNER;
    }

    /** The current extract: the newest one. */
    public function forAccount(Account $account): ?PropertyExtract
    {
        return $this->extracts->currentFor($account);
    }

    /** @return PropertyExtract[] every version, newest (current) first */
    public function historyFor(Account $account): array
    {
        return $this->extracts->historyFor($account);
    }

    /**
     * @param Account[] $accounts
     * @return array<int, PropertyExtract> the current extract of each, keyed by account id
     */
    public function forAccounts(array $accounts): array
    {
        return $this->extracts->currentForAccounts($accounts);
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

        return $this->store($object, $tmpPath, $originalName, $user, null);
    }

    /** The administrator's upload: always a new version; the previous ones are kept. */
    public function uploadFromAdmin(Account $object, string $tmpPath, string $originalName, string $adminLogin, ?string $actor = null): string
    {
        return $this->store($object, $tmpPath, $originalName, null, $adminLogin, $actor);
    }

    public function delete(PropertyExtract $extract): void
    {
        $account = $extract->getAccount();
        $storedName = $extract->getStoredName();
        $summary = sprintf(
            '%s: видалено версію витягу «%s» (завантажив %s, %s)',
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

    private function store(Account $object, string $tmpPath, string $originalName, ?TelegramUser $user, ?string $adminLogin, ?string $actor = null): string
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

        $existing = $this->extracts->currentFor($object);

        if ($existing !== null && $adminLogin === null) {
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

        $oldSha = $existing?->getSha256();
        $extract = (new PropertyExtract($object))->setFile($storedName, $originalName, $mime, $size, $sha256, $user, $adminLogin);

        try {
            $this->em->persist($extract);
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

        $this->journal->record(($actor !== null ? ['actor' => $actor] : []) + [
            'summary' => sprintf(
                '%s: %s «%s» (%s, %s)',
                $object->getPlaceLabel(),
                $existing !== null ? 'завантажено нову версію витягу' : 'завантажено витяг',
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

        return self::SAVED;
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
