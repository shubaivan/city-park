<?php

namespace App\Tests\Command;

use App\Command\TenantProposeCommand;
use App\Entity\Account;
use App\Entity\TelegramUser;
use App\Repository\AccountRepository;
use App\Repository\PersonDocumentRepository;
use App\Repository\TelegramUserRepository;
use App\Service\TenantConfirmation;
use PHPUnit\Framework\TestCase;
use SergiX44\Nutgram\Nutgram;
use Symfony\Component\Console\Tester\CommandTester;

/** `--role=family` sends the family question; a missing passport or contract warns but does not block. */
class TenantProposeCommandTest extends TestCase
{
    private function tester(TenantConfirmation $tenants): CommandTester
    {
        $users = $this->createMock(TelegramUserRepository::class);
        $users->method('findOneBy')->willReturn((new TelegramUser())->setTelegramId('7')->setFirstName('Олена'));
        $accounts = $this->createMock(AccountRepository::class);
        $accounts->method('findOneBy')->willReturn((new Account())->setAccountNumber('210017')->setHouseNumber('19')->setApartmentNumber('17'));
        $documents = $this->createMock(PersonDocumentRepository::class);
        $documents->method('forPerson')->willReturn([]);

        return new CommandTester(new TenantProposeCommand($users, $accounts, $tenants, $this->createMock(Nutgram::class), $documents));
    }

    public function testAFamilyMemberIsProposedAsFamilyWithoutAPassport(): void
    {
        $tenants = $this->createMock(TenantConfirmation::class);
        $tenants->method('owners')->willReturn([new TelegramUser()]);
        $tenants->expects($this->once())->method('propose')
            ->with($this->anything(), $this->anything(), $this->anything(), 'main_admin', TelegramUser::ROLE_FAMILY)
            ->willReturn(TenantConfirmation::PROPOSED);

        $tester = $this->tester($tenants);
        $tester->execute(['telegramId' => '7', '--account' => '210017', '--role' => 'family']);

        $this->assertSame(0, $tester->getStatusCode());
        $this->assertStringContainsString('член родини', $tester->getDisplay());
        $this->assertStringContainsString('договору оренди', $tester->getDisplay());
    }

    public function testAnUnknownRoleIsRefused(): void
    {
        $tenants = $this->createMock(TenantConfirmation::class);
        $tenants->expects($this->never())->method('propose');

        $tester = $this->tester($tenants);
        $tester->execute(['telegramId' => '7', '--account' => '210017', '--role' => 'owner']);

        $this->assertSame(1, $tester->getStatusCode());
    }

    public function testADryRunSendsNothing(): void
    {
        $tenants = $this->createMock(TenantConfirmation::class);
        $tenants->method('owners')->willReturn([]);
        $tenants->expects($this->never())->method('propose');

        $tester = $this->tester($tenants);
        $tester->execute(['telegramId' => '7', '--account' => '210017', '--role' => 'family', '--dry-run' => true]);

        $this->assertStringContainsString('[dry run]', $tester->getDisplay());
    }
}
