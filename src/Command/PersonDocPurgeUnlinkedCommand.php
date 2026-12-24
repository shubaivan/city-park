<?php

namespace App\Command;

use App\Repository\PersonDocumentRepository;
use App\Service\PersonDocumentService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Cron, nightly: documents of people who are not linked to any object any more. Unlinking
 * deletes them at once; this catches the rest (an account cleared in the panel form, a file
 * imported for somebody who was never linked). A person waiting on an owner request is kept,
 * and so is anybody whose newest document is younger than --grace-hours.
 *
 *   bin/console person-doc:purge-unlinked --dry-run
 */
#[AsCommand(name: 'person-doc:purge-unlinked', description: 'Delete the documents of people linked to no object')]
class PersonDocPurgeUnlinkedCommand extends Command
{
    public function __construct(private PersonDocumentRepository $repository, private PersonDocumentService $documents)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('grace-hours', null, InputOption::VALUE_REQUIRED, 'Keep people whose newest document is younger than this', '24')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'List and delete nothing');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $before = new \DateTime('-' . max(0, (int)$input->getOption('grace-hours')) . ' hours', new \DateTimeZone('Europe/Kyiv'));
        $dryRun = (bool)$input->getOption('dry-run');
        $people = 0;
        $files = 0;

        foreach ($this->repository->unlinkedHolders($before) as $person) {
            ++$people;

            if ($dryRun) {
                $count = count($this->repository->forPerson($person));
                $files += $count;
                $output->writeln(sprintf('  #%d — документів: %d', (int)$person->getId(), $count));

                continue;
            }

            $files += $this->documents->purgeFor($person, 'bot', 'не привʼязаний до обʼєкта');
        }

        if ($dryRun || $files > 0) {
            $output->writeln(sprintf('[%s]%s людей: %d, документів: %d', date('Y-m-d H:i'), $dryRun ? ' [dry run]' : ' видалено —', $people, $files));
        }

        return Command::SUCCESS;
    }
}
