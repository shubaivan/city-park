<?php

namespace App\Command;

use App\Service\TenantConfirmation;
use SergiX44\Nutgram\Nutgram;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/** Cron, hourly: tenant/family requests the owners left unanswered for 24 h (none before TENANT_NO_EXPIRY_BEFORE). */
#[AsCommand(name: 'tenant:expire', description: 'Drop new tenant requests unanswered for 24 h; list unanswered rechecks for Ivan')]
class TenantExpireCommand extends Command
{
    public function __construct(private TenantConfirmation $tenants, private Nutgram $bot)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('dry-run', null, InputOption::VALUE_NONE, 'Count what would happen, change and send nothing');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $dryRun = (bool)$input->getOption('dry-run');
        $result = $this->tenants->expire($this->bot, null, $dryRun);

        if ($dryRun || $result['expired'] + $result['unanswered'] + $result['unlinked'] + $result['asked'] > 0) {
            $until = $this->tenants->noExpiryBefore();
            $output->writeln(sprintf(
                '[%s]%s знято: %d, відкладено до %s: %d, без відповіді (перевірка): %d, відвʼязано (перевірка): %d, надіслано новим власникам: %d',
                date('Y-m-d H:i'),
                $dryRun ? ' [dry run]' : '',
                $result['expired'],
                $until?->format('Y-m-d H:i') ?? '—',
                $result['held'],
                $result['unanswered'],
                $result['unlinked'],
                $result['asked'],
            ));
        }

        return Command::SUCCESS;
    }
}
