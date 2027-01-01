<?php

declare(strict_types=1);

namespace MwCli;

use MediaWiki\Config\Config;
use MediaWiki\MainConfigNames;

/**
 * Switches the wiki's read-only mode through $wgReadOnlyFile, without output, for
 * `mw site read-only` and `mw core update`. Fails if it can't.
 *
 * @internal
 */
final class ReadOnlyFile
{
    public function __construct(private readonly Config $config)
    {
    }

    /**
     * Makes the wiki read-only. $force replaces the reason if it is already.
     */
    public function activate(string $reason, bool $force): void
    {
        $this->failIfReadOnlyInSettings();
        $file = $this->path();
        if ($this->isActive() && !$force) {
            Runner::error('The wiki is already read-only. Use --force to replace the reason.');
        }
        // A new file with a random name, opened with x (fails on any existing file or symlink)
        // and written through the handle, so nothing the web server user plants in the upload
        // directory is followed. The umask makes it readable for the web server; the rename means
        // a request never sees a half-written file. One line each, as the tests run as root.
        $temp = dirname($file) . '/mw-cli-' . bin2hex(random_bytes(8));
        $umask = umask(0022);
        $handle = @fopen($temp, 'x');
        umask($umask);
        $written = $handle !== false && fwrite($handle, $reason) === strlen($reason);
        $closed = $handle !== false && fclose($handle);
        $moved = $written && $closed && rename($temp, $file);
        $moved || $handle === false || @unlink($temp);
        $moved || Runner::error("Can't write '$file'.");
    }

    /**
     * Makes the wiki editable again.
     */
    public function deactivate(): void
    {
        $this->failIfReadOnlyInSettings();
        $file = $this->path();
        $message = 'The wiki isn\'t read-only through $wgReadOnlyFile.';
        $this->isActive() || Runner::error($message);
        @unlink($file) || Runner::error("Can't delete '$file'.");
    }

    /**
     * Whether $wgReadOnlyFile makes the wiki read-only: it exists and isn't empty, as MediaWiki
     * checks it, so it counts even if this user can't read it. Callers must know that
     * $wgReadOnly is unset, which would win over the file.
     */
    public function isActive(): bool
    {
        $file = $this->path();
        return is_file($file) && filesize($file) > 0;
    }

    /**
     * Fails if LocalSettings.php sets $wgReadOnly: any value, even false, wins over the file, and
     * mw can't change it.
     */
    private function failIfReadOnlyInSettings(): void
    {
        $setting = $this->config->get(MainConfigNames::ReadOnly);
        $message = '$wgReadOnly in LocalSettings.php decides whether the wiki is read-only.';
        $setting === null || Runner::error($message);
    }

    /**
     * MediaWiki fills in "$wgUploadDirectory/lock_yBgMBwiR" if LocalSettings.php leaves it out.
     * Taken as it is, like MediaWiki's own check in this process, so status and edits agree.
     */
    private function path(): string
    {
        return (string) $this->config->get(MainConfigNames::ReadOnlyFile);
    }
}
