<?php

namespace App\Tests\Controller;

use App\Controller\AdminExtractController;
use App\Entity\Account;
use App\Entity\PropertyExtract;
use App\Entity\TelegramUser;
use App\Repository\AccountRepository;
use App\Service\PropertyExtractService;
use App\Service\PropertyRegistry;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\User\InMemoryUser;
use Twig\Environment;

/**
 * An extract is somebody's ownership document. Only the full administrator opens it: not
 * the complaints role (who reads the object card), not the gate, not a visitor. And it is
 * served from the private store with its own type, never sniffed, never cached.
 */
class AdminExtractAccessTest extends WebTestCase
{
    private const PDF = "%PDF-1.4\n%%EOF\n";

    private function loginAs(string $login): KernelBrowser
    {
        $client = static::createClient();
        $provider = static::getContainer()->get('security.user.provider.concrete.users_in_memory');
        $client->loginUser($provider->loadUserByIdentifier($login));

        return $client;
    }

    /** @return array<string, array{string, string}> */
    public static function extractRoutes(): array
    {
        return [
            'viewing the file' => ['GET', '/admin/objects/1/extract'],
            'downloading it' => ['GET', '/admin/objects/1/extract?download=1'],
            'uploading or replacing' => ['POST', '/admin/objects/1/extract'],
            'deleting' => ['POST', '/admin/objects/1/extract/delete'],
        ];
    }

    /** @dataProvider extractRoutes */
    public function testTheComplaintsRoleIsRefused(string $method, string $path): void
    {
        $client = $this->loginAs('serhii');
        $client->request($method, $path);

        $this->assertSame(403, $client->getResponse()->getStatusCode(), $method . ' ' . $path . ' must be refused to the complaints role');
    }

    /** @dataProvider extractRoutes */
    public function testAVisitorIsSentToTheLogin(string $method, string $path): void
    {
        $client = static::createClient();
        $client->request($method, $path);

        $this->assertSame(302, $client->getResponse()->getStatusCode());
        $this->assertStringContainsString('/login', (string)$client->getResponse()->headers->get('Location'));
    }

    /** The administrator gets past the firewall (no database here, so not necessarily 200). */
    public function testTheAdministratorIsLetThrough(): void
    {
        $client = $this->loginAs('alina');
        $client->request('GET', '/admin/objects/1/extract');

        $this->assertNotSame(403, $client->getResponse()->getStatusCode());
        $this->assertNotSame(302, $client->getResponse()->getStatusCode());
    }

    public function testTheFileIsStreamedWithItsTypeAndNoCaching(): void
    {
        $dir = sys_get_temp_dir() . '/extract-serve-' . uniqid();
        mkdir($dir);
        $path = $dir . '/1-' . str_repeat('d', 32) . '.pdf';
        file_put_contents($path, self::PDF);

        $account = (new Account())->setAccountNumber('410012')->setApartmentNumber('12')->setHouseNumber('21')->setStreet('Козацька');
        $extract = (new PropertyExtract($account))->setFile(basename($path), 'Витяг кв 12.pdf', 'application/pdf', strlen(self::PDF), 'sha', null, 'alina');

        $accounts = $this->createMock(AccountRepository::class);
        $accounts->method('find')->willReturn($account);
        $extracts = $this->createMock(PropertyExtractService::class);
        $extracts->method('forAccount')->willReturn($extract);
        $extracts->method('path')->willReturn($path);

        self::bootKernel();
        $controller = new AdminExtractController();
        $controller->setContainer(static::getContainer());

        $inline = $controller->show(1, new Request(), $accounts, $extracts);
        $this->assertInstanceOf(BinaryFileResponse::class, $inline);
        $this->assertSame('application/pdf', $inline->headers->get('Content-Type'));
        $this->assertSame('nosniff', $inline->headers->get('X-Content-Type-Options'));
        $this->assertStringContainsString('no-store', (string)$inline->headers->get('Cache-Control'));
        $this->assertStringStartsWith('inline;', (string)$inline->headers->get('Content-Disposition'));
        $this->assertStringContainsString("filename*=utf-8''", (string)$inline->headers->get('Content-Disposition'));

        $download = $controller->show(1, new Request(['download' => '1']), $accounts, $extracts);
        $this->assertStringStartsWith('attachment;', (string)$download->headers->get('Content-Disposition'));

        @unlink($path);
        @rmdir($dir);
    }

    public function testAnObjectWithoutAnExtractIs404(): void
    {
        $accounts = $this->createMock(AccountRepository::class);
        $accounts->method('find')->willReturn(new Account());
        $extracts = $this->createMock(PropertyExtractService::class);
        $extracts->method('forAccount')->willReturn(null);

        self::bootKernel();
        $controller = new AdminExtractController();
        $controller->setContainer(static::getContainer());

        $this->expectException(NotFoundHttpException::class);
        $controller->show(1, new Request(), $accounts, $extracts);
    }

    /** Older versions are served by id — only the object's own; another object's id is a 404. */
    public function testAnEarlierVersionIsServedOnlyForItsOwnObject(): void
    {
        $dir = sys_get_temp_dir() . '/extract-serve-' . uniqid();
        mkdir($dir);
        $path = $dir . '/1-' . str_repeat('a', 32) . '.pdf';
        file_put_contents($path, self::PDF);

        $account = (new Account())->setAccountNumber('410012')->setApartmentNumber('12')->setHouseNumber('21')->setStreet('Козацька');
        $current = (new PropertyExtract($account))->setFile('1-' . str_repeat('b', 32) . '.pdf', 'new.pdf', 'application/pdf', 10, 'sha2', null, 'alina');
        $older = (new PropertyExtract($account))->setFile(basename($path), 'old.pdf', 'application/pdf', strlen(self::PDF), 'sha1', null, 'alina');
        (new \ReflectionProperty(PropertyExtract::class, 'id'))->setValue($current, 8);
        (new \ReflectionProperty(PropertyExtract::class, 'id'))->setValue($older, 7);

        $accounts = $this->createMock(AccountRepository::class);
        $accounts->method('find')->willReturn($account);
        $extracts = $this->createMock(PropertyExtractService::class);
        $extracts->method('historyFor')->willReturn([$current, $older]);
        $extracts->method('path')->willReturnCallback(static fn (PropertyExtract $e): ?string => $e === $older ? $path : null);

        self::bootKernel();
        $controller = new AdminExtractController();
        $controller->setContainer(static::getContainer());

        $response = $controller->show(1, new Request(), $accounts, $extracts, 7);
        $this->assertStringContainsString('old.pdf', (string)$response->headers->get('Content-Disposition'));

        @unlink($path);
        @rmdir($dir);

        $this->expectException(NotFoundHttpException::class);
        $controller->show(1, new Request(), $accounts, $extracts, 99);
    }

    /** The complaints role sees that there is an extract on the card — and nothing to open. */
    public function testTheObjectCardHidesTheFileFromTheComplaintsRole(): void
    {
        $admin = $this->renderCard('ROLE_ADMIN');
        $this->assertStringContainsString('/admin/objects/356/extract', $admin);
        $this->assertStringContainsString('Завантажити нову версію', $admin);
        $this->assertStringContainsString('name="version"', $admin);
        $this->assertStringContainsString('✅ поточний', $admin);
        $this->assertStringContainsString('🗂 попередній', $admin);
        $this->assertStringContainsString('Перший.pdf', $admin);
        $this->assertStringContainsString('версій: 2', $admin);
        $this->assertStringContainsString('Витяг кв 12.pdf', $admin);

        $complaints = $this->renderCard('ROLE_COMPLAINTS');
        $this->assertStringContainsString('📄 Витяг з реєстру', $complaints);
        $this->assertStringNotContainsString('/admin/objects/356/extract', $complaints);
        $this->assertStringNotContainsString('Витяг кв 12.pdf', $complaints);
        $this->assertStringNotContainsString('Перший.pdf', $complaints);
        $this->assertStringNotContainsString('name="version"', $complaints);
    }

    public function testAnObjectWithoutAnExtractOffersTheAdministratorTheUpload(): void
    {
        $html = $this->renderCard('ROLE_ADMIN', withExtract: false);

        $this->assertStringContainsString('Витяг не завантажено', $html);
        $this->assertStringContainsString('enctype="multipart/form-data"', $html);
        $this->assertStringContainsString('Завантажити витяг', $html);
    }

    private function renderCard(string $role, bool $withExtract = true): string
    {
        self::bootKernel();
        static::getContainer()->get('security.token_storage')->setToken(
            new UsernamePasswordToken(new InMemoryUser('alina', null, [$role]), 'main', [$role]),
        );

        // csrf_token() on the extract forms needs a session to keep the token in.
        $request = new \Symfony\Component\HttpFoundation\Request();
        $request->setSession(new \Symfony\Component\HttpFoundation\Session\Session(
            new \Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage(),
        ));
        static::getContainer()->get('request_stack')->push($request);

        $account = (new Account())->setAccountNumber('220050')->setApartmentNumber('12')->setHouseNumber('21')->setStreet('Козацька');
        (new \ReflectionProperty(Account::class, 'id'))->setValue($account, 356);
        $uploader = (new TelegramUser())->setFirstName('Ніка');
        (new \ReflectionProperty(TelegramUser::class, 'id'))->setValue($uploader, 9);
        $extract = (new PropertyExtract($account))->setFile('356-' . str_repeat('e', 32) . '.pdf', 'Витяг кв 12.pdf', 'application/pdf', 240_000, str_repeat('f', 64), $uploader, null);
        (new \ReflectionProperty(PropertyExtract::class, 'id'))->setValue($extract, 2);
        $first = (new PropertyExtract($account))->setFile('356-' . str_repeat('d', 32) . '.pdf', 'Перший.pdf', 'application/pdf', 1000, str_repeat('c', 64), null, 'alina');
        (new \ReflectionProperty(PropertyExtract::class, 'id'))->setValue($first, 1);

        return static::getContainer()->get(Environment::class)->render('admin/object.html.twig', [
            'account' => $account,
            'registry' => static::getContainer()->get(PropertyRegistry::class),
            'threshold' => 939.60,
            'tariff' => 13.5,
            'block' => null,
            'owners' => [],
            'siblings' => [],
            'groupDebt' => 0,
            'complaints' => [],
            'expected' => [],
            'cars' => [],
            'history' => [],
            'extractHistory' => $withExtract ? [$extract, $first] : [],
            'extractMissing' => [],
        ]);
    }
}
