<?php

namespace App\Command;

use App\Entity\Account;
use App\Entity\TelegramUser;
use App\Repository\AccountRepository;
use App\Repository\PersonDocumentRepository;
use App\Repository\TelegramUserRepository;
use App\Service\TenantConfirmation;
use SergiX44\Nutgram\Nutgram;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * A person we identified says they rent this object (or belong to the owner's family): ask
 * its owners in the bot.
 *
 *   bin/console tenant:propose 409300522 --account=210017 --dry-run
 *   bin/console tenant:propose 409300522 --account=210017 --role=family --dry-run
 */
#[AsCommand(name: 'tenant:propose', description: 'Ask the owners of an object to confirm a tenant or a family member')]
class TenantProposeCommand extends Command
{
    public function __construct(
        private TelegramUserRepository $users,
        private AccountRepository $accounts,
        private TenantConfirmation $tenants,
        private Nutgram $bot,
        private ?PersonDocumentRepository $documents = null,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('telegramId', InputArgument::REQUIRED, 'Telegram id of the tenant')
            ->addOption('account', null, InputOption::VALUE_REQUIRED, 'Особовий рахунок of the object')
            ->addOption('role', null, InputOption::VALUE_REQUIRED, 'tenant or family', TelegramUser::ROLE_TENANT)
            ->addOption('admin', null, InputOption::VALUE_REQUIRED, 'Panel login the request is credited to', 'main_admin')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Show who would be asked and send nothing');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $person = $this->users->findOneBy(['telegram_id' => (string)$input->getArgument('telegramId')]);
        $account = $this->accounts->findOneBy(['account_number' => (string)$input->getOption('account')]);

        if (!$person instanceof TelegramUser || !$account instanceof Account) {
            $io->error(!$person instanceof TelegramUser ? 'Немає такого мешканця.' : 'Немає такого особового рахунку (--account).');

            return Command::FAILURE;
        }

        $role = (string)$input->getOption('role');

        if (!in_array($role, [TelegramUser::ROLE_TENANT, TelegramUser::ROLE_FAMILY], true)) {
            $io->error('--role: tenant або family.');

            return Command::FAILURE;
        }

        $problem = $this->tenants->problem($person, $account);

        if ($problem !== null) {
            $io->error(self::explain($problem));

            return Command::FAILURE;
        }

        $owners = $this->tenants->owners($account);
        $io->writeln(sprintf(
            '%s → %s (%s) як %s; власники в боті: %s',
            strip_tags(TenantConfirmation::who($person)),
            $account->getPlaceLabel(),
            $account->getAccountNumber(),
            $role === TelegramUser::ROLE_FAMILY ? 'член родини' : 'орендар',
            $owners === [] ? 'немає — Івану піде сповіщення, запит чекатиме' : implode(', ', array_map(static fn (TelegramUser $u) => '#' . $u->getId() . ' ' . $u->getDisplayName(), $owners)),
        ));

        if ($this->documents !== null && $this->documents->forPerson($person) === []) {
            $io->warning('У «Документах особи» немає ні договору оренди, ні першої сторінки паспорта — запит усе одно можна надіслати.');
        }

        if ($input->getOption('dry-run')) {
            $io->writeln('[dry run] нічого не надіслано');

            return Command::SUCCESS;
        }

        $result = $this->tenants->propose($this->bot, $person, $account, (string)$input->getOption('admin'), $role);
        $io->writeln(self::explain($result));

        return Command::SUCCESS;
    }

    public static function explain(string $result): string
    {
        return match ($result) {
            TenantConfirmation::PROPOSED => 'Запит надіслано власникам.',
            TenantConfirmation::NO_OWNER => 'Власника в боті немає — Івану надіслано сповіщення, запит чекає.',
            TenantConfirmation::ALREADY_LINKED => 'Людина вже привʼязана до обʼєкта — нічого не змінено.',
            TenantConfirmation::ALREADY_PENDING => 'У людини вже є запит, що чекає відповіді — нічого не змінено.',
            TenantConfirmation::ALREADY_ASKED => 'Власника вже питали про цю людину — повторно не питаємо.',
            TenantConfirmation::NOT_LINKED => 'Людина не привʼязана до обʼєкта — для неї tenant:propose.',
            TenantConfirmation::WRONG_ROLE => 'Перевіряти можна лише орендаря або члена родини (роль задає resident:set-role).',
            default => $result,
        };
    }
}
