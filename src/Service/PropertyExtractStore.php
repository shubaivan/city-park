<?php

namespace App\Service;

/**
 * The extracts on disk — outside public/, because each one is somebody's personal data.
 *
 * The directory is `var/uploads/extracts` by default (EXTRACTS_DIR overrides it): nginx
 * serves public/ only, so nothing here has a URL. Files are named by a random token, not by
 * the object, so a name seen in a log points at nobody.
 */
class PropertyExtractStore
{
    private const NAME_PATTERN = '/^[0-9]+-[a-f0-9]{32}\.(pdf|jpg|png)$/';

    public function __construct(private string $extractsDir)
    {
    }

    /**
     * Move a validated file into the store. Returns the stored name.
     *
     * @throws \RuntimeException when the directory or the file cannot be written
     */
    public function save(string $sourcePath, int $accountId, string $extension): string
    {
        $dir = $this->extractsDir;

        if (!is_dir($dir) && !@mkdir($dir, 0770, true) && !is_dir($dir)) {
            throw new \RuntimeException('extracts directory cannot be created');
        }

        $name = sprintf('%d-%s.%s', $accountId, bin2hex(random_bytes(16)), $extension);
        $target = $dir . '/' . $name;

        if (!@copy($sourcePath, $target)) {
            throw new \RuntimeException('extract file cannot be written');
        }

        @chmod($target, 0640);

        return $name;
    }

    /** Absolute path of a stored file, or null when the name is not one of ours or is gone. */
    public function path(string $storedName): ?string
    {
        if (preg_match(self::NAME_PATTERN, $storedName) !== 1) {
            return null;
        }

        $path = $this->extractsDir . '/' . $storedName;

        return is_file($path) ? $path : null;
    }

    public function remove(string $storedName): void
    {
        $path = $this->path($storedName);

        if ($path !== null) {
            @unlink($path);
        }
    }
}
