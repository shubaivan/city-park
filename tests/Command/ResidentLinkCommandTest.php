<?php

namespace App\Tests\Command;

use App\Command\ResidentLinkCommand;
use App\Entity\Account;
use App\Entity\TelegramUser;
use App\Repository\AccountRepository;
use App\Repository\TelegramUserRepository;
use App\Service\ActionLog\ActorContext;
use App\Service\ActionLog\AdminActionJournal;
use App\Service\ResidentChatInvites;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use SergiX44\Nutgram\Nutgram;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;

/** Linking a verified person: with a role and a note, never twice, moving only when asked to. */
class ResidentLinkCommandTest extends TestCase
{
    private int $notices = 0;

    private function execute(TelegramUser $person, Account $target, array $options): int
    {
        $users = $this->createMock(TelegramUserRepository::class);
        $users->method('findOneBy')->willReturn($person);
        $accounts = $this->createMock(AccountRepository::class);
        $accounts->method('findOneBy')->willReturn($target);
        $bot = $this->createMock(Nutgram::class);
        $bot->method('sendMessage')->willReturnCallback(function () {
            ++$this->notices;

            return null;
        });

        return (new CommandTester(new ResidentLinkCommand(
            $users,
            $accounts,
            $this->createMock(EntityManagerInterface::class),
            new ActorContext(new TokenStorage(), new RequestStack()),
            $this->createMock(AdminActionJournal::class),
            $this->createMock(ResidentChatInvites::class),
            $bot,
        )))->execute(['telegramId' => '1'] + $options);
    }

    private function object(int $id, string $number): Account
    {
        $account = (new Account())->setAccountNumber($number);
        (new \ReflectionProperty(Account::class, 'id'))->setValue($account, $id);

        return $account;
    }

    public function testAnUnlinkedPersonIsLinkedWithTheRoleAndTold(): void
    {
        $person = (new TelegramUser())->setChatId('1');

        $this->assertSame(0, $this->execute($person, $this->object(816, '525110'), ['--account' => '525110', '--role' => 'owner', '--note' => 'витяг']));
        $this->assertSame('525110', $person->getAccount()->getAccountNumber());
        $this->assertSame(TelegramUser::ROLE_OWNER, $person->getRole());
        $this->assertSame(1, $this->notices);
    }

    public function testSomebodyOnAnotherObjectMovesOnlyWithMove(): void
    {
        $person = (new TelegramUser())->setChatId('1')->setAccount($this->object(70, '510008'));
        $target = $this->object(816, '525110');

        $this->assertSame(1, $this->execute($person, $target, ['--account' => '525110', '--role' => 'owner', '--note' => 'x']));
        $this->assertSame('510008', $person->getAccount()->getAccountNumber());

        $this->assertSame(0, $this->execute($person, $target, ['--account' => '525110', '--role' => 'owner', '--note' => 'x', '--move' => true]));
        $this->assertSame('525110', $person->getAccount()->getAccountNumber());
    }

    public function testAlreadyLinkedThereIsRefused(): void
    {
        $target = $this->object(816, '525110');

        $this->assertSame(1, $this->execute((new TelegramUser())->setAccount($target), $target, ['--account' => '525110', '--role' => 'owner', '--note' => 'x']));
    }

    public function testADryRunChangesNothingAndTellsNobody(): void
    {
        $person = new TelegramUser();

        $this->assertSame(0, $this->execute($person, $this->object(816, '525110'), ['--account' => '525110', '--role' => 'tenant', '--note' => 'x', '--dry-run' => true]));
        $this->assertNull($person->getAccount());
        $this->assertSame(0, $this->notices);
    }
}
