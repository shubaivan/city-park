<?php

namespace App\Tests\Service;

use App\Entity\PersonDocument;
use App\Entity\TelegramUser;
use App\Repository\PersonDocumentRepository;
use App\Service\ActionLog\AdminActionJournal;
use App\Service\PersonDocumentService;
use App\Service\PropertyExtractStore;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;

/** Passports: PDF/JPG/PNG checked on the bytes, kept in the private store, every upload and delete journalled. */
class PersonDocumentServiceTest extends TestCase
{
    private const PDF = "%PDF-1.4\n1 0 obj << /Type /Catalog >> endobj\ntrailer << /Root 1 0 R >>\n%%EOF\n";

    private string $dir;
    private string $tmp;
    private array $journal = [];

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/person-docs-' . uniqid();
        $this->tmp = sys_get_temp_dir() . '/person-doc-upload-' . uniqid();
        file_put_contents($this->tmp, self::PDF);
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->dir . '/*') ?: []);
        @rmdir($this->dir);
        @unlink($this->tmp);
    }

    private function service(): PersonDocumentService
    {
        $journal = $this->createMock(AdminActionJournal::class);
        $journal->method('record')->willReturnCallback(function (array $row): void {
            $this->journal[] = $row;
        });

        return new PersonDocumentService(
            $this->createMock(PersonDocumentRepository::class),
            $this->createMock(EntityManagerInterface::class),
            $journal,
            new PropertyExtractStore($this->dir),
        );
    }

    private function person(): TelegramUser
    {
        $person = (new TelegramUser())->setFirstName('Поліна');
        (new \ReflectionProperty(TelegramUser::class, 'id'))->setValue($person, 353);

        return $person;
    }

    public function testAPassportIsStoredPrivatelyAndJournalled(): void
    {
        $this->assertSame(PersonDocumentService::SAVED, $this->service()->upload($this->person(), PersonDocument::TYPE_PASSPORT, $this->tmp, 'pass.pdf', 'main_admin'));
        $this->assertCount(1, glob($this->dir . '/353-*.pdf'));
        $this->assertSame('main_admin', $this->journal[0]['actor']);
        $this->assertStringContainsString('Паспорт', $this->journal[0]['summary']);
    }

    public function testATenantsLeaseContractIsAcceptedInsteadOfAPassport(): void
    {
        $this->assertSame(PersonDocumentService::SAVED, $this->service()->upload($this->person(), PersonDocument::TYPE_CONTRACT, $this->tmp, 'dohovir.pdf', 'main_admin'));
        $this->assertSame('Договір оренди', PersonDocument::TYPES[PersonDocument::TYPE_CONTRACT]);
    }

    public function testAnUnknownTypeIsRefused(): void
    {
        $this->assertNotSame(PersonDocumentService::SAVED, $this->service()->upload($this->person(), 'diploma', $this->tmp, 'd.pdf', 'main_admin'));
    }

    public function testSomethingThatIsNotADocumentIsRefused(): void
    {
        file_put_contents($this->tmp, 'not a pdf');

        $this->assertSame(PersonDocumentService::BAD_TYPE, $this->service()->upload($this->person(), PersonDocument::TYPE_PASSPORT, $this->tmp, 'x.pdf', 'main_admin'));
        $this->assertSame([], $this->journal);
    }

    public function testDeletingRemovesTheFileAndIsJournalled(): void
    {
        $service = $this->service();
        $store = new PropertyExtractStore($this->dir);
        $document = (new PersonDocument($this->person(), PersonDocument::TYPE_PASSPORT))
            ->setFile($store->save($this->tmp, 353, 'pdf'), 'pass.pdf', 'application/pdf', 10, 'x', 'main_admin');

        $service->delete($document, 'main_admin');

        $this->assertSame([], glob($this->dir . '/*'));
        $this->assertStringContainsString('видалено документ', $this->journal[0]['summary']);
    }
}
