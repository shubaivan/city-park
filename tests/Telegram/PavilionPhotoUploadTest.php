<?php

namespace App\Tests\Telegram;

use App\Service\PhotoUploadFlow;
use App\Telegram\Photo\Command\PavilionPhotoUpload;
use App\Telegram\Photo\Command\PhotoUploadInfo;
use PHPUnit\Framework\TestCase;
use SergiX44\Nutgram\Conversations\Conversation;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use SergiX44\Nutgram\Telegram\Types\Message\Message;

/** «📷 Завантажити фото альтанки»: the explicit upload step in front of PhotoUploadFlow::process(). */
class PavilionPhotoUploadTest extends TestCase
{
    /** @var list<string> */
    private array $texts = [];

    private int $processed = 0;

    private int $infoShown = 0;

    private bool $active = true;

    private bool $processFails = false;

    private function bot(?array $message = null, ?string $callback = null): Nutgram
    {
        $bot = $this->createMock(Nutgram::class);
        $bot->method('isCallbackQuery')->willReturn($callback !== null);
        $bot->method('chatId')->willReturn(1);

        if ($message !== null) {
            $bot->method('message')->willReturn(Message::fromArray([
                'message_id' => 10, 'date' => 1756800000, 'chat' => ['id' => 1, 'type' => 'private'], ...$message,
            ]));
        }

        if ($callback !== null) {
            $bot->method('callbackQuery')->willReturn(Update::fromArray([
                'update_id' => 1,
                'callback_query' => ['id' => '1', 'from' => ['id' => 1, 'is_bot' => false, 'first_name' => 'R'], 'chat_instance' => 'x', 'data' => $callback],
            ])->callback_query);
        }

        $bot->method('sendMessage')->willReturnCallback(function (...$args) {
            $this->texts[] = (string)$args[0];

            return null;
        });

        return $bot;
    }

    private function conversation(string $step): PavilionPhotoUpload
    {
        $flow = $this->createMock(PhotoUploadFlow::class);
        $flow->method('hasActiveRequest')->willReturnCallback(fn () => $this->active);
        $flow->method('process')->willReturnCallback(function (): void {
            ++$this->processed;
            if ($this->processFails) {
                throw new \RuntimeException('disk full');
            }
        });

        $info = $this->createMock(PhotoUploadInfo::class);
        $info->method('__invoke')->willReturnCallback(function (): void {
            ++$this->infoShown;
        });

        $conversation = new PavilionPhotoUpload($flow, $info);
        (new \ReflectionProperty(Conversation::class, 'step'))->setValue($conversation, $step);

        return $conversation;
    }

    private function execute(PavilionPhotoUpload $conversation, string $step, Nutgram $bot): void
    {
        (new \ReflectionProperty(Conversation::class, 'bot'))->setValue($conversation, $bot);
        $conversation->{$step}($bot);
    }

    private function photo(): array
    {
        return ['photo' => [['file_id' => 'large', 'file_unique_id' => 'u2', 'width' => 1280, 'height' => 960]]];
    }

    public function testTheButtonAsksForThePhotoWhenAnObligationIsOpen(): void
    {
        $conversation = $this->conversation('start');

        $this->execute($conversation, 'start', $this->bot(callback: PavilionPhotoUpload::START));

        $this->assertSame([PavilionPhotoUpload::PROMPT], $this->texts);
        $this->assertSame('receive', (new \ReflectionProperty(Conversation::class, 'step'))->getValue($conversation));
        $this->assertSame(0, $this->infoShown);
    }

    public function testWithNothingOpenTheButtonShowsTheStatusScreenInstead(): void
    {
        $this->active = false;
        $conversation = $this->conversation('start');

        $this->execute($conversation, 'start', $this->bot(callback: PavilionPhotoUpload::START));

        $this->assertSame([], $this->texts);
        $this->assertSame(1, $this->infoShown);
    }

    public function testAPhotoInsideTheStepGoesThroughTheSameObligationLogic(): void
    {
        $this->execute($this->conversation('receive'), 'receive', $this->bot($this->photo()));

        $this->assertSame(1, $this->processed);
        $this->assertSame([], $this->texts);
    }

    public function testAFileIsNotTakenAndThePersonIsAskedForAPhoto(): void
    {
        $this->execute($this->conversation('receive'), 'receive', $this->bot(['document' => ['file_id' => 'd', 'file_unique_id' => 'd1', 'file_name' => 'a.jpg']]));

        $this->assertSame(0, $this->processed);
        $this->assertSame([PavilionPhotoUpload::AS_PHOTO], $this->texts);
    }

    public function testTextKeepsWaiting(): void
    {
        $this->execute($this->conversation('receive'), 'receive', $this->bot(['text' => 'привіт']));

        $this->assertSame(0, $this->processed);
        $this->assertSame([PavilionPhotoUpload::WAITING], $this->texts);
    }

    public function testAnyTapCancelsToTheStatusScreen(): void
    {
        $this->execute($this->conversation('receive'), 'receive', $this->bot(callback: 'photo-upload-info'));

        $this->assertSame(0, $this->processed);
        $this->assertSame(1, $this->infoShown);
    }

    public function testAFailureIsAnsweredNotThrown(): void
    {
        $this->processFails = true;

        $this->execute($this->conversation('receive'), 'receive', $this->bot($this->photo()));

        $this->assertSame(['⚠️ Не вдалося зберегти фото. Будь ласка, надішліть його ще раз.'], $this->texts);
    }
}
