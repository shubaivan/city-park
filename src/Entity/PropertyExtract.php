<?php

namespace App\Entity;

use App\Repository\PropertyExtractRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * «📄 Витяг» — the ownership extract from the state register, one per object (23.12.2026).
 *
 * Asked for to make verification better: the bot links a person to a flat on the strength
 * of a phone number the ОСББ has, and an extract is the document that says whose the flat
 * actually is. **Optional** — nothing in the bot depends on it.
 *
 * - **Residents upload once per object.** The partial unique index on `account_id` for
 *   bot rows is what makes «завантажити можна один раз» true under two family members
 *   pressing at the same moment; the service's own check only makes the refusal polite.
 * - **The panel keeps history.** An administrator may upload as often as needed, and every
 *   upload is a new row — the newest is the current extract, the older ones stay listed and
 *   downloadable, so a wrong upload never destroys a real one. Deleting a version is an
 *   explicit, confirmed, journalled act.
 * - **The file is personal data and never under public/.** It lives in a private directory
 *   (`PropertyExtractStore`), named by a random token, and is served only by an
 *   administrator-only controller.
 * - **Who uploaded it** is kept as the resident (SET NULL, like everywhere else) or, for a
 *   file the administrator imported from Viber or a message, the panel login.
 */
#[ORM\Entity(repositoryClass: PropertyExtractRepository::class)]
#[ORM\Table(name: 'property_extract')]
#[ORM\Index(name: 'pe_account_idx', columns: ['account_id'])]
#[ORM\UniqueConstraint(name: 'pe_bot_account_uniq', columns: ['account_id'], options: ['where' => "((source)::text = 'bot'::text)"])]
class PropertyExtract
{
    public const SOURCE_BOT = 'bot';
    public const SOURCE_ADMIN = 'admin';

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: Account::class)]
    #[ORM\JoinColumn(name: 'account_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private ?Account $account = null;

    /** Relative to the store's directory — never a path the browser sees. */
    #[ORM\Column(type: Types::STRING, length: 120, nullable: false)]
    private string $stored_name = '';

    #[ORM\Column(type: Types::STRING, length: 255, nullable: false)]
    private string $original_name = '';

    #[ORM\Column(type: Types::STRING, length: 64, nullable: false)]
    private string $mime_type = '';

    #[ORM\Column(type: Types::INTEGER, nullable: false)]
    private int $size_bytes = 0;

    #[ORM\Column(type: Types::STRING, length: 64, nullable: false)]
    private string $sha256 = '';

    #[ORM\ManyToOne(targetEntity: TelegramUser::class)]
    #[ORM\JoinColumn(name: 'uploaded_by_id', referencedColumnName: 'id', nullable: true, onDelete: 'SET NULL')]
    private ?TelegramUser $uploadedBy = null;

    /** The panel login, when the administrator uploaded it. */
    #[ORM\Column(type: Types::STRING, length: 64, nullable: true)]
    private ?string $uploaded_by_admin = null;

    #[ORM\Column(type: Types::STRING, length: 16, nullable: false, options: ['default' => self::SOURCE_BOT])]
    private string $source = self::SOURCE_BOT;

    #[ORM\Column(type: Types::DATETIME_MUTABLE, nullable: false)]
    private \DateTime $uploaded_at;

    public function __construct(Account $account)
    {
        $this->account = $account;
        $this->uploaded_at = new \DateTime('now', new \DateTimeZone('Europe/Kyiv'));
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getAccount(): ?Account
    {
        return $this->account;
    }

    public function getStoredName(): string
    {
        return $this->stored_name;
    }

    public function getOriginalName(): string
    {
        return $this->original_name;
    }

    public function getMimeType(): string
    {
        return $this->mime_type;
    }

    public function getSizeBytes(): int
    {
        return $this->size_bytes;
    }

    public function getSha256(): string
    {
        return $this->sha256;
    }

    public function getUploadedBy(): ?TelegramUser
    {
        return $this->uploadedBy;
    }

    public function getUploadedByAdmin(): ?string
    {
        return $this->uploaded_by_admin;
    }

    public function getSource(): string
    {
        return $this->source;
    }

    public function getUploadedAt(): \DateTime
    {
        return $this->uploaded_at;
    }

    public function isPdf(): bool
    {
        return $this->mime_type === 'application/pdf';
    }

    /** «Іван Петренко» or «панель: alina» — who put this file here. */
    public function getUploaderLabel(): string
    {
        if ($this->source === self::SOURCE_ADMIN) {
            return 'панель: ' . ($this->uploaded_by_admin ?? '—');
        }

        return $this->uploadedBy?->getDisplayName() ?? 'мешканець (видалений)';
    }

    /** The file behind this row — set once, when the row is made. */
    public function setFile(
        string $storedName,
        string $originalName,
        string $mimeType,
        int $sizeBytes,
        string $sha256,
        ?TelegramUser $uploadedBy,
        ?string $uploadedByAdmin,
    ): static {
        $this->stored_name = $storedName;
        $this->original_name = mb_substr($originalName, 0, 255);
        $this->mime_type = $mimeType;
        $this->size_bytes = $sizeBytes;
        $this->sha256 = $sha256;
        $this->uploadedBy = $uploadedBy;
        $this->uploaded_by_admin = $uploadedByAdmin !== null ? mb_substr($uploadedByAdmin, 0, 64) : null;
        $this->source = $uploadedByAdmin !== null ? self::SOURCE_ADMIN : self::SOURCE_BOT;
        $this->uploaded_at = new \DateTime('now', new \DateTimeZone('Europe/Kyiv'));

        return $this;
    }
}
