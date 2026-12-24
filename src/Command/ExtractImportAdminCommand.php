<?php

namespace App\Command;

use App\Repository\AccountRepository;
use App\Service\PropertyExtractService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Upload an extract that came by Viber, WhatsApp or a chat with the accountant, as if the
 * administrator had put it in through the object card: a new version, journalled under that
 * login. The same file twice is skipped, so a rerun adds nothing.
 *
 *   bin/console extract:import-admin 410041 /path/vytyah.jpg --dry-run
 *   bin/console extract:import-admin 410041 /path/vytyah.jpg
 */
#[AsCommand(
    name: 'extract:import-admin',
    description: 'Upload an ownership extract for an object as the administrator',
)]
class ExtractImportAdminCommand extends Command
{
    public function __construct(
        private AccountRepository $accounts,
        private PropertyExtractService $extracts,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('accountNumber', InputArgument::REQUIRED, 'Особовий рахунок of the object')
            ->addArgument('file', InputArgument::REQUIRED, 'Path to the PDF, JPG or PNG')
            ->addOption('admin', null, InputOption::VALUE_REQUIRED, 'Panel login the upload is credited to', 'main_admin')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Check everything and write nothing');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $number = trim((string)$input->getArgument('accountNumber'));
        $path = (string)$input->getArgument('file');
        $admin = trim((string)$input->getOption('admin'));

        $account = $this->accounts->findOneBy(['account_number' => $number]);

        if ($account === null) {
            $io->error('Немає об’єкта з особовим рахунком ' . $number);

            return Command::FAILURE;
        }

        if (!is_readable($path)) {
            $io->error('Cannot read ' . $path);

            return Command::FAILURE;
        }

        $current = $this->extracts->forAccount($account);

        if ($current !== null && $current->getSha256() === hash_file('sha256', $path)) {
            $io->writeln(sprintf('%s (%s): цей файл уже є поточним витягом — пропущено.', $account->getPlaceLabel(), $number));

            return Command::SUCCESS;
        }

        if ($input->getOption('dry-run')) {
            $io->writeln(sprintf(
                '[dry run] %s (%s) ← %s, від імені %s%s',
                $account->getPlaceLabel(),
                $number,
                basename($path),
                $admin,
                $current !== null ? ' (нова версія, попередня лишиться в історії)' : '',
            ));

            return Command::SUCCESS;
        }

        $result = $this->extracts->uploadFromAdmin($account, $path, basename($path), $admin, $admin);

        if ($result !== PropertyExtractService::SAVED) {
            $io->error(sprintf('%s (%s): не завантажено — %s', $account->getPlaceLabel(), $number, $result));

            return Command::FAILURE;
        }

        $io->writeln(sprintf('%s (%s): витяг завантажено (%s).', $account->getPlaceLabel(), $number, basename($path)));

        return Command::SUCCESS;
    }
}
