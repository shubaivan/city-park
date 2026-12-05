<?php

namespace App\Command;

use App\Entity\ScheduledSet;
use App\Repository\ScheduledSetRepository;
use App\Service\SchedulePavilionService;
use App\Service\UkDateFormatter;
use App\Service\WeatherService;
use App\Service\PavilionPhotoService;
use Psr\Log\LoggerInterface;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Properties\ParseMode;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'RemindCommand',
    description: 'remind user about schedule pavilion',
)]
class RemindCommand extends Command
{
    public function __construct(
        private LoggerInterface $logger,
        private ScheduledSetRepository $repository,
        private Nutgram $bot,
        private WeatherService $weatherService,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $date = SchedulePavilionService::createNewDate();
            $io = new SymfonyStyle($input, $output);

            $this->log($io, sprintf('start RemindCommand at %s', $date->format('Y-m-d H:i:s')));

            $nextHour = (intval($date->format('H')) + 1) % 24;
            $currentHour = intval($date->format('H'));

            $this->log($io, sprintf(
                'year %s, month %s, day %s, currentHour %s, nextHour %s',
                $date->format('Y'),
                $date->format('m'),
                $date->format('d'),
                $currentHour,
                $nextHour
            ));

            foreach ([1, 2] as $pavilion) {
                $upcomingSets = $this->repository->getByParams(
                    $pavilion,
                    $date->format('Y'),
                    $date->format('m'),
                    $date->format('d'),
                    $nextHour
                );
                // onlyFuture: false because the booking already started ~45 min ago,
                // so its scheduled_at is in the past relative to "now".
                $endingSets = $this->repository->getByParams(
                    $pavilion,
                    $date->format('Y'),
                    $date->format('m'),
                    $date->format('d'),
                    $currentHour,
                    null,
                    false
                );

                $this->log($io, sprintf('upcoming: count %s, ending: count %s, pavilion %s', count($upcomingSets), count($endingSets), $pavilion));

                // Remind about upcoming booking (starts in 15 min) — unless the same
                // account is already sitting there: then the session simply goes on.
                foreach ($upcomingSets as $scheduledSet) {
                    if (self::sameAccountIn($scheduledSet, $endingSets)) {
                        $this->log($io, sprintf('skipped (upcoming, session continues) set id %s, pavilion %s', $scheduledSet->getId(), $pavilion));
                        continue;
                    }

                    $scheduledAt = $scheduledSet->getScheduledAt();
                    $text = sprintf(
                        "⏰ Ваше бронювання альтанки №%s починається о <b>%s</b>\n📅 <b>%s</b>\nЧекаємо на вас!",
                        $scheduledSet->getPavilion(),
                        UkDateFormatter::time($scheduledAt),
                        UkDateFormatter::dayDate($scheduledAt)
                    );
                    $forecast = $this->weatherService->getDailyForecastLine($scheduledAt);
                    if ($forecast !== null) {
                        $text .= "\nПрогноз: " . $forecast;
                    }

                    if ($this->send($io, $scheduledSet, $text)) {
                        $this->log($io, sprintf('reminded (upcoming) set id %s, pavilion %s', $scheduledSet->getId(), $pavilion));
                    }
                }

                // Remind about ending booking (ends in 15 min) — only at the real end of
                // a session. 05.12.2026: Вікторія had 18–21 booked and was told at 18:45
                // and 19:45 that her booking was ending and a photo was due.
                foreach ($endingSets as $scheduledSet) {
                    if (self::sameAccountIn($scheduledSet, $upcomingSets)) {
                        $this->log($io, sprintf('skipped (ending, session continues) set id %s, pavilion %s', $scheduledSet->getId(), $pavilion));
                        continue;
                    }

                    $endHour = ($currentHour + 1) % 24;
                    $endLabel = UkDateFormatter::hourEmoji($endHour) . ' ' . sprintf('%02d:00', $endHour);
                    // The one moment the photo is easiest to take: the person is still
                    // standing in the альтанка. The obligation used to be announced only
                    // after it was already running out — a reminder at end+20 to somebody
                    // who has already walked home.
                    $text = sprintf(
                        "🔔 Ваше бронювання альтанки №%s закінчується о <b>%s</b>. Будь ласка, звільніть альтанку.\n\n%s",
                        $scheduledSet->getPavilion(),
                        $endLabel,
                        PavilionPhotoService::obligationNotice()
                    );

                    if ($this->send($io, $scheduledSet, $text)) {
                        $this->log($io, sprintf('reminded (ending) set id %s, pavilion %s', $scheduledSet->getId(), $pavilion));
                    }
                }
            }

            $io->success('Success');
        } catch (\Throwable $t) {
            $this->logger->error($t->getMessage());
            $io->error('Error');
            $io->error($t->getMessage());
        }

        return Command::SUCCESS;
    }

    /**
     * Does another hour in $sets belong to the same account (any family member) as $set?
     * Accountless users fall back to the same Telegram user.
     *
     * @param ScheduledSet[] $sets
     */
    public static function sameAccountIn(ScheduledSet $set, array $sets): bool
    {
        $user = $set->getTelegramUserId();
        $accountId = $user->getAccount()?->getId();

        foreach ($sets as $other) {
            $otherUser = $other->getTelegramUserId();
            if ($accountId !== null ? $otherUser->getAccount()?->getId() === $accountId : $otherUser === $user) {
                return true;
            }
        }

        return false;
    }

    /**
     * One failed send (05.12.2026: a cURL timeout at 18:45) must not cost everybody
     * after it their reminder.
     */
    private function send(SymfonyStyle $io, ScheduledSet $set, string $text): bool
    {
        try {
            $this->bot->sendMessage(
                text: $text,
                chat_id: $set->getTelegramUserId()->getChatId(),
                parse_mode: ParseMode::HTML
            );

            return true;
        } catch (\Throwable $t) {
            $this->logger->error(sprintf('send failed for set id %s: %s', $set->getId(), $t->getMessage()));
            $io->error(sprintf('send failed for set id %s: %s', $set->getId(), $t->getMessage()));

            return false;
        }
    }

    private function log(SymfonyStyle $io, string $msg): void
    {
        $this->logger->info($msg);
        $io->success($msg);
    }
}
