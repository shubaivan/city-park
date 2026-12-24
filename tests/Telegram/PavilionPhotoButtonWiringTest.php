<?php

namespace App\Tests\Telegram;

use App\Entity\Account;
use App\Entity\PhotoUploadRequest;
use App\Entity\TelegramUser;
use App\Repository\PavilionPhotoRepository;
use App\Repository\PhotoUploadRequestRepository;
use App\Service\PavilionPhotoService;
use App\Service\PhotoUploadFlow;
use App\Service\SchedulePavilionService;
use App\Service\TelegramUserService;
use App\Telegram\Info\Command\InfoCommand;
use App\Telegram\Photo\Command\PavilionPhotoUpload;
use App\Telegram\Photo\Command\PhotoUploadInfo;
use App\Telegram\SchedulePavilion\Command\BookingHistory;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\NullLogger;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;

/**
 * «📷 Завантажити фото альтанки» is offered wherever a pavilion photo is asked for, and the
 * texts point at it instead of «просто надішліть фото у цей чат» (24.12.2026).
 */
class PavilionPhotoButtonWiringTest extends TestCase
{
    private ?InlineKeyboardMarkup $markup = null;

    private string $text = '';

    private function bot(): Nutgram
    {
        $bot = $this->createMock(Nutgram::class);
        $bot->method('isCallbackQuery')->willReturn(false);
        $names = array_map(static fn (\ReflectionParameter $p) => $p->getName(), (new \ReflectionMethod(Nutgram::class, 'sendMessage'))->getParameters());
        $bot->method('sendMessage')->willReturnCallback(function (...$values) use ($names) {
            $args = array_combine(array_slice($names, 0, count($values)), $values);
            $this->text = (string)$args['text'];
            $this->markup = $args['reply_markup'] ?? null;

            return null;
        });

        return $bot;
    }

    private function hasButton(?InlineKeyboardMarkup $markup): bool
    {
        foreach ($markup?->inline_keyboard ?? [] as $row) {
            foreach ($row as $button) {
                if ($button->callback_data === PavilionPhotoUpload::START) {
                    return true;
                }
            }
        }

        return false;
    }

    private function request(bool $stillAllowed): PhotoUploadRequest
    {
        $request = $this->createMock(PhotoUploadRequest::class);
        $request->method('isOpen')->willReturn(true);
        $request->method('getSessionStartAt')->willReturn(new \DateTime('2026-12-24 18:00'));
        $request->method('getPavilion')->willReturn(1);
        $request->method('getId')->willReturn($stillAllowed ? 1 : 2);

        return $request;
    }

    /** @param list<PhotoUploadRequest> $open */
    private function deps(array $open, bool $allowed): array
    {
        $account = new Account();
        $users = $this->createMock(TelegramUserService::class);
        $users->method('getCurrentUser')->willReturn((new TelegramUser())->setAccount($account));
        $requests = $this->createMock(PhotoUploadRequestRepository::class);
        $requests->method('findOpenForAccount')->willReturn($open);
        $photos = $this->createMock(PavilionPhotoService::class);
        $photos->method('isUploadStillAllowed')->willReturn($allowed);

        return [$users, $requests, $photos];
    }

    public function testTheStatusScreenOffersTheButtonWhileAPhotoIsStillTaken(): void
    {
        (new PhotoUploadInfo(...$this->deps([$this->request(true)], true)))($this->bot());

        $this->assertTrue($this->hasButton($this->markup));
        $this->assertStringContainsString(PavilionPhotoUpload::LABEL, $this->text);
    }

    public function testNoButtonOnceTheCutoffHasPassed(): void
    {
        (new PhotoUploadInfo(...$this->deps([$this->request(false)], false)))($this->bot());

        $this->assertFalse($this->hasButton($this->markup));
    }

    public function testTheFlowKnowsWhenAnExplicitUploadIsPossible(): void
    {
        [$users, $requests, $photos] = $this->deps([$this->request(true)], true);
        $this->assertTrue((new PhotoUploadFlow($users, $requests, $photos, new NullLogger(), new NullLogger()))->hasActiveRequest());

        [$users, $requests, $photos] = $this->deps([$this->request(false)], false);
        $this->assertFalse((new PhotoUploadFlow($users, $requests, $photos, new NullLogger(), new NullLogger()))->hasActiveRequest());

        [$users, $requests, $photos] = $this->deps([], true);
        $this->assertFalse((new PhotoUploadFlow($users, $requests, $photos, new NullLogger(), new NullLogger()))->hasActiveRequest());
    }

    public function testTheInfoPhotoTopicPointsAtTheButtonAndCarriesIt(): void
    {
        $body = (new \ReflectionClassConstant(InfoCommand::class, 'TOPICS'))->getValue()['photo']['body'];
        $this->assertStringContainsString(PavilionPhotoUpload::LABEL, $body);
        $this->assertStringNotContainsString('Просто надішліть фото у цей чат', $body);

        $info = (new \ReflectionClass(InfoCommand::class))->newInstanceWithoutConstructor();
        (new \ReflectionMethod(InfoCommand::class, 'renderTopic'))->invoke($info, $this->bot(), 'photo');

        $this->assertTrue($this->hasButton($this->markup));
    }

    /** @dataProvider historyCases */
    public function testTheBookingHistoryOffersTheButtonOnlyWhenSomethingIsOpen(bool $open): void
    {
        $flow = $this->createMock(PhotoUploadFlow::class);
        $flow->method('hasActiveRequest')->willReturn($open);
        $history = new BookingHistory(
            $this->createMock(SchedulePavilionService::class),
            $this->createMock(PavilionPhotoRepository::class),
            $this->createMock(PhotoUploadRequestRepository::class),
            $this->createMock(PavilionPhotoService::class),
            $this->createMock(EntityManagerInterface::class),
            $this->createMock(CacheItemPoolInterface::class),
            $flow,
        );
        $now = new \DateTime('2026-12-24 12:00');
        $markup = (new \ReflectionMethod(BookingHistory::class, 'buildNavigation'))->invoke($history, (clone $now)->modify('monday this week'), $now);

        $this->assertSame($open, $this->hasButton($markup));
    }

    public static function historyCases(): array
    {
        return ['open obligation' => [true], 'nothing open' => [false]];
    }

    /** Reminder, block notice and last-call warning: the button under each, the text pointing at it. */
    public function testEveryPhotoAskFromTheCronCarriesTheButton(): void
    {
        $source = (string)file_get_contents(__DIR__ . '/../../src/Command/PavilionPhotoCheckCommand.php');

        $this->assertSame(3, substr_count($source, 'reply_markup: PavilionPhotoUpload::markup()'));
        $this->assertSame(3, substr_count($source, 'PavilionPhotoUpload::LABEL'));
        $this->assertStringNotContainsString('у цей чат', $source);
        $this->assertStringNotContainsString('в цей чат', $source);
    }
}
