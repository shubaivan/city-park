<?php

namespace App\Command;

use App\Entity\PersonDocument;
use App\Entity\TelegramUser;
use App\Repository\TelegramUserRepository;
use App\Service\PersonDocumentService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * A passport (or a tenant's lease contract) sent to us in Telegram, onto the person's card — a panel upload credited to
 * `--admin` in the journal.
 *
 *   bin/console person-doc:import 409300522 passport /tmp/p.jpg --dry-run
 *   bin/console person-doc:import 409300522 contract /tmp/d.pdf --dry-run
 */
#[AsCommand(name: 'person-doc:import', description: 'Attach a person document (passport or lease contract) to a resident card')]
class PersonDocImportCommand extends Command
{
    public function __construct(private TelegramUserRepository $users, private PersonDocumentService $documents)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('telegramId', InputArgument::REQUIRED, 'Telegram id of the person')
            ->addArgument('type', InputArgument::REQUIRED, implode('|', array_keys(PersonDocument::TYPES)))
            ->addArgument('file', InputArgument::REQUIRED, 'PDF, JPG or PNG up to 12 MB')
            ->addOption('admin', null, InputOption::VALUE_REQUIRED, 'Panel login the upload is credited to', 'main_admin')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Check everything and store nothing');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $person = $this->users->findOneBy(['telegram_id' => (string)$input->getArgument('telegramId')]);
        $type = (string)$input->getArgument('type');
        $file = (string)$input->getArgument('file');

        if (!$person instanceof TelegramUser || !isset(PersonDocument::TYPES[$type])) {
            $io->error(!$person instanceof TelegramUser ? 'Немає такого мешканця.' : 'Тип: ' . implode('|', array_keys(PersonDocument::TYPES)));

            return Command::FAILURE;
        }

        $problem = PersonDocumentService::problem($file);

        if ($problem !== null) {
            $io->error('Файл не підходить: ' . $problem);

            return Command::FAILURE;
        }

        $line = sprintf('#%d %s ← %s (%s)', (int)$person->getId(), $person->getDisplayName(), PersonDocument::TYPES[$type], basename($file));

        if ($input->getOption('dry-run')) {
            $io->writeln('[dry run] ' . $line);

            return Command::SUCCESS;
        }

        $result = $this->documents->upload($person, $type, $file, basename($file), (string)$input->getOption('admin'));
        $io->writeln($line . ' — ' . ($result === PersonDocumentService::SAVED ? 'збережено' : $result));

        return $result === PersonDocumentService::SAVED ? Command::SUCCESS : Command::FAILURE;
    }
}
