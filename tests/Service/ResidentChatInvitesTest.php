<?php

namespace App\Tests\Service;

use App\Entity\Account;
use App\Entity\TelegramUser;
use App\Repository\ScheduledSetRepository;
use App\Repository\TelegramUserRepository;
use App\Service\ActionLog\ActorContext;
use App\Service\ActionLog\AdminActionJournal;
use App\Service\AdminTelegramChats;
use App\Service\GuardService;
use App\Service\ResidentChatInvites;
use App\Service\ResidentChatService;
use App\Service\TelegramUserService;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Chat\Chat;
use SergiX44\Nutgram\Telegram\Types\Chat\ChatInviteLink;
use SergiX44\Nutgram\Telegram\Types\Chat\ChatMemberLeft;
use SergiX44\Nutgram\Telegram\Types\Chat\ChatMemberMember;
use SergiX44\Nutgram\Telegram\Types\Chat\ChatMemberUpdated;
use SergiX44\Nutgram\Telegram\Types\User\User;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;

/**
 * The personal door into the residents' chat (07.12.2026): a verified resident gets a
 * one-person, ten-minute link without a join request; whoever comes in through it must be
 * the person it was made for.
 */
class ResidentChatInvitesTest extends TestCase
{
    private const CHAT = '-1002345678901';
    private const ADMIN_CHAT = 471925876;

    private AdminActionJournal $journal;

    private function invites(): ResidentChatInvites
    {
        $userService = $this->createMock(TelegramUserService::class);
        $userService->method('resolveAccount')->willReturnCallback(fn (TelegramUser $u) => $u->getAccount());

        $chat = new ResidentChatService(
            $this->createMock(TelegramUserRepository::class),
            $userService,
            new NullLogger(),
            new GuardService($this->createMock(ScheduledSetRepository::class), ''),
            self::CHAT,
            'https://t.me/+shared',
        );

        $this->journal = new AdminActionJournal(
            $this->createMock(Connection::class),
            new ActorContext(new TokenStorage(), new RequestStack()),
            new NullLogger(),
        );
        $this->journal->useMemory();

        return new ResidentChatInvites(
            $chat,
            $userService,
            $this->journal,
            new AdminTelegramChats('main_admin:' . self::ADMIN_CHAT),
            new NullLogger(),
        );
    }

    private function resident(): TelegramUser
    {
        return (new TelegramUser())
            ->setTelegramId('5550001')
            ->setAccount((new Account())->setAccountNumber('8-8-0-002')->setApartmentNumber('2'));
    }

    private function link(string $name): ChatInviteLink
    {
        $link = new ChatInviteLink();
        $link->invite_link = 'https://t.me/+personal';
        $link->name = $name;

        return $link;
    }

    private function join(int $who, ?ChatInviteLink $link): ChatMemberUpdated
    {
        $user = new User();
        $user->id = $who;
        $user->first_name = 'Тест';

        $chat = new Chat();
        $chat->id = (int)self::CHAT;

        $old = new ChatMemberLeft();
        $old->user = $user;
        $new = new ChatMemberMember();
        $new->user = $user;

        $update = new ChatMemberUpdated();
        $update->chat = $chat;
        $update->from = $user;
        $update->old_chat_member = $old;
        $update->new_chat_member = $new;
        $update->invite_link = $link;

        return $update;
    }

    public function testAVerifiedResidentGetsAOnePersonLinkWithoutARequest(): void
    {
        $bot = $this->createMock(Nutgram::class);
        $bot->expects($this->once())->method('createChatInviteLink')
            ->with(
                self::CHAT,
                'cp-u5550001',
                $this->callback(fn (int $at) => $at > time() && $at <= time() + 600),
                1,
                false,
            )
            ->willReturn($this->link('cp-u5550001'));

        $this->assertSame('https://t.me/+personal', $this->invites()->personalLink($bot, $this->resident()));
    }

    public function testSomebodyUnverifiedGetsNoPersonalLink(): void
    {
        $bot = $this->createMock(Nutgram::class);
        $bot->expects($this->never())->method('createChatInviteLink');

        $this->assertNull($this->invites()->personalLink($bot, (new TelegramUser())->setTelegramId('5550002')));
    }

    public function testATelegramRefusalFallsBackToTheSharedLink(): void
    {
        $bot = $this->createMock(Nutgram::class);
        $bot->method('createChatInviteLink')->willThrowException(new \RuntimeException('not enough rights'));

        $this->assertNull($this->invites()->personalLink($bot, $this->resident()));
    }

    public function testTheRightPersonIsLetInAndTheLinkRevoked(): void
    {
        $bot = $this->createMock(Nutgram::class);
        $bot->expects($this->once())->method('revokeChatInviteLink')->with(self::CHAT, 'https://t.me/+personal');
        $bot->expects($this->never())->method('banChatMember');
        $bot->expects($this->never())->method('sendMessage');

        $invites = $this->invites();
        $invites->handleChatMember($bot, $this->join(5550001, $this->link('cp-u5550001')));

        $this->assertSame([], $this->journal->recorded());
    }

    public function testSomebodyElseIsRemovedJournalledAndReported(): void
    {
        $bot = $this->createMock(Nutgram::class);
        $bot->expects($this->once())->method('revokeChatInviteLink');
        $bot->expects($this->once())->method('banChatMember')->with((int)self::CHAT, 7770007);
        $bot->expects($this->once())->method('unbanChatMember')->with((int)self::CHAT, 7770007, true);
        $bot->expects($this->once())->method('sendMessage')
            ->with($this->stringContains('tg 7770007'), self::ADMIN_CHAT);

        $invites = $this->invites();
        $invites->handleChatMember($bot, $this->join(7770007, $this->link('cp-u5550001')));

        $rows = $this->journal->recorded();
        $this->assertCount(1, $rows);
        $this->assertStringContainsString('зроблене для tg 5550001', $rows[0]['summary']);
        $this->assertStringContainsString('видалено з чату', $rows[0]['summary']);
    }

    public function testJoinsNotThroughOurLinksAreLeftAlone(): void
    {
        $bot = $this->createMock(Nutgram::class);
        $bot->expects($this->never())->method('revokeChatInviteLink');
        $bot->expects($this->never())->method('banChatMember');

        $invites = $this->invites();
        $invites->handleChatMember($bot, $this->join(7770007, null));
        $invites->handleChatMember($bot, $this->join(7770007, $this->link('Головне посилання')));

        $this->assertSame([], $this->journal->recorded());
    }

    public function testTheChatMemberUpdateIsDeliveredAndHandled(): void
    {
        $root = dirname(__DIR__, 2);

        $this->assertStringContainsString("'chat_member'", (string)file_get_contents($root . '/src/Command/BotWebhookUpdateCommand.php'));
        $this->assertStringContainsString(
            'onChatMember(\App\Telegram\ResidentChat\Command\ChatMemberCommand::class)',
            (string)file_get_contents($root . '/config/telegram.php'),
        );
    }
}
