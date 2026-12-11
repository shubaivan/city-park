<?php

namespace App\Tests\Service;

use App\Entity\Account;
use App\Entity\BlockVoteCampaign;
use App\Entity\TelegramUser;
use App\Service\BlockVoteService;
use App\Service\OwnerGroupService;
use PHPUnit\Framework\TestCase;

class VoteThroughOwnerGroupTest extends TestCase
{
    public function testTheGroupOwnerVotesForEachFlatAndParkingNobodyLivesOn(): void
    {
        $flat = $this->account(85, '220085');
        $secondFlat = $this->account(86, '220086');
        $parking = $this->account(138, '217138');
        $storage = $this->account(12, '215012');
        $rented = $this->account(87, '220087');
        $rented->getUsers()->add($this->user(TelegramUser::ROLE_TENANT));
        $owner = $this->user(TelegramUser::ROLE_OWNER);
        $flat->getUsers()->add($owner);

        $siblings = [$secondFlat, $parking, $storage, $rented];
        $groups = $this->createMock(OwnerGroupService::class);
        $groups->method('siblings')->willReturn($siblings);
        $groups->method('recipientsOf')->willReturnCallback(
            static fn (Account $account): array => $account->getUsers()->isEmpty() ? [$owner] : $account->getUsers()->toArray(),
        );

        $service = (new \ReflectionClass(BlockVoteService::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty(BlockVoteService::class, 'ownerGroups'))->setValue($service, $groups);

        $campaign = new BlockVoteCampaign();

        $this->assertSame([$flat, $secondFlat, $parking], $service->votingObjects($flat, $owner, $campaign));
        $this->assertSame([$flat], $service->votingObjects($flat, $this->user(TelegramUser::ROLE_TENANT), $campaign));
        $this->assertTrue($service->mayVote($secondFlat));
        $this->assertFalse($service->mayVote($storage));
    }

    private function account(int $id, string $number): Account
    {
        $account = (new Account())->setAccountNumber($number)->setApartmentNumber((string)$id)->setHouseNumber('19');
        $account->setOwnerGroupId(85);
        (new \ReflectionProperty(Account::class, 'id'))->setValue($account, $id);

        return $account;
    }

    private function user(string $role): TelegramUser
    {
        $user = new TelegramUser();
        $user->setRole($role);

        return $user;
    }
}
