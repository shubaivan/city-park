<?php

namespace App\Controller;

use App\Entity\Account;
use App\Entity\ExpectedResident;
use App\Entity\Complaint;
use App\Entity\AccountStatusLog;
use App\Entity\RentalListing;
use App\Entity\ServiceOffer;
use App\Entity\ScheduledSet;
use App\Entity\TelegramUser;
use App\Entity\PropertyExtract;
use App\Repository\AccountRepository;
use App\Repository\AdminActionLogRepository;
use App\Service\ActionLog\ActionLogView;
use App\Repository\BookingLogRepository;
use App\Repository\CarPlateRepository;
use App\Service\AvatarService;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use App\Repository\ComplaintRepository;
use App\Repository\ExpectedResidentRepository;
use App\Repository\DebtSnapshotRepository;
use App\Repository\AccountStatusLogRepository;
use App\Repository\AdminLoginRepository;
use App\Repository\PavilionPhotoRepository;
use App\Repository\PhotoUploadRequestRepository;
use App\Repository\RentalListingRepository;
use App\Repository\GateEventRepository;
use App\Repository\GuestPassRepository;
use App\Repository\LinkClickRepository;
use App\Repository\QrScanRepository;
use App\Service\GuardCalendar;
use App\Service\GuardFeed;
use App\Repository\SmsLogRepository;
use App\Repository\SmsRunRepository;
use App\Service\SmsSender;
use App\Service\DebtSmsCampaign;
use App\Telegram\Info\Command\InfoCommand;
use App\Repository\ServiceOfferRepository;
use App\Repository\ScheduledSetRepository;
use App\Repository\TariffRepository;
use App\Repository\TelegramUserRepository;
use App\Entity\BlockVoteCampaign;
use App\Repository\BlockVoteBallotRepository;
use App\Repository\BlockVoteCampaignRepository;
use App\Service\AccountStatusAuditor;
use App\Service\BlockReasonResolver;
use App\Service\BlockVoteService;
use App\Service\AreaRegistryImport;
use App\Service\DebtAnnouncer;
use App\Service\DebtFileGuard;
use App\Service\ImportArchive;
use App\Service\OwnerGroupService;
use App\Service\PersonDocumentService;
use App\Service\ResidentUnlink;
use App\Service\PhoneKey;
use App\Service\PropertyRegistry;
use App\Service\PropertyExtractService;
use App\Service\AccountAccessService;
use App\Service\ComplaintService;
use App\Service\DebtPolicy;
use App\Service\DeepLink;
use App\Service\PavilionPhotoService;
use App\Service\RentalListingService;
use App\Service\ServiceOfferService;
use App\Service\ResidentChatService;
use App\Service\SchedulePavilionService;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Properties\ParseMode;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx as XlsxWriter;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\Serializer\Normalizer\AbstractNormalizer;
use Symfony\Component\Serializer\Normalizer\DenormalizerInterface;
use Symfony\Component\Serializer\SerializerInterface;

class AdminController extends AbstractController
{
    /**
     * How much of the sign-in history the page draws. Four people signing in a few times
     * a day means about a fortnight, which is the horizon anybody actually asks about.
     */
    private const LOGINS_SHOWN = 200;

    public function __construct(
        protected readonly DenormalizerInterface $denormalizer,
        protected readonly SerializerInterface $serializer,
        protected readonly AccountStatusAuditor $statusAuditor,
        protected readonly AccountStatusLogRepository $statusLogRepository,
    ) {}

    #[Route('/admin/guide', name: 'app_admin_guide')]
    public function guide(): Response
    {
        return $this->render('admin/guide.html.twig');
    }

    /**
     * Who signed in to the panel, and who tried to.
     *
     * Open to everyone who can sign in, on purpose — see App\Entity\AdminLogin. Four
     * colleagues seeing their own last visit and each other's is what turns an entry
     * nobody recognises into something said out loud the same day; a log only the owner
     * reads is an audit trail nobody opens.
     */
    #[Route('/admin/logins', name: 'app_admin_logins', methods: [Request::METHOD_GET])]
    public function logins(AdminLoginRepository $logins): Response
    {
        return $this->render('admin/logins.html.twig', [
            'entries' => $logins->findRecent(self::LOGINS_SHOWN),
            'last_seen' => $logins->lastSeenByLogin(),
            'failed_week' => $logins->countFailedSince(new \DateTimeImmutable('-7 days')),
            'shown' => self::LOGINS_SHOWN,
        ]);
    }

    /** SMS drawn on /admin/sms. A debt run is a few hundred rows; this is one run and change. */
    private const SMS_SHOWN = 500;

    /**
     * Every SMS the bot tried to send: to whom, when, what, and what came back.
     *
     * The journal existed from the first day of the channel and had no page, so «кому і що
     * ми відправили» was answerable only over SSH. Read by everyone who can sign in, GET
     * only — Иван's call (30.09.2026), same as the sign-in and scan logs.
     */
    #[Route('/admin/sms', name: 'app_admin_sms', methods: [Request::METHOD_GET])]
    public function sms(SmsLogRepository $sms, DebtSmsCampaign $campaign, SmsSender $sender, SmsRunRepository $runs): Response
    {
        $monthStart = new \DateTime('first day of this month 00:00', new \DateTimeZone('Europe/Kyiv'));

        // What is left on TurboSMS, on every visit and for everybody who opens the page —
        // «скільки на рахунку» is asked before any send, and the answer was only on
        // turbosms.ua behind a login nobody but Иван has. Null means «unknown», not zero.
        $balance = $sender->balance();

        // The picture as it stands, drawn on every visit (Иван, 07.10.2026: «админ зашёл —
        // ему показало»): how many owe above the threshold, how many of them have a number,
        // what sending costs, what is on the account — and the button. Computing it sends
        // nothing and writes nothing. Only for whoever may press the button; the journal
        // and the balance stay readable by everybody.
        $preview = $this->isGranted('ROLE_ADMIN') ? $campaign->estimate($balance) : null;

        return $this->render('admin/sms.html.twig', [
            'entries' => $sms->recent(self::SMS_SHOWN),
            'month' => $sms->summarySince($monthStart),
            'shown' => self::SMS_SHOWN,
            'price' => SmsSender::PRICE_PER_PART,
            'preview' => $preview,
            'min_debt' => DebtSmsCampaign::DEFAULT_MIN_DEBT,
            'balance' => $balance,
            'turbosms_id' => SmsSender::ACCOUNT_ID,
            'run' => $runs->latestStatus(new \DateTimeImmutable()),
        ]);
    }

    /**
     * The step between «Відправити СМС» and the money: who exactly, and how much.
     *
     * A page of its own rather than a browser confirm(), so the list is read before the
     * send and a phone's dialog cannot be tapped through. A GET: it spends nothing.
     * ROLE_ADMIN only, by the `^/admin` rule.
     */
    #[Route('/admin/sms/debt/confirm', name: 'app_admin_sms_debt_confirm', methods: [Request::METHOD_GET])]
    public function smsDebtConfirm(Request $request, DebtSmsCampaign $campaign, SmsSender $sender): Response
    {
        $estimate = $campaign->estimate($sender->balance(), null, array_values($request->query->all('ids')));

        if ($estimate['blocked'] !== null) {
            $this->addFlash('warning', 'Нічого не надіслано. ' . $estimate['blocked']);

            return $this->redirectToRoute('app_admin_sms', ['_fragment' => 'debt-sms']);
        }

        return $this->render('admin/sms_confirm.html.twig', [
            'preview' => $estimate,
            'price' => SmsSender::PRICE_PER_PART,
            'min_debt' => DebtSmsCampaign::DEFAULT_MIN_DEBT,
        ]);
    }

    /**
     * The tap. Everything that can refuse lives in DebtSmsCampaign::sendConfirmed(), so that the
     * list, the balance and the lock are all checked at this moment. It only queues and returns;
     * the worker sends (DebtSmsDelivery).
     * ROLE_ADMIN only, by the `^/admin` rule — Сергій reads the journal and does not spend
     * the ОСББ's money.
     */
    #[Route('/admin/sms/debt', name: 'app_admin_sms_debt', methods: [Request::METHOD_POST])]
    public function smsDebt(Request $request, DebtSmsCampaign $campaign): Response
    {
        if (!$this->isCsrfTokenValid('sms-debt', (string)$request->request->get('_token'))) {
            $this->addFlash('error', 'Сторінка застаріла — оновіть її і натисніть ще раз. Нічого не надіслано.');

            return $this->redirectToRoute('app_admin_sms');
        }

        $result = $campaign->sendConfirmed(
            (string)$request->request->get('fingerprint'),
            array_values($request->request->all('ids')),
            'панель: ' . $this->getUser()?->getUserIdentifier(),
        );

        $this->addFlash($result['flash'], $result['message']);

        return $this->redirectToRoute('app_admin_sms', ['_fragment' => 'debt-sms']);
    }

    /**
     * The guard post's screen (Иван, 20.11.2026): entries, exits and QR scans of one week,
     * newest first, grouped by day — and the live passes above them.
     *
     * The post keeps this page open all day on its own PC, so it is built for that: one
     * week at a time (`?week=<Monday>`), never the whole history, and the current week
     * tops itself up every 10 seconds from `scansFeed()` below instead of reloading.
     *
     * Who scanned whose code is also what makes opening the scan to the whole house
     * defensible (09.09.2026): «хто їх пустив і коли вони заходили» is answered here and
     * nowhere else. Read by everyone who can sign in, GET only: a security log that can be
     * edited is not a log.
     */
    #[Route('/admin/scans', name: 'app_admin_scans', methods: [Request::METHOD_GET])]
    public function scans(Request $request, QrScanRepository $scans, GuestPassRepository $passes, GateEventRepository $gate, TelegramUserRepository $people, GuardCalendar $calendar): Response
    {
        $now = new \DateTime('now', new \DateTimeZone('Europe/Kyiv'));
        $passId = self::passFilter($request);
        // One filter at a time: a pass, or a person's personal code (22.11.2026).
        $personId = $passId === null ? self::personFilter($request) : null;
        $monday = GuardFeed::parseWeek($request->query->get('week'), $now);
        $currentWeek = GuardFeed::weekStart($now);
        $person = null;

        if ($passId !== null || $personId !== null) {
            // One pass, or one person, its whole life — a pass is reused for days, sometimes
            // across a week's edge, and «що було з цим пропуском» is one question.
            $tomorrow = (clone $now)->modify('+1 day');
            $feedScans = $scans->between(new \DateTime(GuardFeed::SINCE), $tomorrow, 3000, $passId, $personId);
            $feedEvents = $gate->between(new \DateTime(GuardFeed::SINCE), $tomorrow, 3000, $passId, $personId);
            $pass = $passId !== null ? ($passes->withIssuers([$passId])[0] ?? null) : null;
        } else {
            $until = (clone $monday)->modify('+7 days');
            $feedScans = $scans->between($monday, $until);
            $feedEvents = $gate->between($monday, $until);
            $pass = null;
        }

        $isCurrent = $monday == $currentWeek;
        $items = $this->feedWithContacts(GuardFeed::merge($feedScans, $feedEvents), $passes, $people, $now);
        $filtered = $passId !== null || $personId !== null;
        // The person's details come only from a line the log already holds for them — never a
        // bare lookup by id, or the guard's login could page through every resident's phone.
        $person = $personId !== null ? self::personFrom($items, $personId) : null;

        // The calendar opens on the month being looked at: the pass's latest line, or the
        // week on the screen.
        $month = GuardCalendar::parseMonth(
            $request->query->get('month'),
            $filtered ? ($items[0]['at'] ?? $now) : ($isCurrent ? $now : $monday),
            $now,
        );
        $nextMonth = (clone $month)->modify('+1 month');

        return $this->render('admin/scans.html.twig', [
            'days' => GuardFeed::byDay($items),
            'week' => $monday,
            'week_label' => GuardFeed::weekLabel($monday),
            'is_current_week' => $isCurrent,
            'is_live' => $filtered || $isCurrent,
            'prev_week' => (clone $monday)->modify('-7 days')->format('Y-m-d'),
            'next_week' => $isCurrent ? null : (clone $monday)->modify('+7 days')->format('Y-m-d'),
            'cursor' => GuardFeed::cursor($feedScans, $feedEvents),
            'pass_filter' => $passId,
            'pass' => $pass,
            'pass_info' => $pass !== null ? GuardFeed::passSummary($pass, $now) : null,
            'person_filter' => $personId,
            'person' => $person,
            'person_label' => $personId !== null ? self::personLabelFrom($items, $personId) : null,
            'calendar' => [
                'month' => $month->format('Y-m'),
                'label' => GuardCalendar::monthLabel($month),
                'weeks' => GuardCalendar::grid($month, $calendar->counts($month, $passId, $personId), $now),
                'prev' => (clone $month)->modify('-1 month')->format('Y-m'),
                'next' => $nextMonth <= $now ? $nextMonth->format('Y-m') : null,
            ],
            // The live passes, so the page answers «які пропуски зараз ходять по ЖК» as
            // well as «хто ними скористався».
            'passes' => $passes->liveWithIssuers(60),
            'now' => $now,
        ]);
    }

    /**
     * The 10-second poll of the current week, or of one pass (`pass`): what arrived after
     * the ids the page last saw. Rows come rendered by the same partial as the page, so the
     * two cannot drift apart. `week` lets the page notice that Monday has come and reload
     * itself; a pass's page has no week, so it says `pass` and never reloads.
     */
    #[Route('/admin/scans/feed', name: 'app_admin_scans_feed', methods: [Request::METHOD_GET])]
    public function scansFeed(Request $request, QrScanRepository $scans, GateEventRepository $gate, GuestPassRepository $passes, TelegramUserRepository $people): JsonResponse
    {
        $now = new \DateTime('now', new \DateTimeZone('Europe/Kyiv'));
        $passId = self::passFilter($request);
        $personId = $passId === null ? self::personFilter($request) : null;
        $monday = GuardFeed::weekStart($now);
        $from = $passId !== null || $personId !== null ? new \DateTime(GuardFeed::SINCE) : $monday;
        $afterScan = max(0, $request->query->getInt('scan'));
        $afterEvent = max(0, $request->query->getInt('event'));

        $newScans = $scans->newerThan($afterScan, $from, 200, $passId, $personId);
        $newEvents = $gate->newerThan($afterEvent, $from, 200, $passId, $personId);
        $guardOnly = $this->isGranted('ROLE_GUARD') && !$this->isGranted('ROLE_ADMIN') && !$this->isGranted('ROLE_COMPLAINTS');

        $rows = [];

        // Oldest first, so the page can put each one on top and end up newest first.
        foreach (array_reverse($this->feedWithContacts(GuardFeed::merge($newScans, $newEvents), $passes, $people, $now)) as $item) {
            $rows[] = [
                'key' => $item['key'],
                'day' => $item['at']->format('Y-m-d'),
                'day_label' => GuardFeed::dayLabel($item['at']),
                'type' => $item['type'],
                'replaces' => $item['replaces'],
                'html' => $this->renderView('admin/_scan_feed_row.html.twig', ['item' => $item, 'guard_only' => $guardOnly, 'fresh' => true]),
            ];
        }

        $response = new JsonResponse([
            'week' => $passId !== null ? 'pass' : ($personId !== null ? 'person' : $monday->format('Y-m-d')),
            'cursor' => GuardFeed::cursor($newScans, $newEvents, $afterScan, $afterEvent),
            'rows' => $rows,
            // Kyiv, from the server: the page shows it as «оновлено о …», and the guard PC's
            // own clock (its timezone) is not to be trusted (22.11.2026).
            'now' => $now->format('H:i:s'),
        ]);
        $response->headers->set('Cache-Control', 'no-store');

        return $response;
    }

    /** `?pass=<id>` — one pass's lines; anything that is not a positive id is no filter. */
    private static function passFilter(Request $request): ?int
    {
        $raw = (string)$request->query->get('pass', '');

        return preg_match('/^[1-9]\d{0,8}$/', $raw) ? (int)$raw : null;
    }

    /** `?person=<id>` — one person's personal-code lines (22.11.2026); same shape as `?pass=`. */
    private static function personFilter(Request $request): ?int
    {
        $raw = (string)$request->query->get('person', '');

        return preg_match('/^[1-9]\d{0,8}$/', $raw) ? (int)$raw : null;
    }

    /**
     * @param list<array<string, mixed>> $items
     */
    private static function personFrom(array $items, int $personId): ?\App\Entity\TelegramUser
    {
        foreach ($items as $item) {
            if (($item['person_id'] ?? null) === $personId && ($item['person'] ?? null) instanceof \App\Entity\TelegramUser) {
                return $item['person'];
            }
        }

        return null;
    }

    /**
     * The person's name as the log kept it, for the banner when the person is gone from the bot.
     *
     * @param list<array<string, mixed>> $items
     */
    private static function personLabelFrom(array $items, int $personId): ?string
    {
        foreach ($items as $item) {
            if (($item['person_id'] ?? null) === $personId && ($item['person_label'] ?? '') !== '') {
                return $item['person_label'];
            }
        }

        return null;
    }

    /**
     * Who to ring beside every feed line — the pass's issuer, the flat's people — loaded
     * in two queries for the whole page or poll, never one per line.
     *
     * @param list<array<string, mixed>> $items
     *
     * @return list<array<string, mixed>>
     */
    private function feedWithContacts(array $items, GuestPassRepository $passes, TelegramUserRepository $people, \DateTimeInterface $now): array
    {
        return GuardFeed::withContacts(
            $items,
            $passes->withIssuers(GuardFeed::passIds($items)),
            $people->linkedTo(GuardFeed::residentAccountIds($items)),
            $now,
        );
    }

    /**
     * The house's list of cars, as the households wrote it («🚗 Мої авто», 20.10.2026).
     *
     * The «зелений список» the parking discussion kept asking for. It fills voluntarily, so
     * the counter is spelled out — how many objects have written anything down is the one
     * number that says how far this list can be trusted yet.
     */
    #[Route('/admin/cars', name: 'app_admin_cars', methods: [Request::METHOD_GET])]
    public function cars(CarPlateRepository $plates, AccountRepository $accounts): Response
    {
        $all = $plates->allWithAccounts();
        $objects = [];

        foreach ($all as $plate) {
            $objects[(int)$plate->getAccount()?->getId()] = true;
        }

        return $this->render('admin/cars.html.twig', [
            'plates' => $all,
            'objectCount' => count($objects),
            'totalObjects' => $accounts->count([]),
        ]);
    }

    /**
     * The same list as a spreadsheet — what an access system, or the meeting that chooses
     * one, will be handed. UTF-8 with a BOM, or Excel opens «буд.» as mojibake.
     */
    #[Route('/admin/cars.csv', name: 'app_admin_cars_csv', methods: [Request::METHOD_GET])]
    public function carsCsv(CarPlateRepository $plates): Response
    {
        $out = fopen('php://temp', 'r+');
        fwrite($out, "\xEF\xBB\xBF");
        fputcsv($out, ['Номер', 'Паркомісце', 'Власне/оренда', 'О/р паркомісця', 'Об\'єкт', 'Особовий рахунок', 'Додав', 'Коли'], ';');

        foreach ($plates->allWithAccounts() as $plate) {
            fputcsv($out, [
                $plate->getDisplay(),
                $plate->getParkingSpot() ?? '',
                match ($plate->isSpotOwned()) { true => 'власне', false => 'оренда', null => '' },
                $plate->getParkingAccount()?->getAccountNumber() ?? '',
                $plate->getAccount()?->getPlaceLabel() ?? '',
                $plate->getAccount()?->getAccountNumber() ?? '',
                $plate->getAddedBy()?->getDisplayName() ?? '',
                $plate->getCreatedAt()->format('d.m.Y H:i'),
            ], ';');
        }

        rewind($out);
        $csv = (string)stream_get_contents($out);
        fclose($out);

        return new Response($csv, Response::HTTP_OK, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => sprintf('attachment; filename="city-park-cars-%s.csv"', date('Y-m-d')),
        ]);
    }

    /** A number written against the wrong flat — the dispute the bot sends to a human. */
    #[Route('/admin/cars/remove', name: 'app_admin_car_remove', methods: [Request::METHOD_POST])]
    public function carRemove(
        Request $request,
        CarPlateRepository $plates,
        EntityManagerInterface $em,
        LoggerInterface $adminLogger,
    ): Response
    {
        $id = (int)$request->request->get('plate_id');
        $plate = $id > 0 ? $plates->find($id) : null;

        if ($plate === null) {
            $this->addFlash('error', 'Номер не знайдено — можливо, його вже видалили.');

            return $this->redirectToRoute('app_admin_cars');
        }

        $display = $plate->getDisplay();
        $em->remove($plate);
        $em->flush();

        $adminLogger->info('car plate removed in the panel', [
            'plate' => $display,
            'by' => (string)$this->getUser()?->getUserIdentifier(),
        ]);
        $this->addFlash('success', sprintf('Номер %s видалено.', $display));

        return $this->redirectToRoute('app_admin_cars');
    }

    #[Route('/admin', name: 'app_admin')]
    public function index(EntityManagerInterface $em): Response
    {
        return $this->render('admin/index.html.twig', [
        ]);
    }

    #############
    # Community vote-to-block
    #############

    #[Route('/admin/block-votes', name: 'app_admin_block_votes', methods: [Request::METHOD_GET])]
    public function blockVotes(
        Request $request,
        AccountRepository $accountRepository,
        BlockVoteCampaignRepository $campaignRepository,
        BlockVoteBallotRepository $ballotRepository,
        ScheduledSetRepository $scheduledSetRepository,
        BlockVoteService $voteService,
    ): Response {
        // Optional ?candidate=<особовий рахунок> → show a confirmation preview of WHO is about
        // to be put up for a vote (apartment, residents, status) before the mass broadcast.
        $preview = null;
        $candidateNumber = trim((string)$request->query->get('candidate', ''));
        if ($candidateNumber !== '') {
            $cand = $accountRepository->findOneBy(['account_number' => $candidateNumber]);
            if (!$cand) {
                $preview = ['found' => false, 'account_number' => $candidateNumber];
            } else {
                $names = [];
                foreach ($cand->getUsers() as $u) {
                    $label = trim(implode(' ', array_filter([$u->getFirstName(), $u->getLastName()])));
                    if ($u->getUsername()) {
                        $label .= ($label !== '' ? ' ' : '') . '@' . $u->getUsername();
                    }
                    if ($u->getPhoneNumber()) {
                        $label .= ($label !== '' ? ' · ' : '') . $u->getPhoneNumber();
                    }
                    $names[] = $label !== '' ? $label : ('Telegram ID ' . $u->getTelegramId());
                }
                $eligible = count($voteService->eligibleVoters($cand));
                $lastBooking = $scheduledSetRepository->lastBookingForAccount($cand);
                $preview = [
                    'found' => true,
                    'label' => $voteService->candidateLabel($cand),
                    'last_booking' => $lastBooking
                        ? sprintf(
                            'Альтанка %s · %s',
                            $lastBooking->getPavilion() == 1 ? 'Перша' : 'Друга',
                            $lastBooking->getScheduledDateTime()->format('d.m.Y H:i')
                        )
                        : null,
                    'account_number' => $cand->getAccountNumber(),
                    'apartment_number' => $cand->getApartmentNumber(),
                    'street' => $cand->getStreet(),
                    'house_number' => $cand->getHouseNumber(),
                    'is_active' => $cand->isActive(),
                    'is_apartment' => $cand->isApartment(),
                    'vote_block_count' => $cand->getVoteBlockCount(),
                    'debt' => $cand->getDebt(),
                    'names' => $names,
                    'eligible' => $eligible,
                    'needed' => (int) floor($eligible * \App\Entity\BlockVoteCampaign::PASS_FRACTION) + 1,
                    'already_open' => $campaignRepository->findOpenForCandidate($cand) !== null,
                ];
            }
        }

        $open = [];
        foreach ($campaignRepository->findOpen() as $campaign) {
            $tally = $ballotRepository->tally($campaign);
            $open[] = [
                'id' => $campaign->getId(),
                'kind' => $campaign->getKind(),
                // Who voted how. The account is the unit that votes, but on a flat with
                // three residents «кв. 85» does not say who pressed the button.
                'ballots' => $ballotRepository->forCampaign($campaign),
                'broadcast' => $campaign->isBroadcast(),
                'author' => $campaign->getAuthor()?->getDisplayName(),
                'label' => $voteService->subjectLabel($campaign),
                'details' => $campaign->getDetails(),
                'account_number' => $campaign->getCandidate()?->getAccountNumber(),
                'blocks' => $campaign->getCandidate()?->getVoteBlockCount() ?? 0,
                'eligible' => $campaign->getEligibleCount(),
                'yes' => $tally['yes'],
                'no' => $tally['no'],
                'needed' => $campaign->yesNeeded(),
                'deadline' => $campaign->getDeadlineAt(),
                'created_by' => $campaign->getCreatedBy(),
            ];
        }

        $recent = [];
        foreach ($campaignRepository->findRecent(50) as $campaign) {
            if ($campaign->isOpen()) {
                continue;
            }
            $recent[] = [
                'id' => $campaign->getId(),
                'kind' => $campaign->getKind(),
                'ballots' => $ballotRepository->forCampaign($campaign),
                'author' => $campaign->getAuthor()?->getDisplayName(),
                'label' => $voteService->subjectLabel($campaign),
                'account_number' => $campaign->getCandidate()?->getAccountNumber(),
                'blocks' => $campaign->getCandidate()?->getVoteBlockCount() ?? 0,
                'status' => $campaign->getStatus(),
                'eligible' => $campaign->getEligibleCount(),
                'yes' => $campaign->getResultYes(),
                'no' => $campaign->getResultNo(),
                'needed' => $campaign->yesNeeded(),
                'closed_at' => $campaign->getClosedAt(),
            ];
        }

        return $this->render('admin/block-votes.html.twig', [
            'open' => $open,
            'recent' => $recent,
            'preview' => $preview,
            'vote_days' => BlockVoteService::VOTE_DAYS,
            'block_days' => BlockVoteService::BLOCK_DAYS,
        ]);
    }

    #[Route('/admin/block-vote/create', name: 'app_admin_block_vote_create', methods: [Request::METHOD_POST])]
    public function blockVoteCreate(
        Request $request,
        AccountRepository $accountRepository,
        BlockVoteService $voteService,
    ): Response {
        $accountNumber = trim((string)$request->request->get('account_number'));
        if ($accountNumber === '') {
            $this->addFlash('error', 'Вкажіть особовий рахунок кандидата.');
            return $this->redirectToRoute('app_admin_block_votes');
        }

        $account = $accountRepository->findOneBy(['account_number' => $accountNumber]);
        if (!$account) {
            $this->addFlash('error', sprintf('Аккаунт з особовим рахунком «%s» не знайдено.', $accountNumber));
            return $this->redirectToRoute('app_admin_block_votes');
        }

        try {
            $actor = $this->getUser()?->getUserIdentifier();
            $campaign = $voteService->openCampaign($account, $actor);
            // Announced only once the row is complete — see openQuestion() for the post
            // that went out with no question in it.
            $voteService->broadcast($campaign);
        } catch (\RuntimeException $e) {
            $this->addFlash('error', $e->getMessage());
            return $this->redirectToRoute('app_admin_block_votes');
        }

        $this->addFlash('success', sprintf(
            'Голосування відкрито: %s. Потрібно «За»: %d з %d. Сповіщено мешканців.',
            $voteService->candidateLabel($account),
            $campaign->yesNeeded(),
            $campaign->getEligibleCount(),
        ));
        return $this->redirectToRoute('app_admin_block_votes');
    }

    /**
     * Put a question to the house.
     *
     * Same machinery as a block campaign and deliberately no more: it is advisory. Nothing
     * is enacted when it closes — the counts go in the archive and the ОСББ decides. A bot
     * that could enact a house decision off a yes/no with no quorum would be a worse thing
     * than no bot at all.
     */
    #[Route('/admin/block-vote/question', name: 'app_admin_block_vote_question', methods: [Request::METHOD_POST])]
    public function blockVoteQuestion(
        Request $request,
        BlockVoteService $voteService,
    ): Response {
        $question = trim((string)$request->request->get('question'));
        $details = trim((string)$request->request->get('details'));

        if (mb_strlen($question) < 10) {
            $this->addFlash('error', 'Сформулюйте питання — принаймні 10 символів.');

            return $this->redirectToRoute('app_admin_block_votes');
        }

        try {
            $campaign = $voteService->openQuestion($question, $details !== '' ? $details : null, (string)$this->getUser()?->getUserIdentifier());
        } catch (\Throwable $e) {
            $this->addFlash('error', $e->getMessage());

            return $this->redirectToRoute('app_admin_block_votes');
        }

        $this->addFlash('success', sprintf(
            'Питання поставлено. Голосування триває %d днів, право голосу мають %d мешканців.',
            BlockVoteService::VOTE_DAYS,
            $campaign->getEligibleCount(),
        ));

        return $this->redirectToRoute('app_admin_block_votes');
    }

    /**
     * Send a resident's question to everybody.
     *
     * Creating a vote and broadcasting it are separate acts: anybody may ask the house
     * something and it is live at once, but a DM to every voter plus a post in the chat
     * rings 171 phones and cannot be recalled, so it needs somebody accountable. Not a
     * gate, though — a question that collects enough ballots on its own broadcasts itself,
     * so an awkward one cannot be buried by nobody approving it.
     */
    #[Route('/admin/block-vote/broadcast', name: 'app_admin_block_vote_broadcast', methods: [Request::METHOD_POST])]
    public function blockVoteBroadcast(
        Request $request,
        BlockVoteCampaignRepository $campaignRepository,
        BlockVoteService $voteService,
    ): Response {
        $id = (int)$request->request->get('campaign_id');
        $campaign = $id > 0 ? $campaignRepository->find($id) : null;

        if ($campaign === null || !$campaign->isOpen() || $campaign->isBroadcast()) {
            $this->addFlash('error', 'Це голосування вже розіслане або завершене.');

            return $this->redirectToRoute('app_admin_block_votes');
        }

        $voteService->broadcast($campaign);

        $this->addFlash('success', sprintf(
            'Розіслано %d мешканцям і опубліковано в чаті.',
            $campaign->getEligibleCount(),
        ));

        return $this->redirectToRoute('app_admin_block_votes');
    }

    #[Route('/admin/block-vote/cancel', name: 'app_admin_block_vote_cancel', methods: [Request::METHOD_POST])]
    public function blockVoteCancel(
        Request $request,
        BlockVoteCampaignRepository $campaignRepository,
        BlockVoteService $voteService,
    ): Response {
        $id = (int)$request->request->get('campaign_id');
        $campaign = $id > 0 ? $campaignRepository->find($id) : null;
        if (!$campaign) {
            $this->addFlash('error', 'Голосування не знайдено.');
            return $this->redirectToRoute('app_admin_block_votes');
        }

        $voteService->cancelCampaign($campaign);
        $this->addFlash('success', 'Голосування скасовано.');
        return $this->redirectToRoute('app_admin_block_votes');
    }

    #[Route('/admin/block-vote/remind', name: 'app_admin_block_vote_remind', methods: [Request::METHOD_POST])]
    public function blockVoteRemind(
        Request $request,
        BlockVoteCampaignRepository $campaignRepository,
        BlockVoteService $voteService,
    ): Response {
        $id = (int)$request->request->get('campaign_id');
        $campaign = $id > 0 ? $campaignRepository->find($id) : null;
        if (!$campaign || !$campaign->isOpen()) {
            $this->addFlash('error', 'Голосування не знайдено або вже завершене.');
            return $this->redirectToRoute('app_admin_block_votes');
        }

        $n = $voteService->dispatchReminders($campaign);
        $this->addFlash('success', sprintf(
            'Нагадування поставлено в чергу для %d мешканців, які ще не проголосували. Розсилка йде у фоні.',
            $n,
        ));
        return $this->redirectToRoute('app_admin_block_votes');
    }

    #############
    # Rental listings ("здається квартира")
    #############

    #[Route('/admin/complaints', name: 'app_admin_complaints', methods: [Request::METHOD_GET])]
    public function complaints(ComplaintRepository $complaints, ComplaintService $complaintService): Response
    {
        $list = $complaints->findAllNewestFirst();

        return $this->render('admin/complaints.html.twig', [
            'complaints' => $list,
            // Both fetched in one query each: the page renders every complaint with its
            // discussion and the author's contact under it, and per-row lookups here are
            // how a page of 200 entries becomes 400 queries.
            'threads' => $complaintService->threadsFor($list),
        ]);
    }

    /**
     * The desktop half of what the head of the ОСББ can also do from the bot card.
     *
     * The bot is where a status actually gets moved — she is on a phone, standing next to
     * the thing that broke. This exists for the review pass: a table of everything, and a
     * place to type "що зробили", which is awkward on a phone keyboard.
     */
    #[Route('/admin/complaints/status', name: 'app_admin_complaint_status', methods: [Request::METHOD_POST])]
    public function complaintStatus(
        Request $request,
        ComplaintRepository $complaints,
        ComplaintService $complaintService,
    ): Response {
        $complaint = $complaints->find((int)$request->request->get('id'));
        $status = (string)$request->request->get('status');

        if (!$complaint instanceof Complaint || !in_array($status, Complaint::STATUSES, true)) {
            return $this->redirectToRoute('app_admin_complaints');
        }

        $resolution = trim((string)$request->request->get('resolution'));

        // A hold must say what it is waiting for. The service throws otherwise — which
        // would be a 500 on a form submit — so the panel catches it here and says so.
        if (in_array($status, [Complaint::STATUS_ON_HOLD, Complaint::STATUS_REJECTED], true)
            && $resolution === ''
        ) {
            $this->addFlash('error', sprintf(
                $status === Complaint::STATUS_ON_HOLD
                    ? 'Заявка №%d: щоб відкласти, напишіть у полі «нотатка», чого вона чекає. '
                        . 'Без причини «відкладено» читається мешканцями як «нам байдуже».'
                    : 'Заявка №%d: щоб відхилити, напишіть у полі «нотатка», чому. '
                        . 'Без причини «відхилено» читається мешканцями як «нам байдуже».',
                $complaint->getId(),
            ));

            return $this->redirectToRoute('app_admin_complaints');
        }

        $complaintService->changeStatus(
            $complaint,
            $status,
            (string)$this->getUser()?->getUserIdentifier(),
            // An empty box means "no note", not "wipe the note": passing null lets
            // changeStatus keep it, or clear it when a hold is being left.
            note: $resolution !== '' ? $resolution : null,
        );

        return $this->redirectToRoute('app_admin_complaints');
    }

    /**
     * Hand the manager the same one-shot photo page the bot offers, from the desktop.
     *
     * A POST that mints and redirects rather than a link rendered into the page: a token
     * is minted per use and burned on «Готово», so rendering one next to every card would
     * put twenty live links on a screen that is often left open.
     */
    #[Route('/admin/complaints/{id}/result-photos', name: 'app_admin_complaint_result_photos', methods: [Request::METHOD_POST])]
    public function complaintResultPhotos(
        int $id,
        ComplaintRepository $complaints,
        ComplaintService $complaintService,
    ): Response {
        $complaint = $complaints->find($id);

        if (!$complaint instanceof Complaint) {
            return $this->redirectToRoute('app_admin_complaints');
        }

        return $this->redirectToRoute('complaint_photo_page', [
            'token' => $complaintService->issuePhotoToken($complaint, Complaint::PHOTOS_RESULT),
        ]);
    }

    /**
     * The desktop half of the official discussion.
     *
     * Typing a real answer — «майстер приїде у вівторок після 14:00» — on a phone keyboard
     * is why /admin/complaints exists at all. The comment reaches the author's Telegram the
     * same way it would from the bot: the notification lives in ComplaintService, not in
     * the handler, precisely so this path is not the silent one.
     */
    #[Route('/admin/complaints/comment', name: 'app_admin_complaint_comment', methods: [Request::METHOD_POST])]
    public function complaintComment(
        Request $request,
        ComplaintRepository $complaints,
        ComplaintService $complaintService,
    ): Response {
        $complaint = $complaints->find((int)$request->request->get('id'));
        $text = $complaintService->trimComment((string)$request->request->get('text'));

        if ($complaint instanceof Complaint && $text !== '') {
            $complaintService->comment(
                $complaint,
                null,
                $text,
                official: true,
                label: $complaintService->adminLabel($this->getUser()?->getUserIdentifier()),
            );

            $this->addFlash('notice', sprintf(
                'Заявка №%d: повідомлення додано в обговорення, автор отримав сповіщення.',
                $complaint->getId(),
            ));
        }

        return $this->redirectToRoute('app_admin_complaints');
    }

    #[Route('/admin/rentals', name: 'app_admin_rentals', methods: [Request::METHOD_GET])]
    public function rentals(RentalListingRepository $listingRepository, DebtPolicy $debtPolicy): Response
    {
        $listings = $listingRepository->findRecent();

        // Debt is shown for context only: a debtor may still advertise their own property
        // (see RentalListingService::canPublish), but an admin taking a call about a
        // listing should not have to look the account up in a second tab.
        $debtByListing = [];
        foreach ($listings as $listing) {
            $account = $listing->getAccount();
            $debtByListing[$listing->getId()] = [
                'debt' => (float)$account->getDebt(),
                'over' => (float)$account->getDebt() > $debtPolicy->getThresholdFor($account),
            ];
        }

        return $this->render('admin/rentals.html.twig', [
            'listings' => $listings,
            'debtByListing' => $debtByListing,
            'lifetimeDays' => RentalListing::LIFETIME_DAYS,
        ]);
    }

    #[Route('/admin/rentals/block', name: 'app_admin_rental_block', methods: [Request::METHOD_POST])]
    public function rentalBlock(
        Request $request,
        RentalListingRepository $listingRepository,
        RentalListingService $rentalService,
    ): Response {
        $id = (int)$request->request->get('listing_id');
        $listing = $id > 0 ? $listingRepository->find($id) : null;

        if (!$listing || !$listing->isActive()) {
            $this->addFlash('error', 'Оголошення не знайдено або вже неактивне.');
            return $this->redirectToRoute('app_admin_rentals');
        }

        $rentalService->block($listing, (string)$this->getUser()?->getUserIdentifier());
        $this->addFlash('success', 'Оголошення знято зі списку.');

        return $this->redirectToRoute('app_admin_rentals');
    }

    /**
     * The trade board, for the one action an admin has on it: taking an advert down.
     *
     * Unlike the rental page there is no debt column. A debt is context for a flat being
     * rented out — the ОСББ takes calls about it — but what a resident charges for laying
     * tiles is between them and their neighbour, and putting their arrears next to it on
     * the same screen invites a decision nobody asked the panel to make.
     */
    #[Route('/admin/services', name: 'app_admin_services', methods: [Request::METHOD_GET])]
    public function services(ServiceOfferRepository $offers): Response
    {
        return $this->render('admin/services.html.twig', [
            'offers' => $offers->findRecent(),
            'lifetimeDays' => ServiceOffer::LIFETIME_DAYS,
        ]);
    }

    #[Route('/admin/services/block', name: 'app_admin_service_block', methods: [Request::METHOD_POST])]
    public function serviceBlock(
        Request $request,
        ServiceOfferRepository $offers,
        ServiceOfferService $offerService,
    ): Response {
        $id = (int)$request->request->get('offer_id');
        $offer = $id > 0 ? $offers->find($id) : null;

        if (!$offer instanceof ServiceOffer || !$offer->isActive()) {
            $this->addFlash('error', 'Оголошення не знайдено або вже неактивне.');

            return $this->redirectToRoute('app_admin_services');
        }

        $offerService->block($offer, (string)$this->getUser()?->getUserIdentifier());
        $this->addFlash('success', 'Оголошення знято зі списку.');

        return $this->redirectToRoute('app_admin_services');
    }

    /**
     * Who followed a link out of the residents' chat, and into what.
     *
     * This page exists because Telegram answers nothing else: the read list of a message is
     * shown only to whoever sent it, these posts are sent by the bot, and the Bot API has no
     * read-receipt method. A click is the only available signal — and a better one, since
     * «seen» means somebody scrolled past while a tap means they wanted the thing.
     *
     * Two numbers, deliberately, because they answer different questions: `clicks` is how
     * much attention a post got, `people` is how many households it reached. A neighbour who
     * opens the same electrician three times is interested, not three people.
     *
     * Read by both roles. Nothing here is anybody's to change, so GET only — same call as
     * the sign-in log.
     */
    /**
     * Clicks per board, **including the boards nobody has opened**.
     *
     * The table below it lists posts that got a click, so a board whose posts are being
     * ignored has no row at all — and "no row" reads as "no such thing", not as zero. That
     * is the one number this page exists to produce: whether the chat post is doing
     * anything for that board. A zero here is the answer, not a missing entry.
     *
     * The guard's QR is left out on purpose: it is signed, carries no id and is never
     * recorded — see DeepLink.
     */
    private static function clicksByKind(array $summary): array
    {
        $kinds = [
            DeepLink::KIND_SERVICE => 'послуги',
            DeepLink::KIND_RENTAL => 'оренда і продаж',
            DeepLink::KIND_COMPLAINT => 'заявки',
            DeepLink::KIND_VOTE => 'голосування',
            DeepLink::KIND_DEBT => 'борги',
            DeepLink::KIND_INFO => 'інструкція',
        ];

        $out = [];

        foreach ($kinds as $kind => $word) {
            $rows = array_filter($summary, static fn (array $row): bool => $row['kind'] === $kind);

            $out[] = [
                'kind' => $kind,
                'word' => $word,
                'posts' => count($rows),
                'clicks' => array_sum(array_map(static fn (array $r): int => (int)$r['clicks'], $rows)),
                // Summed per post: the same neighbour opening two adverts is two rows here
                // and one person in each. There is no honest way to de-duplicate across
                // posts without a second query, and the per-post figure is the one that
                // answers «чи спрацював пост».
                'people' => array_sum(array_map(static fn (array $r): int => (int)$r['people'], $rows)),
            ];
        }

        return $out;
    }

    /**
     * A resident's cached Telegram photo, or 404.
     *
     * Served from `var/avatars/` rather than published under `public/`: it is a person's
     * face and it belongs behind the same login as their phone number. Both roles may see
     * it — Сергій already reads the resident register, and a face is the least of what is
     * on that page.
     *
     * `private` caching, briefly: the picture changes when the sync notices Telegram's did,
     * and a shared cache must not hold a resident's face for the next reader.
     *
     * The role split is in `access_control` with every other one, not in an attribute here
     * — one place to read the whole boundary.
     *
     * `/full` is the tap-to-enlarge copy, and it **falls back to the small file** rather
     * than answering 404: the big one only exists for people synced since it was added.
     */
    #[Route(
        '/admin/avatar/{id}/{size}',
        name: 'app_admin_avatar',
        requirements: ['id' => '\d+', 'size' => 'full'],
        defaults: ['size' => null],
        methods: [Request::METHOD_GET],
    )]
    public function avatar(TelegramUser $user, AvatarService $avatars, ?string $size = null): Response
    {
        $file = $avatars->fileFor($user, full: $size === 'full');

        if ($file === null) {
            throw $this->createNotFoundException();
        }

        $response = new BinaryFileResponse($file);
        $response->setPrivate();
        $response->setMaxAge(3600);
        $response->headers->set('Content-Type', 'image/jpeg');

        return $response;
    }

    #[Route('/admin/links', name: 'app_admin_links', methods: [Request::METHOD_GET])]
    public function links(
        LinkClickRepository $clicks,
        ServiceOfferRepository $offers,
        RentalListingRepository $listings,
        ComplaintRepository $complaints,
        BlockVoteCampaignRepository $campaigns,
        DebtSnapshotRepository $snapshots,
    ): Response {
        $summary = $clicks->summary();
        $recent = $clicks->recent();

        // What each row is about, resolved in one query per kind rather than one per row.
        //
        // **Every kind `DeepLink` can mint must be here.** Votes and the debtors' post were
        // missing until 08.09.2026, so 56 clicks on the Face ID vote were drawn as
        // «🔧 заявка #4 (видалено)» and linked to the rental register — the template's
        // if/else ended in an unguarded `else`, and an unlisted kind fell into it looking
        // exactly like a complaint.
        $titles = [];

        foreach ([
            DeepLink::KIND_SERVICE => $offers,
            DeepLink::KIND_RENTAL => $listings,
            DeepLink::KIND_COMPLAINT => $complaints,
            DeepLink::KIND_VOTE => $campaigns,
            DeepLink::KIND_DEBT => $snapshots,
        ] as $kind => $repository) {
            // Both tables: «Останні переходи» needs the listing too, to say sale or rent, and
            // the two lists are capped separately, so one can hold a row the other does not.
            $ids = [];
            foreach ($summary as $row) {
                if ($row['kind'] === $kind) {
                    $ids[(int)$row['target_id']] = (int)$row['target_id'];
                }
            }
            foreach ($recent as $click) {
                if ($click->getKind() === $kind) {
                    $ids[$click->getTargetId()] = $click->getTargetId();
                }
            }
            $ids = array_values($ids);

            foreach ($ids === [] ? [] : $repository->findBy(['id' => $ids]) as $entity) {
                $titles[$kind][$entity->getId()] = $entity;
            }
        }

        // The instructions are not rows in a table — the topic titles live in the bot,
        // next to the ids they belong to, so the page cannot invent a name for one it
        // does not know.
        $infoTitles = InfoCommand::linkableTitles();

        return $this->render('admin/links.html.twig', [
            'summary' => $summary,
            'titles' => $titles,
            'info_titles' => $infoTitles,
            'by_kind' => self::clicksByKind($summary),
            'recent' => $recent,
        ]);
    }

    #############
    # Schedule
    #############

    /** Entries drawn on /admin/bookings-log — a busy weekend is a few dozen, so roughly a month. */
    private const BOOKING_LOG_SHOWN = 400;

    /**
     * Every hour booked, refused or removed, and by whom.
     *
     * `scheduled_set` is hard-deleted, so «я бронював, а броні немає» had no answer: on
     * 25.10.2026 a resident's three weekend hours were simply not there and nothing could
     * say whether he had removed them or the rules had refused them. ROLE_ADMIN, like the
     * schedule it explains; GET only, because a journal that can be edited is not one.
     */
    #[Route('/admin/bookings-log', name: 'app_admin_booking_log', methods: [Request::METHOD_GET])]
    public function bookingLog(BookingLogRepository $log): Response
    {
        return $this->render('admin/booking_log.html.twig', [
            'entries' => $log->latest(self::BOOKING_LOG_SHOWN),
            'total' => $log->total(),
            'shown' => self::BOOKING_LOG_SHOWN,
        ]);
    }

    #[Route('/admin/schedule', name: 'app_admin_schedule')]
    public function schedule(): Response
    {
        $fieldNames = ScheduledSet::$dataTableFields;

        array_map(function ($k) use (&$dataTableColumnData) {
            $dataTableColumnData[] = ['data' => $k];
        }, $fieldNames);

        return $this->render('admin/schedule.html.twig', [
            'th_keys' => $fieldNames,
            'dataTableKeys' => $dataTableColumnData,
        ]);
    }

    #[Route('/admin/schedule/data-table', name: 'admin-schedule-data-table', options: ['expose' => true])]
    public function getScheduleDataTable(
        ScheduledSetRepository $repository,
        PavilionPhotoRepository $photoRepository,
        PhotoUploadRequestRepository $requestRepository,
        PavilionPhotoService $photoService,
        AccountRepository $accountRepository,
        Request $request,
    ) {
        $dataTable = $repository
            ->getDataTablesData($request->request->all());

        $this->attachPhotoInfo($dataTable, $photoRepository, $requestRepository, $photoService);
        $this->attachVoteBlockCount($dataTable, $accountRepository);

        return $this->json(
            array_merge(
                [
                    "draw" => $request->request->get('draw'),
                    "recordsTotal" => $repository
                        ->getDataTablesData($request->request->all(), true, true),
                    "recordsFiltered" => $repository
                        ->getDataTablesData($request->request->all(), true)
                ],
                ['data' => $dataTable]
            )
        );
    }

    /**
     * Decorate schedule rows with the booker's community-vote-block tally. Rows carry only
     * account_number, so we map counts by that in one query rather than per-row lookups.
     */
    private function attachVoteBlockCount(array &$rows, AccountRepository $accountRepository): void
    {
        if (!$rows) {
            return;
        }

        $counts = [];
        foreach ($accountRepository->createQueryBuilder('a')
                     ->select('a.account_number AS an', 'a.vote_block_count AS c')
                     ->andWhere('a.vote_block_count > 0')
                     ->getQuery()->getResult() as $r) {
            $counts[(string)$r['an']] = (int)$r['c'];
        }

        foreach ($rows as &$row) {
            $row['vote_blocks'] = $counts[(string)($row['account_number'] ?? '')] ?? 0;
        }
        unset($row);
    }

    /**
     * Decorate schedule rows with the photo/status of the session each hour belongs to.
     */
    private function attachPhotoInfo(
        array &$rows,
        PavilionPhotoRepository $photoRepository,
        PhotoUploadRequestRepository $requestRepository,
        PavilionPhotoService $photoService,
    ): void {
        if (!$rows) {
            return;
        }

        $obligationStart = $photoService->obligationStartAt();

        // We don't have account_id in the result rows (just account_number).
        // Fetch all PavilionPhoto + all requests once and match by account_number+pavilion+window.
        // Both open and resolved requests are loaded: a resolved request with no photo on file
        // (blocked then forgiven / bulk-unblocked) must render distinctly from a session still
        // awaiting a photo — otherwise both look like "⏳ Очікує".
        $em = $photoRepository->createQueryBuilder('p')->getEntityManager();
        $photos = $em->createQuery(
            'SELECT p, a FROM App\Entity\PavilionPhoto p JOIN p.account a'
        )->getResult();
        $requests = $em->createQuery(
            'SELECT r, a FROM App\Entity\PhotoUploadRequest r JOIN r.account a'
        )->getResult();

        $photosByKey = [];
        /** @var \App\Entity\PavilionPhoto $photo */
        foreach ($photos as $photo) {
            $photosByKey[$photo->getAccount()->getAccountNumber() . ':' . $photo->getPavilion()][] = $photo;
        }
        $reqsByKey = [];
        /** @var \App\Entity\PhotoUploadRequest $req */
        foreach ($requests as $req) {
            $reqsByKey[$req->getAccount()->getAccountNumber() . ':' . $req->getPavilion()][] = $req;
        }

        foreach ($rows as &$row) {
            $row['photo_url'] = null;
            $row['photo_status'] = 'legacy';

            $accountNumber = $row['account_number'] ?? null;
            $pavilion = $row['pavilion'] ?? null;
            $scheduledAtStr = $row['scheduled_at'] ?? null;
            if (!$accountNumber || $pavilion === null || !$scheduledAtStr) {
                continue;
            }
            try {
                $scheduledAt = new \DateTime($scheduledAtStr);
            } catch (\Throwable) {
                continue;
            }

            $key = $accountNumber . ':' . $pavilion;
            $sessionEnd = (clone $scheduledAt)->modify('+1 hour');

            if ($sessionEnd <= $obligationStart) {
                $row['photo_status'] = 'legacy';
                continue;
            }

            $matchedPhoto = null;
            foreach ($photosByKey[$key] ?? [] as $photo) {
                if ($photo->getSessionStartAt() <= $scheduledAt && $photo->getSessionEndAt() > $scheduledAt) {
                    $matchedPhoto = $photo;
                    break;
                }
            }
            if ($matchedPhoto) {
                $row['photo_url'] = $matchedPhoto->getFilePath();
                $row['photo_status'] = 'uploaded';
                continue;
            }

            $matchedReq = null;
            foreach ($reqsByKey[$key] ?? [] as $req) {
                if ($req->getSessionStartAt() <= $scheduledAt && $req->getSessionEndAt() > $scheduledAt) {
                    $matchedReq = $req;
                    break;
                }
            }
            if ($matchedReq) {
                if ($matchedReq->getResolvedAt() !== null) {
                    // Request closed but no photo on file (the photo case is handled above):
                    // session was blocked then forgiven / bulk-unblocked without an upload.
                    $row['photo_status'] = 'forgiven';
                } else {
                    $row['photo_status'] = $matchedReq->getBlockedAt() ? 'blocked' : 'pending';
                }
                continue;
            }

            if ($scheduledAt > new \DateTime()) {
                $row['photo_status'] = 'future';
            } else {
                $row['photo_status'] = 'pending';
            }
        }
    }

    #############
    # Photo Upload Requests
    #############

    #[Route('/admin/photo-requests', name: 'app_admin_photo_requests')]
    public function photoRequests(PhotoUploadRequestRepository $requestRepository, PavilionPhotoRepository $photoRepository): Response
    {
        $open = $requestRepository->findOpen();
        // Sessions resolved within the last 14 days too, for context.
        $recent = $requestRepository->createQueryBuilder('r')
            ->andWhere('r.resolved_at IS NOT NULL')
            ->andWhere('r.resolved_at >= :since')
            ->setParameter('since', (new \DateTime())->modify('-14 days'))
            ->orderBy('r.resolved_at', 'DESC')
            ->setMaxResults(50)
            ->getQuery()->getResult();

        $allPhotos = $photoRepository->findAll();

        $photosByKey = [];
        foreach ($allPhotos as $photo) {
            $key = $photo->getAccount()->getId() . ':' . $photo->getPavilion() . ':' . $photo->getSessionStartAt()->format('Y-m-d H:i');
            $photosByKey[$key] = $photo;
        }

        // For each open request, find any photo this account uploaded on the same
        // calendar day in the same pavilion. Lets admin close the request using an
        // adjacent-session photo when the family-pair edge case happens.
        $candidatePhotosByReq = [];
        foreach ($open as $req) {
            $candidates = [];
            $reqDay = $req->getSessionStartAt()->format('Y-m-d');
            foreach ($allPhotos as $photo) {
                if ($photo->getAccount()->getId() !== $req->getAccount()->getId()) {
                    continue;
                }
                if ($photo->getPavilion() !== $req->getPavilion()) {
                    continue;
                }
                if ($photo->getSessionStartAt()->format('Y-m-d') !== $reqDay) {
                    continue;
                }
                $candidates[] = $photo;
            }
            $candidatePhotosByReq[$req->getId()] = $candidates;
        }

        return $this->render('admin/photo-requests.html.twig', [
            'open' => $open,
            'recent' => $recent,
            'photosByKey' => $photosByKey,
            'candidatePhotosByReq' => $candidatePhotosByReq,
        ]);
    }

    #[Route('/admin/photo-requests/{id}/resolve', name: 'app_admin_photo_request_resolve', methods: [Request::METHOD_POST])]
    public function resolvePhotoRequest(
        int $id,
        PhotoUploadRequestRepository $requestRepository,
        PavilionPhotoService $photoService,
    ): JsonResponse {
        $req = $requestRepository->find($id);
        if (!$req) {
            return $this->json(['ok' => false, 'error' => 'not found'], Response::HTTP_NOT_FOUND);
        }
        if ($req->isOpen()) {
            $photoService->resolveRequest($req, SchedulePavilionService::createNewDate());
        }
        return $this->json(['ok' => true]);
    }

    #############
    # Telegram Users
    #############
    #############
    # Об'єкти нерухомості — the register of properties, next to the register of people
    #############

    /**
     * Every property in the house, with its owners and its owner-group.
     *
     * `/admin/users` answers "who is this person and what do they owe"; this answers "what
     * is this object and who stands behind it". They are different questions and the panel
     * had only the first, which meant an object nobody had linked themselves to could not
     * be looked at at all — and those are exactly the ones nobody is chasing for the debt.
     *
     * Rendered server-side rather than as another DataTable: 172 rows is small enough that
     * paging is machinery for nothing, and a plain page with a filter box works on the
     * phone this is read on without a JS build step behind every change.
     */
    /** Objects shown per page. The register is read on a phone; 60 cards is about 150 KB. */
    private const OBJECTS_PER_PAGE = 60;

    /** Rows the object picker returns per page; it pages on scroll, it does not cap. */
    private const OBJECTS_SEARCH_LIMIT = 30;

    #[Route('/admin/objects', name: 'app_admin_objects', methods: [Request::METHOD_GET])]
    public function objects(Request $request, PropertyRegistry $registry): Response
    {
        $rows = $registry->overview();

        // Arriving from a person's card: /admin/objects?object=<особовий рахунок>. It has
        // always meant "find this one", and now that the search runs on the server it is
        // simply the search term — still visible in the box, still clearable.
        $query = trim((string)($request->query->get('q') ?? $request->query->get('object') ?? ''));
        $chip = trim((string)$request->query->get('chip'));
        $house = trim((string)$request->query->get('house'));

        $found = PropertyRegistry::narrow($rows, $query, $chip, $house);

        // The whole register grew from 172 objects to 966 when the ОСББ's own file was
        // imported, and every card was being rendered: 2.4 MB of HTML and a page 117 000
        // pixels tall, opened from a phone. Paging is shown, never silent — «показано
        // 1–60 з 966» — because a filter that hides rows without saying so is how "я не
        // знайшла" turns into "його немає в системі".
        $pages = max(1, (int)ceil(count($found) / self::OBJECTS_PER_PAGE));
        $page = max(1, min((int)$request->query->get('page', 1), $pages));
        $offset = ($page - 1) * self::OBJECTS_PER_PAGE;

        return $this->render('admin/objects.html.twig', [
            'rows' => array_slice($found, $offset, self::OBJECTS_PER_PAGE),
            'stats' => $registry->stats($rows),
            'houses' => $registry->houses($rows),
            'found' => count($found),
            'total' => count($rows),
            'page' => $page,
            'pages' => $pages,
            'from' => $found === [] ? 0 : $offset + 1,
            'to' => min($offset + self::OBJECTS_PER_PAGE, count($found)),
            'q' => $query,
            'chip' => $chip,
            'house' => $house,
            // The template names sibling objects, and the label rules live in one place.
            'registry' => $registry,
        ]);
    }

    /**
     * The object picker behind the linking forms on a resident's card.
     *
     * Those forms used to be a bare text box: the accountant had to know the особовий
     * рахунок by heart or open the register in another tab, copy the number and come back
     * — and a typo attaches a person to somebody else's flat silently, because a рахунок
     * that exists is a рахунок that is accepted. Searching by «85», «комірчина» or
     * «Козацька 19» and picking a line that spells out the address removes both the trip
     * and the class of mistake.
     *
     * Deliberately the same rules as the register itself (`PropertyRegistry::narrow`), so
     * a word that finds an object on /admin/objects finds it here — the accountant's file
     * says «паркінг», the bot says «паркомісце», the ОСББ register says «Комора».
     */
    #[Route('/admin/objects/search', name: 'app_admin_objects_search', methods: [Request::METHOD_GET])]
    public function objectsSearch(Request $request, PropertyRegistry $registry): JsonResponse
    {
        $query = trim((string)$request->query->get('q'));
        $found = PropertyRegistry::narrow($registry->overview(), $query, '', '');

        // Paged, not capped. The first shape answered the first thirty and said how many
        // it had matched, which on an empty search reads as «у нас тільки тридцять
        // квартир» — the register is 966 and the picker is now the only way an object is
        // ever chosen, so all of it has to be reachable. Scrolling the dropdown asks for
        // the next page; nothing is loaded until somebody scrolls that far.
        $page = max(1, (int)$request->query->get('page', 1));
        $offset = ($page - 1) * self::OBJECTS_SEARCH_LIMIT;

        $results = [];

        foreach (array_slice($found, $offset, self::OBJECTS_SEARCH_LIMIT) as $row) {
            /** @var Account $account */
            $account = $row['account'];
            $owners = count($row['owners'] ?? []);

            $results[] = [
                'id' => $account->getAccountNumber(),
                // The number alone is what the old box asked for and what nobody can
                // check; the address is how the accountant knows the object.
                'text' => sprintf(
                    '%s · %s · %s%s',
                    $account->getAccountNumber(),
                    $row['place'] ?? '',
                    $row['type_label'] ?? '',
                    $owners === 0 ? ' · ❓ без власника' : sprintf(' · 👤 %d', $owners),
                ),
            ];
        }

        return $this->json([
            'results' => $results,
            'pagination' => ['more' => $offset + count($results) < count($found)],
            // The count is drawn above the list as «знайдено N» — a picker that shows part
            // of a set and says nothing about the rest is how "я не знайшла" happens.
            'total' => count($found),
        ]);
    }

    /**
     * One property, on a page of its own.
     *
     * The register is a list — 173 cards, filters, counters — and it was also carrying the
     * forms for every one of them. Arriving from a link meant landing on the whole list
     * with one card in it, filters and all. Same split as people: the register answers
     * "which objects", the page answers "this object".
     */
    #[Route('/admin/objects/{id}', name: 'app_admin_object', requirements: ['id' => '\d+'], methods: [Request::METHOD_GET])]
    public function object(
        int $id,
        AccountRepository $accountRepository,
        PropertyRegistry $registry,
        OwnerGroupService $ownerGroups,
        DebtPolicy $debtPolicy,
        BlockReasonResolver $blockReasonResolver,
        ComplaintRepository $complaints,
        TariffRepository $tariffRepository,
        ExpectedResidentRepository $expectedResidents,
        EntityManagerInterface $em,
        CarPlateRepository $carPlates,
        AdminActionLogRepository $actionLog,
        ActionLogView $actionView,
        PropertyExtractService $extracts,
    ): Response {
        $account = $accountRepository->find($id);

        if (!$account instanceof Account) {
            throw $this->createNotFoundException('Немає такого об’єкта');
        }

        $siblings = $ownerGroups->siblings($account);
        $extractHistory = $extracts->historyFor($account);

        return $this->render('admin/object.html.twig', [
            'account' => $account,
            'registry' => $registry,
            'threshold' => $debtPolicy->getThresholdFor($account),
            'tariff' => (float)$tariffRepository->getOrCreate($em)->getPricePerMeter(),
            'block' => $blockReasonResolver->resolve($account),
            'owners' => $registry->ownersOf($account),
            'siblings' => $siblings,
            'groupDebt' => array_reduce(
                $siblings,
                static fn (float $carry, Account $s): float => $carry + (float)($s->getDebt() ?? 0),
                (float)($account->getDebt() ?? 0),
            ),
            'complaints' => $complaints->findByAccount($account),
            'expected' => $expectedResidents->forAccount($account),
            'cars' => $carPlates->forAccount($account),
            'history' => $this->statusLogRepository->findRecentForAccount($account, 10),
            'actions' => $actionView->present($actionLog->forAccount($id, 20), $id),
            'extractHistory' => $extractHistory,
            'extractMissing' => array_values(array_map(
                static fn (PropertyExtract $e): ?int => $e->getId(),
                array_filter($extractHistory, static fn (PropertyExtract $e): bool => $extracts->path($e) === null),
            )),
        ]);
    }

    /**
     * "Це той самий власник" — merge two objects into one owner group.
     *
     * A plain form post rather than the JSON endpoint the users page uses, because this
     * page has no JavaScript of its own. Both go through OwnerGroupService.
     */
    /*
     * There is no `objectsCreate` here any more (08.09.2026).
     *
     * The register of objects is the ОСББ's, imported whole by `objects:import-registry`:
     * 966 rows with their площа and their type, and every object anybody is linked to came
     * from it. A row created by hand arrives without площа — so its blocking threshold
     * quietly falls back to the flat `DEBT_BLOCK_THRESHOLD` rather than
     * `area × tariff × 1.5` — and a mistyped особовий рахунок is a row the debt import will
     * never match, which reads on every screen as an object that owes nothing rather than
     * as one whose arrears reach nobody. Иван's call: the file is the source, so the file
     * is the only way in.
     *
     * The five objects on prod with no площа are exactly the leftovers of the old form and
     * of the days before that import; not one of them has a resident linked to it.
     */
    /**
     * Correct what kind of property an object is.
     *
     * The type used to be recomputed from the особовий рахунок on every read, so a row with
     * a mistyped number was permanently the wrong kind of thing and nobody could say
     * otherwise. It decides the label on the public debtors' board, the address in a
     * complaint posted to the residents' chat and the right to book the pavilion, so it is
     * worth being able to fix by hand.
     */
    #[Route('/admin/objects/type', name: 'app_admin_objects_type', methods: [Request::METHOD_POST])]
    public function objectsSetType(
        Request $request,
        AccountRepository $accountRepository,
        EntityManagerInterface $em,
    ): Response {
        $account = $accountRepository->find((int)$request->request->get('account_id'));
        $type = (string)$request->request->get('unit_type');

        if (!$account instanceof Account) {
            $this->addFlash('error', 'Об’єкт не знайдено.');

            return $this->redirectToRoute('app_admin_objects');
        }

        if (!isset(Account::UNIT_TYPES[$type])) {
            $this->addFlash('error', 'Невідомий тип об’єкта.');

            return $this->redirectToRoute('app_admin_objects');
        }

        $account->setUnitType($type);
        $em->flush();

        $this->addFlash('notice', sprintf(
            '%s — тепер %s.',
            $account->getAccountNumber(),
            Account::UNIT_TYPES[$type],
        ));

        return $this->redirectToRoute('app_admin_object', ['id' => $account->getId()]);
    }

    /**
     * Write down a phone the ОСББ says belongs to this object, before its owner is in the bot.
     *
     * The link then happens by itself: the next time that number reaches the bot —
     * through /phone, or on any screen at all if it is already saved — `resolveAccount()`
     * finds this row and attaches the person to this object. Nobody has to notice they
     * arrived and link them by hand, which is what stood between буд. 19, кв. 50 and its
     * 16 314 грн of arrears on 21.09.2026.
     *
     * A duplicate is refused **by name**, not by letting the unique index throw: a person
     * belongs to one object, so the same number on two of them is a question only a human
     * can answer, and the accountant needs to be told which object already has it.
     */
    #[Route('/admin/objects/expected/add', name: 'app_admin_objects_expected_add', methods: [Request::METHOD_POST])]
    public function objectsExpectedAdd(
        Request $request,
        AccountRepository $accountRepository,
        ExpectedResidentRepository $expectedResidents,
        PropertyRegistry $registry,
        EntityManagerInterface $em,
    ): Response {
        $account = $accountRepository->find((int)$request->request->get('account_id'));
        $phone = trim((string)$request->request->get('phone'));
        $fullName = trim((string)$request->request->get('full_name'));

        if (!$account instanceof Account) {
            $this->addFlash('error', 'Об’єкт не знайдено.');

            return $this->redirectToRoute('app_admin_objects');
        }

        if (PhoneKey::of($phone) === '') {
            $this->addFlash('error', 'Це не схоже на номер телефону — потрібно щонайменше 9 цифр.');

            return $this->redirectToRoute('app_admin_object', ['id' => $account->getId()]);
        }

        $existing = $expectedResidents->findByPhone($phone);
        if ($existing instanceof ExpectedResident) {
            $holder = $existing->getAccount();
            $this->addFlash('error', sprintf(
                'Цей номер уже записано за об’єктом %s (%s)%s.',
                $holder instanceof Account ? $registry->place($holder) : '—',
                $holder?->getAccountNumber() ?? '—',
                $existing->isClaimed() ? ' — і мешканець уже за ним прийшов' : '',
            ));

            return $this->redirectToRoute('app_admin_object', ['id' => $account->getId()]);
        }

        $em->persist(new ExpectedResident(
            $account,
            $phone,
            $fullName === '' ? null : $fullName,
            $this->getUser()?->getUserIdentifier(),
        ));
        $em->flush();

        $this->addFlash('notice', sprintf(
            'Записано: %s чекає на цьому об’єкті. Щойно цей номер з’явиться в боті — прив’яжеться сам.',
            $fullName === '' ? $phone : sprintf('%s (%s)', $fullName, $phone),
        ));

        return $this->redirectToRoute('app_admin_object', ['id' => $account->getId()]);
    }

    /**
     * Take a number back off an object.
     *
     * A claimed row is left alone: it is the record that somebody really did arrive on
     * that number, and deleting it would take away the only evidence the pre-registration
     * ever worked. Unlinking the person who arrived is a separate button on their card,
     * where it says what it costs.
     */
    #[Route('/admin/objects/expected/remove', name: 'app_admin_objects_expected_remove', methods: [Request::METHOD_POST])]
    public function objectsExpectedRemove(
        Request $request,
        ExpectedResidentRepository $expectedResidents,
        EntityManagerInterface $em,
    ): Response {
        $expected = $expectedResidents->find((int)$request->request->get('expected_id'));

        if (!$expected instanceof ExpectedResident) {
            $this->addFlash('error', 'Запис не знайдено.');

            return $this->redirectToRoute('app_admin_objects');
        }

        $accountId = $expected->getAccount()?->getId();

        if ($expected->isClaimed()) {
            $this->addFlash('error', 'За цим номером мешканець уже прийшов — запис залишається як свідчення. Відв’язати людину можна в її картці.');

            return $accountId
                ? $this->redirectToRoute('app_admin_object', ['id' => $accountId])
                : $this->redirectToRoute('app_admin_objects');
        }

        $phone = $expected->getPhone();
        $em->remove($expected);
        $em->flush();

        $this->addFlash('notice', sprintf('Номер %s більше не очікується на цьому об’єкті.', $phone));

        return $accountId
            ? $this->redirectToRoute('app_admin_object', ['id' => $accountId])
            : $this->redirectToRoute('app_admin_objects');
    }

    #[Route('/admin/objects/group/link', name: 'app_admin_objects_group_link', methods: [Request::METHOD_POST])]
    public function objectsGroupLink(
        Request $request,
        AccountRepository $accountRepository,
        OwnerGroupService $ownerGroups,
    ): Response {
        $source = $accountRepository->find((int)$request->request->get('account_id'));
        $partnerNumber = trim((string)$request->request->get('partner_account_number'));
        $partner = $partnerNumber === ''
            ? null
            : $accountRepository->findOneBy(['account_number' => $partnerNumber]);

        if (!$source instanceof Account) {
            $this->addFlash('error', 'Об’єкт не знайдено.');
        } elseif (!$partner instanceof Account) {
            $this->addFlash('error', sprintf('Особового рахунку «%s» немає в базі бота.', $partnerNumber));
        } else {
            $error = $ownerGroups->link($source, $partner);

            $error === null
                ? $this->addFlash('notice', sprintf(
                    'Об’єднано: %s і %s — тепер це один власник.',
                    $source->getAccountNumber(),
                    $partner->getAccountNumber(),
                ))
                : $this->addFlash('error', $error);
        }

        return $source instanceof Account
            ? $this->redirectToRoute('app_admin_object', ['id' => $source->getId()])
            : $this->redirectToRoute('app_admin_objects');
    }

    #[Route('/admin/objects/group/unlink', name: 'app_admin_objects_group_unlink', methods: [Request::METHOD_POST])]
    public function objectsGroupUnlink(
        Request $request,
        AccountRepository $accountRepository,
        OwnerGroupService $ownerGroups,
    ): Response {
        $account = $accountRepository->find((int)$request->request->get('account_id'));

        if (!$account instanceof Account) {
            $this->addFlash('error', 'Об’єкт не знайдено.');

            return $this->redirectToRoute('app_admin_objects');
        }

        $error = $ownerGroups->unlink($account);

        $error === null
            ? $this->addFlash('notice', sprintf('%s відв’язано від групи.', $account->getAccountNumber()))
            : $this->addFlash('error', $error);

        return $this->redirectToRoute('app_admin_object', ['id' => $account->getId()]);
    }

    #[Route('/admin/users', name: 'app_admin_users')]
    public function users(
        EntityManagerInterface $em,
        AccountRepository $accountRepository,
        TelegramUserRepository $repository,
    ): Response
    {
        $fieldNames = TelegramUser::$dataTableFields;
        $fieldNames[] = 'action';
        // Appended LAST on purpose: telegram_users.js columnDefs target columns by index
        // (5,6,7,8,10,16), so a new column must not shift those — it goes after `action`.
        $fieldNames[] = 'vote_blocks';
        // Same rule again: appended after vote_blocks so the indexed columnDefs keep
        // pointing at the columns they were written for.
        $fieldNames[] = 'role';
        // And again. ПІБ is drawn inside the name cell rather than as a column of its own
        // — see telegram_users.js — but it still has to travel in the row payload.
        $fieldNames[] = 'full_name';

        array_map(function ($k) use (&$dataTableColumnData) {
            $dataTableColumnData[] = ['data' => $k];
        }, $fieldNames);

        $residents = $repository->countByHouse();

        return $this->render('admin/telegram-users.html.twig', [
            'th_keys' => $fieldNames,
            'dataTableKeys' => $dataTableColumnData,
            // For the per-building filter row. Derived from the data — a hardcoded list
            // silently drops a building the day one appears — and counting *residents*,
            // not objects: this table lists people, and a chip promising the flat count
            // next to a longer list of people is a small lie about the filter.
            'houses' => array_map(
                static fn (string $house): array => [
                    'house' => $house,
                    'count' => $residents[$house] ?? 0,
                ],
                $accountRepository->distinctHouseNumbers(),
            ),
        ]);
    }

    #############
    # Картка мешканця — a page, not a modal
    #############

    /**
     * One resident, on a page of their own.
     *
     * This was a modal: a narrow column over the table, unreadable on anything, and — the
     * part that actually cost time — it had no address. Close it and there was no way back
     * except finding the row again in a server-side table of 453 people. A card that other
     * screens link to (the objects register names its owners) has to be somewhere you can
     * link *to*.
     *
     * Every action on it is its own small form posting to its own endpoint, instead of one
     * JSON payload that meant "save the whole person" — so moving somebody to another flat
     * can no longer happen as a side effect of correcting their площа.
     */
    #[Route('/admin/users/{id}', name: 'app_admin_resident', requirements: ['id' => '\d+'], methods: [Request::METHOD_GET])]
    public function resident(
        int $id,
        TelegramUserRepository $repository,
        DebtPolicy $debtPolicy,
        BlockReasonResolver $blockReasonResolver,
        PropertyRegistry $registry,
        OwnerGroupService $ownerGroups,
        TariffRepository $tariffRepository,
        EntityManagerInterface $em,
        ScheduledSetRepository $scheduledSetRepository,
        CarPlateRepository $carPlates,
        AdminActionLogRepository $actionLog,
        ActionLogView $actionView,
        PropertyExtractService $extracts,
        ?PersonDocumentService $personDocs = null,
    ): Response {
        $user = $repository->find($id);

        if (!$user instanceof TelegramUser) {
            throw $this->createNotFoundException('Немає такого мешканця');
        }

        $account = $user->getAccount();
        $siblings = $account ? $ownerGroups->siblings($account) : [];

        return $this->render('admin/resident.html.twig', [
            'user' => $user,
            'account' => $account,
            'threshold' => $account ? $debtPolicy->getThresholdFor($account) : null,
            'tariff' => (float)$tariffRepository->getOrCreate($em)->getPricePerMeter(),
            'block' => $blockReasonResolver->resolve($account),
            'siblings' => $siblings,
            'extracts' => $account ? $extracts->forAccounts([$account, ...$siblings]) : [],
            'personDocs' => $personDocs !== null && $this->isGranted('ROLE_ADMIN') ? $personDocs->forPerson($user) : [],
            'registry' => $registry,
            'history' => $account ? $this->statusLogRepository->findRecentForAccount($account, 10) : [],
            'roommates' => $account
                ? array_values(array_filter(
                    $account->getUsers()->toArray(),
                    static fn (TelegramUser $u): bool => $u->getId() !== $user->getId(),
                ))
                : [],
            // Only for the unlink warning: a booking outlives the link to the flat, and
            // the gate's board would then read «❓ без особового рахунку» for an hour
            // somebody has actually reserved.
            'upcomingBookings' => $account ? count($scheduledSetRepository->getOwn($user)) : 0,
            'cars' => $carPlates->forResident($user),
            'actions' => $actionView->present($actionLog->forUser($id, 20)),
        ]);
    }

    /**
     * ПІБ as the ОСББ's registry spells it.
     *
     * Separate from the Telegram name on purpose: that one is whatever the person chose to
     * call themselves, and it is how the accountant recognises who is writing in the chat.
     * The registry name is what matches a квитанція. Both are true about the same person.
     */
    #[Route('/admin/users/{id}/name', name: 'app_admin_resident_name', requirements: ['id' => '\d+'], methods: [Request::METHOD_POST])]
    public function residentName(int $id, Request $request, TelegramUserRepository $repository, EntityManagerInterface $em): Response
    {
        $user = $this->residentOr404($id, $repository);
        $user->setFullName((string)$request->request->get('full_name'));
        $em->flush();

        $this->addFlash('notice', $user->getFullName() === null
            ? 'ПІБ очищено — показуємо ім’я з Telegram.'
            : 'ПІБ збережено: ' . $user->getFullName());

        return $this->redirectToRoute('app_admin_resident', ['id' => $id]);
    }

    /** Who this person is to the flat — owner / family / tenant. */
    #[Route('/admin/users/{id}/role', name: 'app_admin_resident_role', requirements: ['id' => '\d+'], methods: [Request::METHOD_POST])]
    public function residentRole(int $id, Request $request, TelegramUserRepository $repository, EntityManagerInterface $em): Response
    {
        $user = $this->residentOr404($id, $repository);
        $user->setRole(($role = (string)$request->request->get('role')) === '' ? null : $role);
        $em->flush();

        $this->addFlash('notice', 'Роль оновлено: ' . $user->getRoleLabel());

        return $this->redirectToRoute('app_admin_resident', ['id' => $id]);
    }

    /** The flat's own fields. Never the особовий рахунок — that is a move, and it has its own form. */
    #[Route('/admin/users/{id}/account', name: 'app_admin_resident_account', requirements: ['id' => '\d+'], methods: [Request::METHOD_POST])]
    public function residentAccount(int $id, Request $request, TelegramUserRepository $repository, EntityManagerInterface $em): Response
    {
        $user = $this->residentOr404($id, $repository);
        $account = $user->getAccount();

        if (!$account instanceof Account) {
            $this->addFlash('error', 'У мешканця немає особового рахунку — спершу прив’яжіть його.');

            return $this->redirectToRoute('app_admin_resident', ['id' => $id]);
        }

        $account
            ->setHouseNumber(trim((string)$request->request->get('house_number')))
            ->setApartmentNumber(trim((string)$request->request->get('apartment_number')))
            ->setStreet(trim((string)$request->request->get('street')) ?: 'Козацька');

        // Blank or nonsense leaves the stored area alone: the registry import is the real
        // source, and a typo here silently changes the block threshold for the whole flat.
        $area = trim(str_replace(',', '.', (string)$request->request->get('area')));

        if ($area !== '' && is_numeric($area) && (float)$area > 0) {
            $account->setArea(number_format((float)$area, 2, '.', ''));
        }

        $em->flush();
        $this->addFlash('notice', 'Дані об’єкта збережено.');

        return $this->redirectToRoute('app_admin_resident', ['id' => $id]);
    }

    /** Block or unblock, with every side effect, through the one service that knows them. */
    #[Route('/admin/users/{id}/status', name: 'app_admin_resident_status', requirements: ['id' => '\d+'], methods: [Request::METHOD_POST])]
    public function residentStatus(
        int $id,
        Request $request,
        TelegramUserRepository $repository,
        AccountAccessService $access,
    ): Response {
        $user = $this->residentOr404($id, $repository);
        $account = $user->getAccount();

        if (!$account instanceof Account) {
            $this->addFlash('error', 'У мешканця немає особового рахунку.');

            return $this->redirectToRoute('app_admin_resident', ['id' => $id]);
        }

        $reason = (string)$request->request->get('reason') ?: null;

        $error = $request->request->get('action') === 'block'
            ? $access->block($account, $reason)
            : $access->unblock($account, $reason);

        $error === null
            ? $this->addFlash('notice', 'Статус змінено, мешканців сповіщено.')
            : $this->addFlash('error', $error);

        return $this->redirectToRoute('app_admin_resident', ['id' => $id]);
    }

    /**
     * Remove somebody from the residents' chat, or let them back in.
     *
     * The same call the console command makes — one path, one log line. Kicking and
     * banning are separate buttons rather than one control with a checkbox, because the
     * two are easy to confuse and the expensive mistake is one-directional: a ban meant
     * as "leave and cool off" keeps a neighbour out of the house chat until somebody
     * remembers to lift it.
     */
    #[Route('/admin/users/{id}/chat', name: 'app_admin_resident_chat', requirements: ['id' => '\d+'], methods: [Request::METHOD_POST])]
    public function residentChatModeration(
        int $id,
        Request $request,
        TelegramUserRepository $repository,
        ResidentChatService $residentChat,
        Nutgram $bot,
    ): Response {
        $user = $this->residentOr404($id, $repository);
        $action = (string)$request->request->get('action');
        $reason = trim((string)$request->request->get('reason')) ?: null;

        $allowed = [
            ResidentChatService::MODERATION_KICK,
            ResidentChatService::MODERATION_BAN,
            ResidentChatService::MODERATION_UNBAN,
        ];

        if (!in_array($action, $allowed, true)) {
            $this->addFlash('error', 'Невідома дія.');

            return $this->redirectToRoute('app_admin_resident', ['id' => $id]);
        }

        try {
            $said = $residentChat->moderate($bot, $user, $action, $reason, (string)$this->getUser()?->getUserIdentifier());

            if ($request->request->get('notify')) {
                $residentChat->tellAboutModeration($bot, $user, $action, $reason);
            }

            $this->addFlash('notice', $said);
        } catch (\Throwable $e) {
            $this->addFlash('error', $e->getMessage());
        }

        return $this->redirectToRoute('app_admin_resident', ['id' => $id]);
    }

    /**
     * Move this person to another особовий рахунок.
     *
     * Its own form, on purpose. It used to ride inside the general save — type a different
     * number into the о/р field and the person moved — which is exactly the shape of edit
     * somebody makes by accident while fixing an address. The flat they leave keeps its
     * other residents and its data untouched.
     */
    #[Route('/admin/users/{id}/move', name: 'app_admin_resident_move', requirements: ['id' => '\d+'], methods: [Request::METHOD_POST])]
    public function residentMove(
        int $id,
        Request $request,
        TelegramUserRepository $repository,
        AccountRepository $accountRepository,
        EntityManagerInterface $em,
        LoggerInterface $adminLogger,
    ): Response {
        $user = $this->residentOr404($id, $repository);
        $number = trim((string)$request->request->get('account_number'));

        if ($number === '') {
            $this->addFlash('error', 'Вкажіть особовий рахунок.');

            return $this->redirectToRoute('app_admin_resident', ['id' => $id]);
        }

        $target = $accountRepository->findOneBy(['account_number' => $number]);

        if (!$target instanceof Account) {
            $this->addFlash('error', sprintf(
                'Рахунку %s немає в базі. Створіть об’єкт у розділі «Об’єкти нерухомості», потім поверніться сюди.',
                $number,
            ));

            return $this->redirectToRoute('app_admin_resident', ['id' => $id]);
        }

        $from = $user->getAccount();
        $user->setAccount($target);
        $em->flush();

        $adminLogger->info('Admin account reassignment', [
            'user_id' => $user->getId(),
            'from_account_number' => $from?->getAccountNumber(),
            'to_account_number' => $target->getAccountNumber(),
        ]);

        // A first link and a move are the same write and a different sentence: telling
        // somebody who has just attached a new resident that "the previous account is
        // unchanged" names an account that never existed. The place label comes from the
        // entity, never assembled here — «кв.» hand-built from apartment_number is how a
        // комірчина gets published as a flat.
        $this->addFlash('notice', $from instanceof Account
            ? sprintf(
                'Перенесено на рахунок %s (%s). Попередній рахунок і його мешканці не змінились.',
                $target->getAccountNumber(),
                $target->getPlaceLabel(),
            )
            : sprintf(
                'Прив’язано до рахунку %s (%s). Тепер бот бачить, з якої він квартири.',
                $target->getAccountNumber(),
                $target->getPlaceLabel(),
            ));

        return $this->redirectToRoute('app_admin_resident', ['id' => $id]);
    }

    /** Conditional owners: extra phones the bot recognises as belonging to this flat. */
    #[Route('/admin/users/{id}/phones', name: 'app_admin_resident_phones', requirements: ['id' => '\d+'], methods: [Request::METHOD_POST])]
    public function residentPhones(int $id, Request $request, TelegramUserRepository $repository, EntityManagerInterface $em): Response
    {
        $user = $this->residentOr404($id, $repository);

        $names = (array)$request->request->all('phone_name');
        $values = (array)$request->request->all('phone_value');
        $phones = [];

        foreach ($values as $i => $value) {
            $value = trim((string)$value);

            if ($value === '') {
                continue;
            }

            $phones[] = [
                'property_name' => trim((string)($names[$i] ?? '')) ?: 'Умовний власник',
                'property_value' => $value,
            ];
        }

        $user->setAdditionalPhones($phones);
        $em->flush();

        $this->addFlash('notice', sprintf('Збережено умовних власників: %d.', count($phones)));

        return $this->redirectToRoute('app_admin_resident', ['id' => $id]);
    }

    #[Route('/admin/users/{id}/group/link', name: 'app_admin_resident_group_link', requirements: ['id' => '\d+'], methods: [Request::METHOD_POST])]
    public function residentGroupLink(
        int $id,
        Request $request,
        TelegramUserRepository $repository,
        AccountRepository $accountRepository,
        OwnerGroupService $ownerGroups,
    ): Response {
        $user = $this->residentOr404($id, $repository);
        $account = $user->getAccount();
        $partner = $accountRepository->findOneBy([
            'account_number' => trim((string)$request->request->get('partner_account_number')),
        ]);

        if (!$account instanceof Account || !$partner instanceof Account) {
            $this->addFlash('error', 'Не знайдено рахунок для об’єднання.');

            return $this->redirectToRoute('app_admin_resident', ['id' => $id]);
        }

        $error = $ownerGroups->link($account, $partner);

        $error === null
            ? $this->addFlash('notice', 'Об’єкти об’єднані: тепер це один власник.')
            : $this->addFlash('error', $error);

        return $this->redirectToRoute('app_admin_resident', ['id' => $id]);
    }

    #[Route('/admin/users/{id}/group/unlink', name: 'app_admin_resident_group_unlink', requirements: ['id' => '\d+'], methods: [Request::METHOD_POST])]
    public function residentGroupUnlink(
        int $id,
        Request $request,
        TelegramUserRepository $repository,
        AccountRepository $accountRepository,
        OwnerGroupService $ownerGroups,
    ): Response {
        $this->residentOr404($id, $repository);
        $account = $accountRepository->find((int)$request->request->get('account_id'));

        if (!$account instanceof Account) {
            $this->addFlash('error', 'Об’єкт не знайдено.');

            return $this->redirectToRoute('app_admin_resident', ['id' => $id]);
        }

        $error = $ownerGroups->unlink($account);

        $error === null
            ? $this->addFlash('notice', sprintf('%s відв’язано.', $account->getAccountNumber()))
            : $this->addFlash('error', $error);

        return $this->redirectToRoute('app_admin_resident', ['id' => $id]);
    }

    /**
     * Take a person off their особовий рахунок without putting them on another one.
     *
     * The only way to undo a link used to be to move the person to a *different* existing
     * account, and the move form refuses an empty value — so a resident attached to the
     * wrong flat, or one who has sold theirs, could not be detached at all. Аліна hit this
     * on 08.09.2026 asking «як відв'язати людину від об'єкта»; the answer was that you
     * cannot.
     *
     * Deliberately NOT a delete. The `TelegramUser` row stays, and so do their bookings,
     * complaints and listings: the person really did press /start and really did report
     * that lift, and `/admin/users` must keep showing them — as «⏳ Не прив'язаний», which
     * is what they now are. Deleting rows to express "this link was wrong" would lose the
     * history that explains why it was made.
     *
     * ROLE_ADMIN only, like every other write on this card: this decides whose booking is
     * blocked and who gets into the house chat, which is the accountant's work, not the
     * complaints role's.
     */
    #[Route('/admin/users/{id}/account/unlink', name: 'app_admin_resident_unlink', requirements: ['id' => '\d+'], methods: [Request::METHOD_POST])]
    public function residentUnlink(
        int $id,
        TelegramUserRepository $repository,
        ResidentUnlink $unlink,
        Nutgram $bot,
        LoggerInterface $adminLogger,
    ): Response {
        $user = $this->residentOr404($id, $repository);
        $from = $user->getAccount();

        if (!$from instanceof Account) {
            $this->addFlash('error', 'Цей мешканець і так ні до чого не прив’язаний.');

            return $this->redirectToRoute('app_admin_resident', ['id' => $id]);
        }

        $kicked = $unlink->unlink($bot, $user, 'відвʼязав адміністратор');

        $adminLogger->info('Admin account unlink', [
            'user_id' => $user->getId(),
            'from_account_number' => $from->getAccountNumber(),
            'by' => $this->getUser()?->getUserIdentifier(),
        ]);

        // Says what changed *for the person*, not what changed in the database. The flat
        // itself is untouched and that is the first thing anybody wonders about.
        $this->addFlash('notice', sprintf(
            'Відв’язано від рахунку %s (%s). Рахунок, його борг і решта мешканців не змінились. '
                . 'Ця людина більше не може бронювати альтанку, не бачить боргів і заявок, '
                . 'її номер прибрано з «Родичів» цього рахунку, а в чат мешканців її не пустить%s.',
            $from->getAccountNumber(),
            $from->getPlaceLabel(),
            $kicked ? ' (з чату її щойно видалено)' : '',
        ));

        return $this->redirectToRoute('app_admin_resident', ['id' => $id]);
    }

    private function residentOr404(int $id, TelegramUserRepository $repository): TelegramUser
    {
        $user = $repository->find($id);

        if (!$user instanceof TelegramUser) {
            throw $this->createNotFoundException('Немає такого мешканця');
        }

        return $user;
    }

    #[Route('/admin/users/data-table', name: 'admin-users-data-table', options: ['expose' => true])]
    public function getUsersDataTable(
        TelegramUserRepository $repository,
        AccountRepository $accountRepository,
        DebtPolicy $debtPolicy,
        BlockReasonResolver $blockReasonResolver,
        TariffRepository $tariffRepository,
        EntityManagerInterface $em,
        Request $request,
    ) {
        // Inject tariff + fallback so the repository can build the per-row
        // debt-threshold predicate used by the "Заблоковані за борг" filter.
        $params = $request->request->all();
        $params['_debt_price_per_meter'] = (float)$tariffRepository->getOrCreate($em)->getPricePerMeter();
        $params['_debt_fallback_threshold'] = (float)$debtPolicy->getThreshold();

        $dataTable = $repository->getDataTablesData($params);

        foreach ($dataTable as &$row) {
            $accNum = $row['account_number'] ?? null;
            if ($accNum === null) {
                $row['debt_threshold'] = null;
                $row['block_reason_label'] = null;
                $row['block_reason_details'] = null;
                $row['vote_blocks'] = 0;
                continue;
            }
            $account = $accountRepository->findOneBy(['account_number' => $accNum]);
            $row['debt_threshold'] = $account
                ? number_format($debtPolicy->getThresholdFor($account), 2, '.', '')
                : null;
            $row['vote_blocks'] = $account ? $account->getVoteBlockCount() : 0;
            $reason = $blockReasonResolver->resolve($account);
            $row['block_reason_label'] = $reason['label'] ?? null;
            $row['block_reason_details'] = $reason['details'] ?? null;
        }
        unset($row);

        // Show the label, not the enum value: the column is read by the accountant and
        // the head of the ОСББ, neither of whom should have to translate "tenant".
        foreach ($dataTable as &$row) {
            $row['role'] = TelegramUser::ROLES[$row['role'] ?? ''] ?? '—';
        }
        unset($row);

        // The face, drawn inside the name cell.
        //
        // Carried as plain keys on the row rather than as two more columns: DataTables
        // hands the whole JSON row to a renderer, so this needs no `<th>`, no hidden
        // columnDef and — the part that matters here — no shifting of the indexes every
        // other def in telegram_users.js is written against. `block_reason_label` travels
        // the same way for the same reason.
        //
        // One query for the page, not one per row: 25 rows, ids we already have.
        $ids = array_values(array_filter(array_map(
            static fn (array $row): int => (int)($row['id'] ?? 0),
            $dataTable,
        )));

        $people = [];

        foreach ($ids === [] ? [] : $repository->findBy(['id' => $ids]) as $person) {
            $people[$person->getId()] = $person;
        }

        foreach ($dataTable as &$row) {
            $person = $people[(int)($row['id'] ?? 0)] ?? null;

            $row['avatar'] = $person && $person->getPhotoPath()
                ? $this->generateUrl('app_admin_avatar', ['id' => $person->getId()])
                : null;
            // Over half of them have no photo the bot may have, so the initials are not a
            // rare fallback — they are what most rows render.
            $row['initials'] = $person ? $person->getInitials() : '?';
        }
        unset($row);

        return $this->json(
            array_merge(
                [
                    "draw" => $request->request->get('draw'),
                    "recordsTotal" => $repository->getDataTablesData($params, true, true),
                    "recordsFiltered" => $repository->getDataTablesData($params, true),
                ],
                ['data' => $dataTable]
            )
        );
    }

    #[Route('/admin/debt', name: 'app_admin_debt')]
    public function debt(ImportArchive $archive): Response
    {
        return $this->render('admin/debt.html.twig', [
            'archive' => $archive->recent(ImportArchive::KIND_DEBT),
        ]);
    }

    /**
     * Hand back one archived spreadsheet.
     *
     * Behind ^/admin like everything else — these files carry every account's arrears, so
     * they are exactly as private as the panel that lists them. The filename arrives over
     * HTTP and is validated inside ImportArchive::path(), which also re-checks that the
     * resolved path is still inside the archive directory.
     */
    #[Route('/admin/import-archive/{kind}/{name}', name: 'app_admin_import_archive_download', methods: [Request::METHOD_GET])]
    public function downloadImportArchive(string $kind, string $name, ImportArchive $archive): Response
    {
        $path = $archive->path($kind, $name);

        if ($path === null) {
            throw $this->createNotFoundException('No such archived import');
        }

        return $this->file($path, $name);
    }

    #[Route('/admin/area', name: 'app_admin_area', methods: [Request::METHOD_GET])]
    public function area(EntityManagerInterface $em, ImportArchive $archive): Response
    {
        return $this->renderArea($em, archive: $archive);
    }

    /**
     * Closed for every login since 27.11.2026 (security.yaml denies the path before the
     * catch-all ^/admin): that morning the area registry was uploaded into the debt form and
     * zeroed 438 debts. The house does not change; the owner updates the areas himself with
     * `bin/console area:import-registry`. The action is kept, on the same parser, so the
     * route and its journal label stay what they were if the decision is ever reversed.
     */
    #[Route('/admin/area/upload', name: 'app_admin_area_upload', methods: [Request::METHOD_POST])]
    public function uploadArea(
        Request $request,
        AreaRegistryImport $import,
        EntityManagerInterface $em,
        LoggerInterface $adminLogger,
        ImportArchive $archive,
    ): Response {
        /** @var UploadedFile|null $file */
        $file = $request->files->get('area_file');

        if (!$file || !$file->isValid()) {
            return $this->renderArea($em, ['error' => 'Файл не завантажено або пошкоджено.'], $archive);
        }

        $archive->store($file, ImportArchive::KIND_AREA, $this->getUser()?->getUserIdentifier());

        $parsed = $import->read($file->getPathname());
        $result = $import->apply($parsed['rows']);

        $adminLogger->info('Area upload', [
            'parsed' => count($parsed['rows']),
            'updated' => $result['updated'],
            'not_found' => count($result['not_found']),
            'skipped' => $parsed['skipped'],
        ]);

        return $this->renderArea($em, [
            'success' => sprintf(
                'Опрацьовано рядків: %d. Оновлено акаунтів: %d. Не знайдено в базі: %d. Пропущено (0/нечислових): %d.',
                count($parsed['rows']),
                $result['updated'],
                count($result['not_found']),
                $parsed['skipped']
            ),
            'not_found' => $result['not_found'],
        ], $archive);
    }

    private function renderArea(EntityManagerInterface $em, array $extra = [], ?ImportArchive $archive = null): Response
    {
        $stats = $em->createQuery(
            'SELECT COUNT(a.id) AS total,
                    SUM(CASE WHEN a.area IS NOT NULL AND a.area > 0 THEN 1 ELSE 0 END) AS with_area
             FROM App\Entity\Account a'
        )->getSingleResult();

        return $this->render('admin/area.html.twig', array_merge([
            'total' => (int)$stats['total'],
            'with_area' => (int)$stats['with_area'],
            'archive' => $archive?->recent(ImportArchive::KIND_AREA) ?? [],
        ], $extra));
    }

    #[Route('/admin/tariff', name: 'app_admin_tariff', methods: [Request::METHOD_GET])]
    public function tariff(TariffRepository $tariffRepository, EntityManagerInterface $em, DebtPolicy $debtPolicy): Response
    {
        $tariff = $tariffRepository->getOrCreate($em);
        return $this->render('admin/tariff.html.twig', [
            'tariff' => $tariff,
            'fallback_threshold' => $debtPolicy->getThreshold(),
        ]);
    }

    #[Route('/admin/tariff/save', name: 'app_admin_tariff_save', methods: [Request::METHOD_POST])]
    public function tariffSave(
        Request $request,
        TariffRepository $tariffRepository,
        EntityManagerInterface $em,
        LoggerInterface $adminLogger,
        DebtPolicy $debtPolicy,
    ): Response {
        $raw = trim((string)$request->request->get('price_per_meter', ''));
        $normalized = str_replace(',', '.', $raw);

        if ($normalized === '' || !is_numeric($normalized) || (float)$normalized < 0) {
            $tariff = $tariffRepository->getOrCreate($em);
            return $this->render('admin/tariff.html.twig', [
                'tariff' => $tariff,
                'fallback_threshold' => $debtPolicy->getThreshold(),
                'error' => 'Ціна має бути невідʼємним числом (наприклад, 13.50).',
            ]);
        }

        $tariff = $tariffRepository->getOrCreate($em);
        $old = $tariff->getPricePerMeter();
        $tariff->setPricePerMeter(number_format((float)$normalized, 2, '.', ''));
        $em->flush();

        $adminLogger->info('Admin tariff updated', [
            'old_price' => $old,
            'new_price' => $tariff->getPricePerMeter(),
        ]);

        return $this->render('admin/tariff.html.twig', [
            'tariff' => $tariff,
            'fallback_threshold' => $debtPolicy->getThreshold(),
            'success' => sprintf('Збережено. Нова ціна: %s грн/м². Перерахунок порогів відбудеться при наступному завантаженні файлу боржників.', $tariff->getPricePerMeter()),
        ]);
    }

    #[Route('/admin/debt/example', name: 'app_admin_debt_example')]
    public function debtExample(): Response
    {
        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Боржники');

        $sheet->setCellValue('A1', 'Боржники (приклад файлу для завантаження)');
        $sheet->mergeCells('A1:C1');
        $sheet->getStyle('A1')->getFont()->setBold(true);

        $sheet->setCellValue('A2', '№ кв.');
        $sheet->setCellValue('B2', 'Особ. рах.');
        $sheet->setCellValue('C2', 'Борг');
        $sheet->getStyle('A2:C2')->getFont()->setBold(true);

        $sheet->setCellValue('A3', '74');
        $sheet->setCellValue('B3', '1010074');
        $sheet->setCellValue('C3', 1350.50);

        foreach (['A', 'B', 'C'] as $col) {
            $sheet->getColumnDimension($col)->setAutoSize(true);
        }

        $tmp = tempnam(sys_get_temp_dir(), 'debt_example_');
        (new XlsxWriter($spreadsheet))->save($tmp);
        $content = file_get_contents($tmp);
        @unlink($tmp);

        return new Response(
            $content,
            Response::HTTP_OK,
            [
                'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                'Content-Disposition' => 'attachment; filename="debtors-example.xlsx"',
                'Content-Length' => (string)strlen($content),
            ]
        );
    }

    #[Route('/admin/debt/upload', name: 'app_admin_debt_upload', methods: [Request::METHOD_POST])]
    public function uploadDebt(
        Request $request,
        AccountRepository $accountRepository,
        EntityManagerInterface $em,
        LoggerInterface $adminLogger,
        Nutgram $bot,
        DebtPolicy $debtPolicy,
        PavilionPhotoService $photoService,
        DebtAnnouncer $announcer,
        ImportArchive $archive,
        OwnerGroupService $ownerGroups,
    ): Response
    {
        /** @var UploadedFile|null $file */
        $file = $request->files->get('debt_file');

        if (!$file || !$file->isValid()) {
            return $this->render('admin/debt.html.twig', [
                'archive' => $archive->recent(ImportArchive::KIND_DEBT),
                'result' => [
                    'success' => false,
                    'processed' => 0,
                    'updated' => 0,
                    'not_found' => 0,
                    'reset' => 0,
                    'missing' => ['Файл не завантажено або пошкоджено'],
                ],
            ]);
        }

        $spreadsheet = IOFactory::load($file->getPathname());
        $worksheet = $spreadsheet->getActiveSheet();

        $debtData = [];
        $processed = 0;

        foreach ($worksheet->getRowIterator(3) as $row) {
            $rowIndex = $row->getRowIndex();
            $accountNumber = $worksheet->getCell('B' . $rowIndex)->getValue();
            $debt = $worksheet->getCell('C' . $rowIndex)->getValue();

            if ($accountNumber === null || $debt === null) {
                continue;
            }

            $accountNumber = trim((string)$accountNumber);
            if ($accountNumber === '' || $accountNumber === 'Сума:') {
                continue;
            }

            $debtData[$accountNumber] = (float)$debt;
            $processed++;
        }

        $adminLogger->info('Debt upload: parsed rows', ['count' => $processed]);

        // Is it a debtors file at all? Decided before the first write or message: on
        // 27.11.2026 the area registry went through this form and the reset loop below
        // "paid off" 438 accounts and announced it to the house (DebtFileGuard).
        $allAccounts = $accountRepository->findAll();
        $guard = DebtFileGuard::check($debtData, $allAccounts);

        if ($guard['refusal'] !== null) {
            $adminLogger->warning('Debt upload refused: not a debtors file', [
                'file' => $file->getClientOriginalName(),
                'actor' => $this->getUser()?->getUserIdentifier(),
                'parsed' => $processed,
                'matched' => $guard['matched'],
                'debtors' => $guard['debtors'],
                'would_reset' => $guard['would_reset'],
            ]);

            return $this->render('admin/debt.html.twig', [
                'archive' => $archive->recent(ImportArchive::KIND_DEBT),
                'refused' => $guard['refusal'],
            ]);
        }

        // Keep the spreadsheet before anything is written. Everything downstream
        // overwrites: the debt column is written in place and DebtSnapshot keeps only the
        // totals, so without this the only copy of what the house was billed on lives in
        // the accountant's Telegram history. A refused file is not archived: the archive
        // is the record of what the bot counted debts from.
        $archive->store($file, ImportArchive::KIND_DEBT, $this->getUser()?->getUserIdentifier());

        $updated = 0;
        $notFound = 0;
        $missing = [];
        $missingDebt = 0.0;
        $blocked = 0;

        foreach ($debtData as $accountNumber => $debt) {
            $account = $accountRepository->findOneBy(['account_number' => $accountNumber]);
            if ($account) {
                $account->setDebt((string)$debt);
                $wasActive = $account->isActive();
                $accountThreshold = $debtPolicy->getThresholdFor($account);

                if ($debtPolicy->isOverThreshold($debt, $account)) {
                    $account->setIsActive(false);
                    $em->persist($account);

                    if ($wasActive) {
                        // The audit entry is not optional bookkeeping — it is the only
                        // record of who blocked this account and why, and the unblock
                        // branch below has always written one. Without it a web upload
                        // blocked people silently: on 03.09.2026 an import took the house
                        // from 9 blocked accounts to 22, and account_status_log showed
                        // nothing but unblocks for that whole day. The CLI paths
                        // (debt:import-file, debt:recompute) always logged; only this one
                        // did not, and this is the one the accountant actually uses.
                        $this->statusAuditor->log(
                            $account, true, false,
                            AccountStatusLog::SOURCE_DEBT_IMPORT,
                            'debt',
                            sprintf('web debt upload: debt=%.2f, threshold=%.2f', $debt, $accountThreshold),
                        );
                        $blocked++;
                        foreach ($ownerGroups->recipientsOf($account) as $user) {
                            if ($user->getChatId()) {
                                try {
                                    $bot->sendMessage(
                                        text: OwnerGroupService::objectLine($account) . sprintf(
                                            "🚫 Вас <b>ЗАБЛОКОВАНО</b> через борг: <b>%s грн</b>\n\n"
                                            . "Персональний поріг для вашої квартири: <b>%s грн</b>\n"
                                            . "<i>(площа × тариф ОСББ × 1.5 = 150%% місячної плати)</i>\n\n"
                                            . "Сплатіть заборгованість, щоб поновити доступ до бронювання.",
                                            number_format($debt, 2, '.', ' '),
                                            number_format($accountThreshold, 2, '.', ' ')
                                        ),
                                        chat_id: $user->getChatId(),
                                        parse_mode: ParseMode::HTML
                                    );
                                } catch (\Throwable $e) {
                                    $adminLogger->error('Failed to notify user: ' . $e->getMessage());
                                }
                            }
                        }
                    }
                } else {
                    // Debt within threshold: reactivate — UNLESS a standing photo block
                    // must keep the account down. is_active is shared between debt and photo
                    // blocks, so clearing a debt must never lift a photo block: that stays
                    // until an admin clears it explicitly.
                    if (!$wasActive && !$photoService->hasOpenBlockingRequest($account) && !$account->isUnderVoteBlock()) {
                        $account->setIsActive(true);
                        $this->statusAuditor->log(
                            $account, false, true,
                            AccountStatusLog::SOURCE_DEBT_IMPORT,
                            'debt',
                            'web debt upload: debt within threshold',
                        );
                    }
                    $em->persist($account);
                }

                $updated++;
            } else {
                // Kept with its figure, not just counted. The house total the bot publishes
                // is the sum over accounts we know about, and rows we cannot match are
                // silently absent from it — so "скільки боргу лишилось за кадром" has to be
                // answerable on the same screen, or the published number quietly drifts
                // away from the ОСББ's own books.
                $missing[$accountNumber] = $debt;
                $missingDebt += $debt;
                $notFound++;
            }
        }

        // Reset debt for accounts NOT present in the uploaded file.
        // The file is treated as a full snapshot of outstanding debt — any account
        // missing from it is considered to have no debt and must be reactivated.
        // We only touch accounts that previously had debt > 0, so admin-deactivated
        // (debt = 0, is_active = false) accounts awaiting confirmation stay untouched.
        $reset = 0;
        $uploadedAccountNumbers = array_map('strval', array_keys($debtData));

        foreach ($allAccounts as $account) {
            if (in_array($account->getAccountNumber(), $uploadedAccountNumbers, true)) {
                continue;
            }

            $hadDebt = $account->getDebt() !== null && (float)$account->getDebt() > 0;
            if (!$hadDebt) {
                continue;
            }

            $wasInactive = !$account->isActive();

            $account->setDebt('0');

            // Clear the debt unconditionally, but only restore access if no standing photo
            // block remains — a photo block must outlive the debt reset (admin-only release).
            $keepBlockedByPhoto = $wasInactive && ($photoService->hasOpenBlockingRequest($account) || $account->isUnderVoteBlock());
            if (!$keepBlockedByPhoto) {
                if ($wasInactive) {
                    $account->setIsActive(true);
                    $this->statusAuditor->log(
                        $account, false, true,
                        AccountStatusLog::SOURCE_DEBT_IMPORT,
                        'debt',
                        'web debt upload: reset (not in file)',
                    );
                }
            } else {
                $adminLogger->info('Debt reset but account kept blocked by open photo request', [
                    'account_id' => $account->getId(),
                ]);
            }
            $em->persist($account);
            $reset++;

            if ($wasInactive && !$keepBlockedByPhoto) {
                foreach ($ownerGroups->recipientsOf($account) as $user) {
                    if ($user->getChatId()) {
                        try {
                            $bot->sendMessage(
                                text: OwnerGroupService::objectLine($account) . "✅ Ваш борг <b>повністю погашено</b> — доступ до бронювання відновлено.\n\n"
                                    . "<i>Нагадуємо: блок вмикається автоматично, якщо борг перевищить персональний поріг (площа × тариф ОСББ × 1.5, тобто 150% місячної плати).</i>",
                                chat_id: $user->getChatId(),
                                parse_mode: ParseMode::HTML
                            );
                        } catch (\Throwable $e) {
                            $adminLogger->error('Failed to notify user about debt reset: ' . $e->getMessage());
                        }
                    }
                }
            }
        }

        $em->flush();

        // Same tail as debt:import-file: record the new totals and tell the residents'
        // chat. Non-fatal by construction — the accountant's upload has already landed.
        $announced = $announcer->afterImport();

        $adminLogger->info('Debt upload complete', [
            'updated' => $updated,
            'not_found' => $notFound,
            'missing_debt' => round($missingDebt, 2),
            'blocked' => $blocked,
            'reset' => $reset,
            'announced' => $announced,
        ]);

        return $this->render('admin/debt.html.twig', [
            'archive' => $archive->recent(ImportArchive::KIND_DEBT),
            'result' => [
                'success' => true,
                'processed' => $processed,
                'updated' => $updated,
                'not_found' => $notFound,
                'missing_debt' => round($missingDebt, 2),
                'blocked' => $blocked,
                'reset' => $reset,
                'missing' => $missing,
                'announced' => $announced,
            ],
        ]);
    }
}
