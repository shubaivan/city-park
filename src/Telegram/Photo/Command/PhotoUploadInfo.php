<?php

namespace App\Telegram\Photo\Command;

use App\Entity\Account;
use App\Service\OsbbContacts;
use App\Entity\PhotoUploadRequest;
use App\Repository\PhotoUploadRequestRepository;
use App\Service\PavilionPhotoService;
use App\Service\SchedulePavilionService;
use App\Service\TelegramUserService;
use App\Service\UkDateFormatter;
use App\Telegram\Start\Command\StartCommand;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Properties\ParseMode;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;

class PhotoUploadInfo
{
    public function __construct(
        private TelegramUserService $telegramUserService,
        private PhotoUploadRequestRepository $requestRepository,
        private PavilionPhotoService $photoService,
    ) {}

    public function __invoke(Nutgram $bot): void
    {
        $user = $this->telegramUserService->getCurrentUser();
        $account = $user?->getAccount();

        if (!$account) {
            $bot->sendMessage(
                text: '📷 У вас немає прив\'язаного акаунту, тож завантаження не потрібне.',
                reply_markup: InlineKeyboardMarkup::make()->addRow(StartCommand::homeButton()),
            );
            return;
        }

        $open = $this->requestRepository->findOpenForAccount($account);
        $open = array_values(array_filter($open, fn(PhotoUploadRequest $r) => $r->isOpen()));

        if (!$open) {
            $bot->sendMessage(
                text: $this->notYetDueNotice($account, SchedulePavilionService::createNewDate())
                    ?? '✅ <b>У вас немає очікуючих завантажень фото.</b>',
                parse_mode: ParseMode::HTML,
                reply_markup: InlineKeyboardMarkup::make()->addRow(StartCommand::homeButton()),
            );
            return;
        }

        $now = SchedulePavilionService::createNewDate();
        $hasActive = false;
        $hasExpired = false;

        $lines = ['📸 <b>Завантажте фото зовнішнього вигляду альтанки</b>', ''];
        $lines[] = 'Очікується завантаження для:';
        foreach ($open as $req) {
            $start = $req->getSessionStartAt();
            $allowed = $this->photoService->isUploadStillAllowed($req, $now);
            $hasActive = $hasActive || $allowed;
            $hasExpired = $hasExpired || !$allowed;
            $lines[] = sprintf(
                '   %s 🏠 Альт. %d · 📅 %s · ⏰ %s',
                $allowed ? '🟢' : '❌',
                $req->getPavilion(),
                UkDateFormatter::dayDate($start),
                UkDateFormatter::time($start),
            );
        }
        $lines[] = '';
        if ($hasActive) {
            $lines[] = '<i>Натисніть «' . PavilionPhotoUpload::LABEL . '» нижче й надішліть фото — ми прикріпимо його до бронювання.</i>';
        }
        if ($hasExpired) {
            $lines[] = sprintf(
                "❌ — прострочено (минув час на завантаження — %s після блокування).\nДля розблокування "
                . OsbbContacts::PHOTO_UNBLOCK . '.',
                PavilionPhotoService::uploadGraceLabel(),
            );
        }

        $markup = InlineKeyboardMarkup::make();

        if ($hasActive) {
            $markup->addRow(PavilionPhotoUpload::button());
        }

        $bot->sendMessage(
            text: implode("\n", $lines),
            parse_mode: ParseMode::HTML,
            reply_markup: $markup->addRow(StartCommand::homeButton()),
        );
    }

    /**
     * A booking still running (or still ahead today) has no request yet — the cron makes
     * it after the session ends. «Немає очікуючих» then reads as «фото не потрібне»
     * (05.12.2026, Вікторія, 18–21). Say when the photo is due instead.
     */
    public function notYetDueNotice(Account $account, \DateTime $now): ?string
    {
        $dayStart = (clone $now)->setTime(0, 0);
        $dayEnd = (clone $dayStart)->modify('+1 day');

        $next = null;
        foreach ($this->photoService->detectSessions($account, $dayStart, $dayEnd) as $session) {
            if ($session['end'] > $now && ($next === null || $session['start'] < $next['start'])) {
                $next = $session;
            }
        }

        if ($next === null) {
            return null;
        }

        return sprintf(
            $next['start'] <= $now
                ? '⏳ Бронювання ще триває — надішліть фото після <b>%s</b> (коли воно завершиться).'
                : '⏳ Бронювання сьогодні ще попереду — надішліть фото після <b>%s</b> (коли воно завершиться).',
            $next['end']->format('H:i'),
        );
    }
}
