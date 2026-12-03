<?php

namespace App\Tests\Command;

use App\Command\ResidentChatBanCommand;
use App\Repository\TelegramUserRepository;
use App\Service\ResidentChatService;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use SergiX44\Nutgram\Testing\FakeNutgram;

/**
 * resident-chat:ban by @username acts only when Telegram confirms the handle is still that
 * person's. A stored @username can be stale — dropped, and taken by somebody else since —
 * and a ban by it would then land on the wrong neighbour.
 */
class ResidentChatBanUsernameTest extends TestCase
{
    private function isCurrent(FakeNutgram $bot, string $username): bool
    {
        $command = new ResidentChatBanCommand(
            $bot,
            $this->createMock(ResidentChatService::class),
            $this->createMock(TelegramUserRepository::class),
            $this->createMock(EntityManagerInterface::class),
            new NullLogger(),
        );

        return (new \ReflectionMethod($command, 'usernameIsCurrent'))->invoke($command, 100000001, $username);
    }

    public function testTheSameHandleInAnyCaseIsConfirmed(): void
    {
        $bot = FakeNutgram::instance();
        $bot->willReceive(['id' => 100000001, 'type' => 'private', 'first_name' => 'A', 'username' => 'Handle']);

        $this->assertTrue($this->isCurrent($bot, 'handle'));
    }

    public function testAHandleThePersonNoLongerHasIsRefused(): void
    {
        $bot = FakeNutgram::instance();
        $bot->willReceive(['id' => 100000001, 'type' => 'private', 'first_name' => 'A', 'username' => 'another']);

        $this->assertFalse($this->isCurrent($bot, 'handle'));
    }

    public function testNoUsernameAtAllIsRefused(): void
    {
        $bot = FakeNutgram::instance();
        $bot->willReceive(['id' => 100000001, 'type' => 'private', 'first_name' => 'A']);

        $this->assertFalse($this->isCurrent($bot, 'handle'));
    }

    public function testTelegramUnreachableIsRefused(): void
    {
        $bot = FakeNutgram::instance();
        $bot->willReceive([], false);

        $this->assertFalse($this->isCurrent($bot, 'handle'));
    }
}
