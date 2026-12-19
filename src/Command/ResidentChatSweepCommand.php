<?php

namespace App\Command;

use App\Service\ResidentChatSweep;
use SergiX44\Nutgram\Nutgram;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/** Nightly: remove from the residents' chat everyone who no longer has an особовий рахунок. */
#[AsCommand(
    name: 'resident-chat:sweep',
    description: 'Kick chat members who are no longer linked to an особовий рахунок',
)]
class ResidentChatSweepCommand extends Command
{
    public function __construct(
        private Nutgram $bot,
        private ResidentChatSweep $sweep,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Only list who would be removed')
            ->addOption('limit', null, InputOption::VALUE_REQUIRED, 'Remove nobody when more than this are found', (string)ResidentChatSweep::DEFAULT_LIMIT);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $dryRun = (bool)$input->getOption('dry-run');

        try {
            $r = $this->sweep->run($this->bot, $dryRun, max(0, (int)$input->getOption('limit')));
        } catch (\Throwable $e) {
            $io->error($e->getMessage());

            return Command::FAILURE;
        }

        $io->writeln(sprintf(
            '[%s] checked %d unlinked, %d still in chat, removed %d, failed %d, unknown %d%s%s',
            date('Y-m-d H:i'),
            $r['checked'],
            count($r['outsiders']),
            count($r['removed']),
            count($r['failed']),
            $r['unknown'],
            $r['held'] ? ' — HELD (over limit)' : '',
            $dryRun ? ' — dry run' : '',
        ));

        foreach ($r['outsiders'] as $u) {
            $io->writeln(sprintf('  #%d tg %s %s', (int)$u->getId(), (string)$u->getTelegramId(), $u->getDisplayName()));
        }

        return $r['held'] || $r['failed'] !== [] ? Command::FAILURE : Command::SUCCESS;
    }
}
