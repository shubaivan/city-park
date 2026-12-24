<?php

namespace App\Tests\Command;

use App\Command\TenantRecheckCommand;
use App\Entity\Account;
use App\Entity\TelegramUser;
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
}
