<?php
/** @var SergiX44\Nutgram\Nutgram $bot */

use SergiX44\Nutgram\Conversations\Conversation;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Properties\ChatType;
use SergiX44\Nutgram\Telegram\Properties\UpdateType;
use \App\Telegram\Start\Command\StartCommand;

Conversation::refreshOnDeserialize();

// The running mode is set by the bundle's NutgramFactory. Setting it again here replaced the
// mode that checks `webhook_secret` with one that does not.

/**
 * Everything below this line was written for a one-to-one chat with the bot.
 *
 * As an administrator of the residents' group the bot loses Telegram's privacy mode and
 * receives that group's messages as well — and the handlers cannot tell the difference:
 * onPhoto would file a picture posted in the chat as pavilion evidence and close
 * somebody's photo obligation, onContact would treat a forwarded contact card as the
 * sender confirming their own phone, and a live conversation would swallow group chatter
 * as an answer to its last question.
 *
 * So the private-chat rule lives here, once, instead of in every handler. The chat gate's
 * own updates are about a group by definition and are the only ones let through.
 */
$bot->middleware(function (Nutgram $bot, $next) {
    $update = $bot->update();

    if ($update === null) {
        $next($bot);

        return;
    }

    $gateUpdates = [
        UpdateType::CHAT_JOIN_REQUEST,
        UpdateType::CHAT_MEMBER,
        UpdateType::MY_CHAT_MEMBER,
    ];

    if (in_array($update->getType(), $gateUpdates, true)) {
        $next($bot);

        return;
    }

    $type = $update->getChat()?->type;
    $type = $type instanceof ChatType ? $type->value : $type;

    // «🧹 Прибирання»: comments in that topic are carried to the cleaning crew,
    // anonymously (CleaningCommentRelay). Captured here because nothing from a group may
    // go further; capture() checks chat and topic itself and never throws.
    if ($type !== null && $type !== ChatType::PRIVATE->value) {
        try {
            $bot->getContainer()->get(\App\Service\CleaningCommentRelay::class)->capture($update->message);
        } catch (\Throwable) {
            // a group message must never turn into a /hook 500
        }

        return;
    }

    // A worker answering a relayed comment: there is nobody on the other end to hear it.
    if ($type === ChatType::PRIVATE->value && $update->message?->reply_to_message !== null) {
        try {
            if ($bot->getContainer()->get(\App\Service\CleaningCommentRelay::class)->isReplyToRelay($update->message)) {
                $bot->sendMessage(text: \App\Service\CleaningCommentRelay::REPLY_REFUSED, chat_id: $update->message->chat->id);

                return;
            }
        } catch (\Throwable) {
            // fall through to the ordinary handlers
        }
    }

    // No chat at all (inline queries, poll answers) keeps the old behaviour: those
    // never carried a chat to be confused about in the first place.
    $next($bot);
});

$bot->registerCommand(StartCommand::class);
$bot->registerCommand(\App\Telegram\ApprovePhone\Command\ApprovePhoneCommand::class);
$bot->registerCommand(\App\Telegram\SchedulePavilion\Command\Schedule::class);

$bot->onContact(\App\Telegram\ApprovePhone\Command\EventApprovePhoneCommand::class);
$bot->onCallbackQueryData(\App\Telegram\ApprovePhone\Command\ApprovePhoneCommand::MENU_CALLBACK, \App\Telegram\ApprovePhone\Command\ApprovePhoneCommand::class);

$bot->onPhoto(\App\Telegram\Photo\Command\UploadPhotoCommand::class);
// Cleaning crew (service_staff): «📷 Фотозвіт» screen; the photos themselves go through onPhoto.
$bot->onCommand('report', \App\Telegram\Cleaning\Command\CleaningReportCommand::class);
$bot->onCallbackQueryData(\App\Telegram\Cleaning\Command\CleaningReportCommand::MENU_CALLBACK, \App\Telegram\Cleaning\Command\CleaningReportCommand::class);

$bot->onLocation(\App\Telegram\Location\Command\LocationCommand::class);
$bot->onCallbackQueryData('type:route', \App\Telegram\Location\Command\RouteCommand::class);
$bot->onCommand('route', \App\Telegram\Location\Command\RouteCommand::class);

$bot->onCallbackQueryData(\App\Telegram\Start\Command\StartCommand::PAVILION_MENU_CALLBACK, fn (Nutgram $bot) => \App\Telegram\Start\Command\StartCommand::pavilionMenu($bot));
$bot->onCallbackQueryData('schedule-pavilion', \App\Telegram\SchedulePavilion\Command\SchedulePavilion::class);
$bot->onCommand('обрати павільйон', \App\Telegram\SchedulePavilion\Command\SchedulePavilion::class);
$bot->onCallbackQueryData('own-schedule', \App\Telegram\SchedulePavilion\Command\OwnSchedule::class);
$bot->onCallbackQueryData('booking-history', \App\Telegram\SchedulePavilion\Command\BookingHistory::class);
$bot->onCallbackQueryData('^bh:week:\d{4}-W\d{2}$', \App\Telegram\SchedulePavilion\Command\BookingHistory::class);
$bot->onCallbackQueryData('^bh:photo:\d+$', \App\Telegram\SchedulePavilion\Command\BookingHistory::class);
$bot->onCommand('history', \App\Telegram\SchedulePavilion\Command\BookingHistory::class);

$bot->onCallbackQueryData(\App\Telegram\Start\Command\StartCommand::MAIN_MENU_CALLBACK, \App\Telegram\Start\Command\StartCommand::class);

$bot->onCallbackQueryData('photo-upload-info', \App\Telegram\Photo\Command\PhotoUploadInfo::class);
$bot->onCommand('photo', \App\Telegram\Photo\Command\PhotoUploadInfo::class);
// «📷 Завантажити фото альтанки» — the explicit upload step (24.12.2026); a photo just sent still works.
$bot->onCallbackQueryData('^pavilion-photo:start$', \App\Telegram\Photo\Command\PavilionPhotoUpload::class);

$bot->onCallbackQueryData('info-menu', \App\Telegram\Info\Command\InfoCommand::class);
$bot->onCallbackQueryData('^info-topic:.+$', \App\Telegram\Info\Command\InfoCommand::class);
$bot->onCommand('info', \App\Telegram\Info\Command\InfoCommand::class);

$bot->onCallbackQueryData(\App\Telegram\Rental\Command\RentalMenuCommand::MENU_CALLBACK, \App\Telegram\Rental\Command\RentalMenuCommand::class);
$bot->onCallbackQueryData('^rent:(?:(?:view|page|photos|contact|phone|extend|remove|share|vdel|vdelok):\d+|pic:\d+:\d+|deal:(?:all|rent|sale):\d+|noop)$', \App\Telegram\Rental\Command\RentalMenuCommand::class);
$bot->onCallbackQueryData('^rent:video:\d+$', \App\Telegram\Rental\Command\RentalVideo::class);
$bot->onMessageType(\SergiX44\Nutgram\Telegram\Properties\MessageType::VIDEO, \App\Telegram\Rental\Command\RentalVideoHint::class);
$bot->onMessageType(\SergiX44\Nutgram\Telegram\Properties\MessageType::VIDEO_NOTE, \App\Telegram\Rental\Command\RentalVideoHint::class);
$bot->onMessageType(\SergiX44\Nutgram\Telegram\Properties\MessageType::DOCUMENT, \App\Telegram\Rental\Command\RentalVideoHint::class);
$bot->onCallbackQueryData(\App\Telegram\Rental\Command\RentalPublish::START_CALLBACK, \App\Telegram\Rental\Command\RentalPublish::class);
$bot->onCallbackQueryData(\App\Telegram\Rental\Command\RentalPublish::START_SALE_CALLBACK, \App\Telegram\Rental\Command\RentalPublish::class);
$bot->onCommand('rent', \App\Telegram\Rental\Command\RentalMenuCommand::class);

// The house's own trade board. Same button shapes as the rental noticeboard, one prefix
// apart — an unrouted `svc:` callback errors nowhere, it just spins, which from the
// resident's side is indistinguishable from the bot being down. ServiceCallbackWiringTest
// walks the literals in the sources against the regex below.
$bot->onCallbackQueryData(\App\Telegram\ServiceOffer\Command\ServiceMenuCommand::MENU_CALLBACK, \App\Telegram\ServiceOffer\Command\ServiceMenuCommand::class);
$bot->onCallbackQueryData('^svc:(?:(?:view|page|my|photos|contact|phone|extend|remove|share):\d+|pic:\d+:\d+|noop)$', \App\Telegram\ServiceOffer\Command\ServiceMenuCommand::class);
$bot->onCallbackQueryData(\App\Telegram\ServiceOffer\Command\ServicePublish::START_CALLBACK, \App\Telegram\ServiceOffer\Command\ServicePublish::class);
// «✏️ Змінити» names its offer: a person may have three, and restarting the publish
// flow blind would edit whichever one happened to be theirs first.
$bot->onCallbackQueryData('^svc:edit:\d+$', \App\Telegram\ServiceOffer\Command\ServicePublish::class);
$bot->onCommand('services', \App\Telegram\ServiceOffer\Command\ServiceMenuCommand::class);

$bot->onCallbackQueryData(\App\Telegram\Voting\Command\VotingMenuCommand::MENU_CALLBACK, \App\Telegram\Voting\Command\VotingMenuCommand::class);
$bot->onCallbackQueryData('^bvote:\d+:(yes|no)(?::\d+)?$', \App\Telegram\Voting\Command\VotingMenuCommand::class);
$bot->onCallbackQueryData(\App\Telegram\Voting\Command\VotingMenuCommand::PAST_CALLBACK, \App\Telegram\Voting\Command\VotingMenuCommand::class);
$bot->onCallbackQueryData(\App\Telegram\Voting\Command\VotingMenuCommand::REFRESH_CALLBACK, \App\Telegram\Voting\Command\VotingMenuCommand::class);
// The index and one card per vote: a wall of votes in one message is unreadable at two
// and impossible at forty.
$bot->onCallbackQueryData('^vote:(?:view|refresh|page):\d+$', \App\Telegram\Voting\Command\VotingMenuCommand::class);
// Anybody may ask the house something; only the broadcast waits for an admin.
$bot->onCallbackQueryData('^vote:(?:drop:\d+|noop)$', \App\Telegram\Voting\Command\VotingMenuCommand::class);
$bot->onCallbackQueryData(\App\Telegram\Voting\Command\VoteAsk::START_CALLBACK, \App\Telegram\Voting\Command\VoteAsk::class);
$bot->onCommand('vote', \App\Telegram\Voting\Command\VotingMenuCommand::class);

// The house's problem register. cmp:status is guarded inside the handler, not here:
// a callback from anyone else has to answer with an explanation, not silence.
$bot->onCallbackQueryData(\App\Telegram\Complaint\Command\ComplaintMenuCommand::MENU_CALLBACK, \App\Telegram\Complaint\Command\ComplaintMenuCommand::class);
$bot->onCallbackQueryData('^cmp:(?:(?:view|photos|page|del|delok|my|talk|share):\d+|pic:\d+:\d+|status:\d+:[a-z_]+|noop|cancel)$', \App\Telegram\Complaint\Command\ComplaintMenuCommand::class);
$bot->onCallbackQueryData('^cmp:edit:\d+$', \App\Telegram\Complaint\Command\ComplaintEdit::class);
// The official discussion, and the two status changes that have to ask why first. Both are
// guarded inside their conversation: a tap from the wrong person gets an explanation.
$bot->onCallbackQueryData('^cmp:say:\d+$', \App\Telegram\Complaint\Command\ComplaintReply::class);
$bot->onCallbackQueryData('^cmp:(?:hold|reject):\d+$', \App\Telegram\Complaint\Command\ComplaintHold::class);
$bot->onCallbackQueryData(\App\Telegram\Complaint\Command\ComplaintCreate::START_CALLBACK, \App\Telegram\Complaint\Command\ComplaintCreate::class);
$bot->onCommand('problem', \App\Telegram\Complaint\Command\ComplaintMenuCommand::class);

// The gate. Deliberately not in BotMenuUpdateCommand::MENU — that list is pushed to all
// private chats, and /guard belongs to two people. The handler checks the id itself.
$bot->onCallbackQueryData(\App\Telegram\Guard\Command\GuardCommand::MENU_CALLBACK, \App\Telegram\Guard\Command\GuardCommand::class);
$bot->onCommand('guard', \App\Telegram\Guard\Command\GuardCommand::class);
// The gate's one-time link into the panel's QR scan log. Same rule: not on the pushed
// slash menu, the handler checks the id itself.
$bot->onCallbackQueryData(\App\Telegram\Guard\Command\GuardPanelLoginCommand::MENU_CALLBACK, \App\Telegram\Guard\Command\GuardPanelLoginCommand::class);
$bot->onCommand('panel', \App\Telegram\Guard\Command\GuardPanelLoginCommand::class);
// «🚗 В'їзд / 🚙 Виїзд» under the guard's valid scan: gate:<in|out>:<scan>:<sig>, and the
// dead «✅ Обрано» button. Bound to the scan and the guard inside GateLogService::press().
// The literal must equal GateLogService::CALLBACK_PATTERN — GateWiringTest holds them in step.
$bot->onCallbackQueryData('^gate:(?:(?:in|out):\d+:[a-f0-9]{10}|noop)$', \App\Telegram\Guard\Command\GateEventCommand::class);
// The resident's QR, and every other deep link. Nutgram anchors command patterns, so
// `/start` alone still reaches StartCommand and `start {payload}` only ever sees a deep
// link — which is why it must be its own command and not a prefix. It routes on the
// payload's prefix (`g-` the guard's QR, `s-` a service advert) rather than being wired
// straight to one handler: the QR was the first such link, and the day a second appeared
// every link that was not a QR would have been answered «цей QR-код зчитує охорона».
$bot->onCallbackQueryData(\App\Telegram\Guard\Command\GuardQrCommand::MENU_CALLBACK, \App\Telegram\Guard\Command\GuardQrCommand::class);
// Also a slash command: the inline button only exists on a freshly drawn menu, and the
// person looking for their code an hour later is scrolling the ≡ list.
$bot->onCommand('qr', \App\Telegram\Guard\Command\GuardQrCommand::class);
$bot->onCommand('start {payload}', \App\Telegram\Start\Command\StartPayloadCommand::class);

// Passes for the people a flat lets in — the crew, the delivery, the fitter. Same shape as
// every other board: an unrouted button does not error, it just spins, which reads as the
// bot being down. GuestPassWiringTest walks the `pass:` literals against this regex.
$bot->onCallbackQueryData(\App\Telegram\GuestPass\Command\GuestPassCommand::MENU_CALLBACK, \App\Telegram\GuestPass\Command\GuestPassCommand::class);
$bot->onCallbackQueryData('^pass:(?:view|on|off|del|delok|share):\d+$', \App\Telegram\GuestPass\Command\GuestPassCommand::class);
// «⏱ 2 години» carries its length: pass:hrs:<id>:<hours>.
$bot->onCallbackQueryData('^pass:hrs:\d+:\d+$', \App\Telegram\GuestPass\Command\GuestPassCommand::class);
// «📅 3 дні» / «📅 Тиждень» carry the number of days, today counted: pass:days:<id>:<days>.
$bot->onCallbackQueryData('^pass:days:\d+:\d+$', \App\Telegram\GuestPass\Command\GuestPassCommand::class);
$bot->onCallbackQueryData(\App\Telegram\GuestPass\Command\GuestPassCreate::START_CALLBACK, \App\Telegram\GuestPass\Command\GuestPassCreate::class);
$bot->onCommand('pass', \App\Telegram\GuestPass\Command\GuestPassCommand::class);

// «🚗 Мої авто» — the household's car numbers, written voluntarily, and the guard's lookup.
// CarPlateWiringTest walks the `car:` literals against these.
$bot->onCallbackQueryData(\App\Telegram\CarPlate\Command\CarPlateCommand::MENU_CALLBACK, \App\Telegram\CarPlate\Command\CarPlateCommand::class);
$bot->onCallbackQueryData('^car:(?:del|delok|view|own|rent):\d+$', \App\Telegram\CarPlate\Command\CarPlateCommand::class);
$bot->onCallbackQueryData('^car:spot:\d+$', \App\Telegram\CarPlate\Command\CarPlateSpot::class);
// car:pk:<plate>:<parking object>; the pattern also admits the bare prefix the wiring test emits.
$bot->onCallbackQueryData('^car:pk:[\d:]+$', \App\Telegram\CarPlate\Command\CarPlateCommand::class);
$bot->onCallbackQueryData(\App\Telegram\CarPlate\Command\CarPlateAdd::START_CALLBACK, \App\Telegram\CarPlate\Command\CarPlateAdd::class);
$bot->onCallbackQueryData(\App\Telegram\CarPlate\Command\CarPlateCheck::START_CALLBACK, \App\Telegram\CarPlate\Command\CarPlateCheck::class);
$bot->onCommand('car', \App\Telegram\CarPlate\Command\CarPlateCommand::class);

// «📄 Витяг» — the ownership extract, one per object; upload once, the panel changes it.
// ExtractWiringTest walks the `extract:` literals against these.
$bot->onCallbackQueryData(\App\Telegram\Extract\Command\ExtractCommand::MENU_CALLBACK, \App\Telegram\Extract\Command\ExtractCommand::class);
$bot->onCallbackQueryData('^extract:up:\d+$', \App\Telegram\Extract\Command\ExtractUpload::class);
$bot->onCommand('extract', \App\Telegram\Extract\Command\ExtractCommand::class);

// «👥 Мешканці об'єкта» — the owner takes people off his object; adding stays the panel's.
$bot->onCallbackQueryData(\App\Telegram\Household\Command\HouseholdCommand::MENU_CALLBACK, \App\Telegram\Household\Command\HouseholdCommand::class);
$bot->onCallbackQueryData('^people:(?:rm|ok):\d+$', \App\Telegram\Household\Command\HouseholdCommand::class);
$bot->onCommand('people', \App\Telegram\Household\Command\HouseholdCommand::class);

// «Підтвердіть орендаря» — the owner's ✅/❌ (TenantConfirmation, 24.12.2026).
$bot->onCallbackQueryData('^tenant:(?:yes|no):\d+(?::home)?$', \App\Telegram\Tenant\Command\TenantConfirmCommand::class);

// The debtors' board: the menu block is rendered by StartCommand, this is the full list.
$bot->onCallbackQueryData(\App\Telegram\Debt\Command\DebtBoardCommand::MENU_CALLBACK, \App\Telegram\Debt\Command\DebtBoardCommand::class);
// The report is 149 flats long and paged; the dead counter button answers with nothing.
$bot->onCallbackQueryData('^debt-board:(?:page:\d+|noop)$', \App\Telegram\Debt\Command\DebtBoardCommand::class);
$bot->onCommand('debts', \App\Telegram\Debt\Command\DebtBoardCommand::class);

// The residents' chat: the gate on the door, and the button that hands out the key.
$bot->onChatJoinRequest(\App\Telegram\ResidentChat\Command\JoinRequestCommand::class);
// A join through a personal link (ResidentChatInvites): was it the person it was made for?
$bot->onChatMember(\App\Telegram\ResidentChat\Command\ChatMemberCommand::class);
$bot->onCallbackQueryData(\App\Telegram\ResidentChat\Command\ResidentChatCommand::MENU_CALLBACK, \App\Telegram\ResidentChat\Command\ResidentChatCommand::class);
$bot->onCommand('chat', \App\Telegram\ResidentChat\Command\ResidentChatCommand::class);

// Global middleware runs only around a handler that matched. Without this no-op, a plain
// text posted in the residents' chat matches nothing, so the middleware never sees it and
// «🧹 Прибирання» comments would never reach the cleaning crew (CleaningCommentRelay); the
// same for a worker's text reply to a relayed comment. Unmatched private updates still do
// nothing, exactly as before.
$bot->fallback(static function (Nutgram $bot): void {});
