<?php

declare(strict_types=1);

namespace MwCli;

use Closure;
use Generator;

/**
 * A MediaWiki release tarball from releases.wikimedia.org, kept in ~/.mw/cache/, for
 * `mw core verify-checksums` and `mw core update`.
 *
 * MediaWiki publishes no checksums, only signatures, so the whole tarball is downloaded and its
 * signature checked on every use if gpgv is installed. The tarball is read by a tar reader of
 * its own: PharData cuts paths longer than 100 bytes, which the release tarballs keep in pax
 * headers.
 */
final class Release
{
    public const DOWNLOADS = 'https://releases.wikimedia.org/mediawiki/';

    // Module:Version holds the newest release of each supported branch, for mediawiki.org's
    // version templates. Its source is Lua, one `releases["1.43.14"] = "<date>"` line each.
    private const VERSIONS = 'https://www.mediawiki.org/w/api.php?action=query&prop=revisions'
        . '&titles=Module:Version&rvprop=content&rvslots=main&format=json&formatversion=2';

    private function __construct(
        public readonly string $version,
        private readonly string $tarball
    ) {
    }

    /**
     * The release from the cache in $dir, downloaded into it first if it isn't there.
     * $download makes the HTTP client, which only a download needs.
     *
     * @param Closure(): Download $download
     */
    public static function get(string $version, string $dir, Closure $download): self
    {
        preg_match('/^\d+\.\d+\.\d+$/', $version)
            || Runner::error("'$version' isn't the version of a MediaWiki release.");
        // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Report below.
        if (!is_dir($dir) && !@mkdir($dir, 0755, true)) {
            Runner::error("Can't create '$dir'.");
        }
        $tarball = "$dir/mediawiki-$version.tar.gz";
        $url = self::DOWNLOADS . self::branch($version) . "/mediawiki-$version.tar.gz";
        foreach (["$tarball.sig" => "$url.sig", $tarball => $url] as $file => $from) {
            if (is_file($file)) {
                continue;
            }
            // Under its own name only once it's complete, so an interrupted download isn't cached.
            $failed = $download()->toFile($from, "$file.part", ['timeout' => 600]);
            if ($failed !== null) {
                is_file("$file.part") && unlink("$file.part");
                Runner::error("Can't download MediaWiki $version: $failed");
            }
            rename("$file.part", $file);
        }
        self::checkSignature($version, $tarball, $dir);
        return new self($version, $tarball);
    }

    /**
     * The newest release of each supported branch, from mediawiki.org, oldest first.
     *
     * @return non-empty-list<string>
     */
    public static function versions(Download $download): array
    {
        $file = (string) tempnam(sys_get_temp_dir(), 'mw-releases');
        $failed = $download->toFile(self::VERSIONS, $file, ['timeout' => 25]);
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
     * Removes the release tarballs in $dir beyond the newest $keep (0 keeps all), except those
     * of $versions, which the command uses.
     *
     * @param list<string> $versions
     */
    public static function prune(string $dir, int $keep, array $versions): void
    {
        $found = array_map(
            static fn (string $file): string => substr(basename($file), strlen('mediawiki-'), -7),
            glob("$dir/mediawiki-*.tar.gz") ?: []
        );
        usort($found, static fn (string $one, string $two): int => version_compare($two, $one));
        // Unpacked copies that a run left behind, e.g. one stopped at its prompt. A day old, so
        // no update still uses them.
        foreach (glob("$dir/mediawiki-*", GLOB_ONLYDIR) ?: [] as $copy) {
            filemtime($copy) < time() - 86400 && Package::removeDir($copy);
        }
        $old = $keep === 0 ? [] : array_diff(array_slice($found, $keep), $versions);
        foreach ($old as $version) {
            foreach (["mediawiki-$version.tar.gz", "mediawiki-$version.tar.gz.sig"] as $file) {
                is_file("$dir/$file") && unlink("$dir/$file");
            }
        }
    }

    /**
     * The release branch of a version: 1.43 for 1.43.14 or 1.43.0-rc.1.
     */
    public static function branch(string $version): string
    {
        return implode('.', array_slice(explode('.', $version), 0, 2));
    }

    /**
     * The release's files, relative to its folder, with the SHA-256 hash of each.
     *
     * @return Generator<string,string>
     */
    public function files(): Generator
    {
        yield from $this->entries(null);
    }

    /**
     * Unpacks the release into $dir, or next to its tarball, and returns the folder. Each time
     * anew, so the files always come from the tarball whose signature was just checked. Files
     * already in $dir are replaced.
     */
    public function extract(?string $dir = null): string
    {
        // By default a folder of its own for each run, which another update of the same release
        // can't change.
        $dir ??= substr($this->tarball, 0, -strlen('.tar.gz')) . '-' . bin2hex(random_bytes(4));
        foreach ($this->entries($dir) as $unused) {
            // Unpacking happens while reading.
        }
        return $dir;
    }

    /**
     * Unpacks the release into $dir, which may hold other files, for `mw core download`. It
     * unpacks into a private folder in $dir and checks every path before it moves the first
     * file, so a failed check writes nothing. rename() replaces a link at a file's path, where
     * writing would follow it. ponytail: a folder swapped for a link between check and move is
     * still followed; refusing folders that other users can write to would close that.
     */
    public function unpackInto(string $dir): void
    {
        $temp = "$dir/.mw-cli-" . bin2hex(random_bytes(4));
        // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Reported here.
        @mkdir($temp, 0700) || Runner::error("Can't write to '$dir'.");
        try {
            $files = array_keys(iterator_to_array($this->entries($temp)));
            array_walk($files, static fn (string $path) => self::checkTarget($dir, $path));
            foreach ($files as $path) {
                $folder = dirname("$dir/$path");
                is_dir($folder) || mkdir($folder, 0755, true);
                rename("$temp/$path", "$dir/$path") || Runner::error("Can't write '$dir/$path'.");
            }
        } finally {
            Package::removeDir($temp);
        }
    }

    /**
     * Fails if the file at $path can't go into $dir: a folder on the way is a link, no folder
     * or not writable, or a folder is where the file goes.
     */
    private static function checkTarget(string $dir, string $path): void
    {
        $parts = explode('/', $path);
        $file = array_pop($parts);
        foreach ($parts as $part) {
            $dir .= "/$part";
            is_link($dir) && Runner::error("'$dir' is a symbolic link. Remove it first.");
            file_exists($dir) && !is_dir($dir) && Runner::error("'$dir' isn't a directory.");
            // rename() needs to write the folder the file goes into.
            is_dir($dir) && !is_writable($dir) && Runner::error("Can't write to '$dir'.");
        }
        is_dir("$dir/$file") && !is_link("$dir/$file")
            && Runner::error("'$dir/$file' is a directory.");
    }

    /**
     * Checks the signature with gpgv against the keys of the release managers, from
     * https://www.mediawiki.org/keys/keys.txt. gpgv can't read them from a phar, so they're
     * copied into the cache. gpgv exits with 1 for a bad signature, and with 2 when it can't
     * check one, e.g. for a damaged .sig or a key that isn't in keys.txt yet. A bad signature
     * removes both files, as either can be the wrong one; otherwise only the .sig is downloaded
     * again next time.
     */
    private static function checkSignature(string $version, string $tarball, string $dir): void
    {
        $key = "$dir/mediawiki-release.gpg";
        copy(dirname(__DIR__) . '/keys/mediawiki-release.gpg', $key);
        $command = 'gpgv --keyring ' . escapeshellarg($key) . ' '
            . escapeshellarg("$tarball.sig") . ' ' . escapeshellarg($tarball) . ' 2>&1';
        exec($command, $output, $code);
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
    }

    /**
     * Reads the tarball in one pass and yields each file in the release's folder with its hash.
     * With $dir, it also writes each file there. Paths outside the folder or with a `..` are
     * left out: without gpgv, nobody vouches for the tarball, and its paths mustn't reach files
     * outside the wiki.
     *
     * @return Generator<string,string>
     */
    private function entries(?string $dir): Generator
    {
        $tar = gzopen($this->tarball, 'rb') ?: Runner::error("Can't read '$this->tarball'.");
        $prefix = "mediawiki-$this->version/";
        $paxPath = null;
        // Each entry is a 512-byte header and its data, padded to 512 bytes. Zeros end the archive.
        $header = $this->read($tar, 512);
        for (; trim($header, "\0") !== ''; $header = $this->read($tar, 512)) {
            $type = $header[156];
            $name = rtrim(substr($header, 345, 155), "\0");
            $name = $paxPath ?? "$name/" . rtrim(substr($header, 0, 100), "\0");
            $path = self::path($name, $prefix);
            // Plain files only, not directories, links or global headers. ponytail: GNU long
            // names (type L) aren't read; the release tarballs use pax.
            $file = ($type === '0' || $type === "\0") && $path !== null;
            $out = $file && $dir !== null ? self::create("$dir/$path", $header) : null;
            [$hash, $data] = $this->entryData($tar, $header, $out);
            // An extended header for the next entry: "<length> path=<path>\n" among others.
            $paxPath = $type === 'x' && preg_match('/^\d+ path=(.*)$/m', $data, $match)
                ? $match[1]
                : null;
            if ($file) {
                yield $path => $hash;
            }
        }
        gzclose($tar);
    }

    /**
     * The path of an entry relative to the release's folder, or null if it's outside the folder
     * or has a `..`.
     */
    private static function path(string $name, string $prefix): ?string
    {
        $path = substr(ltrim($name, '/'), strlen($prefix));
        $inside = str_starts_with(ltrim($name, '/'), $prefix) && $path !== '';
        return $inside && !in_array('..', explode('/', $path), true) ? $path : null;
    }

    /**
     * Opens a file for an entry, with the entry's permissions (executable or not).
     *
     * @return resource
     */
    // phpcs:ignore Syde.Functions.ReturnTypeDeclaration -- PHP has no type for resources.
    private static function create(string $file, string $header)
    {
        $dir = dirname($file);
        // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Report below.
        is_dir($dir) || @mkdir($dir, 0755, true);
        // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Report below.
        $handle = @fopen($file, 'wb') ?: Runner::error("Can't write '$file'.");
        $executable = (int) octdec(trim(substr($header, 100, 8), " \0")) & 0111;
        chmod($file, $executable !== 0 ? 0755 : 0644);
        return $handle;
    }

    /**
     * Reads the data of the entry whose header was just read, and the padding after it, and
     * writes it to $out if given.
     *
     * @param resource $tar
     * @param resource|null $out
     * @return array{string, string} The data's SHA-256 hash, and the data itself for a pax
     *     header (files can be large).
     */
    // phpcs:ignore Syde.Functions.ArgumentTypeDeclaration -- PHP has no type for resources.
    private function entryData($tar, string $header, $out): array
    {
        $size = (int) octdec(trim(substr($header, 124, 12), " \0"));
        $keep = $header[156] === 'x';
        $hash = hash_init('sha256');
        $data = '';
        for ($left = $size; $left > 0; $left -= 1 << 20) {
            $chunk = $this->read($tar, min($left, 1 << 20));
            $data .= $keep ? $chunk : '';
            hash_update($hash, $chunk);
            // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Reported below.
            $written = $out === null || @fwrite($out, $chunk) === strlen($chunk);
            $written || Runner::error("Can't unpack MediaWiki $this->version.");
        }
        $out === null || fclose($out);
        if ($size % 512 > 0) {
            $this->read($tar, 512 - $size % 512);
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
    private function read($tar, int $length): string
    {
        $data = (string) gzread($tar, $length);
        if (strlen($data) !== $length) {
            unlink($this->tarball);
            Runner::error("'$this->tarball' is incomplete and was removed from the cache.");
        }
        return $data;
    }
}
