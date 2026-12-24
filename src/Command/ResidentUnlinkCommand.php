<?php

namespace App\Command;

use App\Entity\TelegramUser;
use App\Repository\TelegramUserRepository;
use App\Service\ActionLog\ActorContext;
use App\Service\ResidentUnlink;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Properties\ParseMode;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * /people from the console: a confirmed owner says somebody no longer lives or rents there
 * (24.12.2026). Same ResidentUnlink as the bot and the panel — link, «Родичі» phone,
 * journal, chat kick — and the same notice to the person when they were not in the chat.
 *
 *   bin/console resident:unlink 409300522 --account=210017 --note="власник: більше не живе" --dry-run
 */
#[AsCommand(
    name: 'resident:unlink',
    description: 'Take a non-owner off an object at the owner\'s word, journalled as a panel login',
)]
class ResidentUnlinkCommand extends Command
{
    public function __construct(
        private TelegramUserRepository $users,
        private ResidentUnlink $unlink,
        private ActorContext $actor,
        private Nutgram $bot,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('telegramId', InputArgument::REQUIRED, 'Telegram id of the person to take off')
            ->addOption('account', null, InputOption::VALUE_REQUIRED, 'Особовий рахунок they must be linked to')
            ->addOption('note', null, InputOption::VALUE_REQUIRED, 'Why, for the journal and the chat notice')
            ->addOption('admin', null, InputOption::VALUE_REQUIRED, 'Panel login the change is credited to', 'main_admin')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Check everything and change nothing');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $expected = trim((string)$input->getOption('account'));
        $note = trim((string)$input->getOption('note'));

        if ($expected === '' || $note === '') {
            $io->error('Потрібні --account і --note.');

            return Command::FAILURE;
        }

        $person = $this->users->findOneBy(['telegram_id' => (string)$input->getArgument('telegramId')]);
        $account = $person?->getAccount();

        if (!$person instanceof TelegramUser || (string)$account?->getAccountNumber() !== $expected) {
            $io->error(sprintf('Не привʼязаний до %s — нічого не змінено.', $expected));

            return Command::FAILURE;
        }

        if ($person->getRole() === TelegramUser::ROLE_OWNER) {
            $io->error('Це власник — власника так не відвʼязують. Нічого не змінено.');

            return Command::FAILURE;
        }

        $place = $account->getPlaceLabel();
        $line = sprintf('#%d %s — %s (%s)', (int)$person->getId(), $person->getDisplayName(), $place, $expected);

        if ($input->getOption('dry-run')) {
            $io->writeln('[dry run] відвʼязати ' . $line);

            return Command::SUCCESS;
        }

        $this->actor->actAs((string)$input->getOption('admin'));
        $kicked = $this->unlink->unlink($this->bot, $person, $note);

        if (!$kicked) {
            try {
                $this->bot->sendMessage(text: sprintf(ResidentUnlink::OWNER_NOTICE, htmlspecialchars($place, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')), chat_id: (int)$person->getChatId(), parse_mode: ParseMode::HTML);
            } catch (\Throwable) {
                $io->writeln('(повідомлення не доставлено — можливо, бот заблоковано)');
            }
        }

        $io->writeln(sprintf('Відвʼязано %s%s', $line, $kicked ? ', видалено з чату мешканців' : ', повідомлення надіслано'));

        return Command::SUCCESS;
    }
}
