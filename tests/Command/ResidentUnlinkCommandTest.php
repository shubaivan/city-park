<?php

namespace App\Tests\Command;

use App\Command\ResidentUnlinkCommand;
use App\Entity\Account;
use App\Entity\TelegramUser;
use App\Repository\TelegramUserRepository;
use App\Service\ActionLog\ActorContext;
use App\Service\ResidentUnlink;
use PHPUnit\Framework\TestCase;
use SergiX44\Nutgram\Nutgram;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;

/** Off an object at the owner's word: only somebody linked there, never the owner, always with a reason. */
class ResidentUnlinkCommandTest extends TestCase
{
    private int $unlinks = 0;
    private int $notices = 0;

    private function execute(TelegramUser $person, array $input, bool $kicked = false): int
    {
        $users = $this->createMock(TelegramUserRepository::class);
        $users->method('findOneBy')->willReturn($person);

        $unlink = $this->createMock(ResidentUnlink::class);
        $unlink->method('unlink')->willReturnCallback(function () use ($kicked): bool {
            ++$this->unlinks;

            return $kicked;
        });

        $bot = $this->createMock(Nutgram::class);
        $bot->method('sendMessage')->willReturnCallback(function () {
            ++$this->notices;

            return null;
        });

        return (new CommandTester(new ResidentUnlinkCommand($users, $unlink, new ActorContext(new TokenStorage(), new RequestStack()), $bot)))
            ->execute(['telegramId' => '1'] + $input);
    }

    private function person(?string $role): TelegramUser
    {
        return (new TelegramUser())->setTelegramId('1')->setChatId('1')->setRole($role)
            ->setAccount((new Account())->setAccountNumber('210017'));
    }

    public function testAFamilyMemberIsTakenOffAndTold(): void
    {
        $this->assertSame(0, $this->execute($this->person(TelegramUser::ROLE_FAMILY), ['--account' => '210017', '--note' => 'більше не живе']));
        $this->assertSame(1, $this->unlinks);
        $this->assertSame(1, $this->notices);
    }

    public function testSomebodyKickedFromTheChatIsNotToldTwice(): void
    {
        $this->execute($this->person(TelegramUser::ROLE_TENANT), ['--account' => '210017', '--note' => 'виїхав'], kicked: true);

        $this->assertSame(1, $this->unlinks);
        $this->assertSame(0, $this->notices);
    }

    public function testTheOwnerIsRefused(): void
    {
        $this->assertSame(1, $this->execute($this->person(TelegramUser::ROLE_OWNER), ['--account' => '210017', '--note' => 'x']));
        $this->assertSame(0, $this->unlinks);
    }

    public function testAnotherObjectIsRefused(): void
    {
        $this->assertSame(1, $this->execute($this->person(null), ['--account' => '999999', '--note' => 'x']));
        $this->assertSame(0, $this->unlinks);
    }

    public function testADryRunChangesNothing(): void
    {
        $this->assertSame(0, $this->execute($this->person(null), ['--account' => '210017', '--note' => 'x', '--dry-run' => true]));
        $this->assertSame(0, $this->unlinks + $this->notices);
    }
}
