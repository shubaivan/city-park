<?php

namespace App\Tests\Command;

use App\Command\TenantExpireCommand;
use App\Service\TenantConfirmation;
use PHPUnit\Framework\TestCase;
use SergiX44\Nutgram\Nutgram;
use Symfony\Component\Console\Tester\CommandTester;

/** `tenant:expire --dry-run` only reports, and says how many wait for the holiday date. */
class TenantExpireCommandTest extends TestCase
{
    public function testADryRunReportsTheHeldRequests(): void
    {
        $tenants = $this->createMock(TenantConfirmation::class);
        $tenants->expects($this->once())->method('expire')->with($this->anything(), null, true)->willReturn(['expired' => 0, 'unanswered' => 0, 'held' => 2, 'unlinked' => 0, 'asked' => 0]);
        $tenants->method('noExpiryBefore')->willReturn(new \DateTimeImmutable('2027-01-21 00:00'));

        $tester = new CommandTester(new TenantExpireCommand($tenants, $this->createMock(Nutgram::class)));
        $tester->execute(['--dry-run' => true]);

        $this->assertStringContainsString('[dry run] знято: 0, відкладено до 2027-01-21 00:00: 2', $tester->getDisplay());
    }
}
