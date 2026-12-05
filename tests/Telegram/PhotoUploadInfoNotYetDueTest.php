<?php

namespace App\Tests\Telegram;

use App\Entity\Account;
use App\Repository\PhotoUploadRequestRepository;
use App\Service\PavilionPhotoService;
use App\Service\TelegramUserService;
use App\Telegram\Photo\Command\PhotoUploadInfo;
use PHPUnit\Framework\TestCase;

/**
 * 📸 «Завантажити фото» during a booking: there is no request yet (the cron makes it after
 * the session ends), and «немає очікуючих» read as «фото не потрібне» — 05.12.2026,
 * Вікторія, 18:00–21:00. The answer names the end of the whole session instead.
 */
class PhotoUploadInfoNotYetDueTest extends TestCase
{
    public function testARunningSessionSaysWhenThePhotoIsDue(): void
    {
        $text = $this->notice('19:30', [['18:00', '21:00']]);

        $this->assertSame('⏳ Бронювання ще триває — надішліть фото після <b>21:00</b> (коли воно завершиться).', $text);
    }

    public function testASessionLaterTodaySaysWhenThePhotoIsDue(): void
    {
        $text = $this->notice('12:00', [['18:00', '20:00']]);

        $this->assertStringContainsString('ще попереду', $text);
        $this->assertStringContainsString('<b>20:00</b>', $text);
    }

    public function testTheEarliestUnfinishedSessionWins(): void
    {
        $text = $this->notice('15:30', [['20:00', '22:00'], ['10:00', '11:00'], ['15:00', '16:00']]);

        $this->assertStringContainsString('ще триває', $text);
        $this->assertStringContainsString('<b>16:00</b>', $text);
    }

    public function testNothingLeftTodayKeepsTheOldAnswer(): void
    {
        $this->assertNull($this->notice('21:10', [['18:00', '21:00']]));
        $this->assertNull($this->notice('21:10', []));
    }

    /** @param array<array{string, string}> $sessions */
    private function notice(string $now, array $sessions): ?string
    {
        $tz = new \DateTimeZone('Europe/Kyiv');
        $at = static fn (string $hm) => new \DateTime('2026-12-05 ' . $hm, $tz);

        $photos = $this->createMock(PavilionPhotoService::class);
        $photos->method('detectSessions')->willReturn(array_map(
            static fn (array $s) => ['pavilion' => 1, 'start' => $at($s[0]), 'end' => $at($s[1]), 'sets' => []],
            $sessions,
        ));

        $info = new PhotoUploadInfo(
            $this->createMock(TelegramUserService::class),
            $this->createMock(PhotoUploadRequestRepository::class),
            $photos,
        );

        return $info->notYetDueNotice(new Account(), $at($now));
    }
}
