<?php

namespace App\Tests\Command;

use App\Command\ResidentSetNameCommand;
use App\Entity\Account;
use App\Entity\TelegramUser;
use App\Repository\TelegramUserRepository;
use App\Service\ActionLog\ActorContext;
use App\Service\ActionLog\AdminActionJournal;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;

/** The ПІБ from the extract: set only on the person linked to the object named, journalled as the panel login. */
class ResidentSetNameCommandTest extends TestCase
{
    private function execute(TelegramUser $user, array $input, ?array &$journal = null): int
    {
        $users = $this->createMock(TelegramUserRepository::class);
        $users->method('findOneBy')->willReturn($user);

        $log = $this->createMock(AdminActionJournal::class);
        $log->method('record')->willReturnCallback(function (array $row) use (&$journal): void {
            $journal = $row;
        });

        return (new CommandTester(new ResidentSetNameCommand(
            $users,
            $this->createMock(EntityManagerInterface::class),
            new ActorContext(new TokenStorage(), new RequestStack()),
            $log,
        )))->execute($input);
    }

    private function resident(): TelegramUser
    {
        return (new TelegramUser())->setTelegramId('1')->setAccount((new Account())->setAccountNumber('210010'));
    }

    public function testTheNameIsSetAndJournalledWithTheNote(): void
    {
        $user = $this->resident();

        $this->assertSame(0, $this->execute($user, ['who' => '1', 'name' => 'Ворона Ірина Олегівна', '--account' => '210010', '--note' => 'з витягу 24.12'], $journal));
        $this->assertSame('Ворона Ірина Олегівна', $user->getFullName());
        $this->assertSame('main_admin', $journal['actor']);
        $this->assertStringContainsString('з витягу 24.12', $journal['summary']);
    }

    public function testSomebodyOnAnotherObjectIsLeftAlone(): void
    {
        $user = $this->resident();

        $this->assertSame(1, $this->execute($user, ['who' => '1', 'name' => 'Хтось', '--account' => '999999']));
        $this->assertNull($user->getFullName());
    }

    public function testADryRunWritesNothing(): void
    {
        $user = $this->resident();

        $this->assertSame(0, $this->execute($user, ['who' => '1', 'name' => 'Хтось', '--dry-run' => true]));
        $this->assertNull($user->getFullName());
    }
}
