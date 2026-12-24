<?php

namespace App\Service;

/**
 * Everybody a resident is ever told to contact, in one place.
 *
 * The same sentence — «Зверніться до Аліни Бухгалтера (+380 93 658 32 02) або голови ОСББ
 * Люди (+380 67 470 46 24)» — was copy-pasted into twelve files: the block notice, the
 * unblock notice, the photo-miss warnings, the vote result, the FAQ, the phone-approval
 * step. Two problems with that, and only one of them is tidiness:
 *
 * - **a phone number in text cannot be tapped into a chat.** It is a number to write down
 *   and dial, and a resident who reads it on a phone at 22:40 does neither. The one place
 *   that got this right — the main menu — has linked «написати в Telegram» since the head
 *   of the ОСББ has no @username and `t.me/+<phone>` is the only handle she has;
 * - twelve copies means the day one of them changes their number, eleven of them still
 *   send people to the old one.
 *
 * Rendered as HTML, because every caller sends with ParseMode::HTML.
 */
class OsbbContacts
{
    public const ACCOUNTANT_NAME = 'Аліна';
    public const ACCOUNTANT_PHONE = '+380 93 658 32 02';

    public const CHAIR_NAME = 'Людмила Осипенко';
    public const CHAIR_PHONE = '+380 67 470 46 24';

    /** Технічні питання — розробник. He has a @username, so his line is the short one. */
    public const DEV_USERNAME = 'shubaivan';

    /**
     * Заявки — the person who answers for repairs (Сергій, since 07.09.2026).
     *
     * A @username, like the developer's and unlike the two officers': he has one, and it
     * is the handle he already uses. His phone is deliberately **not** published — the two
     * officers' numbers are on the menu because those are the ОСББ's own published lines,
     * and a private number reaches 457 people the moment it is printed here. Add it only
     * if he asks for it.
     */
    public const REPAIRS_NAME = 'Сергій';
    public const REPAIRS_USERNAME = 'differz';

    /**
     * The guard post («Охорона Ситипарк», telegram_user #485, in the bot since
     * 16.09.2026). Residents ask for this number more than for any other on the menu —
     * «хто там ходить по двору», «не можу заїхати». It is the post's work phone, not a person's, so it is published
     * the way the two officers' lines are. A `tel:` link only: the guard is rung, and he
     * is muted in the residents' chat by design, so «написати» would promise a channel he
     * is not meant to answer on.
     */
    public const GUARD_PHONE = '+380 68 369 47 58';

    public const GUARD_LINE = '💂 Охорона ЖК — '
        . '<a href="tel:+380683694758">' . self::GUARD_PHONE . '</a>';

    /**
     * Constants, not method calls, because the FAQ keeps its whole text in a `const` array
     * and PHP constant expressions cannot call anything. Concatenating constants is
     * allowed, so the one definition still lives here and the FAQ still reads it.
     *
     * A @username is the short, obvious handle and is used wherever the person has one.
     * Neither officer does — the head of the ОСББ's registry field is empty and the
     * accountant's Telegram is not linked to the number she publishes — so their line falls
     * back to `t.me/+<phone>`, which is the only handle they have. That is why the shapes
     * differ: it is not a style choice.
     */
    /**
     * What to put in the message to the accountant, so the first message is the whole
     * request (Аліна, 20.10.2026: «бо задовбалась це всім писати»). Without it every
     * «додайте мене» starts a round of «а яка адреса? а на кого оформлено?».
     */
    /**
     * Linking, roles, chat access, «номера немає в реєстрі» — Ivan only since 24.12.2026:
     * the accountant and the head of the ОСББ are out of resident verification.
     */
    public const VERIFY_LINK = '<a href="https://t.me/' . self::DEV_USERNAME . '">@' . self::DEV_USERNAME . '</a>';
    public const VERIFY = 'напишіть в Telegram: ' . self::VERIFY_LINK;


    public const ACCOUNTANT_LINE = '🧾 Аліна, бухгалтер ОСББ — '
        . '<a href="tel:+380936583202">' . self::ACCOUNTANT_PHONE . '</a> · '
        . '<a href="https://t.me/+380936583202">написати</a>';

    public const CHAIR_LINE = '👩‍💼 ' . self::CHAIR_NAME . ', голова ОСББ — '
        . '<a href="tel:+380674704624">' . self::CHAIR_PHONE . '</a> · '
        . '<a href="https://t.me/+380674704624">написати</a>';

    /** No name, only the handle (Иван, 24.12.2026). */
    public const DEV_LINE = '🛠 Технічні питання — ' . self::VERIFY_LINK;

    /** Pavilion photo blocks past the self-unblock window (24.12.2026): only the handle. */
    public const PHOTO_UNBLOCK = 'напишіть в Telegram: ' . self::VERIFY_LINK;

    public const REPAIRS_LINE = '🔧 ' . self::REPAIRS_NAME . ', відповідальний за заявки — '
        . '<a href="https://t.me/' . self::REPAIRS_USERNAME . '">@' . self::REPAIRS_USERNAME . '</a>';

    public const BOTH_LINES = self::ACCOUNTANT_LINE . "\n" . self::CHAIR_LINE;

    /** Both officers plus the developer — for the places that already mentioned him. */
    public const ALL_LINES = self::BOTH_LINES . "\n" . self::DEV_LINE;

    /**
     * «Аліна Бухгалтер — +380 93 658 32 02 · написати», both tappable.
     *
     * `t.me/+<digits>` rather than a @username on purpose: the head of the ОСББ has none
     * (the registry field is empty), and a link that works for one of them and not the
     * other is worse than one shape that works for both.
     */
    public static function accountant(): string
    {
        return self::ACCOUNTANT_LINE;
    }

    public static function chair(): string
    {
        return self::CHAIR_LINE;
    }

    /** Both, one per line — for a message that ends with "who to ask". */
    public static function both(): string
    {
        return self::BOTH_LINES;
    }

    public static function developer(): string
    {
        return self::DEV_LINE;
    }

    public static function guard(): string
    {
        return self::GUARD_LINE;
    }

    public static function repairs(): string
    {
        return self::REPAIRS_LINE;
    }

    public static function all(): string
    {
        return self::ALL_LINES;
    }

    /**
     * The line that closes a block / unblock / photo-miss notice.
     *
     * A sentence rather than a list, because it arrives at the end of bad news and the
     * reader is looking for one thing: who do I write to now.
     */
    public static function askThem(string $lead = 'Зверніться для розблокування:'): string
    {
        return $lead . "\n" . self::both();
    }

}
