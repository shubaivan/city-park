<?php

namespace App\Tests\Telegram;

use App\Entity\Account;
use App\Entity\TelegramUser;
use App\Telegram\ApprovePhone\Service\ContactKeyboard;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Keyboard\ReplyKeyboardRemove;
use SergiX44\Nutgram\Telegram\Types\Message\Message;

/** The leftover «поділитися номером» keyboard goes away once the bot knows the person, and only once. */
class ContactKeyboardTest extends TestCase
{
    private array $sent = [];
    private int $deleted = 0;

    private function bot(): Nutgram
    {
        $bot = $this->createMock(Nutgram::class);
        $bot->method('chatId')->willReturn(42);
        $bot->method('sendMessage')->willReturnCallback(function (...$args) {
            $this->sent[] = $args;
            $message = (new \ReflectionClass(Message::class))->newInstanceWithoutConstructor();
            $message->message_id = 7;

            return $message;
        });
        $bot->method('deleteMessage')->willReturnCallback(function () {
            ++$this->deleted;

            return true;
        });

        return $bot;
    }

    private function keyboard(): ContactKeyboard
    {
        return new ContactKeyboard($this->createMock(EntityManagerInterface::class));
    }

    public function testSomebodyWithANumberLosesTheKeyboardOnce(): void
    {
        $user = (new TelegramUser())->setPhoneNumber('380952113759');
        $bot = $this->bot();

        $this->keyboard()->clearIfStale($bot, $user);
        $this->keyboard()->clearIfStale($bot, $user);

        $this->assertCount(1, $this->sent);
        $this->assertNotEmpty(array_filter($this->sent[0], fn ($arg) => $arg instanceof ReplyKeyboardRemove));
        $this->assertSame(1, $this->deleted);
        $this->assertFalse($user->isContactKeyboardOpen());
    }

    public function testALinkedPersonWithoutANumberLosesItToo(): void
    {
        $user = (new TelegramUser())->setAccount(new Account());

        $this->keyboard()->clearIfStale($this->bot(), $user);

        $this->assertCount(1, $this->sent);
    }

    public function testSomebodyTheBotCannotRecogniseKeepsIt(): void
    {
        $user = new TelegramUser();

        $this->keyboard()->clearIfStale($this->bot(), $user);

        $this->assertSame([], $this->sent);
        $this->assertTrue($user->isContactKeyboardOpen());
    }

    public function testOfferingItAgainMeansItMayNeedRemovingAgain(): void
    {
        $user = (new TelegramUser())->setContactKeyboardOpen(false);

        $this->keyboard()->offer($user);

        $this->assertTrue($user->isContactKeyboardOpen());
    }
}
