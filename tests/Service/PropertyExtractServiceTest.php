<?php

namespace App\Tests\Service;

use App\Entity\Account;
use App\Entity\PropertyExtract;
use App\Entity\TelegramUser;
use App\Repository\PropertyExtractRepository;
use App\Service\ActionLog\ActorContext;
use App\Service\ActionLog\AdminActionJournal;
use App\Service\OwnerGroupService;
use App\Service\PropertyExtractRules;
use App\Service\PropertyExtractService;
use App\Service\PropertyExtractStore;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;

/**
 * «📄 Витяг»: once per object from the bot, only by somebody linked to it, PDF/JPG/PNG up to
 * 12 MB — checked on the bytes, with the file kept outside public/ and every change
 * journalled. The panel adds versions and never overwrites one.
 */
class PropertyExtractServiceTest extends TestCase
{
    private const PDF = "%PDF-1.4\n1 0 obj << /Type /Catalog >> endobj\ntrailer << /Root 1 0 R >>\n%%EOF\n";

    private string $dir;

    private string $tmp;

    private ?PropertyExtract $existing = null;

    /** @var object[] */
    private array $persisted = [];

    private int $flushes = 0;

    private ?\Throwable $flushThrows = null;

    private AdminActionJournal $journal;

    /** @var Account[] */
    private array $siblings = [];

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/extract-store-' . uniqid();
        $this->tmp = sys_get_temp_dir() . '/extract-upload-' . uniqid();
        file_put_contents($this->tmp, self::PDF);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->dir);
        @unlink($this->tmp);
    }

    private function service(): PropertyExtractService
    {
        $repo = $this->createMock(PropertyExtractRepository::class);
        $repo->method('currentFor')->willReturnCallback(fn () => $this->existing);

        $groups = $this->createMock(OwnerGroupService::class);
        $groups->method('siblings')->willReturnCallback(fn () => $this->siblings);

        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('persist')->willReturnCallback(function (object $o): void {
            $this->persisted[] = $o;
        });
        $em->method('flush')->willReturnCallback(function (): void {
            $this->flushes++;

            if ($this->flushThrows !== null) {
                throw $this->flushThrows;
            }
        });

        $this->journal = new AdminActionJournal(
            $this->createMock(Connection::class),
            new ActorContext(new TokenStorage(), new RequestStack()),
            new NullLogger(),
        );
        $this->journal->useMemory();

        return new PropertyExtractService($repo, new PropertyExtractStore($this->dir), $groups, $em, $this->journal, new NullLogger());
    }

    private function account(int $id, string $apartment = '12'): Account
    {
        $account = (new Account())->setAccountNumber('41' . str_pad((string)$id, 4, '0', STR_PAD_LEFT))
            ->setApartmentNumber($apartment)->setHouseNumber('21')->setStreet('Козацька');
        (new \ReflectionProperty(Account::class, 'id'))->setValue($account, $id);

        return $account;
    }

    private function resident(Account $account, ?string $role = TelegramUser::ROLE_OWNER): TelegramUser
    {
        $user = (new TelegramUser())->setTelegramId('100500')->setAccount($account)->setRole($role);
        (new \ReflectionProperty(TelegramUser::class, 'id'))->setValue($user, 5);

        return $user;
    }

    /** @return string[] */
    private function storedFiles(): array
    {
        return glob($this->dir . '/*') ?: [];
    }

    public function testTheFirstUploadIsStoredPrivatelyAndJournalled(): void
    {
        $flat = $this->account(1);
        $result = $this->service()->uploadFromBot($flat, $this->resident($flat), $flat, $this->tmp, 'витяг.pdf');

        $this->assertSame(PropertyExtractService::SAVED, $result);
        $this->assertCount(1, $this->persisted);
        $extract = $this->persisted[0];
        $this->assertInstanceOf(PropertyExtract::class, $extract);
        $this->assertSame('application/pdf', $extract->getMimeType());
        $this->assertSame(hash('sha256', self::PDF), $extract->getSha256());
        $this->assertSame(strlen(self::PDF), $extract->getSizeBytes());
        $this->assertSame('витяг.pdf', $extract->getOriginalName());
        $this->assertSame(PropertyExtract::SOURCE_BOT, $extract->getSource());

        $files = $this->storedFiles();
        $this->assertCount(1, $files);
        $this->assertStringNotContainsString('/public/', $files[0]);
        $this->assertSame(self::PDF, file_get_contents($files[0]));

        $rows = $this->journal->recorded();
        $this->assertCount(1, $rows);
        $this->assertStringContainsString('завантажено витяг', $rows[0]['summary']);
        $this->assertSame(1, $rows[0]['account_id']);
    }

    /** Once per object: a second upload is refused whoever uploaded the first. */
    public function testAnObjectWithAnExtractRefusesAnotherFromTheBot(): void
    {
        $flat = $this->account(1);
        $this->existing = (new PropertyExtract($flat))->setFile('1-' . str_repeat('a', 32) . '.pdf', 'old.pdf', 'application/pdf', 10, 'x', null, null);

        $result = $this->service()->uploadFromBot($flat, $this->resident($flat), $flat, $this->tmp, 'new.pdf');

        $this->assertSame(PropertyExtractService::ALREADY, $result);
        $this->assertSame([], $this->persisted);
        $this->assertSame(0, $this->flushes);
        $this->assertSame([], $this->storedFiles());
        $this->assertSame('old.pdf', $this->existing->getOriginalName());
    }

    /** Two family members at the same instant: the unique index decides, the loser's file goes. */
    public function testALostRaceIsAnsweredAsAlreadyUploadedAndLeavesNoFile(): void
    {
        $flat = $this->account(1);
        $this->flushThrows = $this->createMock(UniqueConstraintViolationException::class);

        $result = $this->service()->uploadFromBot($flat, $this->resident($flat), $flat, $this->tmp, 'v.pdf');

        $this->assertSame(PropertyExtractService::ALREADY, $result);
        $this->assertSame([], $this->storedFiles());
        $this->assertSame([], $this->journal->recorded());
    }

    public function testSomebodyNotLinkedToTheObjectCannotUpload(): void
    {
        $mine = $this->account(1);
        $neighbours = $this->account(2, '13');

        $result = $this->service()->uploadFromBot($mine, $this->resident($mine), $neighbours, $this->tmp, 'v.pdf');

        $this->assertSame(PropertyExtractService::FORBIDDEN, $result);
        $this->assertSame([], $this->storedFiles());
    }

    /** The owner acts for the whole owner group; a tenant uploads nothing — an extract proves ownership. */
    public function testTheOwnerGroupIsTheOwnersButNotTheTenants(): void
    {
        $flat = $this->account(1);
        $parking = $this->account(3, '103');
        $this->siblings = [$parking];
        $service = $this->service();

        $this->assertTrue($service->mayUpload($flat, $this->resident($flat), $parking));
        $this->assertSame([$flat, $parking], $service->objectsFor($flat, $this->resident($flat)));

        $tenant = $this->resident($flat, TelegramUser::ROLE_TENANT);
        $this->assertFalse($service->mayUpload($flat, $tenant, $parking));
        $this->assertFalse($service->mayUpload($flat, $tenant, $flat));
        $this->assertSame(PropertyExtractService::FORBIDDEN, $service->uploadFromBot($flat, $tenant, $flat, $this->tmp, 'v.pdf'));
        $this->assertSame(PropertyExtractService::FORBIDDEN, $service->uploadFromBot($flat, $tenant, $parking, $this->tmp, 'v.pdf'));
    }

    /** Only «Власник»: family and a resident whose role nobody set yet see the status, nothing more. */
    public function testOnlyTheOwnerUploads(): void
    {
        $flat = $this->account(1);
        $service = $this->service();

        foreach ([TelegramUser::ROLE_FAMILY, null] as $role) {
            $person = $this->resident($flat, $role);
            $this->assertFalse($service->mayUpload($flat, $person, $flat));
            $this->assertSame([$flat], $service->objectsFor($flat, $person));
        }
    }

    public function testAnUnlinkedReaderHasNoObjects(): void
    {
        $this->assertSame([], $this->service()->objectsFor(null, new TelegramUser()));
    }

    /** The bytes decide, not the name: a text file called .pdf is not an extract. */
    public function testAFileThatIsNotReallyAPdfOrPictureIsRefused(): void
    {
        file_put_contents($this->tmp, "just some text, renamed\n");
        $flat = $this->account(1);

        $result = $this->service()->uploadFromBot($flat, $this->resident($flat), $flat, $this->tmp, 'fake.pdf');

        $this->assertSame(PropertyExtractService::BAD_TYPE, $result);
        $this->assertSame([], $this->storedFiles());
    }

    public function testAFileOverTenMegabytesIsRefused(): void
    {
        $handle = fopen($this->tmp, 'wb');
        fwrite($handle, '%PDF-1.4' . "\n");
        ftruncate($handle, PropertyExtractRules::MAX_BYTES + 1);
        fclose($handle);
        $flat = $this->account(1);

        $result = $this->service()->uploadFromBot($flat, $this->resident($flat), $flat, $this->tmp, 'big.pdf');

        $this->assertSame(PropertyExtractService::TOO_BIG, $result);
        $this->assertSame([], $this->storedFiles());
    }

    public function testAPngIsAcceptedAndKeepsItsType(): void
    {
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==');
        file_put_contents($this->tmp, $png);
        $flat = $this->account(1);

        $result = $this->service()->uploadFromBot($flat, $this->resident($flat), $flat, $this->tmp, 'vytyah-foto');

        $this->assertSame(PropertyExtractService::SAVED, $result);
        $this->assertSame('image/png', $this->persisted[0]->getMimeType());
        $this->assertSame('vytyah-foto.png', $this->persisted[0]->getOriginalName());
        $this->assertStringEndsWith('.png', $this->storedFiles()[0]);
    }

    /** The administrator may upload again as often as needed; the previous file and row stay as history. */
    public function testTheAdministratorAddsANewVersionAndThePreviousOneIsKept(): void
    {
        $flat = $this->account(1);
        mkdir($this->dir);
        $old = '1-' . str_repeat('b', 32) . '.pdf';
        file_put_contents($this->dir . '/' . $old, self::PDF);
        $this->existing = (new PropertyExtract($flat))->setFile($old, 'wrong.pdf', 'application/pdf', 10, 'oldsha', $this->resident($flat), null);

        $service = $this->service();
        $this->assertSame(PropertyExtractService::SAVED, $service->uploadFromAdmin($flat, $this->tmp, 'correct.pdf', 'alina'));
        $this->assertSame(PropertyExtractService::SAVED, $service->uploadFromAdmin($flat, $this->tmp, 'again.pdf', 'alina'));

        $this->assertFileExists($this->dir . '/' . $old);
        $this->assertCount(3, $this->storedFiles());
        $this->assertCount(2, $this->persisted);
        $this->assertNotSame($this->existing, $this->persisted[0]);
        $this->assertSame('wrong.pdf', $this->existing->getOriginalName(), 'the earlier row is untouched');
        $this->assertSame('correct.pdf', $this->persisted[0]->getOriginalName());
        $this->assertSame(PropertyExtract::SOURCE_ADMIN, $this->persisted[0]->getSource());
        $this->assertSame('alina', $this->persisted[0]->getUploadedByAdmin());
        $this->assertNull($this->persisted[0]->getUploadedBy());
        $this->assertStringContainsString('нову версію', $this->journal->recorded()[0]['summary']);
        $this->assertSame(['oldsha', hash('sha256', self::PDF)], $this->journal->recorded()[0]['changes']['extract_sha256']);
    }

    /** The admin's version does not reopen the bot: an object with any extract refuses residents. */
    public function testAResidentCannotUploadOnceTheAdministratorHas(): void
    {
        $flat = $this->account(1);
        $this->existing = (new PropertyExtract($flat))->setFile('1-' . str_repeat('d', 32) . '.pdf', 'v.pdf', 'application/pdf', 10, 'sha', null, 'alina');

        $result = $this->service()->uploadFromBot($flat, $this->resident($flat), $flat, $this->tmp, 'mine.pdf');

        $this->assertSame(PropertyExtractService::ALREADY, $result);
        $this->assertSame([], $this->persisted);
    }

    public function testDeletingRemovesTheFileAndIsJournalled(): void
    {
        $flat = $this->account(1);
        mkdir($this->dir);
        $name = '1-' . str_repeat('c', 32) . '.pdf';
        file_put_contents($this->dir . '/' . $name, self::PDF);
        $extract = (new PropertyExtract($flat))->setFile($name, 'v.pdf', 'application/pdf', 10, 'sha', null, 'alina');

        $this->service()->delete($extract);

        $this->assertFileDoesNotExist($this->dir . '/' . $name);
        $this->assertStringContainsString('видалено версію витягу', $this->journal->recorded()[0]['summary']);
    }

    /** A stored name from the database never becomes a path outside the store. */
    public function testTheStoreRefusesNamesThatAreNotItsOwn(): void
    {
        $store = new PropertyExtractStore($this->dir);

        $this->assertNull($store->path('../../.env'));
        $this->assertNull($store->path('1-' . str_repeat('a', 32) . '.php'));
        $this->assertNull($store->path('1-' . str_repeat('a', 32) . '.pdf'), 'missing on disk');
    }

    public function testDeclaredTypesAndSizesBeforeDownloading(): void
    {
        $this->assertNull(PropertyExtractRules::declaredProblem('application/pdf', 'v.pdf', 1000));
        $this->assertNull(PropertyExtractRules::declaredProblem('image/jpeg', 'v.jpg', 1000));
        $this->assertNull(PropertyExtractRules::declaredProblem('image/png', 'v.png', null));
        $this->assertNull(PropertyExtractRules::declaredProblem('application/octet-stream', 'v.PDF', 1000));
        $this->assertSame(PropertyExtractRules::BAD_TYPE, PropertyExtractRules::declaredProblem('application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'v.docx', 1000));
        $this->assertSame(PropertyExtractRules::BAD_TYPE, PropertyExtractRules::declaredProblem('video/mp4', 'v.mp4', 1000));
        $this->assertSame(PropertyExtractRules::BAD_TYPE, PropertyExtractRules::declaredProblem(null, 'v.heic', 1000));
        $this->assertSame(PropertyExtractRules::TOO_BIG, PropertyExtractRules::declaredProblem('application/pdf', 'v.pdf', PropertyExtractRules::MAX_BYTES + 1));
        $this->assertNull(PropertyExtractRules::declaredProblem('application/pdf', 'v.pdf', PropertyExtractRules::MAX_BYTES));
    }
}
