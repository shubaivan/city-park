<?php

namespace App\Entity;

use App\Repository\PersonDocumentRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * A person's own document, attached to their card in the panel (24.12.2026): for now the
 * passport page with the ПІБ (or, for a tenant, the lease contract), which is how we identify
 * somebody before linking them.
 * Owners' passports are deleted after the check; tenants' are kept. Files live in the
 * private store (`PERSON_DOCS_DIR`), never under public/.
 */
#[ORM\Entity(repositoryClass: PersonDocumentRepository::class)]
#[ORM\Table(name: 'person_document')]
#[ORM\Index(name: 'pd_user_idx', columns: ['telegram_user_id'])]
class PersonDocument
{
    public const TYPE_PASSPORT = 'passport';
    /** A tenant (or family member) may show the lease contract instead of the passport page. */
    public const TYPE_CONTRACT = 'contract';

    public const TYPES = [self::TYPE_PASSPORT => 'Паспорт', self::TYPE_CONTRACT => 'Договір оренди'];

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: TelegramUser::class)]
    #[ORM\JoinColumn(name: 'telegram_user_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private TelegramUser $person;

    #[ORM\Column(type: Types::STRING, length: 16)]
    private string $type;

    #[ORM\Column(type: Types::STRING, length: 120)]
    private string $stored_name = '';

    #[ORM\Column(type: Types::STRING, length: 255)]
    private string $original_name = '';

    #[ORM\Column(type: Types::STRING, length: 64)]
    private string $mime_type = '';

    #[ORM\Column(type: Types::INTEGER)]
    private int $size_bytes = 0;

    #[ORM\Column(type: Types::STRING, length: 64)]
    private string $sha256 = '';

    #[ORM\Column(type: Types::STRING, length: 64)]
    private string $uploaded_by_admin = '';

    #[ORM\Column(type: Types::DATETIME_MUTABLE)]
    private \DateTime $uploaded_at;

    public function __construct(TelegramUser $person, string $type)
    {
        $this->person = $person;
        $this->type = $type;
        $this->uploaded_at = new \DateTime('now', new \DateTimeZone('Europe/Kyiv'));
    }

    public function setFile(string $storedName, string $originalName, string $mimeType, int $sizeBytes, string $sha256, string $admin): static
    {
        $this->stored_name = $storedName;
        $this->original_name = mb_substr($originalName, 0, 255);
        $this->mime_type = $mimeType;
        $this->size_bytes = $sizeBytes;
        $this->sha256 = $sha256;
        $this->uploaded_by_admin = mb_substr($admin, 0, 64);

        return $this;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getPerson(): TelegramUser
    {
        return $this->person;
    }

    public function getType(): string
    {
        return $this->type;
    }

    public function getTypeLabel(): string
    {
        return self::TYPES[$this->type] ?? $this->type;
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

    public function getUploadedByAdmin(): string
    {
        return $this->uploaded_by_admin;
    }

    public function getUploadedAt(): \DateTime
    {
        return $this->uploaded_at;
    }
}
