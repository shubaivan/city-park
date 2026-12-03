<?php

namespace App\Tests\Service;

use App\Entity\Account;
use App\Entity\TelegramUser;
use App\Repository\ExpectedResidentRepository;
use App\Repository\TelegramUserRepository;
use App\Service\TelegramUserService;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;

/**
 * initUser() keeps a known person's @username and name in step with the update's `from`.
 *
 * Until 03.12.2026 they were written on the first /start only, and half the linked
 * residents ended up with an empty or stale @username the panel could not find them by.
 * The person is looked up by telegram_id alone; the name is only ever the thing updated.
 */
class TelegramUserNamesRefreshTest extends TestCase
{
    private function known(): TelegramUser
    {
        return (new TelegramUser())
            ->setId(7)
            ->setTelegramId('100000001')
            ->setChatId('100000001')
            ->setPhoneNumber('380500000001')
            ->setFirstName('Олена')
            ->setLastName(null)
            ->setUsername(null)
            ->setAccount(new Account());
    }

    private function service(?TelegramUser $found, int $flushes): TelegramUserService
    {
        $repo = $this->createMock(TelegramUserRepository::class);
        $repo->expects($this->once())->method('getByTelegramId')->with('100000001')->willReturn($found);

        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects($this->exactly($flushes))->method('flush');

        return new TelegramUserService($repo, $this->createMock(ExpectedResidentRepository::class), $em);
    }

    public function testAKnownPersonsNewUsernameAndNameAreSavedInOneFlush(): void
    {
        $user = $this->known();
        $account = $user->getAccount();

        $this->service($user, 1)->initUser([
            'id' => '100000001',
            'first_name' => 'Олена',
            'last_name' => 'Нова',
            'username' => 'new_handle',
            'chat_id' => '100000001',
        ]);

        $this->assertSame('new_handle', $user->getUsername());
        $this->assertSame('Нова', $user->getLastName());
        $this->assertSame('380500000001', $user->getPhoneNumber(), 'the phone is never touched');
        $this->assertSame($account, $user->getAccount(), 'the flat is never touched');
    }

    public function testAUsernameThePersonDroppedIsCleared(): void
    {
        $user = $this->known()->setUsername('old_handle');

        $this->service($user, 1)->initUser(['id' => '100000001', 'first_name' => 'Олена', 'chat_id' => '100000001']);

        $this->assertNull($user->getUsername());
    }

    public function testAnUpdateWithoutAChatIdStillSavesARename(): void
    {
        $user = $this->known();

        $this->service($user, 1)->initUser(['id' => '100000001', 'first_name' => 'Олена', 'username' => 'h']);

        $this->assertSame('h', $user->getUsername());
        $this->assertSame('100000001', $user->getChatId());
    }

    public function testNoChatIdAndNoRenameMeansNoFlush(): void
    {
        $this->service($this->known(), 0)->initUser(['id' => '100000001', 'first_name' => 'Олена']);
    }

    public function testNonStringNamesAreIgnoredNotCast(): void
    {
        $user = $this->known()->setUsername('kept');

        $this->service($user, 0)->initUser(['id' => '100000001', 'first_name' => ['x'], 'username' => 'kept', 'last_name' => 5]);

        $this->assertSame('Олена', $user->getFirstName());
        $this->assertSame('kept', $user->getUsername());
    }
}
