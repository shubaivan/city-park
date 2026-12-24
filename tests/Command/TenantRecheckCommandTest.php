<?php

namespace App\Tests\Command;

use App\Command\TenantRecheckCommand;
use App\Entity\Account;
use App\Entity\TelegramUser;
use App\Repository\TelegramUserRepository;
use App\Service\TenantConfirmation;
use PHPUnit\Framework\TestCase;
use SergiX44\Nutgram\Nutgram;
use Symfony\Component\Console\Tester\CommandTester;

/** The one-time recheck asks only about the tenants it should, and nobody in a dry run. */
class TenantRecheckCommandTest extends TestCase
{
    private function tenant(string $tgId): TelegramUser
    {
        return (new TelegramUser())->setTelegramId($tgId)->setFirstName('T' . $tgId)->setRole(TelegramUser::ROLE_TENANT)
            ->setAccount((new Account())->setAccountNumber('4100' . $tgId));
    }

    public function testExcludedTenantsAreNotAsked(): void
    {
        $tenants = $this->createMock(TenantConfirmation::class);
        $tenants->method('uncheckedTenants')->willReturn([$this->tenant('1'), $this->tenant('2')]);
        $tenants->method('owners')->willReturn([new TelegramUser()]);
        $asked = [];
        $tenants->method('recheck')->willReturnCallback(function ($bot, TelegramUser $t) use (&$asked): string {
            $asked[] = $t->getTelegramId();

            return TenantConfirmation::PROPOSED;
        });

        $tester = new CommandTester(new TenantRecheckCommand($tenants, $this->createMock(Nutgram::class)));
        $tester->execute(['--exclude' => ['2']]);

        $this->assertSame(['1'], $asked);
        $this->assertStringContainsString('виключено', $tester->getDisplay());
    }

    public function testADryRunAsksNobody(): void
    {
        $tenants = $this->createMock(TenantConfirmation::class);
        $tenants->method('uncheckedTenants')->willReturn([$this->tenant('1')]);
        $tenants->method('owners')->willReturn([new TelegramUser()]);
        $tenants->expects($this->never())->method('recheck');

        (new CommandTester(new TenantRecheckCommand($tenants, $this->createMock(Nutgram::class))))->execute(['--dry-run' => true]);
    }

    public function testOnlyAsksAboutThatOnePerson(): void
    {
        $member = $this->tenant('7')->setRole(TelegramUser::ROLE_FAMILY);
        $users = $this->createMock(TelegramUserRepository::class);
        $users->method('findOneBy')->willReturn($member);
        $tenants = $this->createMock(TenantConfirmation::class);
        $tenants->expects($this->never())->method('uncheckedTenants');
        $tenants->method('recheckProblem')->willReturn(null);
        $tenants->method('owners')->willReturn([new TelegramUser()]);
        $tenants->expects($this->once())->method('recheck')->with($this->anything(), $member)->willReturn(TenantConfirmation::PROPOSED);

        $tester = new CommandTester(new TenantRecheckCommand($tenants, $this->createMock(Nutgram::class), $users));
        $tester->execute(['--only' => '7']);

        $this->assertSame(0, $tester->getStatusCode());
        $this->assertStringContainsString('член родини', $tester->getDisplay());
    }

    public function testOnlyRefusesSomebodyAlreadyAskedAbout(): void
    {
        $users = $this->createMock(TelegramUserRepository::class);
        $users->method('findOneBy')->willReturn($this->tenant('7'));
        $tenants = $this->createMock(TenantConfirmation::class);
        $tenants->method('recheckProblem')->willReturn(TenantConfirmation::ALREADY_PENDING);
        $tenants->expects($this->never())->method('recheck');

        $tester = new CommandTester(new TenantRecheckCommand($tenants, $this->createMock(Nutgram::class), $users));
        $tester->execute(['--only' => '7']);

        $this->assertSame(1, $tester->getStatusCode());
        $this->assertStringContainsString('вже є запит', $tester->getDisplay());
    }

    public function testOnlyInADryRunAsksNobody(): void
    {
        $users = $this->createMock(TelegramUserRepository::class);
        $users->method('findOneBy')->willReturn($this->tenant('7'));
        $tenants = $this->createMock(TenantConfirmation::class);
        $tenants->method('recheckProblem')->willReturn(null);
        $tenants->method('owners')->willReturn([new TelegramUser()]);
        $tenants->expects($this->never())->method('recheck');

        $tester = new CommandTester(new TenantRecheckCommand($tenants, $this->createMock(Nutgram::class), $users));
        $tester->execute(['--only' => '7', '--dry-run' => true]);

        $this->assertStringContainsString('[dry run]', $tester->getDisplay());
    }
}
