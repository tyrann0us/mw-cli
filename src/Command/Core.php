<?php

declare(strict_types=1);

namespace MwCli\Command;

use Closure;
use Composer\Semver\Semver;
use MediaWiki\MainConfigNames;
use MediaWiki\Registration\ExtensionRegistry;
use MwCli\Command;
use MwCli\DatabaseDump;
use MwCli\Download;
use MwCli\ExitException;
use MwCli\Format;
use MwCli\Formatter;
use MwCli\MwMaintenance;
use MwCli\Package;
use MwCli\ReadOnlyFile;
use MwCli\Release;
use MwCli\Runner;
use Throwable;

/**
 * Maintains the MediaWiki installation.
 */
class Core extends Command
{
    // update-db runs maintenance/update.php, which loads MediaWiki itself.
    public const NEEDS_WIKI = ['checkUpdate', 'update', 'verifyChecksums'];

    public const NAMES = [
        'checkUpdate' => 'check-update',
        'updateDb' => 'update-db',
        'verifyChecksums' => 'verify-checksums',
    ];

    /**
     * Lists the MediaWiki releases the wiki can update to.
     *
     * A minor update is the newest release of the wiki's branch, such as 1.43.14 for 1.43.2. A
     * major update is the newest release overall, such as 1.47.1. Warns if the wiki's branch is
     * no longer supported. The releases come from mediawiki.org.
     *
     * ## OPTIONS
     *
     * [--minor]
     * : List only the minor update.
     *
     * [--major]
     * : List only the major update.
     *
     * [--format=<format>]
     * : table, json, csv, yaml or count.
     *
     * [--fields=<fields>]
     * : Comma-separated fields to show: version, update_type, package_url (the release tarball).
     *
     * [--field=<field>]
     * : Prints only the value of this field.
     *
     * ## EXAMPLES
     *
     *     mw core check-update
     *     mw core check-update --minor --field=version
     *
     * @param string[] $args
     * @param array<string,string|bool> $assocArgs
     */
    public function checkUpdate(array $args, array $assocArgs): void
    {
        $releases = $this->releases();
        $branch = Release::branch(MW_VERSION);
        $branches = array_map(Release::branch(...), $releases);
        // A branch newer than every release, such as a master build, counts as supported.
        $newest = $branches[array_key_last($branches)];
        $supported = in_array($branch, $branches, true) || version_compare($branch, $newest, '>=');
        $supported || Runner::warning("MediaWiki $branch is no longer supported.");
        $types = array_keys(array_filter([
            'minor' => $assocArgs['minor'] ?? false,
            'major' => $assocArgs['major'] ?? false,
        ])) ?: ['minor', 'major'];
        $rows = [];
        // Newest first, so each type gets its newest release.
        foreach (array_reverse($releases) as $version) {
            $type = Release::branch($version) === $branch ? 'minor' : 'major';
            if (version_compare($version, MW_VERSION, '>') && in_array($type, $types, true)) {
                $rows[$type] ??= [
                    'version' => $version,
                    'update_type' => $type,
                    'package_url' => Release::DOWNLOADS
                        . Release::branch($version) . "/mediawiki-$version.tar.gz",
                ];
            }
        }
        $table = Format::fromOption($assocArgs, Format::WITHOUT_IDS) === Format::Table;
        // Any other format's output, and --field's, is read by scripts, so it stays an empty list.
        if ($rows === [] && $table && !isset($assocArgs['field'])) {
            // Without its branch, the list doesn't tell whether the wiki has its newest release.
            $supported && Runner::success(match ($types) {
                ['minor'] => 'MediaWiki is at the latest minor release.',
                ['major'] => 'There is no major update.',
                default => 'MediaWiki is at the latest version.',
            });
            return;
        }
        $fields = ['version', 'update_type', 'package_url'];
        Formatter::items(array_values($rows), $assocArgs, $fields);
    }

    /**
     * Downloads a MediaWiki release into --path and unpacks it.
     *
     * Without --version, it takes the newest release; with a branch such as 1.43, the newest
     * release of that branch. Both come from mediawiki.org's list of supported releases. The
     * tarball comes from releases.wikimedia.org into ~/.mw/cache/, which keeps as many as `keep`
     * in the config files says, and gpgv checks its signature. Without --path on the command
     * line, it unpacks into the current directory, because the path in the config files names a
     * wiki. It needs no wiki; `mw core install` sets one up afterwards.
     *
     * ## OPTIONS
     *
     * [--version=<version>]
     * : A release such as 1.43.14, or a branch such as 1.43 for its newest release. Default:
     * the newest release.
     *
     * [--force]
     * : Unpack into a directory that isn't empty, replacing files with the same name. A
     * directory with a LocalSettings.php is a wiki, which `mw core update` updates.
     *
     * ## EXAMPLES
     *
     *     mw --path=/var/www/w core download
     *     mw core download --version=1.43
     *
     * @param string[] $args
     * @param array<string,string|bool> $assocArgs
     */
    public function download(array $args, array $assocArgs): void
    {
        $dir = $this->cli->targetPath();
        file_exists($dir) && !is_dir($dir) && Runner::error("'$dir' isn't a directory.");
        // A wiki there is updated with `mw core update`, which keeps a backup. This also guards
        // against a --path that an SSH alias passes on, which names the remote wiki.
        is_file("$dir/LocalSettings.php") && Runner::error(
            "'$dir' holds a wiki. Use `mw core update` to update it."
        );
        $empty = !is_dir($dir) || scandir($dir) === ['.', '..'];
        $empty || !empty($assocArgs['force'])
            || Runner::error("'$dir' isn't empty. Use --force to unpack into it anyway.");
        $keep = $this->cli->keep();
        // Without a wiki, there are no proxy settings for MediaWiki's client.
        $download = new Download(null);
        $version = self::downloadVersion($assocArgs['version'] ?? null, $download);
        Runner::progress("Downloading MediaWiki $version...");
        $cache = $this->cli->cacheDir();
        $release = Release::get($version, $cache, static fn (): Download => $download);
        // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Reported below.
        is_dir($dir) || @mkdir($dir, 0755, true) || Runner::error("Can't create '$dir'.");
        // Ctrl-C or a lost SSH connection mustn't leave the files half moved.
        $previous = self::ignoreSignals();
        try {
            $release->unpackInto($dir);
        } finally {
            self::restoreSignals($previous);
        }
        Release::prune($cache, $keep, [$version]);
        Runner::success("Downloaded MediaWiki $version to '$dir'.");
    }

    /**
     * Installs the MediaWiki in --path and writes its LocalSettings.php.
     *
     * Runs MediaWiki's installer, which creates the database tables and the administrator. The
     * passwords come from stdin, the administrator's on the first line and the database user's
     * on the second, and reach the installer in files only it can read, never on a command line.
     * Without --path on the command line, it installs the MediaWiki in the current directory.
     * Extensions are added afterwards with `mw extension install --activate`.
     *
     * ## OPTIONS
     *
     * --url=<url>
     * : The wiki's address, such as https://wiki.example.org/w. Its path is where index.php is.
     *
     * --title=<title>
     * : The wiki's name.
     *
     * --admin-user=<user>
     * : The administrator's user name.
     *
     * [--lang=<code>]
     * : The wiki's language. Default: en.
     *
     * [--dbtype=<type>]
     * : mysql, postgres or sqlite. Default: mysql.
     *
     * [--dbhost=<host>]
     * : The database server, with a port if needed. Default: localhost.
     *
     * [--dbname=<name>]
     * : The database. Default: my_wiki.
     *
     * [--dbuser=<user>]
     * : The database user. Default: root.
     *
     * [--dbprefix=<prefix>]
     * : A prefix for the table names.
     *
     * [--dbpath=<dir>]
     * : The directory of SQLite databases, relative to the current directory. Default: data in
     * the wiki's directory.
     *
     * [--skins=<skins>]
     * : Comma-separated skins to load. Default: all in skins/.
     *
     * ## EXAMPLES
     *
     *     printf '%s\n%s\n' "$ADMIN_PASSWORD" "$DB_PASSWORD" | mw --path=/var/www/w core install \
     *         --url=https://wiki.example.org/w --title='Example Wiki' --admin-user=Admin \
     *         --dbname=wiki --dbuser=wiki
     *     echo "$ADMIN_PASSWORD" | mw core install --url=http://localhost --title=Test \
     *         --admin-user=Admin --dbtype=sqlite --dbpath=/var/lib/mediawiki
     *
     * @param string[] $args
     * @param array<string,string|bool> $assocArgs
     */
    public function install(array $args, array $assocArgs): void
    {
        $dir = $this->cli->targetPath();
        is_file("$dir/maintenance/run.php") && is_file("$dir/includes/Defines.php")
            || Runner::error("'$dir' has no MediaWiki files. Run `mw core download` first.");
        // Installed already is a success, so provisioning scripts can run it again.
        if (is_file("$dir/LocalSettings.php")) {
            Runner::success("The wiki in '$dir' is already installed.");
            return;
        }
        $title = (string) $assocArgs['title'];
        $admin = (string) $assocArgs['admin-user'];
        // The installer asks for an empty or "0" name, and stdin is already read, so its
        // defaults would replace the other options.
        foreach (['--title' => $title, '--admin-user' => $admin] as $option => $value) {
            in_array(trim($value), ['', '0'], true) && Runner::error("$option needs a value.");
        }
        $url = (string) $assocArgs['url'];
        $parts = parse_url($url) ?: [];
        in_array($parts['scheme'] ?? '', ['http', 'https'], true) && isset($parts['host'])
            || Runner::error("Invalid URL '$url'.");
        stream_isatty(STDIN) && Runner::error(
            "The passwords are read from stdin: the administrator's on the first line, the "
            . "database user's on the second. Pipe them in."
        );
        $passwords = explode("\n", str_replace("\r", '', (string) stream_get_contents(STDIN)));
        $passwords[0] !== '' || Runner::error("The administrator's password is empty.");
        $files = [];
        try {
            $options = $this->installOptions($assocArgs, $parts);
            $secrets = ['passfile' => $passwords[0], 'dbpassfile' => $passwords[1] ?? ''];
            foreach ($secrets as $name => $password) {
                // tempnam() creates the file readable for its owner only.
                $files[] = $file = (string) tempnam(sys_get_temp_dir(), 'mw-cli-');
                file_put_contents($file, $password);
                $options[] = "--$name=$file";
            }
            // Ctrl-C reaches the installer, while mw goes on to remove the password files. The
            // -- keeps a name that starts with - from being read as an option.
            $previous = self::ignoreSignals();
            $this->maintenance(['install', ...$options, '--', $title, $admin], false, $dir);
        } finally {
            self::restoreSignals($previous ?? []);
            array_map('unlink', $files);
        }
        Runner::success("Installed the wiki '$title' at '$url'.");
    }

    /**
     * Updates MediaWiki to a newer release.
     *
     * Updates to the newest release of the wiki's branch, such as 1.43.14 for 1.43.2, or to the
     * release given. Only for a wiki installed from the release tarball: a git checkout, or a
     * wiki whose composer.local.json adds packages to vendor/, is refused.
     *
     * Checks first and stops before any change if a check fails: the PHP and database versions
     * the release needs, extensions and skins that don't support it, core files that differ
     * from the wiki's release (see `mw core verify-checksums`), write permissions and free disk
     * space. Then, while the wiki is read-only, it backs up the database and the files it
     * replaces into ~/.mw/backups/ and replaces the release's files, its bundled extensions and
     * skins included. Last, it runs `mw core update-db`. LocalSettings.php, images/, other
     * extensions and skins, and files that aren't part of a release stay. If a step fails, it
     * puts the files back and says where the backup is. Afterwards the wiki is read-only if the
     * database update had started or a file couldn't be put back, and editable otherwise.
     *
     * After a failed database update, the files are back at the old version, but the database can
     * be half updated. If the error says that not all files are back, copy the backup's files/ over
     * the wiki's directory first. Restore the database while the wiki is still read-only. Edits
     * saved while the database update ran are lost, because the wiki is editable during that step.
     *
     * On MySQL and MariaDB, use the mysql client, as `mw db import` refuses a read-only wiki. Run
     * it in the backup's directory with the server, user and database from LocalSettings.php. A
     * port in $wgDBserver goes into --port, a socket into --socket. Tables that the update added
     * stay in the database; the old version doesn't use them.
     *
     *       cat database.sql | mysql --host=localhost --user=wiki --password my_wiki
     *
     * On SQLite, stop the web server and everything else that uses the wiki, such as cron jobs.
     * Then copy the backup over the database file, which must belong to the same owner as before.
     * `mw config get SQLiteDataDir` prints its directory, and `mw config get DBname` its name
     * without .sqlite. If a file with the same name and -wal at the end is next to it, move that
     * away first, or the database stays half updated without an error.
     *
     *       cp database.sqlite /var/www/data/my_wiki.sqlite
     *
     * Then make the wiki editable again and clear its caches:
     *
     *       mw site read-only deactivate
     *       mw cache flush
     *
     * If $wgMainCacheType keeps the object cache outside the restored database, clear that too.
     * Otherwise pages can show the text of lost edits. On SQLite, CACHE_DB can be a file of its
     * own, wikicache.sqlite.
     *
     * After an update, only the wiki's newest 3 backups stay, and the cache keeps the tarballs
     * of the newest 3 versions. `keep = 5` in ~/.mw/config.ini or mw.ini changes that number;
     * `keep = 0` keeps everything.
     *
     * ## OPTIONS
     *
     * [--version=<version>]
     * : Update to this release, e.g. 1.47.1 for a major update.
     *
     * [--dry-run]
     * : Only run the checks.
     *
     * [--force]
     * : Replace core files that differ from the wiki's release too. The backup keeps them.
     *
     * [--skip-db-backup]
     * : Don't back up the database, e.g. because it has a backup of its own. Needed without
     * mysqldump, and for databases other than MySQL, MariaDB and SQLite.
     *
     * [--yes]
     * : Update without asking.
     *
     * ## EXAMPLES
     *
     *     mw core update --dry-run
     *     mw core update --version=1.47.1 --yes
     *
     * @param string[] $args
     * @param array<string,string|bool> $assocArgs
     */
    public function update(array $args, array $assocArgs): void
    {
        $wiki = $this->cli->wikiPath();
        $current = MW_VERSION;
        $git = "'$wiki' is a git checkout. Update it with git.";
        file_exists("$wiki/.git") && Runner::error($git);
        is_file("$wiki/composer.local.json") && Runner::error(
            'composer.local.json adds packages to vendor/, which the update would replace. '
            . 'Update MediaWiki with Composer.'
        );
        preg_match('/^\d+\.\d+\.\d+$/', $current)
            || Runner::error("MediaWiki $current isn't a release, so it can't be updated.");
        $target = isset($assocArgs['version'])
            ? (string) $assocArgs['version']
            : $this->newestPatch();
        if ($target === null) {
            Runner::success('MediaWiki is at the latest minor release.');
            return;
        }
        // A success, so that provisioning scripts can run it again.
        if ($target === $current) {
            Runner::success("MediaWiki is up to date at version $current.");
            return;
        }
        version_compare($target, $current, '>')
            || Runner::error("MediaWiki $target isn't newer than $current.");
        $keep = $this->cli->keep();
        $old = iterator_to_array($this->release($current)->files());
        $release = $this->release($target);
        $source = $release->extract();
        $new = iterator_to_array($release->files());
        $replace = null;
        try {
            $replace = $this->updateTo($wiki, $target, $source, $old, $new, $assocArgs);
        } finally {
            $cache = $this->cli->cacheDir();
            $versions = [$current, $target];
            MwMaintenance::afterShutdown(
                static function () use ($replace, $source, $cache, $keep, $versions): void {
                    try {
                        $replace === null || $replace();
                    } finally {
                        // Unpacked anew on every run, and as large as the wiki.
                        Package::removeDir($source);
                        Release::prune($cache, $keep, $versions);
                    }
                }
            );
        }
    }

    /**
     * Checks the update from the release with the files $old to the one with the files $new,
     * unpacked in $source. Returns the step that replaces the files, which runs after MediaWiki
     * shut down (see MwMaintenance::afterShutdown()), or null for --dry-run.
     *
     * @param array<string,string> $old
     * @param array<string,string> $new
     * @param array<string,string|bool> $assocArgs
     */
    private function updateTo(
        string $wiki,
        string $target,
        string $source,
        array $old,
        array $new,
        array $assocArgs
    ): ?Closure {

        $current = MW_VERSION;
        $removed = self::removed($old, $new);
        $force = !empty($assocArgs['force']);
        $skipDb = !empty($assocArgs['skip-db-backup']);
        $problems = [
            ...($force ? [] : $this->changed($old)),
            ...$this->requirements($source),
            ...$this->extensionProblems($wiki, array_keys($old), array_keys($new), $target, $force),
            ...$this->spaceProblems($wiki, $source, array_keys($new + $removed), $skipDb),
            ...($skipDb ? [] : $this->backupProblems()),
            ...$this->readOnlyProblems(),
        ];
        // In the error, one per line, as --quiet hides warnings.
        $problems === [] || Runner::error(
            implode("\n", ["MediaWiki can't be updated to $target.", ...$problems])
        );
        if (!empty($assocArgs['dry-run'])) {
            Runner::success("MediaWiki can be updated from $current to $target.");
            return null;
        }
        Runner::confirm("Update MediaWiki from $current to $target?", $assocArgs);
        [$new, $removed] = [array_keys($new), array_keys($removed)];
        return function () use ($wiki, $source, $current, $target, $new, $removed, $skipDb): void {
            $backup = $this->replace($wiki, $source, $target, $new, $removed, $skipDb);
            self::pruneBackups(dirname($backup), $this->cli->keep());
            Runner::success(
                "Updated MediaWiki from $current to $target. The backup is in '$backup'."
            );
        };
    }

    /**
     * Updates the database after an upgrade of MediaWiki or an extension.
     *
     * Runs maintenance/update.php, which changes the database schema and migrates data as
     * needed. Asks first.
     *
     * ## OPTIONS
     *
     * [--yes]
     * : Update without asking.
     *
     * ## EXAMPLES
     *
     *     mw core update-db
     *     mw core update-db --yes
     *
     * @param string[] $args
     * @param array<string,string|bool> $assocArgs
     */
    public function updateDb(array $args, array $assocArgs): void
    {
        // Fails outside a wiki before asking.
        $this->cli->wikiPath();
        Runner::confirm('Update the database?', $assocArgs);
        // We asked already, so the script's own five-second countdown isn't needed.
        $this->maintenance(['update', '--quick']);
        Runner::success('Updated the database.');
    }

    /**
     * Compares the wiki's files with the release tarball of its version.
     *
     * Lists the files that differ from the release or are missing, and exits with 1 if there
     * are any. Files that the release doesn't contain, such as LocalSettings.php, images/ and
     * extensions installed separately, don't count. The tarball comes from
     * releases.wikimedia.org and is kept in ~/.mw/cache/, together with those of the newest 3
     * versions (see `keep` in `mw help core update`). If gpgv is installed, its signature is
     * checked.
     *
     * ## OPTIONS
     *
     * [--version=<version>]
     * : Compare with this release instead of the wiki's version, e.g. 1.43.14.
     *
     * [--exclude=<files>]
     * : Comma-separated files and directories not to check, relative to the wiki's directory,
     * e.g. vendor when composer.local.json adds packages to it.
     *
     * [--format=<format>]
     * : plain (one warning per file), table, json, csv, yaml or count. Default: plain.
     *
     * ## EXAMPLES
     *
     *     mw core verify-checksums
     *     mw core verify-checksums --exclude=vendor,index.php --format=json
     *
     * @param string[] $args
     * @param array<string,string|bool> $assocArgs
     */
    public function verifyChecksums(array $args, array $assocArgs): void
    {
        $release = $this->release((string) ($assocArgs['version'] ?? MW_VERSION));
        Release::prune($this->cli->cacheDir(), $this->cli->keep(), [$release->version]);
        $exclude = array_map('trim', explode(',', (string) ($assocArgs['exclude'] ?? '')));
        $rows = [];
        foreach ($this->differences($release->files()) as $path => $message) {
            // A file, or a directory with everything in it.
            $excluded = array_filter($exclude, static fn (string $skip): bool => $path === $skip
                || str_starts_with($path, rtrim($skip, '/') . '/'));
            if ($excluded === []) {
                $rows[] = ['file' => $path, 'message' => $message];
            }
        }
        $plain = ($assocArgs['format'] ?? 'plain') === 'plain';
        foreach ($plain ? $rows : [] as $row) {
            Runner::warning("{$row['message']}: {$row['file']}");
        }
        if (!$plain) {
            Formatter::items($rows, $assocArgs, ['file', 'message']);
        }
        $rows === [] || Runner::error("MediaWiki installation doesn't verify against checksums.");
        // Not after a format's output, which scripts read whole.
        if ($plain) {
            Runner::success('MediaWiki installation verifies against checksums.');
        }
    }

    /**
     * A release from the cache in ~/.mw/cache/, downloaded into it first if needed.
     */
    private function release(string $version): Release
    {
        $download = fn (): Download => new Download(
            $this->services()->getHttpRequestFactory(),
            $this->statusText(...),
            true
        );
        return Release::get($version, $this->cli->cacheDir(), $download);
    }

    /**
     * A release's files that differ in the wiki or are missing, with the message for each.
     * Files the release doesn't contain don't count.
     *
     * @param iterable<string,string> $files The release's files, with their hashes.
     * @return array<string,string>
     */
    private function differences(iterable $files): array
    {
        $wiki = $this->cli->wikiPath();
        $differences = [];
        foreach ($files as $path => $hash) {
            $message = match (true) {
                !is_file("$wiki/$path") => "File doesn't exist",
                hash_file('sha256', "$wiki/$path") !== $hash
                    => "File doesn't verify against checksum",
                default => null,
            };
            if ($message !== null) {
                $differences[$path] = $message;
            }
        }
        return $differences;
    }

    /**
     * The newest release of the wiki's branch if it's newer than the wiki, else null.
     */
    private function newestPatch(): ?string
    {
        $branch = Release::branch(MW_VERSION);
        $releases = array_filter(
            $this->releases(),
            static fn (string $version): bool => Release::branch($version) === $branch
        );
        // Without its branch, the list doesn't tell whether the wiki is up to date.
        $releases !== [] || Runner::error(
            "MediaWiki $branch is no longer supported. Use --version to update to a supported "
            . 'release; `mw core check-update` lists them.'
        );
        $newest = end($releases);
        return version_compare($newest, MW_VERSION, '>') ? $newest : null;
    }

    /**
     * Problems with core files that differ from the wiki's release, which the update would
     * overwrite. Missing files don't matter: the update adds them.
     *
     * @param array<string,string> $old The files of the wiki's release, with their hashes.
     * @return list<string>
     */
    private function changed(array $old): array
    {
        $problems = [];
        foreach ($this->differences($old) as $path => $message) {
            $message === "File doesn't exist" || $problems[] = "$message: $path";
        }
        if ($problems !== []) {
            $problems[] = 'The update would replace the changed files. Use --force to replace them '
                . 'anyway; the backup keeps them.';
        }
        return $problems;
    }

    /**
     * Problems with the PHP and database versions that the release in $source needs: PHP from
     * its composer.json, the database from its installer, which keeps the minimum versions in
     * the source only. A version it doesn't state isn't checked.
     *
     * @return list<string>
     */
    private function requirements(string $source): array
    {
        $problems = [];
        $composer = json_decode((string) file_get_contents("$source/composer.json"), true);
        $php = $composer['require']['php'] ?? null;
        // Without a suffix such as -1ubuntu2, which Semver doesn't take as a version.
        $running = PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION . '.' . PHP_RELEASE_VERSION;
        if (is_string($php) && !Semver::satisfies($running, $php)) {
            $problems[] = "The release needs PHP $php, but this is PHP $running.";
        }
        $db = $this->services()->getConnectionProvider()->getReplicaDatabase();
        $type = $db->getType();
        $server = $db->getServerVersion();
        // In includes/Installer/ from MediaWiki 1.44 on, includes/installer/ before.
        $dir = is_dir("$source/includes/Installer") ? 'Installer' : 'installer';
        // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- an unknown type has none.
        $installer = (string) @file_get_contents(
            "$source/includes/$dir/" . ucfirst($type) . 'Installer.php'
        );
        // MySQL and MariaDB have a minimum each.
        $pattern = $type === 'mysql'
            ? "/'" . (str_contains($server, 'MariaDB') ? 'MariaDB' : 'MySQL') . "' => '([\d.]+)'/"
            : '/\$minimumVersion = \'([\d.]+)\'/';
        preg_match('/^[\d.]+/', $server, $running);
        if (
            preg_match($pattern, $installer, $minimum)
            && version_compare($running[0] ?? '0', $minimum[1], '<')
        ) {
            $problems[] = "The release needs $type $minimum[1] or later, but the database is "
                . "$server.";
        }
        return $problems;
    }

    /**
     * Problems with loaded extensions and skins whose extension.json excludes the new release.
     * Those that the new release bundles are replaced by its own and aren't checked. Warns about
     * those it starts or stops bundling.
     *
     * @param list<string> $old The files of the wiki's release.
     * @param list<string> $new The files of the new release.
     * @return list<string>
     */
    private function extensionProblems(string $wiki, array $old, array $new, string $target, bool $force): array
    {
        [$before, $after] = [self::bundled($old), self::bundled($new)];
        $problems = [];
        // Its files would land on top of the copy in the wiki, loaded or not, which keeps the
        // files the release lacks, so the two versions would mix.
        foreach (array_keys(array_diff_key($after, $before)) as $key) {
            $force || !file_exists("$wiki/$key") || $problems[] = "MediaWiki $target bundles "
                . "$key, which is already installed. Use --force to replace its files with those "
                . 'of the release.';
        }
        foreach (ExtensionRegistry::getInstance()->getAllThings() as $name => $info) {
            // Relative to the wiki; one loaded from elsewhere stays as it is.
            $dir = dirname((string) $info['path']);
            $key = str_starts_with($dir, "$wiki/") ? substr($dir, strlen("$wiki/")) : '';
            if (isset($after[$key])) {
                continue;
            }
            isset($before[$key]) && Runner::warning(
                "MediaWiki $target no longer bundles $name, which stays at its current version."
            );
            $json = json_decode((string) file_get_contents((string) $info['path']), true);
            $needs = $json['requires']['MediaWiki'] ?? null;
            if (is_string($needs) && !Semver::satisfies($target, $needs)) {
                $problems[] = "$name needs MediaWiki $needs.";
            }
        }
        return $problems;
    }

    /**
     * Files of the old release that the new one drops, such as removed classes. Extensions and
     * skins that it no longer bundles at all stay installed.
     *
     * @param array<string,string> $old
     * @param array<string,string> $new
     * @return array<string,string>
     */
    private static function removed(array $old, array $new): array
    {
        $dropped = array_diff_key(self::bundled(array_keys($old)), self::bundled(array_keys($new)));
        return array_filter(
            array_diff_key($old, $new),
            static fn (string $path): bool => !isset($dropped[self::bundle($path)]),
            ARRAY_FILTER_USE_KEY
        );
    }

    /**
     * The directories of the extensions and skins that a release bundles, such as
     * extensions/Cite, as keys.
     *
     * @param list<string> $files The files of the release.
     * @return array<string,int>
     */
    private static function bundled(array $files): array
    {
        return array_flip(array_filter(array_map(self::bundle(...), $files)));
    }

    /**
     * The directory of the bundled extension or skin that a file of a release belongs to, or ''.
     */
    private static function bundle(string $file): string
    {
        return preg_match('#^(?:extensions|skins)/[^/]+(?=/)#', $file, $match) ? $match[0] : '';
    }

    /**
     * Problems with writing the files: directories the update can't write to, and free disk
     * space for the new files and for the backup of the old ones.
     *
     * @param list<string> $paths The files of the new release, and those it drops.
     * @return list<string>
     */
    private function spaceProblems(string $wiki, string $source, array $paths, bool $skipDb): array
    {
        $dirs = [];
        $needed = 0;
        // ponytail: a mysqldump's size isn't known beforehand, so only SQLite counts.
        $database = $skipDb ? null : $this->databaseFile();
        $backup = $database !== null ? (int) filesize($database) : 0;
        foreach ($paths as $path) {
            // Each file is replaced by a rename, so its directory, or the first one that
            // exists, must be writable.
            $dir = dirname("$wiki/$path");
            while (!is_dir($dir)) {
                $dir = dirname($dir);
            }
            $dirs[$dir] = true;
            $needed += is_file("$source/$path") ? (int) filesize("$source/$path") : 0;
            $backup += is_file("$wiki/$path") ? (int) filesize("$wiki/$path") : 0;
        }
        $problems = [];
        foreach (array_keys($dirs) as $dir) {
            is_writable($dir) || $problems[] = "Can't write to '$dir'.";
        }
        $backups = dirname($this->cli->cacheDir());
        return [...$problems, ...self::freeSpaceProblems([$wiki => $needed, $backups => $backup])];
    }

    /**
     * @param array<string,int> $bytes The bytes each directory needs.
     * @return list<string>
     */
    private static function freeSpaceProblems(array $bytes): array
    {
        // On one filesystem, both need room at once.
        $needs = [];
        foreach ($bytes as $dir => $size) {
            $device = (int) (stat($dir) ?: ['dev' => 0])['dev'];
            $needs[$device] = [$dir, ($needs[$device][1] ?? 0) + $size];
        }
        $problems = [];
        foreach ($needs as [$dir, $size]) {
            (float) disk_free_space($dir) >= $size || $problems[] = "'$dir' needs "
                . (int) ceil($size / 1e6) . ' MB of free disk space.';
        }
        return $problems;
    }

    /**
     * Problems with backing up the database: MySQL and MariaDB need mysqldump, SQLite is copied,
     * other databases can't be backed up.
     *
     * @return list<string>
     */
    private function backupProblems(): array
    {
        $type = $this->config(MainConfigNames::DBtype);
        exec('command -v mysqldump', $unused, $code);
        $possible = $type === 'sqlite' || ($type === 'mysql' && $code === 0);
        return $possible ? [] : [
            "MW-CLI can't back up this $type database: it copies SQLite, and backs up MySQL and "
            . 'MariaDB with mysqldump. Use --skip-db-backup if the database has a backup of its '
            . 'own.',
        ];
    }

    /**
     * Backs up the database and the files, replaces the files and runs update.php. If anything
     * fails, even a PHP error, the files are put back. The wiki is read-only afterwards if
     * update.php was started, as a database that it changed halfway needs a look before it's
     * restored, or if a file couldn't be put back. Otherwise it's as before and editable again.
     *
     * The wiki is read-only from the backup on, so the backup misses no edit, until the files
     * are replaced: update.php fails on a read-only wiki. Ctrl-C, a closed SSH connection
     * and SIGTERM are ignored meanwhile, as they would stop the update halfway; update.php
     * still gets them and fails, which puts the files back.
     *
     * @param list<string> $new The files of the new release.
     * @param list<string> $removed Files of the old release that the new one drops.
     */
    private function replace(
        string $wiki,
        string $source,
        string $target,
        array $new,
        array $removed,
        bool $skipDb
    ): string {

        $backup = $this->backupDir() . '/mediawiki-' . MW_VERSION . '-' . date('YmdHis');
        // Known before anything changes, so a rollback after any step removes only these.
        $added = array_filter($new, static fn (string $path): bool => !is_file("$wiki/$path"));
        $readOnly = new ReadOnlyFile($this->services()->getMainConfig());
        $reason = "MediaWiki is being updated to $target.";
        // Someone else may have switched it on since the checks, while the question waited.
        $readOnly->isActive() && Runner::error(
            "The wiki has become read-only, so update.php can't run. Make it editable first."
        );
        Runner::progress('Making the wiki read-only...');
        $readOnly->activate($reason, false);
        $previous = self::ignoreSignals();
        $saved = [];
        $updating = false;
        try {
            Runner::progress("Backing up to '$backup'...");
            $skipDb || $this->backupDatabase($backup);
            // Until all are saved, none is replaced, so there's nothing to put back.
            $saved = self::backupFiles($wiki, "$backup/files", [...$new, ...$removed]);
            Runner::progress('Replacing the files...');
            foreach ($new as $path) {
                self::put("$source/$path", "$wiki/$path");
            }
            foreach ($removed as $path) {
                is_file("$wiki/$path") && unlink("$wiki/$path");
            }
            Runner::progress('Making the wiki editable again...');
            $readOnly->deactivate();
            // vendor/ comes with the release, which doesn't always match its composer.json
            // (1.47.1 requires guzzle 7.17.0 and ships 7.18.0), so update.php's check of it
            // would fail.
            $updating = true;
            $this->maintenance(['update', '--quick', '--skip-external-dependencies']);
        } catch (Throwable $exception) {
            // In the error, as --quiet hides warnings. Only a script that failed has no message.
            $why = rtrim($exception->getMessage(), '.') ?: 'update.php failed';
            // Before the files are put back, so nobody edits meanwhile.
            $updating && self::switchReadOnly($readOnly, $reason);
            $failed = self::restore($wiki, "$backup/files", $added, $saved);
            $keep = $updating || $failed !== [];
            $updating || self::switchReadOnly($readOnly, $keep ? $reason : null);
            // Until all files are saved, none is replaced. The backup can hold a database dump.
            [$files, $name] = match (true) {
                $saved === [] => ['Nothing was changed', 'An incomplete backup'],
                $failed === [] => ['Its files are back at ' . MW_VERSION, 'The backup'],
                default => ['Not all of its files are back at ' . MW_VERSION, 'The backup'],
            };
            $state = self::readOnlyState($readOnly->isActive(), $keep);
            $where = is_dir($backup) ? " $name is in '$backup'." : '';
            Runner::error("Can't update MediaWiki to $target. $why. $files$state$where");
        } finally {
            self::restoreSignals($previous);
        }
        return $backup;
    }

    /**
     * Ignores Ctrl-C, a closed SSH connection (SIGHUP) and a kill (SIGTERM), which would stop
     * an update or a download halfway, and returns their handlers before.
     *
     * @return array<int,mixed>
     */
    private static function ignoreSignals(): array
    {
        $previous = [];
        foreach (function_exists('pcntl_signal') ? [SIGINT, SIGHUP, SIGTERM] : [] as $signal) {
            $previous[$signal] = pcntl_signal_get_handler($signal);
            pcntl_signal($signal, static fn () => null);
        }
        return $previous;
    }

    /**
     * @param array<int,mixed> $previous The handlers ignoreSignals() returned.
     */
    private static function restoreSignals(array $previous): void
    {
        foreach ($previous as $signal => $handler) {
            pcntl_signal($signal, $handler);
        }
    }

    /**
     * Copies those of $paths that the wiki has into $files, and returns them.
     *
     * @param list<string> $paths
     * @return list<string>
     */
    private static function backupFiles(string $wiki, string $files, array $paths): array
    {
        $saved = array_values(
            array_filter($paths, static fn (string $path): bool => is_file("$wiki/$path"))
        );
        foreach ($saved as $path) {
            self::put("$wiki/$path", "$files/$path");
        }
        return $saved;
    }

    /**
     * The end of a failed update's error: whether the wiki is read-only, and whether it should be.
     */
    private static function readOnlyState(bool $active, bool $expected): string
    {
        return ($active === $expected ? ', and' : ', but') . ' the wiki '
            . ($active ? 'is' : "isn't") . ' read-only.';
    }

    /**
     * Makes the wiki read-only for $reason after a failed update, or editable without one.
     */
    private static function switchReadOnly(ReadOnlyFile $readOnly, ?string $reason): void
    {
        // Its error mustn't hide where things stand.
        try {
            $reason === null ? $readOnly->deactivate() : $readOnly->activate($reason, true);
        } catch (ExitException $exception) {
            Runner::warning($exception->getMessage());
        }
    }

    /**
     * update.php fails on a read-only wiki, and the update makes the wiki read-only through
     * $wgReadOnlyFile, as `mw site read-only activate` does, which $wgReadOnly overrides.
     *
     * @return list<string>
     */
    private function readOnlyProblems(): array
    {
        $config = $this->services()->getMainConfig();
        $dir = dirname((string) $config->get(MainConfigNames::ReadOnlyFile));
        return array_values(array_filter([
            $this->services()->getReadOnlyMode()->isReadOnly()
                ? "The wiki is read-only, so update.php can't run. Make it editable first." : '',
            $config->get(MainConfigNames::ReadOnly) !== null
                ? '$wgReadOnly in LocalSettings.php decides whether the wiki is read-only, so the '
                    . "update can't make it read-only. Remove the setting first." : '',
            is_writable($dir) ? '' : "Can't write to '$dir', so the update can't make the wiki "
                . 'read-only.',
        ]));
    }

    /**
     * ~/.mw/backups/<wiki path>, such as var%2Fwww%2Fw: each wiki has its own, so keep counts its
     * backups only.
     */
    private function backupDir(): string
    {
        $name = rawurlencode(trim($this->cli->wikiPath(), '/'));
        return dirname($this->cli->cacheDir()) . "/backups/$name";
    }

    /**
     * Removes the backups in $dir beyond the newest $keep (0 keeps all). Only after an update
     * that worked: after one that failed, its backup and the older ones may still be needed.
     */
    private static function pruneBackups(string $dir, int $keep): void
    {
        // Named mediawiki-<version>-<YmdHis>; the time at the end orders them.
        $backups = glob("$dir/mediawiki-*") ?: [];
        usort(
            $backups,
            static fn (string $one, string $two): int => strcmp(substr($two, -14), substr($one, -14))
        );
        foreach ($keep === 0 ? [] : array_slice($backups, $keep) as $backup) {
            Package::removeDir($backup);
        }
    }

    /**
     * Puts the backed-up files back and removes the files that the update added. Goes on past
     * a file it can't write or remove, and returns those.
     *
     * @param array<string> $added
     * @param list<string> $saved
     * @return array<string>
     */
    private static function restore(string $wiki, string $files, array $added, array $saved): array
    {
        $left = array_filter(
            $added,
            static fn (string $path): bool => is_file("$wiki/$path") && !unlink("$wiki/$path")
        );
        $failed = array_filter(
            $saved,
            static fn (string $path): bool => !self::write("$files/$path", "$wiki/$path")
        );
        return [...$left, ...$failed];
    }

    /**
     * Copies a file, or fails.
     */
    private static function put(string $from, string $to): void
    {
        self::write($from, $to) || Runner::error("Can't write '$to'.");
    }

    /**
     * Copies a file through a temporary one next to the target and a rename, so nothing reads
     * a half-written file. Keeps whether it's executable. False if it can't.
     */
    private static function write(string $from, string $to): bool
    {
        $dir = dirname($to);
        // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- The caller reports it.
        is_dir($dir) || @mkdir($dir, 0755, true);
        $temp = "$to.mw-cli-" . bin2hex(random_bytes(4));
        // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- The caller reports it.
        return @copy($from, $temp) && chmod($temp, fileperms($from) & 0777) && rename($temp, $to);
    }

    /**
     * The SQLite database's file, or null for other databases.
     */
    private function databaseFile(): ?string
    {
        return $this->config(MainConfigNames::DBtype) === 'sqlite'
            ? $this->config(MainConfigNames::SQLiteDataDir) . '/'
                . $this->config(MainConfigNames::DBname) . '.sqlite'
            : null;
    }

    /**
     * Copies the SQLite database, or dumps MySQL or MariaDB with mysqldump, into $backup. The
     * password goes through the environment, which other users can't read, not argv.
     */
    private function backupDatabase(string $backup): void
    {
        // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Report below.
        is_dir($backup) || @mkdir($backup, 0700, true) || Runner::error("Can't create '$backup'.");
        $db = $this->services()->getDBLoadBalancerFactory()->getMainLB()
            ->getMaintenanceConnectionRef(DB_PRIMARY);
        $dump = new DatabaseDump($this->services()->getMainConfig(), $db);
        // The whole database, with tables that other wikis share, which update.php can change.
        $failed = $db->getType() === 'sqlite'
            ? $dump->copySqlite("$backup/database.sqlite", 'mw core update')
            : $dump->export([], "$backup/database.sql");
        $failed === null || Runner::error("Can't back up the database: $failed.");
    }

    /**
     * The installer's options for `mw core install`: the server and script path from the URL,
     * and the database and other settings as given.
     *
     * @param array<string,string|bool> $assocArgs
     * @param array<string,int|string> $url The parts of --url.
     * @return list<string>
     */
    private function installOptions(array $assocArgs, array $url): array
    {
        $port = isset($url['port']) ? ":{$url['port']}" : '';
        $options = [
            "--server={$url['scheme']}://{$url['host']}$port",
            '--scriptpath=' . rtrim((string) ($url['path'] ?? ''), '/'),
        ];
        $names = [
            'lang' => 'lang',
            'dbtype' => 'dbtype',
            'dbhost' => 'dbserver',
            'dbname' => 'dbname',
            'dbuser' => 'dbuser',
            'dbprefix' => 'dbprefix',
            'dbpath' => 'dbpath',
            'skins' => 'skins',
        ];
        // The installer writes --dbpath into LocalSettings.php as it is, where a relative path
        // would depend on the directory of each request.
        isset($assocArgs['dbpath'])
            && $assocArgs['dbpath'] = $this->cli->absolutePath((string) $assocArgs['dbpath']);
        foreach (array_intersect_key($names, $assocArgs) as $option => $name) {
            $options[] = "--$name=" . (string) $assocArgs[$option];
        }
        return $options;
    }

    /**
     * A setting of the wiki.
     */
    private function config(string $name): mixed
    {
        return $this->services()->getMainConfig()->get($name);
    }

    /**
     * The release that --version names: a release as it is, the newest of a branch, or, without
     * it, the newest of all. Only branches and the default need mediawiki.org's list.
     */
    private static function downloadVersion(mixed $version, Download $download): string
    {
        $version = is_string($version) ? $version : null;
        if ($version !== null && !preg_match('/^\d+\.\d+$/', $version)) {
            return $version;
        }
        $releases = Release::versions($download);
        $branch = array_filter(
            $releases,
            static fn (string $release): bool => $version === null
                || Release::branch($release) === $version
        );
        $branch !== [] || Runner::error(
            "MediaWiki $version isn't a supported branch. Use one of: "
            . implode(', ', array_map(Release::branch(...), $releases)) . '.'
        );
        return end($branch);
    }

    /**
     * The newest release of each supported branch, oldest first.
     *
     * @return non-empty-list<string>
     */
    private function releases(): array
    {
        $http = $this->services()->getHttpRequestFactory();
        return Release::versions(new Download($http, $this->statusText(...), true));
    }
}
