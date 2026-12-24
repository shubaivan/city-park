<?php

namespace App\Tests\Command;

use App\Command\ObjectGroupLinkCommand;
use App\Entity\Account;
use App\Entity\TelegramUser;
use App\Repository\AccountRepository;
use App\Service\ActionLog\ActorContext;
use App\Service\ActionLog\AdminActionJournal;
use App\Service\OwnerGroupService;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;

/** A second object joins an owner's group only when nobody else lives there. */
class ObjectGroupLinkCommandTest extends TestCase
{
    private function execute(Account $source, Account $partner, bool $dryRun, int &$links): int
    {
        $accounts = $this->createMock(AccountRepository::class);
        $accounts->method('findOneBy')->willReturnCallback(
            fn (array $by) => $by['account_number'] === $source->getAccountNumber() ? $source : $partner,
        );

        $groups = $this->createMock(OwnerGroupService::class);
        $groups->method('link')->willReturnCallback(function () use (&$links): ?string {
            ++$links;

            return null;
        });

        return (new CommandTester(new ObjectGroupLinkCommand(
            $accounts,
            $groups,
            new ActorContext(new TokenStorage(), new RequestStack()),
            $this->createMock(AdminActionJournal::class),
        )))->execute(['account' => $source->getAccountNumber(), 'partner' => $partner->getAccountNumber(), '--dry-run' => $dryRun]);
    }

    public function testAnEmptyObjectJoinsTheGroup(): void
    {
        $links = 0;

        $this->assertSame(0, $this->execute((new Account())->setAccountNumber('410026'), (new Account())->setAccountNumber('310054'), false, $links));
        $this->assertSame(1, $links);
    }

    public function testAnObjectWithItsOwnPeopleIsLeftAlone(): void
    {
        $links = 0;
        $partner = (new Account())->setAccountNumber('310054');
        $partner->getUsers()->add(new TelegramUser());

        $this->assertSame(1, $this->execute((new Account())->setAccountNumber('410026'), $partner, false, $links));
        $this->assertSame(0, $links);
    }

    public function testAnObjectInAnotherGroupIsLeftAlone(): void
    {
        $links = 0;

        $this->assertSame(1, $this->execute((new Account())->setAccountNumber('410026'), (new Account())->setAccountNumber('310054')->setOwnerGroupId(7), false, $links));
        $this->assertSame(0, $links);
    }

    public function testADryRunLinksNothing(): void
    {
        $links = 0;

        $this->assertSame(0, $this->execute((new Account())->setAccountNumber('410026'), (new Account())->setAccountNumber('310054'), true, $links));
        $this->assertSame(0, $links);
    }
}
