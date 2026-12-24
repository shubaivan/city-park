<?php

namespace App\Tests\Command;

use App\Command\BotBroadcastCommand;
use App\Entity\Account;
use App\Entity\TelegramUser;
use App\Repository\ScheduledSetRepository;
use App\Repository\TelegramUserRepository;
use App\Service\AdminTelegramChats;
use App\Service\GuardService;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use SergiX44\Nutgram\Nutgram;
use Symfony\Component\Console\Tester\CommandTester;

/** Who a broadcast reaches: --owners only role «Власник», --no-role only linked people with no role. */
class BotBroadcastAudienceTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/broadcast-test-' . bin2hex(random_bytes(4));
        mkdir($this->dir);
        file_put_contents($this->dir . '/text.html', 'Привіт');
    }

    protected function tearDown(): void
    {
        (new \Symfony\Component\Filesystem\Filesystem())->remove($this->dir);
    }

    private function user(int $chatId, bool $linked, ?string $role): TelegramUser
    {
        return (new TelegramUser())->setTelegramId((string)$chatId)->setChatId((string)$chatId)
            ->setAccount($linked ? new Account() : null)->setRole($role);
    }

    private function sentTo(string $option): array
    {
        $users = $this->createMock(TelegramUserRepository::class);
        $users->method('findAll')->willReturn([
            $this->user(1, true, TelegramUser::ROLE_OWNER),
            $this->user(2, true, TelegramUser::ROLE_TENANT),
            $this->user(3, true, null),
            $this->user(4, false, null),
            $this->user(5, false, null),
            $this->user(6, false, null),
        ]);

        $sent = [];
        $bot = $this->createMock(Nutgram::class);
        $names = array_map(static fn (\ReflectionParameter $p) => $p->getName(), (new \ReflectionMethod(Nutgram::class, 'sendMessage'))->getParameters());
        $bot->method('sendMessage')->willReturnCallback(function (...$values) use (&$sent, $names) {
            $sent[] = (int)array_combine(array_slice($names, 0, count($values)), $values)['chat_id'];

            return null;
        });

        (new CommandTester(new BotBroadcastCommand(
            $bot,
            $users,
            new NullLogger(),
            $this->dir,
            new GuardService($this->createMock(ScheduledSetRepository::class), '5'),
            null,
            null,
            new AdminTelegramChats('main_admin:6'),
        )))
            ->execute(['name' => 'test-audience', 'file' => $this->dir . '/text.html', $option => true]);

        return $sent;
    }

    public function testOwnersOnly(): void
    {
        $this->assertSame([1], $this->sentTo('--owners'));
    }

    public function testUnlinkedPeopleOnlyAndNeverStaff(): void
    {
        $this->assertSame([4], $this->sentTo('--unlinked'));
    }

    public function testLinkedWithoutARoleOnly(): void
    {
        $this->assertSame([3], $this->sentTo('--no-role'));
    }
}
