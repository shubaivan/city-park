<?php

namespace App\Tests\Service;

use App\Entity\Account;
use App\Entity\TelegramUser;
use App\Entity\TenantRequest;
use App\Repository\ExpectedResidentRepository;
use App\Repository\TelegramUserRepository;
use App\Repository\TenantRequestRepository;
use App\Service\TelegramUserService;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;

/** A tenant waiting for the owner's «Так» is not linked around it by a number on record. */
class PendingTenantNotAutoLinkedTest extends TestCase
{
    private function service(?TenantRequest $pending): TelegramUserService
    {
        $users = $this->createMock(TelegramUserRepository::class);
        $users->method('findAccountByConditionalPhone')->willReturn(new Account());
        $requests = $this->createMock(TenantRequestRepository::class);
        $requests->method('pendingFor')->willReturn($pending);

        return new TelegramUserService($users, $this->createMock(ExpectedResidentRepository::class), $this->createMock(EntityManagerInterface::class), $requests);
    }

    public function testAPendingTenantStaysUnlinked(): void
    {
        $person = (new TelegramUser())->setPhoneNumber('380952113759');
        $pending = new TenantRequest($person, new Account(), TenantRequest::KIND_NEW, 'main_admin');

        $this->assertNull($this->service($pending)->resolveAccount($person));
        $this->assertNull($person->getAccount());
    }

    public function testEverybodyElseIsStillLinkedByTheirNumber(): void
    {
        $person = (new TelegramUser())->setPhoneNumber('380952113759');

        $this->assertNotNull($this->service(null)->resolveAccount($person));
    }
}
