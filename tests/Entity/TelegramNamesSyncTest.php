<?php

namespace App\Tests\Entity;

use App\Entity\Account;
use App\Entity\TelegramUser;
use PHPUnit\Framework\TestCase;

/**
 * TelegramUser::syncTelegramNames() — the one writer of username / first / last name after
 * the first /start. It must change those three and nothing else: never the phone, the
 * flat, the role or the chat_id, which are what decide who a person is to the bot.
 */
class TelegramNamesSyncTest extends TestCase
{
    private function user(): TelegramUser
    {
        $account = new Account();

        return (new TelegramUser())
            ->setId(7)
            ->setTelegramId('100000001')
            ->setChatId('100000001')
            ->setPhoneNumber('380000000001')
            ->setFirstName('Олена')
            ->setLastName(null)
            ->setUsername(null)
            ->setFullName('Тестова Олена')
            ->setRole('owner')
            ->setAccount($account);
    }

    public function testANewUsernameIsWrittenAndReported(): void
    {
        $user = $this->user();

        $changes = $user->syncTelegramNames('new_handle', 'Олена', null);

        $this->assertSame(['username' => [null, 'new_handle']], $changes);
        $this->assertSame('new_handle', $user->getUsername());
    }

    public function testNothingChangedReportsNothing(): void
    {
        $user = $this->user()->setUsername('same');

        $this->assertSame([], $user->syncTelegramNames('same', 'Олена', null));
    }

    public function testAnAtSignAndSpacesAreNotStored(): void
    {
        $user = $this->user();

        $user->syncTelegramNames(' @handle ', ' Олена ', '  ');

        $this->assertSame('handle', $user->getUsername());
        $this->assertSame('Олена', $user->getFirstName());
        $this->assertNull($user->getLastName());
    }

    public function testADroppedUsernameAndLastNameAreCleared(): void
    {
        $user = $this->user()->setUsername('old_handle')->setLastName('Стара');

        $changes = $user->syncTelegramNames(null, 'Олена', null);

        $this->assertSame(['username' => ['old_handle', null], 'last_name' => ['Стара', null]], $changes);
        $this->assertNull($user->getUsername());
        $this->assertNull($user->getLastName());
    }

    public function testAMissingFirstNameKeepsTheStoredOne(): void
    {
        $user = $this->user();

        $this->assertSame([], $user->syncTelegramNames(null, null, null));
        $this->assertSame('Олена', $user->getFirstName());
    }

    public function testNothingButTheThreeNameFieldsIsTouched(): void
    {
        $user = $this->user();
        $account = $user->getAccount();

        $user->syncTelegramNames('x', 'Інше', 'Ім’я');

        $this->assertSame(7, $user->getId());
        $this->assertSame('100000001', $user->getTelegramId());
        $this->assertSame('100000001', $user->getChatId());
        $this->assertSame('380000000001', $user->getPhoneNumber());
        $this->assertSame('Тестова Олена', $user->getFullName());
        $this->assertSame('owner', $user->getRole());
        $this->assertSame($account, $user->getAccount());
    }
}
