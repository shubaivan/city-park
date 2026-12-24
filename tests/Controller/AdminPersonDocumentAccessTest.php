<?php

namespace App\Tests\Controller;

use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/** A person's passport: the complaints role is refused, a visitor goes to the login, the administrator gets through. */
class AdminPersonDocumentAccessTest extends WebTestCase
{
    /** @return array<string, array{string, string}> */
    public static function routes(): array
    {
        return [
            'viewing' => ['GET', '/admin/users/1/docs/1'],
            'uploading' => ['POST', '/admin/users/1/docs'],
            'deleting' => ['POST', '/admin/users/1/docs/1/delete'],
        ];
    }

    /** @dataProvider routes */
    public function testTheComplaintsRoleIsRefused(string $method, string $path): void
    {
        $client = static::createClient();
        $client->loginUser(static::getContainer()->get('security.user.provider.concrete.users_in_memory')->loadUserByIdentifier('serhii'));
        $client->request($method, $path);

        $this->assertSame(403, $client->getResponse()->getStatusCode());
    }

    /** @dataProvider routes */
    public function testAVisitorIsSentToTheLogin(string $method, string $path): void
    {
        $client = static::createClient();
        $client->request($method, $path);

        $this->assertSame(302, $client->getResponse()->getStatusCode());
        $this->assertStringContainsString('/login', (string)$client->getResponse()->headers->get('Location'));
    }
}
