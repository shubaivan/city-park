<?php

namespace App\Tests\Service;

use App\Entity\Account;
use App\Entity\TelegramUser;
use App\Entity\TenantRequest;
use App\Repository\AccountRepository;
use App\Repository\TelegramUserRepository;
use App\Repository\TenantRequestRepository;
use App\Service\ActionLog\AdminActionJournal;
use App\Service\AdminTelegramChats;
use App\Service\PersonDocumentService;
use App\Service\ResidentChatInvites;
use App\Service\ResidentUnlink;
use App\Service\TenantConfirmation;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use SergiX44\Nutgram\Nutgram;

/**
 * The owner confirms the tenant: «Так» links, «Ні» drops (or unlinks, for a recheck), a day of
 * silence drops a new request and tells Ivan, and an object with no owner asks nobody.
 */
class TenantConfirmationTest extends TestCase
{
    private const IVAN_CHAT = 999;

    /** @var array<int, string[]> chat id → texts */
    private array $sent = [];
    private array $owners = [];
    private ?TenantRequest $stored = null;
    private array $expiredNew = [];
    private array $unansweredRecheck = [];
    private int $unlinks = 0;
    /** @var int[] people the owner was already asked about */
    private array $askedBefore = [];
    /** @var TelegramUser[] what findBy(role tenant) returns */
    private array $tenantsInBot = [];
    /** @var TenantRequest[] pending, never asked */
    private array $waiting = [];
    /** @var TenantRequest[] pending, asked */
    private array $awaiting = [];
    private Account $flat;

    protected function setUp(): void
    {
        $this->flat = $this->object(98, '210017');
    }

    private function object(int $id, string $number): Account
    {
        $account = (new Account())->setAccountNumber($number)->setHouseNumber('19')->setApartmentNumber('17');
        (new \ReflectionProperty(Account::class, 'id'))->setValue($account, $id);

        return $account;
    }

    private function person(int $id, ?string $role = null, ?Account $account = null): TelegramUser
    {
        $user = (new TelegramUser())->setTelegramId((string)(1000 + $id))->setChatId((string)$id)->setFirstName('P' . $id)->setPhoneNumber('380952113759')->setRole($role)->setAccount($account);
        (new \ReflectionProperty(TelegramUser::class, 'id'))->setValue($user, $id);

        return $user;
    }

    private function service(?PersonDocumentService $documents = null, string $hold = ''): TenantConfirmation
    {
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('persist')->willReturnCallback(function ($entity): void {
            if ($entity instanceof TenantRequest) {
                (new \ReflectionProperty(TenantRequest::class, 'id'))->setValue($entity, 5);
                $this->stored = $entity;
            }
        });

        $requests = $this->createMock(TenantRequestRepository::class);
        $requests->method('find')->willReturnCallback(fn () => $this->stored);
        $requests->method('neverAsked')->willReturnCallback(fn () => $this->waiting);
        $requests->method('pendingAsked')->willReturnCallback(fn () => $this->awaiting);
        $requests->method('askedBefore')->willReturnCallback(fn (array $kinds) => in_array(TenantRequest::KIND_NEW, $kinds, true) ? $this->expiredNew : $this->unansweredRecheck);
        $requests->method('pendingFor')->willReturnCallback(fn (TelegramUser $p) => $this->stored?->isPending() && $this->stored->getPerson() === $p ? $this->stored : null);
        $requests->method('wasRechecked')->willReturnCallback(fn (TelegramUser $p) => in_array($p->getId(), $this->askedBefore, true));

        $users = $this->createMock(TelegramUserRepository::class);
        $users->method('linkedTo')->willReturnCallback(fn () => $this->owners);
        $users->method('findBy')->willReturnCallback(fn () => $this->tenantsInBot);

        $accounts = $this->createMock(AccountRepository::class);
        $accounts->method('findGroupSiblings')->willReturnCallback(fn (Account $a) => [$a]);

        $unlink = $this->createMock(ResidentUnlink::class);
        $unlink->method('unlink')->willReturnCallback(function ($bot, TelegramUser $p): bool {
            ++$this->unlinks;
            $p->setAccount(null);

            return false;
        });

        $invites = $this->createMock(ResidentChatInvites::class);
        $invites->method('personalLink')->willReturn('https://t.me/+invite');

        return new TenantConfirmation($em, $requests, $users, $accounts, $this->createMock(AdminActionJournal::class), new AdminTelegramChats('main_admin:' . self::IVAN_CHAT), $unlink, $invites, null, $documents, $hold);
    }

    private function bot(): Nutgram
    {
        $bot = $this->createMock(Nutgram::class);
        $names = array_map(static fn (\ReflectionParameter $p) => $p->getName(), (new \ReflectionMethod(Nutgram::class, 'sendMessage'))->getParameters());
        $bot->method('sendMessage')->willReturnCallback(function (...$values) use ($names) {
            $args = array_combine(array_slice($names, 0, count($values)), $values);
            $this->sent[(int)$args['chat_id']][] = (string)$args['text'];

            return null;
        });

        return $bot;
    }

    public function testTheOwnersAreAskedAndThePersonStaysUnlinked(): void
    {
        $owner = $this->person(1, TelegramUser::ROLE_OWNER, $this->flat);
        $this->owners = [$owner];
        $tenant = $this->person(2);

        $this->assertSame(TenantConfirmation::PROPOSED, $this->service()->propose($this->bot(), $tenant, $this->flat, 'main_admin'));
        $this->assertNull($tenant->getAccount());
        $this->assertStringContainsString('вказав(ла), що орендує ваш обʼєкт', $this->sent[1][0]);
        $this->assertStringContainsString('+380 ** *** 37 59', $this->sent[1][0]);
        $this->assertStringContainsString('⏳', $this->sent[2][0]);
    }

    public function testYesLinksThemAsATenantWithAChatLink(): void
    {
        $owner = $this->person(1, TelegramUser::ROLE_OWNER, $this->flat);
        $this->owners = [$owner];
        $tenant = $this->person(2);
        $service = $this->service();
        $service->propose($this->bot(), $tenant, $this->flat, 'main_admin');

        $service->decide($this->bot(), 5, $owner, true);

        $this->assertSame($this->flat, $tenant->getAccount());
        $this->assertSame(TelegramUser::ROLE_TENANT, $tenant->getRole());
        $this->assertSame(TenantRequest::CONFIRMED, $this->stored->getStatus());
        $this->assertStringContainsString('https://t.me/+invite', end($this->sent[2]));
    }

    public function testNoLeavesThemUnlinkedAndTellsThem(): void
    {
        $owner = $this->person(1, TelegramUser::ROLE_OWNER, $this->flat);
        $this->owners = [$owner];
        $tenant = $this->person(2);
        $service = $this->service();
        $service->propose($this->bot(), $tenant, $this->flat, 'main_admin');

        $service->decide($this->bot(), 5, $owner, false);

        $this->assertNull($tenant->getAccount());
        $this->assertSame(TenantRequest::REJECTED, $this->stored->getStatus());
        $this->assertStringContainsString('не підтвердив', end($this->sent[2]));
    }

    public function testSomebodyWhoIsNotAnOwnerCannotDecide(): void
    {
        $this->owners = [$this->person(1, TelegramUser::ROLE_OWNER, $this->flat)];
        $tenant = $this->person(2);
        $service = $this->service();
        $service->propose($this->bot(), $tenant, $this->flat, 'main_admin');

        $answer = $service->decide($this->bot(), 5, $this->person(3, TelegramUser::ROLE_FAMILY, $this->flat), true);

        $this->assertStringContainsString('лише власник', $answer);
        $this->assertTrue($this->stored->isPending());
        $this->assertNull($tenant->getAccount());
    }

    public function testNoOwnerInTheBotAsksNobodyAndTellsIvan(): void
    {
        $this->owners = [];
        $tenant = $this->person(2);

        $this->assertSame(TenantConfirmation::NO_OWNER, $this->service()->propose($this->bot(), $tenant, $this->flat, 'main_admin'));
        $this->assertTrue($this->stored->isPending());
        $this->assertNull($this->stored->getAskedAt());
        $this->assertArrayHasKey(self::IVAN_CHAT, $this->sent);
        $this->assertArrayNotHasKey(2, $this->sent);
    }

    public function testADayOfSilenceDropsTheRequestAndTellsThePersonAndIvan(): void
    {
        $tenant = $this->person(2);
        $request = (new TenantRequest($tenant, $this->flat, TenantRequest::KIND_NEW, 'main_admin'))->markAsked();
        $this->expiredNew = [$request];

        $this->assertSame(['expired' => 1, 'unanswered' => 0, 'held' => 0, 'unlinked' => 0, 'asked' => 0], $this->service()->expire($this->bot()));
        $this->assertSame(TenantRequest::EXPIRED, $request->getStatus());
        $this->assertStringContainsString('запит знято', $this->sent[2][0]);
        $this->assertStringNotContainsString('доби', $this->sent[2][0]);
        $this->assertArrayHasKey(self::IVAN_CHAT, $this->sent);
    }

    public function testARecheckNoUnlinksTheTenant(): void
    {
        $owner = $this->person(1, TelegramUser::ROLE_OWNER, $this->flat);
        $this->owners = [$owner];
        $tenant = $this->person(2, TelegramUser::ROLE_TENANT, $this->flat);
        $service = $this->service();
        $service->recheck($this->bot(), $tenant, 'main_admin');

        $service->decide($this->bot(), 5, $owner, false);

        $this->assertSame(1, $this->unlinks);
        $this->assertNull($tenant->getAccount());
    }

    public function testARecheckYesKeepsThemAndTellsThemNothing(): void
    {
        $owner = $this->person(1, TelegramUser::ROLE_OWNER, $this->flat);
        $this->owners = [$owner];
        $tenant = $this->person(2, TelegramUser::ROLE_TENANT, $this->flat);
        $service = $this->service();
        $service->recheck($this->bot(), $tenant, 'main_admin');

        $service->decide($this->bot(), 5, $owner, true);

        $this->assertSame(TenantRequest::CONFIRMED, $this->stored->getStatus());
        $this->assertSame($this->flat, $tenant->getAccount());
        $this->assertArrayNotHasKey(2, $this->sent);
    }

    public function testARecheckNobodyAnsweredKeepsTheTenantAndListsThemForIvan(): void
    {
        $tenant = $this->person(2, TelegramUser::ROLE_TENANT, $this->flat);
        $request = (new TenantRequest($tenant, $this->flat, TenantRequest::KIND_RECHECK, 'main_admin'))->markAsked();
        $this->unansweredRecheck = [$request];

        $this->assertSame(['expired' => 0, 'unanswered' => 1, 'held' => 0, 'unlinked' => 0, 'asked' => 0], $this->service()->expire($this->bot()));
        $this->assertTrue($request->isPending());
        $this->assertNotNull($request->getReportedAt());
        $this->assertSame($this->flat, $tenant->getAccount());
        $this->assertStringContainsString('не відповіли', $this->sent[self::IVAN_CHAT][0]);
    }

    public function testARecheckOfAnObjectWithoutAnOwnerIsSkipped(): void
    {
        $this->owners = [];

        $this->assertSame(TenantConfirmation::NO_OWNER, $this->service()->recheck($this->bot(), $this->person(2, TelegramUser::ROLE_TENANT, $this->flat), 'main_admin'));
        $this->assertNull($this->stored);
    }

    public function testAFamilyMemberIsProposedWithTheFamilyQuestion(): void
    {
        $owner = $this->person(1, TelegramUser::ROLE_OWNER, $this->flat);
        $this->owners = [$owner];
        $member = $this->person(2)->setUsername('olena');

        $this->assertSame(TenantConfirmation::PROPOSED, $this->service()->propose($this->bot(), $member, $this->flat, 'main_admin', TelegramUser::ROLE_FAMILY));
        $this->assertSame(TenantRequest::KIND_FAMILY, $this->stored->getKind());
        $this->assertNull($member->getAccount());
        $this->assertStringContainsString('просить додати його/її як члена вашої родини', $this->sent[1][0]);
        $this->assertStringContainsString('@olena', $this->sent[1][0]);
        $this->assertStringContainsString('член його родини', $this->sent[2][0]);
    }

    public function testFamilyYesLinksThemAsFamilyWithAChatLink(): void
    {
        $owner = $this->person(1, TelegramUser::ROLE_OWNER, $this->flat);
        $this->owners = [$owner];
        $member = $this->person(2);
        $service = $this->service();
        $service->propose($this->bot(), $member, $this->flat, 'main_admin', TelegramUser::ROLE_FAMILY);

        $answer = $service->decide($this->bot(), 5, $owner, true);

        $this->assertSame($this->flat, $member->getAccount());
        $this->assertSame(TelegramUser::ROLE_FAMILY, $member->getRole());
        $this->assertStringContainsString('члена родини', $answer);
        $this->assertStringContainsString('як члена родини', end($this->sent[2]));
        $this->assertStringContainsString('https://t.me/+invite', end($this->sent[2]));
    }

    public function testFamilyNoLeavesThemUnlinkedAndPointsToIvan(): void
    {
        $owner = $this->person(1, TelegramUser::ROLE_OWNER, $this->flat);
        $this->owners = [$owner];
        $member = $this->person(2);
        $service = $this->service();
        $service->propose($this->bot(), $member, $this->flat, 'main_admin', TelegramUser::ROLE_FAMILY);

        $service->decide($this->bot(), 5, $owner, false);

        $this->assertNull($member->getAccount());
        $this->assertSame(TenantRequest::REJECTED, $this->stored->getStatus());
        $this->assertStringContainsString('не підтвердив вас як члена родини', end($this->sent[2]));
        $this->assertStringContainsString('shubaivan', end($this->sent[2]));
    }

    public function testAFamilyRequestExpiresLikeATenantOne(): void
    {
        $member = $this->person(2);
        $request = (new TenantRequest($member, $this->flat, TenantRequest::KIND_FAMILY, 'main_admin'))->markAsked();
        $this->expiredNew = [$request];

        $this->assertSame(['expired' => 1, 'unanswered' => 0, 'held' => 0, 'unlinked' => 0, 'asked' => 0], $this->service()->expire($this->bot()));
        $this->assertSame(TenantRequest::EXPIRED, $request->getStatus());
        $this->assertStringContainsString('як члена родини', $this->sent[2][0]);
        $this->assertStringContainsString('члена родини знято', $this->sent[self::IVAN_CHAT][0]);
    }

    public function testALinkedFamilyMemberCanBeRecheckedAndNoUnlinksThem(): void
    {
        $owner = $this->person(1, TelegramUser::ROLE_OWNER, $this->flat);
        $this->owners = [$owner];
        $member = $this->person(2, TelegramUser::ROLE_FAMILY, $this->flat);
        $service = $this->service();

        $this->assertSame(TenantConfirmation::PROPOSED, $service->recheck($this->bot(), $member, 'main_admin'));
        $this->assertSame(TenantRequest::KIND_FAMILY_RECHECK, $this->stored->getKind());
        $this->assertStringContainsString('член вашої родини', $this->sent[1][0]);
        $this->assertArrayNotHasKey(2, $this->sent);

        $service->decide($this->bot(), 5, $owner, false);

        $this->assertSame(1, $this->unlinks);
        $this->assertNull($member->getAccount());
    }

    public function testNobodyIsAskedAboutTwice(): void
    {
        $owner = $this->person(1, TelegramUser::ROLE_OWNER, $this->flat);
        $this->owners = [$owner];
        $member = $this->person(2, TelegramUser::ROLE_FAMILY, $this->flat);
        $service = $this->service();
        $service->recheck($this->bot(), $member, 'main_admin');
        $first = $this->stored;

        $this->assertSame(TenantConfirmation::ALREADY_PENDING, $service->recheck($this->bot(), $member, 'main_admin'));

        $this->askedBefore = [3];
        $this->assertSame(TenantConfirmation::ALREADY_ASKED, $service->recheck($this->bot(), $this->person(3, TelegramUser::ROLE_TENANT, $this->flat), 'main_admin'));
        $this->assertSame(TenantConfirmation::WRONG_ROLE, $service->recheck($this->bot(), $this->person(4, TelegramUser::ROLE_OWNER, $this->flat), 'main_admin'));
        $this->assertSame(TenantConfirmation::NOT_LINKED, $service->recheck($this->bot(), $this->person(6, TelegramUser::ROLE_FAMILY), 'main_admin'));
        $this->assertSame($first, $this->stored);
        $this->assertCount(1, $this->sent[1]);
    }

    public function testADeclinedNewRequestDeletesTheirDocuments(): void
    {
        $owner = $this->person(1, TelegramUser::ROLE_OWNER, $this->flat);
        $this->owners = [$owner];
        $member = $this->person(2);
        $documents = $this->createMock(PersonDocumentService::class);
        $documents->expects($this->once())->method('purgeFor')->with($member);
        $service = $this->service($documents);
        $service->propose($this->bot(), $member, $this->flat, 'main_admin', TelegramUser::ROLE_FAMILY);

        $service->decide($this->bot(), 5, $owner, false);
    }

    public function testAnExpiredRequestDeletesTheirDocuments(): void
    {
        $tenant = $this->person(2);
        $this->expiredNew = [(new TenantRequest($tenant, $this->flat, TenantRequest::KIND_NEW, 'main_admin'))->markAsked()];
        $documents = $this->createMock(PersonDocumentService::class);
        $documents->expects($this->once())->method('purgeFor')->with($tenant);

        $this->service($documents)->expire($this->bot());
    }

    public function testAConfirmedRequestKeepsTheirDocuments(): void
    {
        $owner = $this->person(1, TelegramUser::ROLE_OWNER, $this->flat);
        $this->owners = [$owner];
        $documents = $this->createMock(PersonDocumentService::class);
        $documents->expects($this->never())->method('purgeFor');
        $service = $this->service($documents);
        $service->propose($this->bot(), $this->person(2), $this->flat, 'main_admin');

        $service->decide($this->bot(), 5, $owner, true);
    }

    public function testNothingExpiresBeforeTheHolidayDate(): void
    {
        $member = $this->person(2);
        $request = (new TenantRequest($member, $this->flat, TenantRequest::KIND_FAMILY, 'main_admin'))->markAsked();
        $this->expiredNew = [$request];
        $documents = $this->createMock(PersonDocumentService::class);
        $documents->expects($this->never())->method('purgeFor');
        $now = new \DateTime('2027-01-20 23:59', new \DateTimeZone('Europe/Kyiv'));

        $this->assertSame(['expired' => 0, 'unanswered' => 0, 'held' => 1, 'unlinked' => 0, 'asked' => 0], $this->service($documents, '2027-01-21 00:00')->expire($this->bot(), $now));
        $this->assertTrue($request->isPending());
        $this->assertSame([], $this->sent);
    }

    public function testFromTheHolidayDateTheUnansweredExpire(): void
    {
        $request = (new TenantRequest($this->person(2), $this->flat, TenantRequest::KIND_NEW, 'main_admin'))->markAsked();
        $this->expiredNew = [$request];
        $now = new \DateTime('2027-01-21 00:17', new \DateTimeZone('Europe/Kyiv'));

        $this->assertSame(1, $this->service(null, '2027-01-21 00:00')->expire($this->bot(), $now)['expired']);
        $this->assertSame(TenantRequest::EXPIRED, $request->getStatus());
    }

    public function testADryRunChangesAndSendsNothing(): void
    {
        $request = (new TenantRequest($this->person(2), $this->flat, TenantRequest::KIND_NEW, 'main_admin'))->markAsked();
        $this->expiredNew = [$request];

        $this->assertSame(1, $this->service()->expire($this->bot(), null, true)['expired']);
        $this->assertTrue($request->isPending());
        $this->assertSame([], $this->sent);
    }

    public function testWhileTheHoldLastsThePersonIsToldTheDeadlineNotADay(): void
    {
        $this->owners = [$this->person(1, TelegramUser::ROLE_OWNER, $this->flat)];
        $service = $this->service(null, '2099-01-21 00:00');
        $service->propose($this->bot(), $this->person(2), $this->flat, 'main_admin');

        $this->assertStringContainsString('до 20 січня 2099 включно', $this->sent[2][0]);
        $this->assertStringNotContainsString('доби', $this->sent[2][0]);
        $this->assertSame('20 січня 2027', $this->service(null, '2027-01-21 00:00')->holdUntilLabel(new \DateTime('2026-12-24')));
        $this->assertNull($this->service(null, '2027-01-21 00:00')->holdUntilLabel(new \DateTime('2027-01-22')));
    }

    public function testAnEarlyLinkedPersonIsConfirmedInPlace(): void
    {
        $owner = $this->person(1, TelegramUser::ROLE_OWNER, $this->flat);
        $this->owners = [$owner];
        $tenant = $this->person(2);
        $service = $this->service();
        $service->propose($this->bot(), $tenant, $this->flat, 'main_admin');
        $tenant->setAccount($this->flat)->setRole(TelegramUser::ROLE_TENANT);

        $answer = $service->decide($this->bot(), 5, $owner, true);

        $this->assertStringContainsString('орендаря підтверджено', $answer);
        $this->assertSame(TenantRequest::CONFIRMED, $this->stored->getStatus());
        $this->assertSame($this->flat, $tenant->getAccount());
        $this->assertSame(TelegramUser::ROLE_TENANT, $tenant->getRole());
        $this->assertStringContainsString('Власник підтвердив', end($this->sent[2]));
        $this->assertStringNotContainsString('приєднатися', end($this->sent[2]));
    }

    public function testAnEarlyLinkedPersonIsUnlinkedOnNo(): void
    {
        $owner = $this->person(1, TelegramUser::ROLE_OWNER, $this->flat);
        $this->owners = [$owner];
        $member = $this->person(2);
        $service = $this->service();
        $service->propose($this->bot(), $member, $this->flat, 'main_admin', TelegramUser::ROLE_FAMILY);
        $member->setAccount($this->flat)->setRole(TelegramUser::ROLE_FAMILY);

        $service->decide($this->bot(), 5, $owner, false);

        $this->assertSame(1, $this->unlinks);
        $this->assertNull($member->getAccount());
        $this->assertStringContainsString('тому вас відвʼязано', end($this->sent[2]));
    }

    public function testSomebodyLinkedElsewhereIsNeitherLinkedNorUnlinked(): void
    {
        $owner = $this->person(1, TelegramUser::ROLE_OWNER, $this->flat);
        $this->owners = [$owner];
        $tenant = $this->person(2);
        $service = $this->service();
        $service->propose($this->bot(), $tenant, $this->flat, 'main_admin');
        $other = $this->object(99, '210018');
        $tenant->setAccount($other);

        $this->assertStringContainsString('іншого обʼєкта', $service->decide($this->bot(), 5, $owner, true));
        $service->decide($this->bot(), 5, $owner, false);

        $this->assertSame(0, $this->unlinks);
        $this->assertSame($other, $tenant->getAccount());
    }

    public function testAnEarlyLinkedPersonIsUnlinkedWhenTheRequestExpiresAfterTheHold(): void
    {
        $tenant = $this->person(2, TelegramUser::ROLE_TENANT, $this->flat);
        $request = (new TenantRequest($tenant, $this->flat, TenantRequest::KIND_NEW, 'main_admin'))->markAsked();
        $this->expiredNew = [$request];

        $this->service(null, '2027-01-21 00:00')->expire($this->bot(), new \DateTime('2027-01-21 00:17', new \DateTimeZone('Europe/Kyiv')));

        $this->assertSame(TenantRequest::EXPIRED, $request->getStatus());
        $this->assertSame(1, $this->unlinks);
        $this->assertNull($tenant->getAccount());
        $this->assertStringContainsString('відвʼязано', $this->sent[self::IVAN_CHAT][0]);
    }

    public function testAnEarlyLinkedPersonKeepsTheRightsDuringTheHold(): void
    {
        $tenant = $this->person(2, TelegramUser::ROLE_TENANT, $this->flat);
        $request = (new TenantRequest($tenant, $this->flat, TenantRequest::KIND_NEW, 'main_admin'))->markAsked();
        $this->expiredNew = [$request];

        $this->service(null, '2027-01-21 00:00')->expire($this->bot(), new \DateTime('2027-01-10 12:17', new \DateTimeZone('Europe/Kyiv')));

        $this->assertTrue($request->isPending());
        $this->assertSame($this->flat, $tenant->getAccount());
        $this->assertSame(0, $this->unlinks);
    }

    public function testUnansweredRechecksAreUnlinkedOnceTheHoldIsOver(): void
    {
        $tenant = $this->person(2, TelegramUser::ROLE_TENANT, $this->flat);
        $request = (new TenantRequest($tenant, $this->flat, TenantRequest::KIND_RECHECK, 'main_admin'))->markAsked()->markReported();
        $this->unansweredRecheck = [$request];

        $result = $this->service(null, '2027-01-21 00:00')->expire($this->bot(), new \DateTime('2027-01-21 00:17', new \DateTimeZone('Europe/Kyiv')));

        $this->assertSame(1, $result['unlinked']);
        $this->assertSame(0, $result['unanswered']);
        $this->assertSame(TenantRequest::EXPIRED, $request->getStatus());
        $this->assertNull($tenant->getAccount());
        $this->assertStringContainsString('їх відвʼязано', $this->sent[self::IVAN_CHAT][0]);
    }

    public function testBeforeTheHoldDateRechecksAreOnlyListed(): void
    {
        $tenant = $this->person(2, TelegramUser::ROLE_TENANT, $this->flat);
        $request = (new TenantRequest($tenant, $this->flat, TenantRequest::KIND_RECHECK, 'main_admin'))->markAsked();
        $this->unansweredRecheck = [$request];

        $result = $this->service(null, '2027-01-21 00:00')->expire($this->bot(), new \DateTime('2027-01-20 23:17', new \DateTimeZone('Europe/Kyiv')));

        $this->assertSame(['expired' => 0, 'unanswered' => 1, 'held' => 0, 'unlinked' => 0, 'asked' => 0], $result);
        $this->assertSame($this->flat, $tenant->getAccount());
        $this->assertTrue($request->isPending());
    }

    public function testADryRunAfterTheHoldUnlinksNobody(): void
    {
        $tenant = $this->person(2, TelegramUser::ROLE_TENANT, $this->flat);
        $this->unansweredRecheck = [(new TenantRequest($tenant, $this->flat, TenantRequest::KIND_RECHECK, 'main_admin'))->markAsked()];

        $result = $this->service(null, '2027-01-21 00:00')->expire($this->bot(), new \DateTime('2027-01-21 00:17', new \DateTimeZone('Europe/Kyiv')), true);

        $this->assertSame(1, $result['unlinked']);
        $this->assertSame($this->flat, $tenant->getAccount());
        $this->assertSame([], $this->sent);
    }

    public function testTenantsWithNoOwnerInTheBotAreListedNotTouchedInTheFirstHour(): void
    {
        $tenant = $this->person(2, TelegramUser::ROLE_TENANT, $this->flat);
        $this->tenantsInBot = [$tenant];
        $this->owners = [];

        $this->service(null, '2027-01-21 00:00')->expire($this->bot(), new \DateTime('2027-01-21 00:17', new \DateTimeZone('Europe/Kyiv')));

        $this->assertSame($this->flat, $tenant->getAccount());
        $this->assertSame(0, $this->unlinks);
        $this->assertStringContainsString('лишаються привʼязаними', $this->sent[self::IVAN_CHAT][0]);

        $this->sent = [];
        $this->service(null, '2027-01-21 00:00')->expire($this->bot(), new \DateTime('2027-01-21 01:17', new \DateTimeZone('Europe/Kyiv')));
        $this->assertSame([], $this->sent);
    }

    public function testAWaitingRequestIsSentOnceTheObjectHasAnOwner(): void
    {
        $owner = $this->person(1, TelegramUser::ROLE_OWNER, $this->flat);
        $tenant = $this->person(2, TelegramUser::ROLE_TENANT, $this->flat);
        $request = new TenantRequest($tenant, $this->flat, TenantRequest::KIND_NEW, 'main_admin');
        (new \ReflectionProperty(TenantRequest::class, 'id'))->setValue($request, 5);
        $this->waiting = [$request];
        $this->owners = [$owner];

        $result = $this->service(null, '2027-01-21 00:00')->expire($this->bot(), new \DateTime('2026-12-25 10:17', new \DateTimeZone('Europe/Kyiv')));

        $this->assertSame(1, $result['asked']);
        $this->assertNotNull($request->getAskedAt());
        $this->assertStringContainsString('Підтвердіть орендаря', $this->sent[1][0]);
        $this->assertTrue($request->isPending());
    }

    public function testAWaitingRequestIsNotSentAtNightOrWithoutAnOwnerOrInADryRun(): void
    {
        $tenant = $this->person(2, TelegramUser::ROLE_TENANT, $this->flat);
        $request = new TenantRequest($tenant, $this->flat, TenantRequest::KIND_FAMILY, 'main_admin');
        $this->waiting = [$request];

        $this->owners = [];
        $this->assertSame(0, $this->service()->expire($this->bot(), new \DateTime('2026-12-25 10:17', new \DateTimeZone('Europe/Kyiv')))['asked']);

        $this->owners = [$this->person(1, TelegramUser::ROLE_OWNER, $this->flat)];
        $this->assertSame(0, $this->service()->expire($this->bot(), new \DateTime('2026-12-25 03:17', new \DateTimeZone('Europe/Kyiv')))['asked']);
        $this->assertSame(1, $this->service()->expire($this->bot(), new \DateTime('2026-12-25 10:17', new \DateTimeZone('Europe/Kyiv')), true)['asked']);

        $this->assertNull($request->getAskedAt());
        $this->assertSame([], $this->sent);
    }

    public function testTheHoldDateListIncludesEarlyLinkedPeopleWaitingForAnOwner(): void
    {
        $tenant = $this->person(2, TelegramUser::ROLE_TENANT, $this->flat);
        $this->waiting = [new TenantRequest($tenant, $this->flat, TenantRequest::KIND_NEW, 'main_admin')];
        $this->owners = [];

        $this->service(null, '2027-01-21 00:00')->expire($this->bot(), new \DateTime('2027-01-21 00:17', new \DateTimeZone('Europe/Kyiv')));

        $this->assertStringContainsString('запит чекає власника', $this->sent[self::IVAN_CHAT][0]);
        $this->assertSame($this->flat, $tenant->getAccount());
        $this->assertSame(0, $this->unlinks);
    }

    public function testAnOwnedFamilyMemberIsNeverUnlinkedForSilenceEvenAfterTheHold(): void
    {
        $this->owners = [$this->person(1, TelegramUser::ROLE_OWNER, $this->flat)];
        $member = $this->person(2, TelegramUser::ROLE_FAMILY, $this->flat);
        $early = (new TenantRequest($member, $this->flat, TenantRequest::KIND_FAMILY, 'main_admin'))->markAsked();
        $other = $this->person(3, TelegramUser::ROLE_FAMILY, $this->flat);
        $recheck = (new TenantRequest($other, $this->flat, TenantRequest::KIND_FAMILY_RECHECK, 'main_admin'))->markAsked()->markReported();
        $this->expiredNew = [$early];
        $this->unansweredRecheck = [$recheck];

        $result = $this->service(null, '2027-01-21 00:00')->expire($this->bot(), new \DateTime('2027-02-01 12:17', new \DateTimeZone('Europe/Kyiv')));

        $this->assertSame(['expired' => 0, 'unanswered' => 0, 'held' => 0, 'unlinked' => 0, 'asked' => 0], $result);
        $this->assertTrue($early->isPending());
        $this->assertTrue($recheck->isPending());
        $this->assertSame($this->flat, $member->getAccount());
        $this->assertSame($this->flat, $other->getAccount());
        $this->assertSame(0, $this->unlinks);
        $this->assertSame([], $this->sent);
    }

    public function testAnOwnedTenantStillLosesTheLinkAfterTheHold(): void
    {
        $this->owners = [$this->person(1, TelegramUser::ROLE_OWNER, $this->flat)];
        $tenant = $this->person(2, TelegramUser::ROLE_TENANT, $this->flat);
        $request = (new TenantRequest($tenant, $this->flat, TenantRequest::KIND_RECHECK, 'main_admin'))->markAsked()->markReported();
        $this->unansweredRecheck = [$request];

        $result = $this->service(null, '2027-01-21 00:00')->expire($this->bot(), new \DateTime('2027-01-21 00:17', new \DateTimeZone('Europe/Kyiv')));

        $this->assertSame(1, $result['unlinked']);
        $this->assertNull($tenant->getAccount());
    }

    public function testAFamilyMemberIsNotToldADeadline(): void
    {
        $this->owners = [$this->person(1, TelegramUser::ROLE_OWNER, $this->flat)];

        $this->service(null, '2099-01-21 00:00')->propose($this->bot(), $this->person(2), $this->flat, 'main_admin', TelegramUser::ROLE_FAMILY);

        $this->assertStringNotContainsString('включно', $this->sent[2][0]);
    }

    public function testTheOwnersReplyInADmConfirmsARecheckAndSendsNothing(): void
    {
        $owner = $this->person(1, TelegramUser::ROLE_OWNER, $this->flat);
        $this->owners = [$owner];
        $member = $this->person(2, TelegramUser::ROLE_FAMILY, $this->flat);
        $this->stored = (new TenantRequest($member, $this->flat, TenantRequest::KIND_FAMILY_RECHECK, 'main_admin'))->markAsked();
        $service = $this->service();

        $this->assertStringStartsWith('[dry run]', $service->confirmByOwnerReply(5, '«Так»', 'main_admin', true));
        $this->assertTrue($this->stored->isPending());

        $done = $service->confirmByOwnerReply(5, '«Так»', 'main_admin');

        $this->assertStringContainsString('підтверджено', $done);
        $this->assertSame(TenantRequest::CONFIRMED, $this->stored->getStatus());
        $this->assertSame($owner, $this->stored->getDecidedBy());
        $this->assertSame($this->flat, $member->getAccount());
        $this->assertSame([], $this->sent);
        $this->assertStringContainsString('уже вирішено', $service->confirmByOwnerReply(5, '«Так»', 'main_admin'));
    }

    public function testTheOwnersReplyInADmLinksANewFamilyMember(): void
    {
        $this->owners = [$this->person(1, TelegramUser::ROLE_OWNER, $this->flat)];
        $member = $this->person(2);
        $this->stored = (new TenantRequest($member, $this->flat, TenantRequest::KIND_FAMILY, 'main_admin'))->markAsked();

        $this->service()->confirmByOwnerReply(5, '«Так»', 'main_admin');

        $this->assertSame($this->flat, $member->getAccount());
        $this->assertSame(TelegramUser::ROLE_FAMILY, $member->getRole());
        $this->assertSame([], $this->sent);
    }

    public function testAnOwnerSeesOnlyTheRequestsPutToHim(): void
    {
        $owner = $this->person(1, TelegramUser::ROLE_OWNER, $this->flat);
        $this->owners = [$owner];
        $mine = (new TenantRequest($this->person(2), $this->flat, TenantRequest::KIND_FAMILY, 'main_admin'))->markAsked();
        $this->awaiting = [$mine];
        $service = $this->service();

        $this->assertSame([$mine], $service->awaitingOwner($owner));
        $this->assertSame([], $service->awaitingOwner($this->person(3, TelegramUser::ROLE_OWNER, $this->object(99, '210018'))));
        $this->assertSame([], $service->awaitingOwner($this->person(4, TelegramUser::ROLE_FAMILY, $this->flat)));
        $this->assertSame([], $this->sent);
    }
}
