<?php

namespace App\Tests\Telegram;

use App\Service\DeepLink;
use App\Telegram\CarPlate\Command\CarPlateCommand;
use App\Service\TelegramUserService;
use App\Telegram\Complaint\Command\ComplaintMenuCommand;
use App\Telegram\Debt\Command\DebtBoardCommand;
use App\Telegram\Info\Command\InfoCommand;
use App\Telegram\Voting\Command\VotingMenuCommand;
use App\Telegram\Guard\Command\GuardQrCommand;
use App\Telegram\Guard\Command\GuardScanCommand;
use App\Telegram\GuestPass\Command\GuestPassCommand;
use App\Telegram\Extract\Command\ExtractCommand;
use App\Telegram\Photo\Command\PavilionPhotoUpload;
use App\Telegram\GuestPass\Command\GuestPassScanCommand;
use App\Telegram\Rental\Command\RentalMenuCommand;
use App\Telegram\ServiceOffer\Command\ServiceMenuCommand;
use App\Telegram\Start\Command\StartPayloadCommand;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Testing\FakeNutgram;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Where each deep link ends up.
 *
 * `start {payload}` used to be wired straight to the guard's QR handler, because the QR was
 * the only deep link there was. Every board now posts one, so the payload goes through a
 * router — and a router is a thing that can silently send a scanned QR to the wrong place,
 * or nowhere.
 *
 * `GuardWiringTest` only asserts that `onCommand('start {payload}'` appears in the config,
 * which stayed true through that change and would stay true through a broken router. This
 * pins what actually has to hold: which handler each prefix reaches, and that every prefix
 * the links are *built* from is one the router *reads*.
 */
class StartPayloadRoutingTest extends KernelTestCase
{
    private function command(
        ?GuardScanCommand $guard = null,
        ?GuestPassScanCommand $passes = null,
        ?ServiceMenuCommand $services = null,
        ?RentalMenuCommand $rentals = null,
        ?ComplaintMenuCommand $complaints = null,
        ?DebtBoardCommand $debts = null,
        ?VotingMenuCommand $votes = null,
        ?InfoCommand $info = null,
        ?CarPlateCommand $cars = null,
        ?GuardQrCommand $ownQr = null,
        ?GuestPassCommand $passMenu = null,
        ?DeepLink $links = null,
        ?ExtractCommand $extract = null,
        ?PavilionPhotoUpload $pavilionPhoto = null,
    ): StartPayloadCommand {
        return new StartPayloadCommand(
            $guard ?? $this->createMock(GuardScanCommand::class),
            $passes ?? $this->createMock(GuestPassScanCommand::class),
            $services ?? $this->createMock(ServiceMenuCommand::class),
            $rentals ?? $this->createMock(RentalMenuCommand::class),
            $complaints ?? $this->createMock(ComplaintMenuCommand::class),
            $debts ?? $this->createMock(DebtBoardCommand::class),
            $votes ?? $this->createMock(VotingMenuCommand::class),
            $info ?? $this->createMock(InfoCommand::class),
            $cars ?? $this->createMock(CarPlateCommand::class),
            $links ?? $this->createMock(DeepLink::class),
            $this->createMock(TelegramUserService::class),
            $ownQr ?? $this->createMock(GuardQrCommand::class),
            $passMenu ?? $this->createMock(GuestPassCommand::class),
            $extract ?? $this->createMock(ExtractCommand::class),
            $pavilionPhoto ?? $this->createMock(PavilionPhotoUpload::class),
        );
    }

    /**
     * A builder's pass is the second signed payload, and it must not fall into the guard's
     * branch — «цей QR-код зчитує охорона» to a бригадир at the gate is the failure this
     * router exists to prevent.
     */
    public function testAGuestPassReachesItsOwnScanner(): void
    {
        $passes = $this->createMock(GuestPassScanCommand::class);
        $passes->expects($this->once())->method('__invoke')
            ->with($this->anything(), 'p-12-abcdef012345');

        $this->command(passes: $passes)($this->bot(), 'p-12-abcdef012345');
    }

    /**
     * A chat post can point at one topic of the instructions, not at the menu of fifteen.
     *
     * «Читайте в боті» under an announcement is the dead end «↗️ Відкрити в боті» was
     * introduced to remove everywhere else.
     */
    public function testAnInfoLinkOpensThatTopic(): void
    {
        $info = $this->createMock(InfoCommand::class);
        $info->expects($this->once())->method('openFromDeepLink')
            ->with($this->anything(), InfoCommand::LINKABLE['qr']);

        $this->command(info: $info)($this->bot(), 'i-' . InfoCommand::LINKABLE['qr']);
    }

    public function testTheGuardsQrStillReachesTheScanner(): void
    {
        $guard = $this->createMock(GuardScanCommand::class);
        $guard->expects($this->once())->method('__invoke')
            ->with($this->anything(), 'g-7-abcdef012345');

        $this->command(guard: $guard)($this->bot(), 'g-7-abcdef012345');
    }

    public function testAServiceLinkOpensThatOffersCard(): void
    {
        $services = $this->createMock(ServiceMenuCommand::class);
        $services->expects($this->once())->method('openFromDeepLink')->with($this->anything(), 42);

        $this->command(services: $services)($this->bot(), 's-42');
    }

    public function testARentalLinkOpensThatListingsCard(): void
    {
        $rentals = $this->createMock(RentalMenuCommand::class);
        $rentals->expects($this->once())->method('openFromDeepLink')->with($this->anything(), 7);

        $this->command(rentals: $rentals)($this->bot(), 'r-7');
    }

    public function testAComplaintLinkOpensThatComplaintsCard(): void
    {
        $complaints = $this->createMock(ComplaintMenuCommand::class);
        $complaints->expects($this->once())->method('openFromDeepLink')->with($this->anything(), 11);

        $this->command(complaints: $complaints)($this->bot(), 'c-11');
    }

    public function testADebtLinkOpensTheBoard(): void
    {
        $debts = $this->createMock(DebtBoardCommand::class);
        $debts->expects($this->once())->method('openFromDeepLink')->with($this->anything(), 3);

        $this->command(debts: $debts)($this->bot(), 'd-3');
    }

    public function testAVoteLinkOpensTheVotingMenu(): void
    {
        $votes = $this->createMock(VotingMenuCommand::class);
        $votes->expects($this->once())->method('openFromDeepLink')->with($this->anything(), 5);

        $this->command(votes: $votes)($this->bot(), 'v-5');
    }

    /**
     * An unknown payload opens the main menu rather than erroring.
     *
     * A link may be forwarded months later from a post that has since been deleted, or
     * simply mistyped. Before the router, anything that was not a QR was answered «цей
     * QR-код зчитує охорона», which is a confusing thing to tell somebody who tapped an
     * advert.
     */
    public function testAnUnknownPayloadFallsThroughToTheMenu(): void
    {
        $guard = $this->createMock(GuardScanCommand::class);
        $guard->expects($this->never())->method('__invoke');

        $services = $this->createMock(ServiceMenuCommand::class);
        $services->expects($this->never())->method('openFromDeepLink');

        $this->command(guard: $guard, services: $services)($this->bot(), 'utm_source=flyer');
    }

    /** «🚗 Внести своє авто» under a chat post opens the reader's own list, whoever was announced. */
    public function testACarsLinkOpensTheReadersOwnList(): void
    {
        $cars = $this->createMock(CarPlateCommand::class);
        $cars->expects($this->once())->method('__invoke');

        $this->command(cars: $cars)($this->bot(), 'a-42');
    }

    /** The cars button is followed but not logged — it repeats under every household's post. */
    public function testACarsLinkIsNotRecordedAsAClick(): void
    {
        $this->assertContains(DeepLink::KIND_CARS, DeepLink::UNRECORDED);
    }

    /** A tap is recorded before the card renders — a slow render must not lose the click. */
    public function testTheClickIsRecordedWithTheKindAndTheId(): void
    {
        $links = $this->createMock(DeepLink::class);
        $links->expects($this->once())->method('record')
            ->with(DeepLink::KIND_RENTAL, 7, $this->anything());

        (new StartPayloadCommand(
            $this->createMock(GuardScanCommand::class),
            $this->createMock(GuestPassScanCommand::class),
            $this->createMock(ServiceMenuCommand::class),
            $this->createMock(RentalMenuCommand::class),
            $this->createMock(ComplaintMenuCommand::class),
            $this->createMock(DebtBoardCommand::class),
            $this->createMock(VotingMenuCommand::class),
            $this->createMock(InfoCommand::class),
            $this->createMock(CarPlateCommand::class),
            $links,
            $this->createMock(TelegramUserService::class),
            $this->createMock(GuardQrCommand::class),
            $this->createMock(GuestPassCommand::class),
        ))($this->bot(), 'r-7');
    }

    /**
     * The guard's scan is not recorded.
     *
     * It is a staff action on somebody else's booking, not a resident following an advert,
     * and this table is defensible precisely because of what it does not hold.
     */
    /** Neither is a builder's pass: both QR kinds are logged in QrScan, never here. */
    public function testAGuestPassScanIsNotRecordedAsAClick(): void
    {
        $links = $this->createMock(DeepLink::class);
        $links->expects($this->never())->method('record');

        (new StartPayloadCommand(
            $this->createMock(GuardScanCommand::class),
            $this->createMock(GuestPassScanCommand::class),
            $this->createMock(ServiceMenuCommand::class),
            $this->createMock(RentalMenuCommand::class),
            $this->createMock(ComplaintMenuCommand::class),
            $this->createMock(DebtBoardCommand::class),
            $this->createMock(VotingMenuCommand::class),
            $this->createMock(InfoCommand::class),
            $this->createMock(CarPlateCommand::class),
            $links,
            $this->createMock(TelegramUserService::class),
            $this->createMock(GuardQrCommand::class),
            $this->createMock(GuestPassCommand::class),
        ))($this->bot(), 'p-12-abcdef012345');
    }

    public function testTheGuardsScanIsNotRecordedAsAClick(): void
    {
        $links = $this->createMock(DeepLink::class);
        $links->expects($this->never())->method('record');

        (new StartPayloadCommand(
            $this->createMock(GuardScanCommand::class),
            $this->createMock(GuestPassScanCommand::class),
            $this->createMock(ServiceMenuCommand::class),
            $this->createMock(RentalMenuCommand::class),
            $this->createMock(ComplaintMenuCommand::class),
            $this->createMock(DebtBoardCommand::class),
            $this->createMock(VotingMenuCommand::class),
            $this->createMock(InfoCommand::class),
            $this->createMock(CarPlateCommand::class),
            $links,
            $this->createMock(TelegramUserService::class),
            $this->createMock(GuardQrCommand::class),
            $this->createMock(GuestPassCommand::class),
        ))($this->bot(), 'g-7-abcdef012345');
    }

    /**
     * Every kind a link can be built for must be a kind the router reads.
     *
     * The prefixes live in one map next to the builder for this reason; the failure this
     * catches is a new board posting a button that lands nowhere, which shows up as a link
     * that opens the main menu and looks like the bot forgetting what you tapped.
     */
    public function testEveryKindTheLinksAreBuiltForIsRouted(): void
    {
        $source = (string)file_get_contents(
            __DIR__ . '/../../src/Telegram/Start/Command/StartPayloadCommand.php'
        );

        foreach (array_keys(DeepLink::PREFIXES) as $kind) {
            $const = 'KIND_' . strtoupper($kind);

            $this->assertStringContainsString(
                'DeepLink::' . $const,
                $source,
                sprintf('%s can be linked to but the router never mentions it', $kind),
            );
        }
    }

    /** `?start=qr` under the vehicle-entry announcement opens the reader's own code. */
    public function testQrOpensTheReadersOwnCode(): void
    {
        $ownQr = $this->createMock(GuardQrCommand::class);
        $ownQr->expects($this->once())->method('__invoke');

        $guard = $this->createMock(GuardScanCommand::class);
        $guard->expects($this->never())->method('__invoke');

        $this->command(guard: $guard, ownQr: $ownQr)($this->bot(), StartPayloadCommand::OPEN_QR);
    }

    /** `?start=extract` opens «📄 Витяг» — status per object and the upload button. */
    public function testExtractOpensTheExtractScreen(): void
    {
        $extract = $this->createMock(ExtractCommand::class);
        $extract->expects($this->once())->method('__invoke');

        $this->command(extract: $extract)($this->bot(), StartPayloadCommand::OPEN_EXTRACT);
    }

    /** `?start=pavilion_photo` opens the «📷 Завантажити фото альтанки» step. */
    public function testPavilionPhotoOpensTheUploadStep(): void
    {
        $upload = $this->createMock(PavilionPhotoUpload::class);
        $upload->expects($this->once())->method('__invoke');

        $this->command(pavilionPhoto: $upload)($this->bot(), StartPayloadCommand::OPEN_PAVILION_PHOTO);
    }

    public function testTheContainerWiresThePavilionPhotoStep(): void
    {
        $router = static::getContainer()->get(StartPayloadCommand::class);

        $this->assertInstanceOf(PavilionPhotoUpload::class, (new \ReflectionProperty(StartPayloadCommand::class, 'pavilionPhoto'))->getValue($router));
    }

    /** The container hands the router its «📄 Витяг» screen — a null here would quietly show the menu instead. */
    public function testTheContainerWiresTheExtractScreen(): void
    {
        $router = static::getContainer()->get(StartPayloadCommand::class);

        $this->assertInstanceOf(ExtractCommand::class, (new \ReflectionProperty(StartPayloadCommand::class, 'extract'))->getValue($router));
    }

    /** `?start=pass` opens the reader's own list of passes. */
    public function testPassOpensTheReadersPassList(): void
    {
        $passMenu = $this->createMock(GuestPassCommand::class);
        $passMenu->expects($this->once())->method('__invoke');

        $scan = $this->createMock(GuestPassScanCommand::class);
        $scan->expects($this->never())->method('__invoke');

        $this->command(passes: $scan, passMenu: $passMenu)($this->bot(), StartPayloadCommand::OPEN_PASSES);
    }

    /** A scanned guest pass (`p-…`) must still reach the scanner, never the pass list. */
    public function testAScannedPassNeverOpensThePassList(): void
    {
        $passMenu = $this->createMock(GuestPassCommand::class);
        $passMenu->expects($this->never())->method('__invoke');

        $scan = $this->createMock(GuestPassScanCommand::class);
        $scan->expects($this->once())->method('__invoke');

        $this->command(passes: $scan, passMenu: $passMenu)($this->bot(), 'p-12-abcdef012345');
    }

    /** The two openers show the reader's own things, so neither is a click on a post. */
    public function testTheDirectOpenersAreNotRecordedAsClicks(): void
    {
        $links = $this->createMock(DeepLink::class);
        $links->expects($this->never())->method('record');

        $this->command(links: $links)($this->bot(), StartPayloadCommand::OPEN_QR);
        $this->command(links: $links)($this->bot(), StartPayloadCommand::OPEN_PASSES);
    }

    private function bot(): Nutgram
    {
        self::bootKernel();

        $bot = FakeNutgram::instance();
        $bot->getContainer()->delegate(self::getContainer());

        return $bot;
    }
}
