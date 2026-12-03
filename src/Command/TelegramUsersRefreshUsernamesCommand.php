<?php

namespace App\Command;

use App\Entity\TelegramUser;
use App\Repository\TelegramUserRepository;
use App\Service\ActionLog\AdminActionJournal;
use Doctrine\ORM\EntityManagerInterface;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Exceptions\TelegramException;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * One-off: ask Telegram for every resident's current @username and name.
 *
 * Until 03.12.2026 the bot wrote those once, on the first /start, and never again, so 166
 * of 317 linked residents carried an empty or stale @username and the panel search by
 * @username missed them. `initUser()` now refreshes them on every private update; this
 * catches up the people who have not written to the bot since.
 *
 * **Dry run unless `--execute`.** It prints the diff (id, old → new) and the totals, and
 * writes nothing. With `--execute` it changes username / first_name / last_name and only
 * those (plus the automatic `updated_at`), and leaves one «Журнал дій» row with the whole
 * old → new map.
 *
 * Keyed by telegram_id: `getChat(telegram_id)` and the row with that telegram_id, never a
 * match by name. One request every PAUSE_MS (≤10/s, well under Telegram's limits); a 429
 * waits the `retry_after` it names (up to MAX_RETRY_AFTER) and asks once more.
 */
#[AsCommand(
    name: 'app:telegram-users:refresh-usernames',
    description: 'Refresh residents\' @username / first / last name from Telegram (dry run unless --execute)',
)]
class TelegramUsersRefreshUsernamesCommand extends Command
{
    public const PAUSE_MS = 100;

    /** A flood-wait longer than this is not slept through: the person counts as unreachable. */
    public const MAX_RETRY_AFTER = 60;

    private const FIELDS = ['username', 'first_name', 'last_name'];

    public function __construct(
        private Nutgram $bot,
        private TelegramUserRepository $users,
        private EntityManagerInterface $em,
        private AdminActionJournal $journal,
        private int $pauseMs = self::PAUSE_MS,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Show what would change, write nothing (the default)')
            ->addOption('execute', null, InputOption::VALUE_NONE, 'Write the changed fields and a journal row');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $execute = (bool)$input->getOption('execute');

        if ($execute && $input->getOption('dry-run')) {
            $io->error('--dry-run і --execute разом не можна: оберіть одне.');

            return Command::FAILURE;
        }

        $people = array_values(array_filter(
            $this->users->findBy([], ['id' => 'ASC']),
            static fn (TelegramUser $u): bool => ctype_digit((string)$u->getTelegramId()) && (int)$u->getTelegramId() > 0,
        ));

        $changed = [];
        $unchanged = 0;
        $unreachable = [];

        foreach ($people as $i => $user) {
            if ($i > 0) {
                usleep($this->pauseMs * 1000);
            }

            $live = $this->lookup((string)$user->getTelegramId());

            if (is_string($live)) {
                $unreachable[] = [$user, $live];
                continue;
            }

            // On a copy: a dry run must not leave the managed entity dirty.
            $after = clone $user;
            $diff = $after->syncTelegramNames(...$live);

            if ($diff === []) {
                $unchanged++;
                continue;
            }

            $changed[] = [$user, $live, $diff, $after];
        }

        if ($changed !== []) {
            $io->table(
                ['id', 'telegram_id', 'username: було → стало', 'ім’я: було → стало'],
                array_map(static fn (array $c): array => [
                    $c[0]->getId(),
                    $c[0]->getTelegramId(),
                    self::arrow($c[2]['username'] ?? null, $c[0]->getUsername()),
                    isset($c[2]['first_name']) || isset($c[2]['last_name'])
                        ? self::name($c[0]) . ' → ' . self::name($c[3])
                        : '',
                ], $changed),
            );
        }

        if ($unreachable !== []) {
            $io->section('Не вдалося запитати Telegram');
            $io->table(
                ['id', 'telegram_id', 'причина'],
                array_map(static fn (array $u): array => [$u[0]->getId(), $u[0]->getTelegramId(), $u[1]], $unreachable),
            );
        }

        $totals = sprintf(
            'Усього %d: змінилося %d, без змін %d, недоступні %d.',
            count($people),
            count($changed),
            $unchanged,
            count($unreachable),
        );

        if (!$execute) {
            $io->note($totals . ' Dry run — нічого не записано. Щоб записати: --execute');

            return Command::SUCCESS;
        }

        if ($changed === []) {
            $io->success($totals . ' Записувати нічого.');

            return Command::SUCCESS;
        }

        $map = [];

        foreach ($changed as [$user, $live]) {
            foreach ($user->syncTelegramNames(...$live) as $field => [$old, $new]) {
                $map[$field][(string)$user->getId()] = [$old, $new];
            }
        }

        $this->em->flush();

        $this->journal->record([
            'summary' => sprintf('Оновлено Telegram-імена (@username, ім’я) з Telegram: у %d мешканців', count($changed)),
            'target_type' => 'telegram_user',
            'changes' => $map,
        ]);

        $io->success($totals . ' Записано.');

        return Command::SUCCESS;
    }

    /**
     * What Telegram reports for this person now: [username, first_name, last_name], or the
     * reason it could not be asked (blocked the bot, never started it, …).
     *
     * @return array{0: ?string, 1: ?string, 2: ?string}|string
     */
    private function lookup(string $telegramId): array|string
    {
        for ($attempt = 0; ; $attempt++) {
            try {
                $chat = $this->bot->getChat((int)$telegramId);
            } catch (TelegramException $e) {
                $wait = (int)$e->getParameter('retry_after', 0);

                if ($e->getCode() === 429 && $wait > 0 && $wait <= self::MAX_RETRY_AFTER && $attempt === 0) {
                    sleep($wait + 1);
                    continue;
                }

                return mb_substr($e->getMessage(), 0, 120);
            } catch (\Throwable $e) {
                return mb_substr($e->getMessage(), 0, 120);
            }

            break;
        }

        if ($chat === null) {
            return 'порожня відповідь Telegram';
        }

        // The same person or nothing: a private chat whose id is the one we asked about.
        $type = $chat->type instanceof \BackedEnum ? $chat->type->value : $chat->type;

        if ((string)$chat->id !== $telegramId || $type !== 'private') {
            return 'відповідь не про цю людину';
        }

        return [$chat->username, $chat->first_name, $chat->last_name];
    }

    /** @param array{0: ?string, 1: ?string}|null $change */
    private static function arrow(?array $change, ?string $current): string
    {
        if ($change === null) {
            return $current !== null ? '@' . $current : '—';
        }

        [$old, $new] = $change;

        return ($old !== null ? '@' . $old : '—') . ' → ' . ($new !== null ? '@' . $new : '—');
    }

    private static function name(TelegramUser $user): string
    {
        $name = trim(($user->getFirstName() ?? '') . ' ' . ($user->getLastName() ?? ''));

        return $name !== '' ? $name : '—';
    }
}
