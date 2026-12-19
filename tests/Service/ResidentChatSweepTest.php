<?php

namespace App\Tests\Service;

use App\Entity\TelegramUser;
use App\Repository\TelegramUserRepository;
use App\Service\ActionLog\ActorContext;
use App\Service\ActionLog\AdminActionJournal;
use App\Service\AdminTelegramChats;
use App\Service\ResidentChatService;
use App\Service\ResidentChatSweep;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Chat\ChatMemberAdministrator;
use SergiX44\Nutgram\Telegram\Types\User\User;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;

class ResidentChatSweepTest extends TestCase
{
    private const ADMIN_TG = 1271019941;

    /** @var list<string> */
    private array $kicked = [];

    /** @var list<string> */
    private array $toAdmin = [];

    /** @var list<string> */
    private array $goodbyes = [];

    private AdminActionJournal $journal;

    private function user(int $id, string $tg): TelegramUser
    {
        $u = (new TelegramUser())->setTelegramId($tg);
        (new \ReflectionProperty(TelegramUser::class, 'id'))->setValue($u, $id);

        return $u;
    }

    /**
     * @param list<TelegramUser>    $unlinked
     * @param array<string, ?bool> $inChat    telegram id => isMember()
     * @param list<string>          $mayJoin   telegram ids that still pass the gate
     */
    private function sweep(array $unlinked, array $inChat, array $mayJoin = []): array
    {
        $chat = $this->createMock(ResidentChatService::class);
        $chat->method('isConfigured')->willReturn(true);
        $chat->method('chatId')->willReturn('-100500');
        $chat->method('mayJoin')->willReturnCallback(fn (TelegramUser $u) => in_array($u->getTelegramId(), $mayJoin, true));
        $chat->method('isMember')->willReturnCallback(fn ($bot, TelegramUser $u) => array_key_exists($u->getTelegramId(), $inChat) ? $inChat[$u->getTelegramId()] : false);
        $chat->method('moderate')->willReturnCallback(function ($bot, TelegramUser $u, string $action) {
            $this->assertSame(ResidentChatService::MODERATION_KICK, $action);
            $this->kicked[] = (string)$u->getTelegramId();

            return 'ok';
        });

        $users = $this->createMock(TelegramUserRepository::class);
        $users->method('findUnlinkedWithTelegram')->willReturn($unlinked);

        $adminUser = new User();
        $adminUser->id = self::ADMIN_TG;
        $admin = new ChatMemberAdministrator();
        $admin->user = $adminUser;

        $bot = $this->createMock(Nutgram::class);
        $bot->method('getChatAdministrators')->willReturn([$admin]);
        $bot->method('sendMessage')->willReturnCallback(function (string $text, $chat_id = null) {
            if ($text === ResidentChatSweep::GOODBYE) {
                $this->goodbyes[] = (string)$chat_id;

                return null;
            }
            $this->toAdmin[] = $text;

            return null;
        });

        $this->journal = new AdminActionJournal(
            $this->createMock(Connection::class),
            new ActorContext(new TokenStorage(), new RequestStack()),
            new NullLogger(),
        );
        $this->journal->useMemory();

        $sweep = new ResidentChatSweep($chat, $users, $this->journal, new AdminTelegramChats('main_admin:471925876'), new NullLogger(), 0);

        return [$sweep, $bot];
    }

    public function testKicksUnlinkedMembersOnlyAndTellsMainAdmin(): void
    {
        [$sweep, $bot] = $this->sweep(
            [$this->user(1, '111'), $this->user(2, '222'), $this->user(3, '333'), $this->user(4, (string)self::ADMIN_TG)],
            ['111' => true, '222' => false, '333' => true, (string)self::ADMIN_TG => true],
            mayJoin: ['333'],
        );

        $r = $sweep->run($bot, false);

        $this->assertSame(['111'], $this->kicked);
        $this->assertSame(['111'], $this->goodbyes);
        $this->assertFalse($r['held']);
        $this->assertCount(1, $this->toAdmin);
        $this->assertStringContainsString('tg 111', $this->toAdmin[0]);
        $this->assertCount(1, $this->journal->recorded());
    }

    public function testDryRunRemovesNobody(): void
    {
        [$sweep, $bot] = $this->sweep([$this->user(1, '111')], ['111' => true]);

        $r = $sweep->run($bot, true);

        $this->assertSame([], $this->kicked);
        $this->assertCount(1, $r['outsiders']);
        $this->assertSame([], $this->toAdmin);
    }

    public function testOverTheLimitRemovesNobodyAndAlerts(): void
    {
        $unlinked = [];
        $inChat = [];
        foreach (range(1, 6) as $i) {
            $unlinked[] = $this->user($i, (string)(1000 + $i));
            $inChat[(string)(1000 + $i)] = true;
        }
        [$sweep, $bot] = $this->sweep($unlinked, $inChat);

        $r = $sweep->run($bot, false, 5);

        $this->assertTrue($r['held']);
        $this->assertSame([], $this->kicked);
        $this->assertCount(1, $this->toAdmin);
        $this->assertStringContainsString('Нікого не видалено', $this->toAdmin[0]);
    }

    public function testQuietNightSaysNothing(): void
    {
        [$sweep, $bot] = $this->sweep([$this->user(1, '111')], ['111' => null]);

        $r = $sweep->run($bot, false);

        $this->assertSame(1, $r['unknown']);
        $this->assertSame([], $this->kicked);
        $this->assertSame([], $this->toAdmin);
        $this->assertSame([], $this->journal->recorded());
    }
}
