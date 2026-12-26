<?php

declare(strict_types=1);

namespace MwCli\Command;

use FilesystemIterator;
use MediaWiki\MainConfigNames;
use MediaWiki\Registration\ExtensionRegistry;
use MediaWiki\SiteStats\SiteStats;
use MediaWiki\SiteStats\SiteStatsInit;
use MwCli\Command;
use MwCli\Formatter;
use MwCli\MwMaintenance;
use MwCli\Runner;
use RecursiveCallbackFilterIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Throwable;

/**
 * Shows information and statistics about the wiki, and switches it to read-only.
 */
class Site extends Command
{
    public const GROUPS = ['read-only' => 'Switches the read-only mode of the wiki, and shows it.'];
    public const NAMES = [
        'readOnlyActivate' => 'read-only activate',
        'readOnlyDeactivate' => 'read-only deactivate',
        'readOnlyIsActive' => 'read-only is-active',
        'readOnlyStatus' => 'read-only status',
    ];

    /** More queued jobs than this make the job-queue check warn. */
    private const LONG_QUEUE = 1000;

    /**
     * Checks the wiki's configuration and state, one row per check.
     *
     * Each check reports success, warning or error. The command exits with 1 if a check reports
     * an error, so scripts and monitoring can run it. The checks:
     *
     * - captcha: warning if anonymous visitors can edit or create accounts and ConfirmEdit,
     *   which asks for a captcha, isn't loaded.
     * - debug: error if $wgShowExceptionDetails, $wgShowDebug, $wgDebugComments or
     *   $wgDebugToolbar show debug output to visitors. MediaWiki leaves the toolbar out with
     *   $wgUseCdn or $wgUseFileCache, and so does the check.
     * - debug-log: error if $wgDebugLogFile, $wgDebugLogGroups or $wgDBerrorLog write a log
     *   inside the wiki's directory, where visitors may download it.
     * - job-queue: warning if more than 1000 jobs are queued, or if jobs failed too often to be
     *   run again.
     * - read-only: warning if the wiki is read-only.
     * - secret-key: error if $wgSecretKey isn't set.
     * - uploads: error if the upload directory contains PHP scripts, warning if this user can't
     *   read it. It reads every folder of the upload directory, which takes a while on a wiki
     *   with many files.
     *
     * ## OPTIONS
     *
     * [<check>...]
     * : Only these checks. Default: all.
     *
     * [--format=<format>]
     * : table, json, csv, yaml or count.
     *
     * [--fields=<fields>]
     * : Comma-separated fields to show. Default: name,status,message.
     *
     * [--field=<field>]
     * : Prints only the value of this field.
     *
     * ## EXAMPLES
     *
     *     mw site check
     *     mw site check debug secret-key
     *
     * @param string[] $args
     * @param array<string,string|bool> $assocArgs
     */
    public function check(array $args, array $assocArgs): void
    {
        $checks = [
            'captcha' => fn (): array => $this->captchaCheck(),
            'debug' => fn (): array => $this->debugCheck(),
            'debug-log' => fn (): array => $this->debugLogCheck(),
            'job-queue' => fn (): array => $this->jobQueueCheck(),
            'read-only' => fn (): array => $this->readOnlyCheck(),
            'secret-key' => fn (): array => $this->secretKeyCheck(),
            'uploads' => fn (): array => $this->uploadsCheck(),
        ];
        $names = $args ? self::known($args, array_keys($checks), 'check') : array_keys($checks);
        $rows = [];
        foreach ($names as $name) {
            // A check that fails, e.g. on a job queue that can't be reached, is an error row, so
            // the other checks still report.
            try {
                [$status, $message] = $checks[$name]();
            } catch (Throwable $exception) {
                [$status, $message] = ['error', "The check failed: {$exception->getMessage()}"];
            }
            $rows[] = ['name' => $name, 'status' => $status, 'message' => $message];
        }
        Formatter::items($rows, $assocArgs, ['name', 'status', 'message']);
        $errors = count(array_keys(array_column($rows, 'status'), 'error', true));
        $errors === 0 || Runner::error(
            $errors === 1 ? '1 check reports an error.' : "$errors checks report an error."
        );
    }

    /**
     * Anonymous edits or sign-ups without a captcha invite spam bots.
     *
     * @return array{string,string}
     */
    private function captchaCheck(): array
    {
        $permissions = $this->services()->getGroupPermissionsLookup();
        $open = array_filter(
            ['edit' => 'edit', 'createaccount' => 'create accounts'],
            static fn (string $right): bool => $permissions->groupHasPermission('*', $right),
            ARRAY_FILTER_USE_KEY
        );
        if (!$open) {
            return ['success', "Anonymous visitors can't edit or create accounts."];
        }
        $captcha = ExtensionRegistry::getInstance()->isLoaded('ConfirmEdit');
        $how = $captcha ? 'ConfirmEdit asks for a captcha' : 'no captcha extension is loaded';
        $can = 'Anonymous visitors can ' . implode(' and ', $open);
        return [$captcha ? 'success' : 'warning', "$can, and $how."];
    }

    /**
     * These settings show internals such as file paths, queries and stack traces to everyone, so
     * each is an error on a public wiki. The toolbar counts only where MWDebug::setup() turns it
     * on, which it doesn't for pages that a CDN or the file cache keeps.
     *
     * @return array{string,string}
     */
    private function debugCheck(): array
    {
        $config = $this->services()->getMainConfig();
        $cached = $config->get(MainConfigNames::UseCdn)
            || $config->get(MainConfigNames::UseFileCache);
        $on = array_keys(array_filter([
            '$wgShowExceptionDetails' => MwMaintenance::showsExceptionDetails(),
            '$wgShowDebug' => $config->get(MainConfigNames::ShowDebug),
            '$wgDebugComments' => $config->get(MainConfigNames::DebugComments),
            '$wgDebugToolbar' => !$cached && $config->get(MainConfigNames::DebugToolbar),
        ]));
        if (!$on) {
            return ['success', 'No debug output is shown to visitors.'];
        }
        $last = array_pop($on);
        $settings = $on ? implode(', ', $on) . " and $last show" : "$last shows";
        return ['error', "$settings debug output to visitors."];
    }

    /**
     * Logs a web request writes into the wiki's directory can be downloaded, unless the web
     * server refuses them. A relative path counts from the wiki's directory, where web requests
     * start; URLs such as udp:// aren't files. A log counts as inside both by its resolved path
     * and by its path as written, as the web server follows symlinks inside the wiki.
     *
     * @return array{string,string}
     */
    private function debugLogCheck(): array
    {
        $config = $this->services()->getMainConfig();
        $files = [
            $config->get(MainConfigNames::DebugLogFile),
            $config->get(MainConfigNames::DBerrorLog),
        ];
        foreach ($config->get(MainConfigNames::DebugLogGroups) as $group) {
            $files[] = is_array($group) ? ($group['destination'] ?? '') : $group;
        }
        $wiki = (string) realpath($this->cli->wikiPath());
        $paths = [];
        foreach (array_filter($files, 'is_string') as $file) {
            $file === '' || str_contains($file, '://')
                || $paths[] = str_starts_with($file, '/') ? $file : "$wiki/$file";
        }
        $inside = array_filter($paths, fn (string $path): bool => $this->inWiki(dirname($path)));
        if (!$inside) {
            return ['success', "No log is written inside the wiki's directory."];
        }
        $list = "'" . implode("', '", array_unique($inside)) . "'";
        $where = "inside the wiki's directory, where visitors may download them";
        return ['error', "Logs are written $where: $list."];
    }

    /**
     * Whether $dir is inside the wiki's directory, by the resolved paths or by the paths as
     * written.
     */
    private function inWiki(string $dir): bool
    {
        $wiki = $this->cli->wikiPath();
        foreach (array_filter([realpath($dir), self::lexical($dir)]) as $path) {
            foreach (array_filter([realpath($wiki), self::lexical($wiki)]) as $prefix) {
                if (str_starts_with("$path/", "$prefix/")) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * The path with . and .. taken out, without following symlinks.
     */
    private static function lexical(string $path): string
    {
        $parts = [];
        foreach (explode('/', $path) as $part) {
            if ($part === '..') {
                array_pop($parts);
            } elseif ($part !== '' && $part !== '.') {
                $parts[] = $part;
            }
        }
        return '/' . implode('/', $parts);
    }

    /**
     * Counts as `mw job count` does: all types, without the jobs a runner has claimed.
     *
     * @return array{string,string}
     */
    private function jobQueueCheck(): array
    {
        $group = $this->services()->getJobQueueGroup();
        $count = 0;
        $abandoned = 0;
        foreach ($group->getQueueTypes() as $type) {
            $count += $group->get($type)->getSize();
            $abandoned += $group->get($type)->getAbandonedCount();
        }
        $jobs = $count === 1 ? '1 job is queued' : "$count jobs are queued";
        $long = self::LONG_QUEUE;
        if ($count > $long) {
            return ['warning', "$jobs, more than $long. Check that a job runner runs them."];
        }
        $failed = $abandoned === 1 ? '1 job' : "$abandoned jobs";
        return $abandoned > 0
            ? ['warning', "$jobs. $failed failed too often to be run again."]
            : ['success', "$jobs."];
    }

    /**
     * A warning, not an error: a wiki is read-only on purpose during maintenance.
     *
     * @return array{string,string}
     */
    private function readOnlyCheck(): array
    {
        $reason = $this->readOnlyReason();
        return $reason === null
            ? ['success', "The wiki isn't read-only."]
            : ['warning', self::readOnlyMessage($reason)];
    }

    /**
     * Without $wgSecretKey, MediaWiki doesn't sign the cookie that marks blocked browsers, and
     * encrypts data in sessions with an empty key unless $wgSessionSecret is set.
     *
     * @return array{string,string}
     */
    private function secretKeyCheck(): array
    {
        $key = $this->services()->getMainConfig()->get(MainConfigNames::SecretKey);
        return is_string($key) && $key !== ''
            ? ['success', '$wgSecretKey is set.']
            : ['error', '$wgSecretKey isn\'t set.'];
    }

    /**
     * PHP scripts don't belong in the upload directory: MediaWiki refuses to upload them, so one
     * there was put by someone else, and a web server may run it. Names such as x.php.png count,
     * as some servers run them too. A folder this user can't read is a warning, as it may hide
     * one.
     *
     * @return array{string,string}
     */
    private function uploadsCheck(): array
    {
        $dir = (string) $this->services()->getMainConfig()->get(MainConfigNames::UploadDirectory);
        [$scripts, $unread] = $this->scanUploads($dir);
        if ($scripts) {
            $what = count($scripts) === 1 ? '1 PHP script' : count($scripts) . ' PHP scripts';
            return ['error', "The upload directory contains $what, such as '{$scripts[0]}'."];
        }
        if ($unread) {
            $what = count($unread) === 1 ? '' : count($unread) . ' folders, such as ';
            return ['warning', "Can't read $what'{$unread[0]}' to look for PHP scripts."];
        }
        return ['success', 'The upload directory contains no PHP scripts.'];
    }

    /**
     * The PHP scripts in $dir and the folders this user can't read, both sorted.
     *
     * @return array{string[],string[]}
     */
    private function scanUploads(string $dir): array
    {
        $unread = is_dir($dir) && !is_readable($dir) ? [$dir] : [];
        $scripts = [];
        foreach (is_dir($dir) && !$unread ? $this->uploadTree($dir) : [] as $file) {
            if ($file->isDir()) {
                $file->isReadable() || $unread[] = $file->getPathname();
                continue;
            }
            preg_match('/\.(php\d*|phtml|phar)(\.|$)/i', $file->getFilename())
                && $scripts[] = $file->getPathname();
        }
        sort($scripts);
        sort($unread);
        return [$scripts, $unread];
    }

    /**
     * Every file and folder below $dir. Folders that can't be read are listed but not entered.
     * MediaWiki's own caches are left out: with $wgCacheDirectory in the upload directory, the
     * localisation cache writes *.l10n.php files there.
     *
     * @return iterable<SplFileInfo>
     */
    private function uploadTree(string $dir): iterable
    {
        $config = $this->services()->getMainConfig();
        $caches = [];
        $store = $config->get(MainConfigNames::LocalisationCacheConf)['storeDirectory'] ?? null;
        foreach ([$config->get(MainConfigNames::CacheDirectory), $store] as $cache) {
            is_string($cache) && $cache !== '' && $caches[] = realpath($cache);
        }
        $tree = new RecursiveCallbackFilterIterator(
            new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
            static fn (SplFileInfo $file): bool => !$file->isDir()
                || !in_array($file->getRealPath(), $caches, true)
        );
        return new RecursiveIteratorIterator(
            $tree,
            RecursiveIteratorIterator::SELF_FIRST,
            RecursiveIteratorIterator::CATCH_GET_CHILD
        );
    }

    /**
     * Shows the wiki's name, MediaWiki version, server, install path, database type and language.
     *
     * ## OPTIONS
     *
     * [--format=<format>]
     * : table, json, csv or yaml.
     *
     * [--fields=<fields>]
     * : Comma-separated fields to show.
     *
     * [--field=<field>]
     * : Prints only the value of this field.
     *
     * ## EXAMPLES
     *
     *     mw site info
     *     mw @prod site info --field=version
     *
     * @param string[] $args
     * @param array<string,string|bool> $assocArgs
     */
    public function info(array $args, array $assocArgs): void
    {
        $config = $this->services()->getMainConfig();
        Formatter::item([
            'name' => $config->get(MainConfigNames::Sitename),
            'version' => MW_VERSION,
            'server' => $config->get(MainConfigNames::Server),
            'path' => $this->cli->wikiPath(),
            'database' => $config->get(MainConfigNames::DBtype),
            'language' => $config->get(MainConfigNames::LanguageCode),
        ], $assocArgs);
    }

    /**
     * Shows how many pages, articles, edits, files and users the wiki has.
     *
     * $wgArticleCountMethod decides which pages are articles. activeusers is the number of users,
     * not counting bots, who made changes in the last $wgActiveUserDays days; MediaWiki updates it
     * only from time to time. The other counts can drift after imports or direct database changes.
     *
     * ## OPTIONS
     *
     * [--rebuild]
     * : Counts everything again and saves the result before showing it.
     *
     * [--format=<format>]
     * : table, json, csv or yaml.
     *
     * [--fields=<fields>]
     * : Comma-separated fields to show.
     *
     * [--field=<field>]
     * : Prints only the value of this field.
     *
     * ## EXAMPLES
     *
     *     mw site stats
     *     mw site stats --field=articles
     *     mw site stats --rebuild
     *
     * @param string[] $args
     * @param array<string,string|bool> $assocArgs
     */
    public function stats(array $args, array $assocArgs): void
    {
        if (!empty($assocArgs['rebuild'])) {
            SiteStatsInit::doAllAndCommit(false, ['activeUsers' => true]);
        }
        Formatter::item([
            'pages' => SiteStats::pages(),
            'articles' => SiteStats::articles(),
            'edits' => SiteStats::edits(),
            'images' => SiteStats::images(),
            'users' => SiteStats::users(),
            'activeusers' => SiteStats::activeUsers(),
        ], $assocArgs);
    }

    /**
     * Makes the wiki read-only.
     *
     * Writes the reason to $wgReadOnlyFile. Visitors can still read, but nobody can edit, and
     * MediaWiki shows the reason on edit pages.
     *
     * ## OPTIONS
     *
     * [--reason=<reason>]
     * : Shown to people who try to edit. Default: The wiki is in read-only mode for maintenance.
     *
     * [--force]
     * : Replace the reason if the wiki is read-only already.
     *
     * ## EXAMPLES
     *
     *     mw site read-only activate --reason='Upgrading to MediaWiki 1.47'
     *
     * @param string[] $args
     * @param array<string,string|bool> $assocArgs
     */
    public function readOnlyActivate(array $args, array $assocArgs): void
    {
        $this->failIfReadOnlyInSettings();
        $file = $this->readOnlyFile();
        $default = 'The wiki is in read-only mode for maintenance.';
        $reason = trim((string) ($assocArgs['reason'] ?? $default));
        // MediaWiki ignores an empty file.
        $reason !== '' || Runner::error('--reason needs a value.');
        if (self::fileReadOnly($file) && empty($assocArgs['force'])) {
            Runner::error('The wiki is read-only already. Use --force to replace the reason.');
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
        Runner::success('Activated read-only mode.');
    }

    /**
     * Makes the wiki editable again.
     *
     * Deletes $wgReadOnlyFile. A $wgReadOnly in LocalSettings.php can only be removed there.
     *
     * ## EXAMPLES
     *
     *     mw site read-only deactivate
     *
     * @param string[] $args
     * @param array<string,string|bool> $assocArgs
     */
    public function readOnlyDeactivate(array $args, array $assocArgs): void
    {
        $this->failIfReadOnlyInSettings();
        $file = $this->readOnlyFile();
        $message = 'The wiki isn\'t read-only through $wgReadOnlyFile.';
        self::fileReadOnly($file) || Runner::error($message);
        @unlink($file) || Runner::error("Can't delete '$file'.");
        Runner::success('Deactivated read-only mode.');
    }

    /**
     * Shows whether the wiki is read-only, and why.
     *
     * ## EXAMPLES
     *
     *     mw site read-only status
     *
     * @param string[] $args
     * @param array<string,string|bool> $assocArgs
     */
    public function readOnlyStatus(array $args, array $assocArgs): void
    {
        $reason = $this->readOnlyReason();
        $message = $reason === null ? "The wiki isn't read-only." : self::readOnlyMessage($reason);
        Runner::line($message);
    }

    /**
     * Exits with 0 if the wiki is read-only and 1 if not, without output, for scripts.
     *
     * ## EXAMPLES
     *
     *     mw site read-only is-active && echo 'Read-only'
     *
     * @param string[] $args
     * @param array<string,string|bool> $assocArgs
     */
    public function readOnlyIsActive(array $args, array $assocArgs): void
    {
        $this->readOnlyReason() !== null || Runner::error('');
    }

    /**
     * Why the wiki is read-only, or null if it isn't: $wgReadOnly, $wgReadOnlyFile, or the
     * database, as for every edit.
     */
    private function readOnlyReason(): ?string
    {
        $reason = $this->services()->getReadOnlyMode()->getReason();
        return $reason === false ? null : (string) $reason;
    }

    /**
     * Whether $wgReadOnlyFile makes the wiki read-only: it exists and isn't empty, as MediaWiki
     * checks it, so it counts even if this user can't read it. Only called once $wgReadOnly is
     * known to be unset.
     */
    private static function fileReadOnly(string $file): bool
    {
        return is_file($file) && filesize($file) > 0;
    }

    /**
     * Fails if LocalSettings.php sets $wgReadOnly: any value, even false, wins over the file, and
     * mw can't change it.
     */
    private function failIfReadOnlyInSettings(): void
    {
        $setting = $this->services()->getMainConfig()->get(MainConfigNames::ReadOnly);
        $message = '$wgReadOnly in LocalSettings.php decides whether the wiki is read-only.';
        $setting === null || Runner::error($message);
    }

    /**
     * MediaWiki fills in "$wgUploadDirectory/lock_yBgMBwiR" if LocalSettings.php leaves it out.
     * Taken as it is, like MediaWiki's own check in this process, so status and edits agree.
     */
    private function readOnlyFile(): string
    {
        return (string) $this->services()->getMainConfig()->get(MainConfigNames::ReadOnlyFile);
    }
}
