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
    // Only check-update loads MediaWiki. update-db runs maintenance/update.php, which loads it
    // itself.
    public const NEEDS_WIKI = ['checkUpdate'];

    public const NAMES = ['checkUpdate' => 'check-update', 'updateDb' => 'update-db'];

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
                    'package_url' => 'https://releases.wikimedia.org/mediawiki/'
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
