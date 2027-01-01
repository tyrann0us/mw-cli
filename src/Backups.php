<?php

declare(strict_types=1);

namespace MwCli;

/**
 * The backups of a wiki in ~/.mw/backups/, which `mw core update`, `mw extension update` and
 * `mw skin update` make.
 *
 * Each wiki has a directory of its own, named after its path, such as var%2Fwww%2Fw, so that
 * `keep` counts its backups only. In it, a backup of MediaWiki is mediawiki-<version>-<YmdHis>,
 * and one of an extension or skin extensions/<name>/<name>-<version>-<YmdHis>. Each extension
 * needs its own directory: in a shared one, Foo-1.0-… and Foo-Bar-1.0-… both start with Foo-.
 *
 * @internal
 */
final class Backups
{
    private function __construct(private readonly string $dir, private readonly int $keep)
    {
    }

    public static function forWiki(Runner $cli): self
    {
        $name = rawurlencode(trim($cli->wikiPath(), '/'));
        return new self(dirname($cli->cacheDir()) . "/backups/$name", $cli->keep());
    }

    /**
     * Where a backup made now goes.
     *
     * @param string $name mediawiki, or the path of an extension or skin, such as
     * extensions/Cite/Cite.
     */
    public function path(string $name, string $version): string
    {
        // An extension can name any version, even one with a slash.
        return "$this->dir/$name-" . rawurlencode($version) . '-' . date('YmdHis');
    }

    /**
     * Copies the directory $dir into a new backup and returns its path, or fails and leaves no
     * backup. A copy works across file systems, and $dir stays in place until it's complete.
     */
    public function copyDir(string $dir, string $name, string $version): string
    {
        $backup = $this->path($name, $version);
        // Under its own name only once it's complete, so that a copy that was stopped halfway
        // isn't taken for a backup.
        $part = "$backup.part";
        $failed = self::copy('-RPp', $dir, $part);
        // cp -p also fails if only the owners or permissions can't be stored there.
        $plain = $failed !== null;
        $plain && $failed = self::copy('-RP', $dir, $part);
        // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Reported below.
        $failed === null && !@rename($part, $backup) && $failed = "can't rename '$part'";
        if ($failed !== null) {
            Package::removeDir($part);
            Runner::error("Can't back up '$dir' to '$backup': $failed.");
        }
        if ($plain) {
            // mkdir() made it for its owner only; a copy of it in extensions/ must be readable.
            // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- The warning covers it.
            @chmod($backup, fileperms($dir) & 0777);
            Runner::warning("The backup '$backup' doesn't keep owners and permissions.");
        }
        return $backup;
    }

    /**
     * Copies $dir to $part, which must not exist, with links as links. Returns null, or why it
     * failed, and then leaves no $part.
     *
     * @param string $options For cp: -RPp keeps owners, permissions and times, too.
     */
    private static function copy(string $options, string $dir, string $part): ?string
    {
        // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Reported by the error.
        @mkdir($part, 0700, true) || Runner::error("Can't create '$part'.");
        $paths = escapeshellarg("$dir/.") . ' ' . escapeshellarg($part);
        exec("cp $options $paths 2>&1", $output, $code);
        if ($code === 0) {
            return null;
        }
        Package::removeDir($part);
        return $output[0] ?? 'cp failed';
    }

    /**
     * Removes the backups of $name beyond the newest `keep` (0 keeps all). Only after an update
     * that worked: after one that failed, its backup and the older ones may still be needed.
     *
     * @param string $made The path of the update's own backup, which always stays.
     */
    public function prune(string $name, string $made): void
    {
        // The time at the end orders them. Anything without one isn't a backup of ours.
        $time = str_repeat('[0-9]', 14);
        // The update's own counts as the newest whatever its name says: the times are local, so
        // after a change of the clock or the time zone, older ones can have later times.
        $older = array_filter(
            glob("$this->dir/$name-*-$time", GLOB_ONLYDIR) ?: [],
            static fn (string $path): bool => basename($path) !== basename($made)
        );
        usort(
            $older,
            static fn (string $one, string $two): int => strcmp(substr($two, -14), substr($one, -14))
        );
        foreach ($this->keep === 0 ? [] : array_slice($older, $this->keep - 1) as $backup) {
            Package::removeDir($backup);
        }
    }
}
