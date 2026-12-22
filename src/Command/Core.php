<?php

declare(strict_types=1);

namespace MwCli\Command;

use MwCli\Command;
use MwCli\Download;
use MwCli\Formatter;
use MwCli\Runner;

/**
 * Maintains the MediaWiki installation.
 */
class Core extends Command
{
    // update-db runs maintenance/update.php, which loads MediaWiki itself.
    public const NEEDS_WIKI = ['checkUpdate', 'verifyChecksums'];

    public const NAMES = [
        'checkUpdate' => 'check-update',
        'updateDb' => 'update-db',
        'verifyChecksums' => 'verify-checksums',
    ];

    private const DOWNLOADS = 'https://releases.wikimedia.org/mediawiki/';

    // Module:Version holds the newest release of each supported branch, for mediawiki.org's
    // version templates. Its source is Lua, one `releases["1.43.14"] = "<date>"` line each.
    private const RELEASES = 'https://www.mediawiki.org/w/api.php?action=query&prop=revisions'
        . '&titles=Module:Version&rvprop=content&rvslots=main&format=json&formatversion=2';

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
        $branch = self::branch(MW_VERSION);
        $branches = array_map(self::branch(...), $releases);
        // A branch newer than every release, such as a master build, counts as supported.
        $newest = $branches[array_key_last($branches)];
        if (!in_array($branch, $branches, true) && version_compare($branch, $newest, '<')) {
            Runner::warning("MediaWiki $branch is no longer supported.");
        }
        $types = array_keys(array_filter([
            'minor' => $assocArgs['minor'] ?? false,
            'major' => $assocArgs['major'] ?? false,
        ])) ?: ['minor', 'major'];
        $rows = [];
        // Newest first, so each type gets its newest release.
        foreach (array_reverse($releases) as $version) {
            $type = self::branch($version) === $branch ? 'minor' : 'major';
            if (version_compare($version, MW_VERSION, '>') && in_array($type, $types, true)) {
                $rows[$type] ??= [
                    'version' => $version,
                    'update_type' => $type,
                    'package_url' => self::DOWNLOADS
                        . self::branch($version) . "/mediawiki-$version.tar.gz",
                ];
            }
        }
        if ($rows === []) {
            Runner::success('MediaWiki is at the latest version.');
            return;
        }
        $fields = ['version', 'update_type', 'package_url'];
        Formatter::items(array_values($rows), $assocArgs, $fields);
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
     * releases.wikimedia.org and is kept in ~/.mw/cache/. If gpgv is installed, its signature
     * is checked.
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
        $version = (string) ($assocArgs['version'] ?? MW_VERSION);
        if (!preg_match('/^\d+\.\d+\.\d+$/', $version)) {
            Runner::error("'$version' isn't the version of a MediaWiki release.");
        }
        $tarball = $this->release($version);
        $wiki = $this->cli->wikiPath();
        $exclude = array_map('trim', explode(',', (string) ($assocArgs['exclude'] ?? '')));
        $prefix = "mediawiki-$version/";
        $rows = [];
        foreach (self::tarFiles($tarball) as $name => $hash) {
            $path = substr($name, strlen($prefix));
            // A file, or a directory with everything in it.
            $excluded = array_filter($exclude, static fn (string $skip): bool => $path === $skip
                || str_starts_with($path, rtrim($skip, '/') . '/'));
            $message = match (true) {
                $excluded !== [] => null,
                !is_file("$wiki/$path") => "File doesn't exist",
                hash_file('sha256', "$wiki/$path") !== $hash
                    => "File doesn't verify against checksum",
                default => null,
            };
            if ($message !== null) {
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
     * The files in a .tar.gz with the SHA-256 hash of each, read in one pass without unpacking.
     * PharData cuts paths longer than 100 bytes, which the release tarballs keep in pax headers.
     *
     * @return iterable<string,string>
     */
    private static function tarFiles(string $tarball): iterable
    {
        $tar = gzopen($tarball, 'rb') ?: Runner::error("Can't read '$tarball'.");
        $paxPath = null;
        // Each entry is a 512-byte header and its data, padded to 512 bytes. Zeros end the archive.
        $header = self::read($tar, 512, $tarball);
        for (; trim($header, "\0") !== ''; $header = self::read($tar, 512, $tarball)) {
            $type = $header[156];
            [$hash, $data] = self::entryData($tar, $header, $tarball);
            if ($type === 'x') {
                // An extended header for the next entry: "<length> path=<path>\n" among others.
                $paxPath = preg_match('/^\d+ path=(.*)$/m', $data, $match) ? $match[1] : null;
                continue;
            }
            $name = rtrim(substr($header, 345, 155), "\0");
            $name = $paxPath ?? ltrim("$name/" . rtrim(substr($header, 0, 100), "\0"), '/');
            $paxPath = null;
            // Plain files only, not directories, links or global headers. ponytail: GNU long names
            // (type L) aren't read; the release tarballs use pax.
            if ($type === '0' || $type === "\0") {
                yield $name => $hash;
            }
        }
        gzclose($tar);
    }

    /**
     * Reads the data of the tar entry whose header was just read, and the padding after it.
     *
     * @param resource $tar
     * @return array{string, string} The data's SHA-256 hash, and the data itself for a pax
     *     header (files can be large).
     */
    // phpcs:ignore Syde.Functions.ArgumentTypeDeclaration -- PHP has no type for resources.
    private static function entryData($tar, string $header, string $tarball): array
    {
        $size = (int) octdec(trim(substr($header, 124, 12), " \0"));
        $keep = $header[156] === 'x';
        $hash = hash_init('sha256');
        $data = '';
        for ($left = $size; $left > 0; $left -= 1 << 20) {
            $chunk = self::read($tar, min($left, 1 << 20), $tarball);
            $data .= $keep ? $chunk : '';
            hash_update($hash, $chunk);
        }
        if ($size % 512 > 0) {
            self::read($tar, 512 - $size % 512, $tarball);
        }
        return [hash_final($hash), $data];
    }

    /**
     * A short read means a damaged download, which must not pass as a release with fewer files.
     * It leaves the cache, so the next run downloads the release again.
     *
     * @param resource $tar
     */
    // phpcs:ignore Syde.Functions.ArgumentTypeDeclaration -- PHP has no type for resources.
    private static function read($tar, int $length, string $tarball): string
    {
        $data = (string) gzread($tar, $length);
        if (strlen($data) !== $length) {
            unlink($tarball);
            Runner::error("'$tarball' is incomplete and was removed from the cache.");
        }
        return $data;
    }

    /**
     * The tarball of a release, from the cache or downloaded into it. The signature is checked
     * on every run if gpgv is installed: MediaWiki publishes no checksums, only signatures.
     */
    private function release(string $version): string
    {
        $dir = $this->cli->cacheDir();
        // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Report below.
        if (!is_dir($dir) && !@mkdir($dir, 0755, true)) {
            Runner::error("Can't create '$dir'.");
        }
        $tarball = "$dir/mediawiki-$version.tar.gz";
        $url = self::DOWNLOADS . self::branch($version) . "/mediawiki-$version.tar.gz";
        $download = null;
        foreach (["$tarball.sig" => "$url.sig", $tarball => $url] as $file => $from) {
            if (is_file($file)) {
                continue;
            }
            $download ??= new Download(
                $this->services()->getHttpRequestFactory(),
                $this->statusText(...),
                true
            );
            // Under its own name only once it's complete, so an interrupted download isn't cached.
            $failed = $download->toFile($from, "$file.part", ['timeout' => 600]);
            if ($failed !== null) {
                is_file("$file.part") && unlink("$file.part");
                Runner::error("Can't download MediaWiki $version: $failed");
            }
            rename("$file.part", $file);
        }
        // The keys of the release managers, from https://www.mediawiki.org/keys/keys.txt. gpgv
        // can't read them from a phar.
        $key = "$dir/mediawiki-release.gpg";
        copy(dirname(__DIR__, 2) . '/keys/mediawiki-release.gpg', $key);
        $command = 'gpgv --keyring ' . escapeshellarg($key) . ' '
            . escapeshellarg("$tarball.sig") . ' ' . escapeshellarg($tarball) . ' 2>&1';
        exec($command, $output, $code);
        // gpgv exits with 1 for a bad signature, and with 2 when it can't check one, e.g. for a
        // damaged .sig or a key that isn't in keys.txt yet. A bad signature removes both files, as
        // either can be the wrong one; otherwise only the .sig is downloaded again next time.
        if ($code === 1) {
            unlink($tarball);
            unlink("$tarball.sig");
            Runner::error(
                "MediaWiki $version doesn't match its signature and was removed from the cache."
            );
        }
        if ($code === 127) {
            Runner::warning(
                "gpgv isn't installed, so the signature of MediaWiki $version isn't checked."
            );
        } elseif ($code !== 0) {
            unlink("$tarball.sig");
            $reason = implode(' ', preg_grep('/^gpgv: /', $output) ?: []);
            Runner::error("Can't check the signature of MediaWiki $version: $reason");
        }
        return $tarball;
    }

    /**
     * The supported releases from mediawiki.org, oldest first.
     *
     * @return non-empty-list<string>
     */
    private function releases(): array
    {
        $file = (string) tempnam(sys_get_temp_dir(), 'mw-releases');
        $download = new Download($this->services()->getHttpRequestFactory(), $this->statusText(...), true);
        $failed = $download->toFile(self::RELEASES, $file, ['timeout' => 25]);
        $json = json_decode((string) file_get_contents($file), true);
        unlink($file);
        $failed === null || Runner::error("Can't look up the MediaWiki releases: $failed");
        $source = $json['query']['pages'][0]['revisions'][0]['slots']['main']['content'] ?? null;
        $source = is_string($source) ? $source : '';
        preg_match_all('/^releases\["(\d+\.\d+\.\d+)"\]/m', $source, $match);
        $releases = $match[1];
        $releases !== [] || Runner::error("Can't read the MediaWiki releases from mediawiki.org.");
        usort($releases, static fn (string $one, string $two): int => version_compare($one, $two));
        return $releases;
    }

    /**
     * The release branch of a version: 1.43 for 1.43.14 or 1.43.0-rc.1.
     */
    private static function branch(string $version): string
    {
        return implode('.', array_slice(explode('.', $version), 0, 2));
    }
}
