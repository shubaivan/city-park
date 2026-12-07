<?php

namespace App\Tests\Command;

use App\Command\ResidentChatExitSyncCommand;
use App\Entity\Account;
use App\Entity\ExpectedResident;
use App\Entity\TelegramUser;
use App\Repository\ExpectedResidentRepository;
use App\Repository\ScheduledSetRepository;
use App\Repository\TelegramUserRepository;
use App\Service\ActionLog\ActorContext;
use App\Service\ActionLog\AdminActionJournal;
use App\Service\AdminTelegramChats;
use App\Service\GuardService;
use App\Service\ResidentChatService;
use App\Service\TelegramUserService;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Chat\ChatMember;
use SergiX44\Nutgram\Telegram\Types\Chat\ChatMemberAdministrator;
use SergiX44\Nutgram\Telegram\Types\Chat\ChatMemberLeft;
use SergiX44\Nutgram\Telegram\Types\Chat\ChatMemberMember;
use SergiX44\Nutgram\Telegram\Types\Chat\ChatMemberRestricted;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;

/**
 * resident-chat:exit-sync — once a night, everybody in the residents' chat without a flat
 * is kicked (ban + unban), journalled, and main_admin gets one summary. Admins, the guard
 * and the configured keep-list are never touched; --dry-run touches nothing at all.
 */
class ResidentChatExitSyncCommandTest extends TestCase
{
    private const CHAT = '-1002345678901';
    private const ADMIN_CHAT = 471925876;

    private AdminActionJournal $journal;

    /** @var array<string, ChatMember|\Throwable> telegram id => what getChatMember answers */
    private array $members = [];

    /** @var TelegramUser[] */
    private array $people = [];

    protected function setUp(): void
    {
        $this->journal = new AdminActionJournal(
            $this->createMock(Connection::class),
            new ActorContext(new TokenStorage(), new RequestStack()),
            new NullLogger(),
        );
        $this->journal->useMemory();
    }

    private function person(int $id, string $tg, ?Account $account = null, ?string $phone = null): TelegramUser
    {
        $user = (new TelegramUser())->setId($id)->setTelegramId($tg)->setChatId($tg)->setFirstName('Людина' . $id)->setLastName(null)->setUsername(null)->setPhoneNumber($phone);
        if ($account) {
            $user->setAccount($account);
        }

        return $this->people[] = $user;
    }

    private static function member(string $class, array $extra = []): ChatMember
    {
        $m = new $class();
        foreach ($extra as $k => $v) {
            $m->{$k} = $v;
        }

        return $m;
    }

    /** @return array{0: CommandTester, 1: Nutgram&\PHPUnit\Framework\MockObject\MockObject} */
    private function command(string $keep = '8889997372', string $guards = ''): array
    {
        $repo = $this->createMock(TelegramUserRepository::class);
        $repo->method('findBy')->willReturnCallback(fn () => $this->people);
        // The conditional-owner door: a phone written against flat 7 by its owner.
        $repo->method('findAccountByConditionalPhone')->willReturnCallback(
            static fn (?string $phone) => $phone === '380500000007' ? new Account() : null,
        );

        $expected = $this->createMock(ExpectedResidentRepository::class);
        $expected->method('findUnclaimedByPhone')->willReturnCallback(function (?string $phone) {
            if ($phone !== '380500000008') {
                return null;
            }
            $e = $this->createMock(ExpectedResident::class);
            $e->method('getAccount')->willReturn(new Account());

            return $e;
        });

        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects($this->never())->method('flush');

        $userService = new TelegramUserService($repo, $expected, $em);
        $guardService = new GuardService($this->createMock(ScheduledSetRepository::class), $guards);

        $chat = new ResidentChatService($repo, $userService, new NullLogger(), $guardService, self::CHAT, 'https://t.me/+shared');

        $bot = $this->createMock(Nutgram::class);
        $bot->method('getChatMember')->willReturnCallback(function ($chatId, int $userId) {
            $this->assertSame((int)self::CHAT, $chatId);
            $answer = $this->members[(string)$userId] ?? self::member(ChatMemberLeft::class, ['status' => 'left']);
            if ($answer instanceof \Throwable) {
                throw $answer;
            }

            return $answer;
        });

        $command = new ResidentChatExitSyncCommand(
            $bot, $chat, $repo, $userService, $guardService, $this->journal,
            new AdminTelegramChats('main_admin:' . self::ADMIN_CHAT), new NullLogger(), $keep, 0,
        );

        return [new CommandTester($command), $bot];
    }

    private function scene(): void
    {
        $this->person(1, '1001', new Account());                 // linked resident, in chat
        $this->person(2, '1002');                                // sold the flat, in chat → out
        $this->person(3, '1003');                                // no flat, never joined
        $this->person(4, '8889997372');                          // the guard: config keep-list
        $this->person(5, '1005');                                // no flat but a chat admin
        $this->person(6, '1006');                                // no flat, muted but inside → out
        $this->person(7, '1007', null, '380500000007');          // conditional owner, not yet linked
        $this->person(8, '1008', null, '380500000008');          // expected by the ОСББ, not yet linked
        $this->person(9, 'web-only');                            // no Telegram id at all

        $member = self::member(ChatMemberMember::class, ['status' => 'member']);
        $this->members = [
            '1001' => $member,
            '1002' => $member,
            '8889997372' => self::member(ChatMemberRestricted::class, ['status' => 'restricted', 'is_member' => true]),
            '1005' => self::member(ChatMemberAdministrator::class, ['status' => 'administrator']),
            '1006' => self::member(ChatMemberRestricted::class, ['status' => 'restricted', 'is_member' => true]),
            '1007' => $member,
            '1008' => $member,
        ];
    }

    public function testOnlyPeopleWithoutAFlatAreKickedJournalledAndSummarised(): void
    {
        $this->scene();
        [$tester, $bot] = $this->command();

        $asked = [];
        $bot->expects($this->exactly(2))->method('banChatMember')
            ->willReturnCallback(function ($chat, int $id) use (&$asked) { $asked[] = $id; return true; });
        $bot->expects($this->exactly(2))->method('unbanChatMember')
            ->with((int)self::CHAT, $this->anything(), true);
        $bot->expects($this->once())->method('sendMessage')
            ->with($this->stringContains('видалено 2'), self::ADMIN_CHAT);

        $this->assertSame(0, $tester->execute([]));
        $this->assertSame([1002, 1006], $asked);

        $rows = $this->journal->recorded();
        $this->assertCount(2, $rows);
        $this->assertSame(ResidentChatExitSyncCommand::ACTOR, $rows[0]['actor']);
        $this->assertSame('telegram_user', $rows[0]['target_type']);
        $this->assertSame(2, $rows[0]['user_id']);
        $this->assertStringContainsString('tg 1002', $rows[0]['summary']);
    }

    public function testOnlyPeopleWithoutAFlatAreEvenAskedAbout(): void
    {
        $this->scene();
        [$tester, $bot] = $this->command();

        $asked = [];
        $bot->expects($this->atLeastOnce())->method('getChatMember')
            ->willReturnCallback(function ($chat, int $id) use (&$asked) {
                $asked[] = $id;

                return $this->members[(string)$id] ?? self::member(ChatMemberLeft::class, ['status' => 'left']);
            });

        $tester->execute(['--dry-run' => true]);

        $this->assertSame([1002, 1003, 1005, 1006], $asked, 'linked, claimable, keep-listed and id-less people are not looked up');
    }

    public function testDryRunListsButRemovesWritesAndSendsNothing(): void
    {
        $this->scene();
        [$tester, $bot] = $this->command();

        $bot->expects($this->never())->method('banChatMember');
        $bot->expects($this->never())->method('unbanChatMember');
        $bot->expects($this->never())->method('sendMessage');

        $this->assertSame(0, $tester->execute(['--dry-run' => true]));

        $out = $tester->getDisplay();
        $this->assertStringContainsString('у чаті без квартири: 2', $out);
        $this->assertStringContainsString('1002', $out);
        $this->assertStringContainsString('1006', $out);
        $this->assertSame([], $this->journal->recorded());
    }

    public function testAGuardFromGuardConfigIsKeptEvenWithoutTheKeepList(): void
    {
        $this->person(4, '8889997372');
        $this->members = ['8889997372' => self::member(ChatMemberRestricted::class, ['status' => 'restricted', 'is_member' => true])];
        [$tester, $bot] = $this->command('', '8889997372');

        $bot->expects($this->never())->method('banChatMember');

        $this->assertSame(0, $tester->execute([]));
    }

    public function testAnEmptyNightSendsNothing(): void
    {
        $this->person(1, '1001', new Account());
        [$tester, $bot] = $this->command();

        $bot->expects($this->never())->method('sendMessage');

        $this->assertSame(0, $tester->execute([]));
        $this->assertSame([], $this->journal->recorded());
    }

    public function testMoreThanMaxRemovesNobodyAndWarnsTheAdmin(): void
    {
        $this->scene();
        [$tester, $bot] = $this->command();

        $bot->expects($this->never())->method('banChatMember');
        $bot->expects($this->once())->method('sendMessage')
            ->with($this->stringContains('нікого не видалено'), self::ADMIN_CHAT);

        $this->assertSame(1, $tester->execute(['--max' => '1']));
        $this->assertSame([], $this->journal->recorded());
    }

    public function testATelegramErrorOnLookupLeavesThePersonAlone(): void
    {
        $this->person(2, '1002');
        $this->members = ['1002' => new \RuntimeException('Bad Request: user not found')];
        [$tester, $bot] = $this->command();

        $bot->expects($this->never())->method('banChatMember');

        $this->assertSame(0, $tester->execute([]));
        $this->assertStringContainsString('Telegram не відповів: 1', $tester->getDisplay());
    }

    public function testAFailedRemovalIsReportedAndFailsTheRun(): void
    {
        $this->person(2, '1002');
        $this->members = ['1002' => self::member(ChatMemberMember::class, ['status' => 'member'])];
        [$tester, $bot] = $this->command();

        $bot->method('banChatMember')->willThrowException(new \RuntimeException('not enough rights'));
        $bot->expects($this->once())->method('sendMessage')
            ->with($this->stringContains('Не вдалося видалити'), self::ADMIN_CHAT);

        $this->assertSame(1, $tester->execute([]));
        $this->assertSame([], $this->journal->recorded());
    }
}
