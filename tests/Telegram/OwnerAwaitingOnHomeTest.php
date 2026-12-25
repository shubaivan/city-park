<?php

namespace App\Tests\Telegram;

use App\Entity\Account;
use App\Entity\TelegramUser;
use App\Entity\TenantRequest;
use App\Telegram\Start\Command\StartCommand;
use PHPUnit\Framework\TestCase;

/**
 * «Головна» of an owner shows the requests waiting for his answer with the same ✅/❌
 * (Иван, 25.12.2026); the buttons bring him back to «Головна».
 */
class OwnerAwaitingOnHomeTest extends TestCase
{
    private function request(int $id, string $name, string $kind): TenantRequest
    {
        $person = (new TelegramUser())->setTelegramId((string)(5000 + $id))->setFirstName($name);
        $request = new TenantRequest($person, (new Account())->setAccountNumber('210099'), $kind, 'main_admin');
        (new \ReflectionProperty(TenantRequest::class, 'id'))->setValue($request, $id);

        return $request;
    }

    public function testNothingWaitingRendersNothing(): void
    {
        $this->assertSame('', StartCommand::renderAwaiting([]));
        $this->assertSame([], StartCommand::awaitingRows([]));
    }

    public function testOneRequestGetsTheLineAndThePlainButtons(): void
    {
        $request = $this->request(11, 'Ганна', TenantRequest::KIND_FAMILY_RECHECK);

        $this->assertStringContainsString('👪 Чекає вашого підтвердження: <b>Ганна</b> — член родини', StartCommand::renderAwaiting([$request]));

        [$row] = StartCommand::awaitingRows([$request]);
        $this->assertSame(['✅ Так', '❌ Ні'], array_map(static fn ($b) => $b->text, $row));
        $this->assertSame(['tenant:yes:11:home', 'tenant:no:11:home'], array_map(static fn ($b) => $b->callback_data, $row));
    }

    public function testSeveralRequestsNameThePersonOnTheirButtons(): void
    {
        $rows = StartCommand::awaitingRows([$this->request(11, 'Ганна', TenantRequest::KIND_FAMILY), $this->request(12, 'Олег', TenantRequest::KIND_NEW)]);

        $this->assertSame('✅ Так — Олег', $rows[1][0]->text);
        $this->assertStringContainsString('🏠 Чекає вашого підтвердження: <b>Олег</b> — орендар', StartCommand::renderAwaiting([$this->request(12, 'Олег', TenantRequest::KIND_NEW)]));
    }

    public function testTheHomeButtonsAreRoutedToTheOwnersAnswer(): void
    {
        $this->assertStringContainsString("'^tenant:(?:yes|no):\\d+(?::home)?$'", (string)file_get_contents(dirname(__DIR__, 2) . '/config/telegram.php'));
        $this->assertSame(1, preg_match('/^tenant:(?:yes|no):\d+(?::home)?$/', 'tenant:yes:11:home'));
    }
}
