<?php

namespace App\Entity;

use App\Repository\TenantRequestRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * «Орендар, очікує підтвердження» (24.12.2026): somebody says they rent an object, the
 * owners of it are asked in the bot, and only a «Так» links them. Until then the person
 * is not linked at all — no resident features, no chat — so nothing else in the bot needs
 * to know this state exists.
 *
 * `recheck` is the same question about a tenant the accountant linked earlier: «Ні» takes
 * them off, silence does not (they were checked once already).
 *
 * The `family*` kinds are the same two questions about a member of the owner's family; on
 * «Так» a new one is linked with the role «Член сім'ї» instead of «Орендар».
 */
#[ORM\Entity(repositoryClass: TenantRequestRepository::class)]
#[ORM\Table(name: 'tenant_request')]
#[ORM\Index(name: 'tr_person_idx', columns: ['telegram_user_id'])]
#[ORM\Index(name: 'tr_status_idx', columns: ['status'])]
class TenantRequest
{
    public const KIND_NEW = 'new';
    public const KIND_RECHECK = 'recheck';
    public const KIND_FAMILY = 'family';
    public const KIND_FAMILY_RECHECK = 'family_recheck';

    public const PENDING = 'pending';
    public const CONFIRMED = 'confirmed';
    public const REJECTED = 'rejected';
    public const EXPIRED = 'expired';

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: TelegramUser::class)]
    #[ORM\JoinColumn(name: 'telegram_user_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private TelegramUser $person;

    #[ORM\ManyToOne(targetEntity: Account::class)]
    #[ORM\JoinColumn(name: 'account_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private Account $account;

    #[ORM\Column(type: Types::STRING, length: 16)]
    private string $kind;

    #[ORM\Column(type: Types::STRING, length: 16)]
    private string $status = self::PENDING;

    #[ORM\Column(type: Types::STRING, length: 64)]
    private string $created_by;

    #[ORM\Column(type: Types::DATETIME_MUTABLE)]
    private \DateTime $created_at;

    /** When the owners were asked; null while the object has no owner in the bot. */
    #[ORM\Column(type: Types::DATETIME_MUTABLE, nullable: true)]
    private ?\DateTime $asked_at = null;

    #[ORM\Column(type: Types::DATETIME_MUTABLE, nullable: true)]
    private ?\DateTime $decided_at = null;

    #[ORM\ManyToOne(targetEntity: TelegramUser::class)]
    #[ORM\JoinColumn(name: 'decided_by_id', referencedColumnName: 'id', nullable: true, onDelete: 'SET NULL')]
    private ?TelegramUser $decidedBy = null;

    /** A recheck nobody answered, once it has been listed for Ivan. */
    #[ORM\Column(type: Types::DATETIME_MUTABLE, nullable: true)]
    private ?\DateTime $reported_at = null;

    public function __construct(TelegramUser $person, Account $account, string $kind, string $createdBy)
    {
        $this->person = $person;
        $this->account = $account;
        $this->kind = $kind;
        $this->created_by = mb_substr($createdBy, 0, 64);
        $this->created_at = self::now();
    }

    public static function now(): \DateTime
    {
        return new \DateTime('now', new \DateTimeZone('Europe/Kyiv'));
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getPerson(): TelegramUser
    {
        return $this->person;
    }

    public function getAccount(): Account
    {
        return $this->account;
    }

    public function getKind(): string
    {
        return $this->kind;
    }

    public function isRecheck(): bool
    {
        return in_array($this->kind, [self::KIND_RECHECK, self::KIND_FAMILY_RECHECK], true);
    }

    public function isFamily(): bool
    {
        return in_array($this->kind, [self::KIND_FAMILY, self::KIND_FAMILY_RECHECK], true);
    }

    /** The role a «Так» gives (or confirms). */
    public function getRole(): string
    {
        return $this->isFamily() ? TelegramUser::ROLE_FAMILY : TelegramUser::ROLE_TENANT;
    }

    public function getStatus(): string
    {
        return $this->status;
    }

    public function isPending(): bool
    {
        return $this->status === self::PENDING;
    }

    public function getCreatedBy(): string
    {
        return $this->created_by;
    }

    public function getCreatedAt(): \DateTime
    {
        return $this->created_at;
    }

    public function getAskedAt(): ?\DateTime
    {
        return $this->asked_at;
    }

    public function markAsked(): static
    {
        $this->asked_at = self::now();

        return $this;
    }

    public function decide(string $status, ?TelegramUser $by): static
    {
        $this->status = $status;
        $this->decidedBy = $by;
        $this->decided_at = self::now();

        return $this;
    }

    public function getDecidedAt(): ?\DateTime
    {
        return $this->decided_at;
    }

    public function getDecidedBy(): ?TelegramUser
    {
        return $this->decidedBy;
    }

    public function getReportedAt(): ?\DateTime
    {
        return $this->reported_at;
    }

    public function markReported(): static
    {
        $this->reported_at = self::now();

        return $this;
    }
}
