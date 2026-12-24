<?php

namespace App\Command;

use App\Entity\TelegramUser;
use App\Service\TenantConfirmation;
use SergiX44\Nutgram\Nutgram;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * One-time: ask the owners about the tenants the accountant linked before owners confirmed
 * them. «Ні» unlinks, silence does not (listed for Ivan by tenant:expire). Objects with no
 * owner in the bot are skipped and listed.
 */
#[AsCommand(name: 'tenant:recheck', description: 'Ask owners to confirm the tenants linked before owner confirmation existed')]
class TenantRecheckCommand extends Command
{
    public function __construct(private TenantConfirmation $tenants, private Nutgram $bot)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('exclude', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Telegram id to leave out, repeatable')
            ->addOption('admin', null, InputOption::VALUE_REQUIRED, 'Panel login the requests are credited to', 'main_admin')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Count and list, send nothing');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $ask = [];
        $noOwner = [];
        $exclude = array_map('strval', (array)$input->getOption('exclude'));

        foreach ($this->tenants->uncheckedTenants() as $tenant) {
            if (in_array((string)$tenant->getTelegramId(), $exclude, true)) {
                $io->writeln(sprintf('  ✕ виключено: %s — %s', $tenant->getAccount()->getPlaceLabel(), strip_tags(TenantConfirmation::who($tenant))));

                continue;
            }

            $owners = $this->tenants->owners($tenant->getAccount());
            $owners === [] ? $noOwner[] = $tenant : $ask[] = [$tenant, $owners];
        }

        $io->writeln(sprintf('Орендарів до перевірки: %d (запит власникам: %d, без власника в боті: %d)', count($ask) + count($noOwner), count($ask), count($noOwner)));

        foreach ($ask as [$tenant, $owners]) {
            $io->writeln(sprintf('  ✉ %s — %s → власники: %d', $tenant->getAccount()->getPlaceLabel(), strip_tags(TenantConfirmation::who($tenant)), count($owners)));
        }

        foreach ($noOwner as $tenant) {
            $io->writeln(sprintf('  — пропущено, немає власника: %s — %s', $tenant->getAccount()->getPlaceLabel(), strip_tags(TenantConfirmation::who($tenant))));
        }

        if ($input->getOption('dry-run')) {
            return Command::SUCCESS;
        }

        foreach ($ask as [$tenant]) {
            $this->tenants->recheck($this->bot, $tenant, (string)$input->getOption('admin'));
            usleep(60_000);
        }

        $io->success(sprintf('Запити надіслано про %d орендарів.', count($ask)));

        return Command::SUCCESS;
    }
}
