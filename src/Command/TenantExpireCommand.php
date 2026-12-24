<?php

namespace App\Command;

use App\Service\TenantConfirmation;
use SergiX44\Nutgram\Nutgram;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/** Cron, hourly: tenant requests the owners left unanswered for 24 h. */
#[AsCommand(name: 'tenant:expire', description: 'Drop new tenant requests unanswered for 24 h; list unanswered rechecks for Ivan')]
class TenantExpireCommand extends Command
{
    public function __construct(private TenantConfirmation $tenants, private Nutgram $bot)
    {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $result = $this->tenants->expire($this->bot);

        if ($result['expired'] + $result['unanswered'] > 0) {
            $output->writeln(sprintf('[%s] знято: %d, без відповіді (перевірка): %d', date('Y-m-d H:i'), $result['expired'], $result['unanswered']));
        }

        return Command::SUCCESS;
    }
}
