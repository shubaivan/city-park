<?php

namespace App\Service;

/**
 * What an extract may be: PDF, JPG or PNG, up to 12 MB.
 *
 * Checked twice. Before downloading, on what Telegram (or the browser) *says* the file is,
 * so a 40 MB video is refused without being fetched; and after, on the bytes themselves
 * (`sniff()`), because the declared type is whatever the sender's phone wrote — a file the
 * administrator later opens from the panel must really be one of the three.
 */
final class PropertyExtractRules
{
    public const MAX_BYTES = 12 * 1024 * 1024;

    /** mime → extension the stored file gets. */
    public const ALLOWED = [
        'application/pdf' => 'pdf',
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
    ];

    private const EXTENSIONS = ['pdf' => 'application/pdf', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png'];

    public const TOO_BIG = '⚠️ Файл завеликий — більше ніж 12 МБ. Надішліть, будь ласка, менший (наприклад, стиснений PDF або фото).';
    public const BAD_TYPE = '⚠️ Такий файл не підходить. Надішліть витяг як PDF-файл або фото (JPG, PNG).';

    private function __construct()
    {
    }

    /**
     * Why a file announced like this cannot be an extract, or null when it may be.
     * An unknown size or type is let through here — the bytes are checked after download.
     */
    public static function declaredProblem(?string $mimeType, ?string $fileName, ?int $size): ?string
    {
        if ($size !== null && $size > self::MAX_BYTES) {
            return self::TOO_BIG;
        }

        $mime = strtolower(trim((string)$mimeType));
        $extension = strtolower(pathinfo((string)$fileName, PATHINFO_EXTENSION));

        if ($mime !== '' && $mime !== 'application/octet-stream') {
            return isset(self::ALLOWED[$mime]) ? null : self::BAD_TYPE;
        }

        if ($extension !== '') {
            return isset(self::EXTENSIONS[$extension]) ? null : self::BAD_TYPE;
        }

        return null;
    }

    /** The real type of the file on disk, when it is one of the three; null otherwise. */
    public static function sniff(string $path): ?string
    {
        if (!is_file($path)) {
            return null;
        }

        $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($path);

        return is_string($mime) && isset(self::ALLOWED[$mime]) ? $mime : null;
    }

    /** «240 КБ», «1,4 МБ» — for the panel and the bot. */
    public static function humanSize(int $bytes): string
    {
        if ($bytes < 1024 * 1024) {
            return max(1, (int)round($bytes / 1024)) . ' КБ';
        }

        return str_replace('.', ',', (string)round($bytes / 1024 / 1024, 1)) . ' МБ';
    }
}
