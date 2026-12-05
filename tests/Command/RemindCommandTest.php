<?php

namespace App\Tests\Command;

use App\Command\RemindCommand;
use App\Entity\Account;
use App\Entity\ScheduledSet;
use App\Entity\TelegramUser;
use App\Repository\ScheduledSetRepository;
use App\Service\WeatherService;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use SergiX44\Nutgram\Nutgram;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * RemindCommand (cron :45) warns about the hour that starts next and the hour that ends.
 *
 * 05.12.2026: Вікторія booked 18:00–21:00 on альтанка 1 and was told at 18:45 and 19:45
 * that her booking was ending and a photo was due — then the 📸 «Завантажити фото» button
 * said there was nothing to upload. Hours of one session are not separate bookings.
 */
class RemindCommandTest extends TestCase
{
    /** @var string[] */
    private array $sent = [];

    public function testAContinuingSessionGetsNeitherAnEndNorAStartReminder(): void
    {
        $viktoria = $this->user(45, '472');

        $this->run1(ending: [$this->set($viktoria, 1)], upcoming: [$this->set($viktoria, 2)]);

        $this->assertSame([], $this->sent);
    }

    public function testAnotherMemberOfTheSameAccountContinuesTheSessionToo(): void
    {
        $this->run1(
            ending: [$this->set($this->user(45, '472'), 1)],
            upcoming: [$this->set($this->user(45, '473'), 2)],
        );

        $this->assertSame([], $this->sent);
    }

    public function testTheRealEndOfASessionStillGetsTheEndReminder(): void
    {
        $this->run1(ending: [$this->set($this->user(45, '472'), 1)], upcoming: []);

        $this->assertCount(1, $this->sent);
        $this->assertStringContainsString('закінчується', $this->sent[0]);
    }

    public function testDifferentAccountsBackToBackEachGetTheirReminder(): void
    {
        $this->run1(
            ending: [$this->set($this->user(45, '472'), 1)],
            upcoming: [$this->set($this->user(46, '500'), 2)],
        );

        $this->assertCount(2, $this->sent);
        $this->assertStringContainsString('починається', $this->sent[0]);
        $this->assertStringContainsString('закінчується', $this->sent[1]);
    }

    /** 05.12.2026 18:45: one cURL timeout ended the run and the reminders after it were lost. */
    public function testOneFailedSendDoesNotStopTheRest(): void
    {
        $this->run1(
            ending: [$this->set($this->user(45, '472'), 1), $this->set($this->user(47, '600'), 3)],
            upcoming: [],
            failFirst: true,
        );

        $this->assertCount(1, $this->sent);
    }

    /**
     * @param ScheduledSet[] $ending
     * @param ScheduledSet[] $upcoming
     */
    private function run1(array $ending, array $upcoming, bool $failFirst = false): void
    {
        $repo = $this->createMock(ScheduledSetRepository::class);
        $repo->method('getByParams')->willReturnCallback(
            static function ($pavilion, $y, $m, $d, $hour, $user = null, bool $onlyFuture = true) use ($ending, $upcoming): array {
                if ((int) $pavilion !== 1) {
                    return [];
                }

                return $onlyFuture ? $upcoming : $ending;
            }
        );

        $bot = $this->createMock(Nutgram::class);
        $calls = 0;
        $bot->method('sendMessage')->willReturnCallback(function (string $text) use (&$calls, $failFirst) {
            if ($failFirst && $calls++ === 0) {
                throw new \RuntimeException('cURL error 28: Operation timed out');
            }
            $this->sent[] = $text;

            return null;
        });

        $weather = $this->createMock(WeatherService::class);
        $weather->method('getDailyForecastLine')->willReturn(null);

        $tester = new CommandTester(new RemindCommand(new NullLogger(), $repo, $bot, $weather));
        $tester->execute([]);
    }

    private function user(int $accountId, string $chatId): TelegramUser
    {
        $account = new Account();
        (new \ReflectionProperty(Account::class, 'id'))->setValue($account, $accountId);

        return (new TelegramUser())->setAccount($account)->setChatId($chatId);
    }

    private function set(TelegramUser $user, int $id): ScheduledSet
    {
        $set = (new ScheduledSet())->setTelegramUserId($user)->setPavilion(1)->setScheduledAt(new \DateTime());
        (new \ReflectionProperty(ScheduledSet::class, 'id'))->setValue($set, $id);

        return $set;
    }
}
