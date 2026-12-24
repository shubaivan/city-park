<?php

namespace App\Tests\Service;

use App\Entity\Account;
use App\Entity\TelegramUser;
use App\Repository\TelegramUserRepository;
use App\Service\ActionLog\AdminActionJournal;
use App\Service\OwnerGroupService;
use App\Service\PersonDocumentService;
use App\Service\ResidentChatService;
use App\Service\ResidentUnlink;
use App\Service\TelegramUserService;
use App\Telegram\Household\Command\HouseholdCommand;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use SergiX44\Nutgram\Nutgram;

/**
 * An unlink has to hold: the phone listed in «Родичі» of the account would link the person
 * straight back, and the chat must not keep them. The bot side removes only, only for the
 * owner, and never another owner.
 */
class ResidentUnlinkTest extends TestCase
{
    private array $kicked = [];

    private function account(int $id): Account
    {
        $account = (new Account())->setAccountNumber('4100' . $id)->setApartmentNumber((string)$id)->setHouseNumber('21')->setStreet('Козацька');
        (new \ReflectionProperty(Account::class, 'id'))->setValue($account, $id);

        return $account;
    }

    private function person(int $id, ?Account $account, ?string $role, string $phone = ''): TelegramUser
    {
        $user = (new TelegramUser())->setTelegramId((string)(1000 + $id))->setAccount($account)->setRole($role)->setPhoneNumber($phone);
        (new \ReflectionProperty(TelegramUser::class, 'id'))->setValue($user, $id);

        return $user;
    }

    private function unlink(array $linked, ?bool $member, ?PersonDocumentService $documents = null): ResidentUnlink
    {
        $users = $this->createMock(TelegramUserRepository::class);
        $users->method('linkedTo')->willReturn($linked);

        $chat = $this->createMock(ResidentChatService::class);
        $chat->method('isMember')->willReturn($member);
        $chat->method('moderate')->willReturnCallback(function ($bot, TelegramUser $user, string $action) {
            $this->kicked[] = [$user->getId(), $action];

            return '';
        });

        return new ResidentUnlink(
            $this->createMock(EntityManagerInterface::class),
            $users,
            $chat,
            $this->createMock(AdminActionJournal::class),
            new NullLogger(),
            $documents,
        );
    }

    public function testTheLinkThePhoneInRodychiAndTheChatAllGo(): void
    {
        $flat = $this->account(7);
        $owner = $this->person(1, $flat, TelegramUser::ROLE_OWNER)->setAdditionalPhones([
            ['property_value' => '+380 67 111 22 33'],
            ['property_value' => '0501234567'],
        ]);
        $tenant = $this->person(2, $flat, TelegramUser::ROLE_TENANT, '380671112233');

        $kicked = $this->unlink([$owner, $tenant], true)->unlink($this->createMock(Nutgram::class), $tenant, 'тест');

        $this->assertNull($tenant->getAccount());
        $this->assertSame([['property_value' => '0501234567']], $owner->getAdditionalPhones());
        $this->assertTrue($kicked);
        $this->assertSame([[2, ResidentChatService::MODERATION_KICK]], $this->kicked);
    }

    public function testSomebodyNotInTheChatIsNotKicked(): void
    {
        $flat = $this->account(7);
        $tenant = $this->person(2, $flat, TelegramUser::ROLE_TENANT, '380671112233');

        $this->assertFalse($this->unlink([$tenant], false)->unlink($this->createMock(Nutgram::class), $tenant, 'тест'));
        $this->assertSame([], $this->kicked);
    }

    public function testOnlyTheOwnerRemovesAndNeverAnotherOwnerOrHimself(): void
    {
        $flat = $this->account(7);
        $parking = $this->account(8);
        $elsewhere = $this->account(9);

        $groups = $this->createMock(OwnerGroupService::class);
        $groups->method('siblings')->willReturn([$parking]);
        $command = new HouseholdCommand(
            $this->createMock(TelegramUserService::class),
            $this->createMock(TelegramUserRepository::class),
            $groups,
            $this->unlink([], null),
        );

        $owner = $this->person(1, $flat, TelegramUser::ROLE_OWNER);
        $family = $this->person(2, $flat, TelegramUser::ROLE_FAMILY);
        $onParking = $this->person(3, $parking, TelegramUser::ROLE_TENANT);
        $coOwner = $this->person(4, $flat, TelegramUser::ROLE_OWNER);
        $stranger = $this->person(5, $elsewhere, TelegramUser::ROLE_TENANT);

        $this->assertTrue($command->mayRemove($owner, $flat, $family));
        $this->assertTrue($command->mayRemove($owner, $flat, $onParking));
        $this->assertFalse($command->mayRemove($owner, $flat, $coOwner));
        $this->assertFalse($command->mayRemove($owner, $flat, $owner));
        $this->assertFalse($command->mayRemove($owner, $flat, $stranger));
        $this->assertFalse($command->mayRemove($family, $flat, $onParking));
        $this->assertFalse($command->mayRemove($this->person(6, $flat, null), $flat, $family));
    }

    public function testTheirDocumentsAreDeletedOnUnlink(): void
    {
        $tenant = $this->person(2, $this->account(7), TelegramUser::ROLE_TENANT, '380671112233');
        $documents = $this->createMock(PersonDocumentService::class);
        $documents->expects($this->once())->method('purgeFor')->with($tenant)->willReturn(2);

        $this->unlink([$tenant], false, $documents)->unlink($this->createMock(Nutgram::class), $tenant, 'тест');
    }

    public function testNobodyLinkedMeansNothingIsDeleted(): void
    {
        $documents = $this->createMock(PersonDocumentService::class);
        $documents->expects($this->never())->method('purgeFor');

        $this->unlink([], false, $documents)->unlink($this->createMock(Nutgram::class), $this->person(2, null, null), 'тест');
    }

    public function testAFailedDeletionDoesNotStopTheUnlink(): void
    {
        $tenant = $this->person(2, $this->account(7), TelegramUser::ROLE_TENANT);
        $documents = $this->createMock(PersonDocumentService::class);
        $documents->method('purgeFor')->willThrowException(new \RuntimeException('disk'));

        $this->unlink([$tenant], true, $documents)->unlink($this->createMock(Nutgram::class), $tenant, 'тест');

        $this->assertNull($tenant->getAccount());
        $this->assertSame([[2, ResidentChatService::MODERATION_KICK]], $this->kicked);
    }
}
