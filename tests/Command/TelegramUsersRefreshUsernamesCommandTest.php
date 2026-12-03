<?php

namespace App\Tests\Command;

use App\Command\TelegramUsersRefreshUsernamesCommand;
use App\Entity\Account;
use App\Entity\TelegramUser;
use App\Repository\TelegramUserRepository;
use App\Service\ActionLog\ActorContext;
use App\Service\ActionLog\AdminActionJournal;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use SergiX44\Nutgram\Testing\FakeNutgram;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;

/**
 * app:telegram-users:refresh-usernames — dry run by default, asks Telegram by telegram_id,
 * writes only username / first / last name and one journal row, and only with --execute.
 */
class TelegramUsersRefreshUsernamesCommandTest extends TestCase
{
    private AdminActionJournal $journal;

    /** @var TelegramUser[] */
    private array $people;

    protected function setUp(): void
    {
        $this->journal = new AdminActionJournal(
            $this->createMock(Connection::class),
            new ActorContext(new TokenStorage(), new RequestStack()),
            new NullLogger(),
        );
        $this->journal->useMemory();

        $this->people = [
            $this->person(1, '100000001', 'Олена', null, null),         // gains a username
            $this->person(2, '100000002', 'Петро', 'Старий', 'petro'),  // unchanged
            $this->person(3, '100000003', 'Іра', null, 'ira_old'),      // blocked the bot
            $this->person(4, 'not-an-id', 'Без', null, null),           // never asked
        ];
    }

    private function person(int $id, string $tg, string $first, ?string $last, ?string $username): TelegramUser
    {
        return (new TelegramUser())
            ->setId($id)
            ->setTelegramId($tg)
            ->setChatId($tg)
            ->setPhoneNumber('38000000000' . $id)
            ->setFirstName($first)
            ->setLastName($last)
            ->setUsername($username)
            ->setAccount(new Account());
    }

    private function runCommand(array $options, int $flushes): CommandTester
    {
        $bot = FakeNutgram::instance();
        $bot->willReceive(['id' => 100000001, 'type' => 'private', 'first_name' => 'Олена', 'username' => 'olena_new']);
        $bot->willReceive(['id' => 100000002, 'type' => 'private', 'first_name' => 'Петро', 'last_name' => 'Старий', 'username' => 'petro']);
        $bot->willReceive([], false);

        $repo = $this->createMock(TelegramUserRepository::class);
        $repo->method('findBy')->willReturn($this->people);

        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects($this->exactly($flushes))->method('flush');

        $tester = new CommandTester(new TelegramUsersRefreshUsernamesCommand($bot, $repo, $em, $this->journal, 0));
        $tester->execute($options);

        // One getChat per person with a real telegram_id, each by that id.
        $asked = array_map(
            static fn (array $h): string => json_decode((string)$h['request']->getBody(), true)['chat_id'] ?? '',
            $bot->getRequestHistory(),
        );
        $this->assertSame(['100000001', '100000002', '100000003'], array_map('strval', $asked));

        return $tester;
    }

    public function testDryRunIsTheDefaultAndWritesNothing(): void
    {
        $tester = $this->runCommand([], 0);
        $out = $tester->getDisplay();

        $this->assertSame(0, $tester->getStatusCode());
        $this->assertStringContainsString('— → @olena_new', $out);
        $this->assertStringContainsString('змінилося 1, без змін 1, недоступні 1', $out);
        $this->assertNull($this->people[0]->getUsername(), 'a dry run leaves the entity as it was');
        $this->assertSame([], $this->journal->recorded());
    }

    public function testExecuteWritesOnlyTheChangedNamesAndOneJournalRow(): void
    {
        $tester = $this->runCommand(['--execute' => true], 1);

        $this->assertSame(0, $tester->getStatusCode());
        $this->assertSame('olena_new', $this->people[0]->getUsername());
        $this->assertSame('380000000001', $this->people[0]->getPhoneNumber());
        $this->assertSame('100000001', $this->people[0]->getChatId());
        $this->assertSame('ira_old', $this->people[2]->getUsername(), 'unreachable people are left alone');

        $rows = $this->journal->recorded();
        $this->assertCount(1, $rows);
        $this->assertSame('telegram_user', $rows[0]['target_type']);
        $this->assertSame(['username' => ['1' => [null, 'olena_new']]], $rows[0]['changes']);
    }

    /** Queue a raw Bot API reply — willReceive() cannot carry error_code / parameters. */
    private static function raw(FakeNutgram $bot, array $body): void
    {
        (function () use ($body) {
            $this->mockHandler->append(new Response($body['ok'] ? 200 : 400, [], json_encode($body)));
        })->call($bot);
    }

    /** @return array{0: CommandTester, 1: FakeNutgram} */
    private function runOne(callable $queue): array
    {
        $bot = FakeNutgram::instance();
        $queue($bot);

        $repo = $this->createMock(TelegramUserRepository::class);
        $repo->method('findBy')->willReturn([$this->people[0]]);

        $tester = new CommandTester(new TelegramUsersRefreshUsernamesCommand(
            $bot, $repo, $this->createMock(EntityManagerInterface::class), $this->journal, 0,
        ));
        $tester->execute([]);

        return [$tester, $bot];
    }

    public function testA429IsWaitedOutAndAskedOnce(): void
    {
        [$tester, $bot] = $this->runOne(function (FakeNutgram $bot): void {
            self::raw($bot, ['ok' => false, 'error_code' => 429, 'description' => 'Too Many Requests: retry after 1', 'parameters' => ['retry_after' => 1]]);
            self::raw($bot, ['ok' => true, 'result' => ['id' => 100000001, 'type' => 'private', 'first_name' => 'Олена', 'username' => 'olena_new']]);
        });

        $this->assertCount(2, $bot->getRequestHistory());
        $this->assertStringContainsString('змінилося 1, без змін 0, недоступні 0', $tester->getDisplay());
    }

    public function testALongFloodWaitIsNotSleptThrough(): void
    {
        [$tester, $bot] = $this->runOne(function (FakeNutgram $bot): void {
            self::raw($bot, ['ok' => false, 'error_code' => 429, 'description' => 'Too Many Requests: retry after 3600', 'parameters' => ['retry_after' => 3600]]);
        });

        $this->assertCount(1, $bot->getRequestHistory());
        $this->assertStringContainsString('недоступні 1', $tester->getDisplay());
    }

    public function testAReplyAboutSomebodyElseIsNotUsed(): void
    {
        [$tester] = $this->runOne(function (FakeNutgram $bot): void {
            $bot->willReceive(['id' => 999999999, 'type' => 'private', 'first_name' => 'Чужий', 'username' => 'stranger']);
        });

        $this->assertStringContainsString('відповідь не про цю людину', $tester->getDisplay());
        $this->assertStringContainsString('недоступні 1', $tester->getDisplay());
    }

    public function testAGroupReplyIsNotUsed(): void
    {
        [$tester] = $this->runOne(function (FakeNutgram $bot): void {
            $bot->willReceive(['id' => 100000001, 'type' => 'supergroup', 'title' => 'X', 'username' => 'group']);
        });

        $this->assertStringContainsString('недоступні 1', $tester->getDisplay());
    }

    public function testDryRunAndExecuteTogetherAreRefused(): void
    {
        $bot = FakeNutgram::instance();
        $repo = $this->createMock(TelegramUserRepository::class);
        $repo->expects($this->never())->method('findBy');

        $tester = new CommandTester(new TelegramUsersRefreshUsernamesCommand(
            $bot, $repo, $this->createMock(EntityManagerInterface::class), $this->journal, 0,
        ));

        $this->assertSame(1, $tester->execute(['--execute' => true, '--dry-run' => true]));
        $this->assertSame([], $bot->getRequestHistory());
    }
}
