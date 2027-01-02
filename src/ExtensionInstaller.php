<?php

declare(strict_types=1);

namespace MwCli;

use Closure;
use MediaWiki\Registration\ExtensionRegistry;
use MediaWiki\Registration\VersionChecker;
use MediaWiki\Shell\Shell;
use UnexpectedValueException;

/**
 * Installs extensions or skins, for `mw extension install` and `mw skin install`: by name from
 * the tarballs that mediawiki.org's ExtensionDistributor offers for each branch, or from an
 * archive, a git repository or a directory.
 *
 * @internal
 */
final class ExtensionInstaller
{
    // The API module is marked internal, but it is what Special:ExtensionDistributor uses.
    private const API = 'https://www.mediawiki.org/w/api.php';
    // PharData tells the format by the extension.
    private const ARCHIVE = '/\.(zip|tar\.gz|tar)([?#].*)?$/i';
    private const URL = '#^(git@|[a-z][a-z0-9+.-]*://)#i';
    // Only explicit paths count, so a name never means a directory by that name.
    private const PATH = '#^\.{0,2}/#';
    // The values of the update field of `mw extension list` and `mw skin list`.
    private const UPDATES = ['available', 'none', 'unavailable'];

    /**
     * @param Extensions $installed Reads the manifests.
     * @param bool $skins Skins (skin.json, wfLoadSkin) rather than extensions.
     * @param string $directory Where they are installed.
     * @param string $tmpDirectory $wgTmpDirectory, for the answers of mediawiki.org's API.
     */
    private function __construct(
        private readonly Download $download,
        private readonly ExtensionRegistry $registry,
        private readonly Extensions $installed,
        private readonly bool $skins,
        private readonly string $directory,
        private readonly string $tmpDirectory
    ) {
    }

    public static function extensions(
        Download $download,
        ExtensionRegistry $registry,
        string $directory,
        string $tmpDirectory
    ): self {

        $installed = Extensions::extensions($registry, $directory);
        return new self($download, $registry, $installed, false, $directory, $tmpDirectory);
    }

    public static function skins(
        Download $download,
        ExtensionRegistry $registry,
        string $directory,
        string $tmpDirectory
    ): self {

        $installed = Extensions::skins($registry, $directory);
        return new self($download, $registry, $installed, true, $directory, $tmpDirectory);
    }

    /**
     * Installs the sources, and with $activate loads them in $settings. A name is downloaded
     * from the branch, by default the one of the installed MediaWiki; a git repository is cloned
     * from the branch, by default its own default one. With $withDependencies, those they
     * require that aren't active come along. Everything is fetched and checked before the first
     * one is moved into the directory.
     *
     * @param string[] $sources Names, archives (files or URLs), git URLs and directories.
     * @param bool $isUpdate Whether it updates installed ones, for the messages.
     * @param array<string,string> $pinned Names with the branch they were installed from, which
     * they keep instead of following MediaWiki's.
     * @param (Closure(): Backups)|null $backups Where an update keeps the old versions. Without
     * it, those that $force replaces are lost.
     */
    public function install(
        array $sources,
        ?string $branch,
        bool $force,
        bool $activate,
        bool $withDependencies,
        string $settings,
        bool $isUpdate = false,
        array $pinned = [],
        ?Closure $backups = null
    ): void {

        $sources = array_values(array_unique($sources));
        $names = array_values(array_filter($sources, self::isName(...)));
        $this->checkTargets($names, $force);
        $activate && !is_writable($settings) && Runner::error("Can't write '$settings'.");
        $release = $branch ?? self::defaultBranch();

        $random = bin2hex(random_bytes(4));
        $staging = "$this->directory/.mw-install-$random";
        @mkdir($staging, 0755) || Runner::error("Can't create '$staging'.");
        $moves = [];
        $saved = [];
        try {
            $pinned = self::pins($names, $branch, $pinned);
            $manifests = $this->stageNames($names, $release, $staging, $isUpdate, $pinned);
            foreach (array_diff($sources, $names) as $source) {
                Runner::progress("Installing {$this->kind()} from '$source'...");
                [$name, $manifest] = $this->stage($source, null, $branch, $staging);
                $manifests[$name] = $manifest;
            }
            // Dependencies come from the branch of the names, or else that of MediaWiki.
            $depsBranch = $names === [] ? self::defaultBranch() : $release;
            $existing = $withDependencies
                ? $this->stageDependencies($manifests, $depsBranch, $staging)
                : [];
            $this->checkTargets(array_keys($manifests), $force);
            $all = $manifests + $existing;
            // Active ones run the new code with the next request, like those --activate loads.
            $isLive = fn (array $manifest, string $name): bool
                => $activate || $this->isLoaded($name, $manifest);
            $live = array_filter($all, $isLive, ARRAY_FILTER_USE_BOTH);
            // Without --activate, what active ones newly require stays unloaded.
            $unloaded = $withDependencies && !$activate ? $this->missing($live) : [];
            $unloaded === [] || Runner::error(
                "Active {$this->kind()}s require '" . implode("', '", $unloaded)
                . "'. Use --activate."
            );
            $this->checkLive($live, array_keys($manifests), "$staging/new");
            $update = $activate ? $this->settingsUpdate($all, $settings) : null;
            $names = array_keys($manifests);
            // All of them before the first one is replaced.
            $saved = $this->backUp($names, $backups);
            $moves = $this->moves($names, "$staging/new", $random);
            $this->putInPlace($moves, $saved, $settings, $update);
        } finally {
            Package::removeDir($staging);
        }
        $activate && $this->report('Activated', $this->notActive($all), 0);
        $this->reportInstalled(count($manifests), $isUpdate, $saved);
        $this->warnAboutRest($manifests, $live);
        $this->removeOld($moves, $saved, $backups);
    }

    /**
     * @param array<string,string> $saved The backups of an update, by name.
     */
    private function reportInstalled(int $count, bool $isUpdate, array $saved): void
    {
        $done = $isUpdate ? 'Updated' : 'Installed';
        $where = match (count($saved)) {
            0 => '',
            1 => " The backup is in '" . current($saved) . "'.",
            default => " The backups are in '" . dirname(current($saved), 2) . "'.",
        };
        Runner::success("$done $count of $count {$this->kind()}s.$where");
    }

    /**
     * Removes the directories that the new ones replaced, and for an update the backups beyond
     * the newest.
     *
     * @param array<string,array{0:string,1:string}> $moves As swap() takes them.
     * @param array<string,string> $saved The backups of an update, by name.
     * @param (Closure(): Backups)|null $backups
     */
    private function removeOld(array $moves, array $saved, ?Closure $backups): void
    {
        foreach ($moves as [, $old]) {
            Package::removeDir($old);
            is_dir($old) && Runner::warning("Can't remove all of '$old'.");
        }
        foreach ($saved as $name => $backup) {
            $backups === null || $backups()->prune($this->backupName($name), $backup);
        }
    }

    /**
     * Copies installed ones into the backups, and returns the paths by name. One without a
     * version in its manifest gets its commit instead. If one can't be copied, the others'
     * backups go too, so that a full disk doesn't get fuller with every try. Does nothing
     * without $backups, as for an install. Asks for the directory only now, as an update that
     * finds nothing to do needs none.
     *
     * @param list<string> $names
     * @param (Closure(): Backups)|null $backups
     * @return array<string,string>
     */
    private function backUp(array $names, ?Closure $backups): array
    {
        if ($backups === null) {
            return [];
        }
        $saved = [];
        try {
            $backups = $backups();
            foreach ($names as $name) {
                $dir = "$this->directory/$name";
                $version = $this->manifest($dir, $name)['version'] ?? '';
                $version = is_scalar($version) ? (string) $version : '';
                $commit = substr(self::installedCommit($dir, null)[0], 0, 7);
                Runner::progress("Backing up {$this->kind()} '$name'...");
                $saved[$name] = $backups->copyDir(
                    $dir,
                    $this->backupName($name),
                    $version === '' ? $commit : $version
                );
            }
        } catch (ExitException $exception) {
            array_map(Package::removeDir(...), $saved);
            Runner::error(
                rtrim($exception->getMessage(), '.')
                . '. Use --skip-backup to update without a backup.'
            );
        }
        return $saved;
    }

    /**
     * The name that Backups takes, such as extensions/Cite/Cite.
     */
    private function backupName(string $name): string
    {
        return "{$this->kind()}s/$name/$name";
    }

    /**
     * Loads installed ones in $settings, after the checks an install with $activate does: what
     * they require, what the active ones require, and the Composer dependencies they load. With
     * $all, every installed one that isn't active.
     *
     * @param list<string> $names Directory names.
     */
    public function activateInstalled(array $names, bool $all, string $settings): void
    {
        is_writable($settings) || Runner::error("Can't write '$settings'.");
        $names = $all ? $this->installedNames(false) : $names;
        $this->isDone($all, $names, "All {$this->kind()}s are already active.")
            || $this->activateNames($names, $settings);
    }

    /**
     * Whether --all found nothing to change, which it reports.
     *
     * @param list<string> $names
     */
    private function isDone(bool $all, array $names, string $message): bool
    {
        $done = $all && $names === [];
        $done && Runner::success($message);
        return $done;
    }

    /**
     * @param list<string> $names Directory names.
     */
    private function activateNames(array $names, string $settings): void
    {
        $manifests = $this->installedManifests($names);
        foreach ($manifests as $name => $manifest) {
            $this->checkNotCopy((string) $name, $manifest);
        }
        $new = array_filter(
            $manifests,
            fn (array $manifest, string $name): bool => !$this->isLoaded($name, $manifest),
            ARRAY_FILTER_USE_BOTH
        );
        $registered = [];
        foreach ($new as $name => $manifest) {
            self::checkCore($name, $manifest);
            // Two directories of the same extension, such as a backup copy, would make
            // MediaWiki fail on every request for loading it twice.
            $as = self::registeredName($name, $manifest);
            $other = $registered[$as] ?? null;
            $other === null || Runner::error(
                ucfirst($this->kind()) . "s '$other' and '$name' are the same, '$as'. "
                . 'Activate one of them.'
            );
            $registered[$as] = $name;
        }
        $this->checkLive($new, [], '');
        $update = $this->settingsUpdate($new, $settings);
        $update === null || LocalSettings::write($settings, ...$update);
        $this->report('Activated', $this->notActive($manifests), count($manifests));
        $this->warnAboutRest($new, $new);
    }

    /**
     * Removes the wfLoadExtension() or wfLoadSkin() lines of active ones from $settings. Fails
     * before any change if another active one requires one of them, if one is the skin of
     * $defaultSkin, or if one is loaded some other way, which mw can't change. With $all, every
     * active one in the directory.
     *
     * @param list<string> $names Directory names.
     */
    public function deactivate(array $names, bool $all, string $settings, ?string $defaultSkin): void
    {
        is_writable($settings) || Runner::error("Can't write '$settings'.");
        $names = $all ? $this->installedNames(true) : $names;
        $this->isDone($all, $names, "No {$this->kind()} is active.")
            || $this->deactivateNames($names, $settings, $defaultSkin);
    }

    /**
     * Updates installed ones whose download on mediawiki.org for their branch has another
     * commit, as an install with --force does, and returns them, or with $dryRun only returns
     * them. With $all, every installed one that has an update; the names given must all have a
     * download.
     *
     * @param list<string> $names Directory names.
     * @param (Closure(): Backups)|null $backups Where the old versions go, or null to lose them.
     * @return list<array{name:string,version:?string,update_version:string,branch:string}>
     */
    public function update(
        array $names,
        bool $all,
        ?string $branch,
        bool $dryRun,
        string $settings,
        ?Closure $backups
    ): array {

        $manifests = $this->installedManifests($all ? $this->installedNames(null) : $names);
        $kind = $this->kind();
        $dirs = [];
        foreach (array_keys($manifests) as $name) {
            $dirs[$name] = "$this->directory/$name";
        }
        $rows = [];
        $pins = [];
        $current = [];
        foreach ($this->updates($dirs, $branch) as $name => [$update, $from, $pinned]) {
            $pinned && $pins[$name] = $from;
            $all || $update !== null || Runner::error(
                ucfirst($kind) . " '$name' can't be updated: it wasn't installed from "
                . "mediawiki.org, or mediawiki.org has no download of it for $from."
            );
            $update === '' && $current[] = $name;
            $version = $manifests[$name]['version'] ?? null;
            $update === null || $update === '' || $rows[] = [
                'name' => $name,
                'version' => is_scalar($version) ? (string) $version : null,
                'update_version' => $update,
                'branch' => $from,
            ];
        }
        // A list for --dry-run has no other lines, so --format=json stays JSON.
        $all || $dryRun || $this->reportCurrent($current, $rows === []);
        $all && !$dryRun && $rows === [] && Runner::success("All {$kind}s are up to date.");
        // One install, so that everything is checked before the first one is replaced.
        $dryRun || $rows === [] || $this->install(
            array_column($rows, 'name'),
            $branch,
            true,
            false,
            false,
            $settings,
            true,
            $pins,
            $backups
        );
        return $rows;
    }

    /**
     * Says which are up to date: as success if there is nothing to update, or else as progress,
     * as the update ends with a success message of its own.
     *
     * @param list<string> $names
     */
    private function reportCurrent(array $names, bool $isAll): void
    {
        foreach ($names as $name) {
            $message = ucfirst($this->kind()) . " '$name' is up to date.";
            $isAll ? Runner::success($message) : Runner::progress($message);
        }
    }

    /**
     * Adds the fields update (available, none or unavailable) and update_version to the rows of
     * `mw extension list` or `mw skin list` if --fields, --field or --update asks for them, and
     * keeps those with the --update given. Asks mediawiki.org only then. One loaded from outside
     * the directory has no update mw can install.
     *
     * @param list<array<string,mixed>> $rows
     * @param array<string,string|bool> $assocArgs
     * @return list<array<string,mixed>>
     */
    public function withUpdates(array $rows, array $assocArgs): array
    {
        $filter = $assocArgs['update'] ?? null;
        $fields = ($assocArgs['fields'] ?? '') . ',' . ($assocArgs['field'] ?? '');
        $asked = $filter !== null || preg_match('/(^|,)\s*update/', (string) $fields) === 1;
        if (!$asked) {
            return $rows;
        }
        $filter === null || Command::known([(string) $filter], self::UPDATES, '--update');
        $directory = realpath($this->directory);
        $dirs = [];
        foreach ($rows as $i => $row) {
            $dir = (string) $row['path'];
            $inside = $directory !== false && realpath(dirname($dir)) === $directory;
            $inside && $dirs[$i] = $dir;
        }
        $updates = $this->updates($dirs, null);
        foreach ($rows as $i => $row) {
            $update = $updates[$i][0] ?? null;
            $row['update'] = match ($update) {
                null => 'unavailable',
                '' => 'none',
                default => 'available',
            };
            $row['update_version'] = $update === '' ? null : $update;
            $rows[$i] = $row;
        }
        $keep = static fn (array $row): bool => $filter === null || $row['update'] === $filter;
        return array_values(array_filter($rows, $keep));
    }

    /**
     * For each directory, by the same key: the commit of mediawiki.org's download if the
     * installed one has another, '' if it has the same, or null if mw can't tell; the branch;
     * and whether that is a recorded one (see installedCommit()). The download's file name ends
     * with the commit's first seven characters, as in Cite-REL1_43-96c3f92.tar.gz.
     *
     * @param array<array-key,string> $dirs
     * @return array<array-key,array{0:?string,1:string,2:bool}>
     */
    private function updates(array $dirs, ?string $branch): array
    {
        $installed = [];
        $names = [];
        foreach ($dirs as $key => $dir) {
            $installed[$key] = self::installedCommit($dir, $branch);
            $installed[$key][0] === '' || $names[] = basename($dir);
        }
        $found = $this->distBranches(array_values(array_unique($names)));
        $keys = array_map('array_keys', array_filter($found, 'is_array'));
        $offered = array_merge([], ...array_values($keys));
        $unknown = $branch !== null && $found !== [] && !in_array($branch, $offered, true);
        $unknown && Runner::error("mediawiki.org has no downloads for $branch.");
        $updates = [];
        foreach ($installed as $key => [$commit, $from, $pinned]) {
            $url = $found[basename($dirs[$key])][$from] ?? null;
            $commit7 = '/-([0-9a-f]{7,40})\.tar\.gz$/';
            $new = is_string($url) && preg_match($commit7, $url, $match) === 1 ? $match[1] : null;
            $known = $commit !== '' && $new !== null;
            $update = $known ? (str_starts_with($commit, $new) ? '' : $new) : null;
            $updates[$key] = [$update, $from, $pinned];
        }
        return $updates;
    }

    /**
     * The commit in the gitinfo.json of $dir, or '' if it isn't a download of mediawiki.org;
     * the branch to compare it with; and whether that is the one mw recorded at the install.
     * Only a gitinfo.json from mediawiki.org has its repository on Wikimedia's Gerrit as its
     * remoteURL, and a git checkout, a submodule among them, has its own way to update: git
     * pull. mw records only a branch other than MediaWiki's (see stageNames()); the others
     * follow MediaWiki's branch, so that they move along with an upgrade of MediaWiki.
     *
     * @return array{0:string,1:string,2:bool}
     */
    private static function installedCommit(string $dir, ?string $branch): array
    {
        $info = json_decode((string) @file_get_contents("$dir/gitinfo.json"), true);
        // A link may be shared with other wikis, which an update would part from it.
        $checkout = file_exists("$dir/.git") || is_link("$dir/.git") || is_link($dir);
        $info = is_array($info) && !$checkout ? $info : [];
        $repository = '#^https://gerrit(-replica)?\.wikimedia\.org/r/mediawiki/(extensions|skins)/'
            . preg_quote(basename($dir), '#') . '(\.git)?$#D';
        $ours = preg_match($repository, (string) ($info['remoteURL'] ?? '')) === 1;
        // mediawiki.org's own gitinfo.json has the commit as its branch.
        $own = trim((string) ($info['branch'] ?? ''));
        $pinned = $branch === null && preg_match('/^(REL\d+_\d+|master)$/D', $own) === 1;
        $from = $branch ?? ($pinned ? $own : self::defaultBranch());
        return [$ours ? trim((string) ($info['headSHA1'] ?? '')) : '', $from, $pinned];
    }

    /**
     * @param list<string> $names Directory names.
     */
    private function deactivateNames(array $names, string $settings, ?string $defaultSkin): void
    {
        $manifests = $this->installedManifests($names);
        $kind = $this->kind();
        $active = [];
        foreach ($manifests as $name => $manifest) {
            $loaded = $this->isLoadedFrom($name);
            $loaded || Runner::warning(ucfirst($kind) . " '$name' isn't active.");
            $loaded && $active[$name] = $manifest;
        }
        $this->checkUnneeded($active, $defaultSkin);
        $load = $this->skins ? 'wfLoadSkin' : 'wfLoadExtension';
        $names = array_keys($active);
        [$contents, $updated, $elsewhere] = LocalSettings::withoutLoads($settings, $load, $names);
        foreach ($elsewhere as $name) {
            Runner::error(
                "mw can't change what loads $kind '$name': it isn't a $load( '$name' ); statement "
                . "of its own in '$settings', outside any block. Remove it where it is loaded."
            );
        }
        $active === [] || LocalSettings::write($settings, $contents, $updated);
        $this->report('Deactivated', array_keys($active), count($manifests));
    }

    /**
     * Fails if another directory with the same name in its manifest is loaded: activating this
     * one would load it twice.
     *
     * @param array<string,mixed> $manifest
     */
    private function checkNotCopy(string $name, array $manifest): void
    {
        $registered = self::registeredName($name, $manifest);
        $path = (string) ($this->registry->getAllThings()[$registered]['path'] ?? '');
        $copy = !$this->isLoadedFrom($name) && $this->isLoaded($name, $manifest);
        $copy && Runner::error(
            ucfirst($this->kind()) . " '$name' is '$registered', which is active from '"
            . dirname($path) . "'. Deactivate that one first."
        );
    }

    /**
     * Fails if an active one that stays requires one of $active, or if one of $active registers
     * $defaultSkin.
     *
     * @param array<string,array<string,mixed>> $active By name.
     */
    private function checkUnneeded(array $active, ?string $defaultSkin): void
    {
        $registered = [];
        foreach ($active as $name => $manifest) {
            $registered[self::registeredName($name, $manifest)] = $name;
            // MediaWiki reads skin names in lower case.
            $skins = array_keys((array) ($manifest['ValidSkinNames'] ?? []));
            $skins = array_map('strtolower', $skins);
            in_array(strtolower((string) $defaultSkin), $skins, true) && Runner::error(
                "Skin '$name' registers the default skin '$defaultSkin'. "
                . 'Change $wgDefaultSkin first.'
            );
        }
        foreach (array_diff_key($this->registry->getAllThings(), $registered) as $other => $info) {
            $json = Extensions::manifest((string) ($info['path'] ?? ''));
            $requires = is_array($json['requires'] ?? null) ? $json['requires'] : [];
            $needs = [
                ...array_keys((array) ($requires['extensions'] ?? [])),
                ...array_keys((array) ($requires['skins'] ?? [])),
            ];
            foreach (array_intersect($needs, array_keys($registered)) as $needed) {
                Runner::error("'$other' requires '$needed'. Deactivate '$other' first.");
            }
        }
    }

    /**
     * The manifests of installed ones by directory name, or fails for one that isn't installed.
     *
     * @param list<string> $names
     * @return array<string,array<string,mixed>>
     */
    private function installedManifests(array $names): array
    {
        $manifests = [];
        foreach (array_unique($names) as $name) {
            $dir = "$this->directory/$name";
            $valid = self::isDirectoryName($name) && is_dir($dir);
            $valid || Runner::error(
                ucfirst($this->kind()) . " '$name' isn't installed in '$this->directory'."
            );
            $manifests[$name] = $this->manifest($dir, $name);
        }
        return $manifests;
    }

    /**
     * Whether mw activates a directory by this name. Only digits would become an int array key.
     */
    private static function isDirectoryName(string $name): bool
    {
        return preg_match('/^[A-Za-z0-9][\w.-]*$/D', $name) === 1 && !ctype_digit($name);
    }

    /**
     * The installed ones that are, or aren't, active, or with null all of them, by directory
     * name.
     *
     * @return list<string>
     */
    private function installedNames(?bool $active): array
    {
        $names = [];
        foreach ($this->installed->manifests() as $path => $manifest) {
            $name = basename(dirname($path));
            if (!self::isDirectoryName($name)) {
                $dir = dirname($path);
                Runner::warning("Skipped '$dir': mw can't load a directory named so.");
                continue;
            }
            $loaded = $active ? $this->isLoadedFrom($name) : $this->isLoaded($name, $manifest);
            ($active === null || $loaded === $active) && $names[] = $name;
        }
        return $names;
    }

    /**
     * Warns about what is left to do: the database changes of those that will be loaded, and the
     * Composer dependencies that one loads but doesn't have, as in a git repository.
     *
     * @param array<string,array<string,mixed>> $manifests Those installed, by name.
     * @param array<string,array<string,mixed>> $live Those that will be loaded, by name.
     */
    private function warnAboutRest(array $manifests, array $live): void
    {
        $kind = ucfirst($this->kind());
        foreach ($live as $name => $manifest) {
            // Extensions add their tables through this hook, which update.php runs.
            isset($manifest['Hooks']['LoadExtensionSchemaUpdates']) && Runner::warning(
                "$kind '$name' may need database changes: run `mw core update-db`."
            );
        }
        foreach (array_diff_key($manifests, $live) as $name => $manifest) {
            $dir = "$this->directory/$name";
            self::lacksVendor($manifest, $dir) && Runner::warning(
                "$kind '$name' needs its Composer dependencies: run `composer install` in '$dir'."
            );
        }
    }

    /**
     * Fails unless those that will be loaded can be: their dependencies, and the Composer
     * dependencies they load.
     *
     * @param array<string,array<string,mixed>> $live By name.
     * @param list<string> $staged Those in $new; the others are in the directory already.
     */
    private function checkLive(array $live, array $staged, string $new): void
    {
        $this->checkDependencies($live);
        $kind = $this->kind();
        foreach ($live as $name => $manifest) {
            $isNew = in_array($name, $staged, true);
            $dir = "$this->directory/$name";
            if (!self::lacksVendor($manifest, $isNew ? "$new/$name" : $dir)) {
                continue;
            }
            $lacks = "$kind '$name' lacks the Composer dependencies it loads.";
            Runner::error(match (true) {
                !$isNew => ucfirst($lacks) . " Run `composer install` in '$dir' first.",
                // Composer needs the new files in place, where an active one would already load
                // them.
                $this->isLoaded($name, $manifest) => "The new version of $lacks Deactivate the "
                    . "$kind and run this command again, then run `composer install` in '$dir' "
                    . 'and activate it.',
                default => ucfirst($lacks) . ' Install it without --activate, then run '
                    . "`composer install` in '$dir' and activate it.",
            });
        }
    }

    /**
     * Whether it loads Composer's autoloader but has none, as in a git repository. MediaWiki
     * skips a missing vendor/autoload.php, and fails once a class from there is used.
     *
     * @param array<string,mixed> $manifest
     */
    private static function lacksVendor(array $manifest, string $dir): bool
    {
        $loads = ($manifest['load_composer_autoloader'] ?? false) === true;
        return $loads && !is_file("$dir/vendor/autoload.php");
    }

    /**
     * What to move for an install of $names from $new.
     *
     * @param list<string> $names
     * @return array<string,array{0:string,1:string}> As swap() takes them.
     */
    private function moves(array $names, string $new, string $random): array
    {
        // The old directories go outside the staging directory, so that one that can't be
        // moved back isn't removed with it.
        $moves = [];
        foreach ($names as $name) {
            $old = "$this->directory/.mw-old-$name-$random";
            $moves["$this->directory/$name"] = ["$new/$name", $old];
        }
        return $moves;
    }

    /**
     * Writes the settings, then moves the new directories into place.
     *
     * @param array<string,array{0:string,1:string}> $moves As swap() takes them.
     * @param array<string,string> $saved The backups of an update, by name.
     * @param array{0:string,1:string}|null $settingsUpdate From settingsUpdate().
     */
    private function putInPlace(
        array $moves,
        array $saved,
        string $settings,
        ?array $settingsUpdate
    ): void {

        // The settings first, so that a failed write leaves the directories as they were.
        $settingsUpdate === null || LocalSettings::write($settings, ...$settingsUpdate);
        $restore = $settingsUpdate === null ? [] : array_reverse($settingsUpdate);
        $undo = static fn () => $restore === [] || LocalSettings::write($settings, ...$restore);
        try {
            self::swap($moves, $undo);
        } catch (ExitException $exception) {
            Runner::error($exception->getMessage() . self::dropBackups($moves, $saved));
        }
    }

    /**
     * Removes the backups of a failed update whose old version is in place again, so that they
     * don't pile up with every try. Returns a sentence for each of the others, for the error.
     *
     * @param array<string,array{0:string,1:string}> $moves As swap() takes them.
     * @param array<string,string> $saved By name.
     */
    public static function dropBackups(array $moves, array $saved): string
    {
        $message = '';
        foreach ($moves as $to => [, $old]) {
            $backup = $saved[basename($to)] ?? null;
            if ($backup === null) {
                continue;
            }
            // swap() moves the old version to $old, and back from there.
            if (is_dir($to) && !file_exists($old)) {
                Package::removeDir($backup);
                continue;
            }
            $message .= " The old version of '$to' isn't back. Its backup is in '$backup'.";
        }
        return $message;
    }

    /**
     * Moves each new directory to its target, keyed by target. Whatever is at a target goes to
     * its old path first. If a move fails, the ones before it are undone, then $undo runs, and
     * it fails.
     *
     * @param array<string,array{0:string,1:string}> $moves Target => [new, old].
     */
    public static function swap(array $moves, callable $undo): void
    {
        $done = [];
        foreach ($moves as $to => [$from, $old]) {
            $replace = file_exists($to) || is_link($to);
            // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Runner::error() reports it.
            $aside = !$replace || @rename($to, $old);
            // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Runner::error() reports it.
            $moved = $aside && @rename($from, $to);
            $done[] = [$to, $from, $aside && $replace ? $old : null, $moved];
            if ($moved) {
                continue;
            }
            foreach (array_reverse($done) as [$doneTo, $doneFrom, $doneOld, $doneMoved]) {
                // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- best effort.
                $doneMoved && @rename($doneTo, $doneFrom);
                // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- best effort.
                $doneOld === null || @rename($doneOld, $doneTo);
            }
            $undo();
            Runner::error("Can't move '$from' to '$to'.");
        }
    }

    /**
     * Fails if a name isn't valid, or its directory exists and isn't to be replaced.
     *
     * @param list<string> $names
     */
    private function checkTargets(array $names, bool $force): void
    {
        foreach ($names as $name) {
            // The name becomes a directory, so it must not be `..` or hold a path.
            $valid = preg_match('/^[A-Za-z0-9][\w.-]*$/D', $name) === 1;
            $valid || Runner::error("Invalid {$this->kind()} name '$name'.");
            $target = "$this->directory/$name";
            // A link to nowhere counts too: it would be moved aside and removed.
            $exists = (file_exists($target) || is_link($target)) && !$force;
            $exists && Runner::error("'$target' already exists. Use --force to replace it.");
        }
    }

    /**
     * The branch of the installed MediaWiki, e.g. REL1_43. A master build, such as
     * 1.48.0-alpha, has no release branch yet; a release candidate has one.
     */
    private static function defaultBranch(): string
    {
        $version = explode('.', MW_VERSION);
        $master = preg_match('/-(alpha|wmf)/', MW_VERSION) === 1;
        return $master ? 'master' : "REL{$version[0]}_{$version[1]}";
    }

    /**
     * Fails unless the extensions and skins each of $live needs are active, or in $live, in the
     * versions it needs, and the abilities it needs, such as running shell commands, are there.
     * The other active extensions and skins must accept their new versions. MediaWiki fails on
     * every request otherwise, mw included. $live are the ones that will be loaded: those to
     * activate, and those active already.
     *
     * @param array<string,array<string,mixed>> $live By name.
     */
    private function checkDependencies(array $live): void
    {
        $credits = $this->registry->getAllThings();
        $replaced = [];
        foreach ($live as $name => $manifest) {
            $registered = self::registeredName($name, $manifest);
            $version = $manifest['version'] ?? null;
            $credits[$registered] = ['name' => $registered, 'version' => $version];
            $replaced[$registered] = true;
        }
        foreach ($live as $name => $manifest) {
            $requires = (array) ($manifest['requires'] ?? []);
            $keys = ['extensions' => 1, 'skins' => 1, 'platform' => 1];
            self::checkRequirements($name, array_intersect_key($requires, $keys), $credits);
        }
        // The other active ones must accept the new versions too, if they need one of them.
        foreach (array_diff_key($this->registry->getAllThings(), $replaced) as $other => $info) {
            $json = Extensions::manifest((string) ($info['path'] ?? ''));
            $requires = is_array($json['requires'] ?? null) ? $json['requires'] : [];
            $needs = array_intersect_key($requires, ['extensions' => 1, 'skins' => 1]);
            self::checkRequirements((string) $other, $needs, $credits);
        }
    }

    /**
     * The contents of $settings before and after the lines that load the ones not loaded yet,
     * or null if all are.
     *
     * @param array<string,array<string,mixed>> $manifests By name.
     * @return array{0:string,1:string}|null
     */
    private function settingsUpdate(array $manifests, string $settings): ?array
    {
        $load = $this->skins ? 'wfLoadSkin' : 'wfLoadExtension';
        $statements = [];
        foreach ($manifests as $name => $manifest) {
            $this->isLoaded($name, $manifest) || $statements[] = "$load( '$name' );";
        }
        return $statements === [] ? null : LocalSettings::withStatements($settings, $statements);
    }

    /**
     * The names of those that weren't active when mw started. Warns about the others.
     *
     * @param array<string,array<string,mixed>> $manifests By name.
     * @return list<string>
     */
    private function notActive(array $manifests): array
    {
        $names = [];
        foreach ($manifests as $name => $manifest) {
            if ($this->isLoaded($name, $manifest)) {
                Runner::warning(ucfirst($this->kind()) . " '$name' is already active.");
                continue;
            }
            $names[] = $name;
        }
        return $names;
    }

    /**
     * Says which of $total were activated or deactivated: one success message for one, or else a
     * line each and one success message with the count. The others had a warning, so one that
     * needed no change gets no success message.
     *
     * @param list<string> $names
     * @param int $total 0 during an install, which ends with a success message of its own.
     */
    private function report(string $done, array $names, int $total): void
    {
        $kind = $this->kind();
        foreach ($names as $name) {
            $message = "$done $kind '$name'.";
            $total === 1 ? Runner::success($message) : Runner::progress($message);
        }
        $total > 1 && Runner::success("$done " . count($names) . " of $total {$kind}s.");
    }

    /**
     * Whether it was loaded when mw started. The registry knows it by the name in its
     * manifest, which can differ from its directory: SyntaxHighlight_GeSHi is SyntaxHighlight.
     *
     * @param array<string,mixed> $manifest
     */
    private function isLoaded(string $name, array $manifest): bool
    {
        // A new version can have another name: then the one loaded from its directory counts.
        $file = "$this->directory/$name/{$this->installed->file()}";
        $paths = array_column($this->registry->getAllThings(), 'path');
        return $this->registry->isLoaded(self::registeredName($name, $manifest))
            || in_array($file, $paths, true);
    }

    /**
     * Whether MediaWiki loaded it from this directory. A copy of an active one, such as a
     * backup, has the same name in its manifest but isn't loaded.
     */
    private function isLoadedFrom(string $name): bool
    {
        $file = "$this->directory/$name/{$this->installed->file()}";
        return in_array($file, array_column($this->registry->getAllThings(), 'path'), true);
    }

    /**
     * @param array<string,mixed> $manifest
     */
    private static function registeredName(string $name, array $manifest): string
    {
        $registered = $manifest['name'] ?? null;
        return is_string($registered) && $registered !== '' ? $registered : $name;
    }

    private function kind(): string
    {
        return $this->skins ? 'skin' : 'extension';
    }

    /**
     * The download URL of each name on the branch.
     *
     * @param list<string> $names
     * @return array<string,string>
     * @param array<string,string> $pinned Names with a branch of their own.
     */
    private function downloads(
        array $names,
        string $branch,
        string $staging,
        array $pinned = []
    ): array {

        $kind = $this->kind();
        $found = $this->distBranches($names, $staging);
        $urls = [];
        foreach ($names as $name) {
            // Unknown names come back only as a warning.
            $branches = $found[$name] ?? null;
            is_array($branches) || Runner::error("Unknown $kind '$name'.");
            unset($branches['source']);
            $from = $pinned[$name] ?? $branch;
            $url = $branches[$from] ?? null;
            if (!is_string($url)) {
                $available = implode(', ', array_keys($branches));
                Runner::error(
                    ucfirst($kind) . " '$name' has no download for $from. "
                    . "Use --branch with one of: $available."
                );
            }
            // Anyone on the way could swap the code of a plain http download.
            str_starts_with($url, 'https://') || Runner::error("'$url' isn't a secure URL.");
            $urls[$name] = $url;
        }
        return $urls;
    }

    /**
     * The download URLs on mediawiki.org of the names that it knows, by name and branch.
     *
     * @param list<string> $names
     * @param ?string $dir Where the answer goes for a moment; by default $wgTmpDirectory.
     * @return array<mixed>
     */
    private function distBranches(array $names, ?string $dir = null): array
    {
        $found = [];
        // The API takes 50 names at a time and drops the rest.
        foreach (array_chunk($names, 50) as $chunk) {
            $query = http_build_query([
                'action' => 'query',
                'list' => 'extdistbranches',
                ($this->skins ? 'edbskins' : 'edbexts') => implode('|', $chunk),
                'format' => 'json',
                'formatversion' => 2,
            ]);
            $random = bin2hex(random_bytes(8));
            $file = ($dir ?? $this->tmpDirectory) . "/mw-cli-api-$random.json";
            try {
                $this->fetch(self::API . "?$query", $file, 25);
                $json = json_decode((string) file_get_contents($file), true);
            } finally {
                is_file($file) && unlink($file);
            }
            is_array($json) || Runner::error("Can't look up the downloads at mediawiki.org.");
            $found += (array) ($json['query']['extdistbranches'][$this->kind() . 's'] ?? []);
        }
        return $found;
    }

    /**
     * Stages the named ones from mediawiki.org and returns their manifests by name.
     *
     * @param list<string> $names
     * @return array<string,array<string,mixed>>
     * @param array<string,string> $pinned Names with a branch of their own.
     */
    private function stageNames(
        array $names,
        string $branch,
        string $staging,
        bool $isUpdate = false,
        array $pinned = []
    ): array {

        $manifests = [];
        foreach ($names === [] ? [] : $this->downloads($names, $branch, $staging, $pinned) as $name => $url) {
            $from = $pinned[$name] ?? $branch;
            $doing = $isUpdate ? 'Updating' : 'Installing';
            Runner::progress("$doing {$this->kind()} '$name' ($from)...");
            $manifests[$name] = $this->stage($url, $name, null, $staging)[1];
            // MediaWiki's branch isn't recorded, so that it moves along with an upgrade.
            $from === self::defaultBranch()
                || self::recordBranch("$staging/new/$name/gitinfo.json", $from);
        }
        return $manifests;
    }

    /**
     * The names to download from another branch than MediaWiki's: all of them with --branch,
     * or else those in $pinned, which `mw extension update` keeps on their recorded branch.
     *
     * @param list<string> $names
     * @param array<string,string> $pinned
     * @return array<string,string>
     */
    private static function pins(array $names, ?string $branch, array $pinned): array
    {
        return $branch === null ? $pinned : array_fill_keys($names, $branch);
    }

    /**
     * Writes the branch a download came from into its gitinfo.json, where mediawiki.org puts the
     * commit, so that `mw extension update` keeps it on that branch. MediaWiki shows
     * only the commit and its date of an extension.
     */
    private static function recordBranch(string $file, string $branch): void
    {
        $info = json_decode((string) @file_get_contents($file), true);
        is_array($info) && file_put_contents($file, json_encode(['branch' => $branch] + $info));
    }

    /**
     * Stages from mediawiki.org what those in $manifests require and isn't active, and what that
     * requires, and adds it to $manifests. Returns the manifests of those among them that are
     * installed already, which are activated but not replaced.
     *
     * @param array<string,array<string,mixed>> $manifests By name.
     * @return array<string,array<string,mixed>>
     */
    private function stageDependencies(array &$manifests, string $branch, string $staging): array
    {
        $existing = [];
        $handled = [];
        $missing = $this->missing($manifests);
        while ($missing !== []) {
            $new = [];
            foreach ($missing as $need) {
                $name = $this->directoryFor($need);
                $this->checkTargets([$name], true);
                $dir = "$this->directory/$name";
                // Still missing once handled: the directory or download by that name is another.
                $other = isset($handled[$need]);
                $other && Runner::error("'$dir' doesn't hold the {$this->kind()} '$need'.");
                $handled[$need] = true;
                if (file_exists($dir)) {
                    $existing[$name] = $this->manifest($dir, $dir);
                    self::checkCore($name, $existing[$name]);
                    continue;
                }
                $new[] = $name;
            }
            $manifests += $this->stageNames($new, $branch, $staging);
            $missing = $this->missing($manifests + $existing);
        }
        return $existing;
    }

    /**
     * The extensions, or skins, those in $have require that are neither among them nor active.
     *
     * @param array<string,array<string,mixed>> $have By name.
     * @return list<string>
     */
    private function missing(array $have): array
    {
        $known = [];
        foreach ($have as $name => $manifest) {
            $known[$name] = $known[self::registeredName($name, $manifest)] = true;
        }
        $missing = [];
        foreach ($have as $manifest) {
            $requires = is_array($manifest['requires'] ?? null) ? $manifest['requires'] : [];
            $needs = (array) ($requires[$this->skins ? 'skins' : 'extensions'] ?? []);
            foreach (array_keys($needs) as $need) {
                $need = (string) $need;
                isset($known[$need]) || $this->registry->isLoaded($need) || $missing[] = $need;
            }
        }
        return array_values(array_unique($missing));
    }

    /**
     * The directory for the extension or skin of this registered name: the one it is loaded
     * from if it is active, which can be named otherwise (SyntaxHighlight is in
     * SyntaxHighlight_GeSHi), or else the name without spaces, as mediawiki.org names it (Page
     * Forms is PageForms). An inactive one under another name doesn't count: it could be a copy
     * such as Foo.old.
     */
    private function directoryFor(string $registered): string
    {
        $loaded = $this->registry->getAllThings()[$registered]['path'] ?? null;
        return is_string($loaded)
            ? basename(dirname($loaded))
            : str_replace(' ', '', $registered);
    }

    /**
     * Whether the source is a name on mediawiki.org rather than an archive, URL or path.
     */
    private static function isName(string $source): bool
    {
        return preg_match(self::ARCHIVE, $source) !== 1
            && preg_match(self::URL, $source) !== 1
            && preg_match(self::PATH, $source) !== 1;
    }

    /**
     * Puts the extension or skin from $source, an archive, a git URL or a directory, into
     * $staging/new/<name>, checks it, and returns its name and manifest. A download from
     * mediawiki.org has $name; any other is named as in its manifest, because MediaWiki loads it
     * from the directory of that name.
     *
     * @return array{0:string,1:array<string,mixed>}
     */
    private function stage(string $source, ?string $name, ?string $branch, string $staging): array
    {
        $work = "$staging/src-" . bin2hex(random_bytes(4));
        $this->fetchTo($work, $source, $name !== null, $branch);
        $file = $this->installed->file();
        $root = Archive::root($work, $file) ?? $work;
        $manifest = $this->manifest($root, $source);
        $own = $manifest['name'] ?? null;
        is_string($own) || Runner::error("'$source' has no valid $file.");
        $name ??= $this->directoryFor($own);
        $this->checkTargets([$name], true);

        self::checkCore($name, $manifest);
        $target = "$staging/new/$name";
        is_dir($target) && Runner::error(ucfirst($this->kind()) . " '$name' is given twice.");
        @mkdir("$staging/new", 0755);
        rename($root, $target) || Runner::error("Can't move '$name' in '$staging'.");
        return [$name, $manifest];
    }

    /**
     * Fails unless the MediaWiki and PHP versions it requires are there. The extensions and skins
     * it needs, and abilities such as ability-shell, matter once it is loaded;
     * checkDependencies() checks them then.
     *
     * @param array<string,mixed> $manifest
     */
    private static function checkCore(string $name, array $manifest): void
    {
        $requires = is_array($manifest['requires'] ?? null) ? $manifest['requires'] : [];
        $platform = array_filter(
            (array) ($requires['platform'] ?? []),
            static fn (string $key): bool => $key === 'php' || str_starts_with($key, 'ext-'),
            ARRAY_FILTER_USE_KEY
        );
        $core = array_intersect_key($requires, ['MediaWiki' => true]);
        $platform === [] || $core['platform'] = $platform;
        self::checkRequirements($name, $core);
    }

    /**
     * Extracts, clones or copies $source into $work.
     */
    private function fetchTo(string $work, string $source, bool $download, ?string $branch): void
    {
        if ($download || preg_match(self::ARCHIVE, $source) === 1) {
            $this->extract($source, $work);
            return;
        }
        if (preg_match(self::URL, $source) === 1) {
            // Plain http and git:// are unauthenticated: anyone on the way could swap the code.
            $secure = preg_match('#^((https|ssh|file)://|git@)#i', $source) === 1;
            $secure || Runner::error("'$source' isn't a secure URL.");
            $branchArgs = $branch === null ? [] : ['--branch', $branch];
            $args = ['clone', '--quiet', '--depth', '1', ...$branchArgs, '--', $source, $work];
            Package::git($args) === null && Runner::error("Can't clone '$source'.");
            return;
        }
        is_dir($source) || Runner::error("'$source' isn't a directory.");
        // cp keeps links inside as links, where PHP's copy() follows them; -H follows $source.
        exec('cp -RH ' . escapeshellarg($source) . ' ' . escapeshellarg($work), $output, $code);
        $code === 0 || Runner::error("Can't copy '$source'.");
    }

    /**
     * Extracts the archive, a file or a URL, into $work.
     */
    private function extract(string $source, string $work): void
    {
        $file = $source;
        if (preg_match(self::URL, $source) === 1) {
            // Anyone on the way could swap the code of a plain http download.
            str_starts_with($source, 'https://') || Runner::error("'$source' isn't a secure URL.");
            preg_match(self::ARCHIVE, $source, $match);
            $file = "$work." . ($match[1] ?? 'tar.gz');
            // A large archive over a slow line takes longer than the default timeout.
            $this->fetch($source, $file, 300);
        }
        is_file($file) || Runner::error("Can't read '$source'.");
        Archive::extract($file, $work, $source);
    }

    /**
     * The manifest in $dir, extension.json or skin.json. $source names it in the error.
     *
     * @return array<string,mixed>
     */
    private function manifest(string $dir, string $source): array
    {
        $file = $this->installed->file();
        return Extensions::manifest("$dir/$file") ?? Runner::error("'$source' has no valid $file.");
    }

    /**
     * Fails with the first of the requirements of $name that isn't met.
     *
     * @param array<mixed> $requires As in extension.json.
     * @param array<string,array<string,mixed>> $credits The extensions and skins there are.
     */
    private static function checkRequirements(string $name, array $requires, array $credits = []): void
    {
        // The version without a suffix such as -1ubuntu2, as MediaWiki's own checks use it.
        $php = PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION . '.' . PHP_RELEASE_VERSION;
        $abilities = ['shell' => !Shell::isDisabled()];
        try {
            $checker = new VersionChecker(MW_VERSION, $php, get_loaded_extensions(), $abilities);
            $checker->setLoadedExtensionsAndSkins($credits);
            $errors = $checker->checkArray([$name => $requires]);
        } catch (UnexpectedValueException $exception) {
            $errors = [['msg' => "$name has invalid requirements: " . $exception->getMessage()]];
        }
        $errors === [] || Runner::error((string) $errors[0]['msg']);
    }

    /**
     * Downloads the URL into the file, or fails.
     */
    private function fetch(string $url, string $file, int $timeout): void
    {
        $failed = $this->download->toFile($url, $file, ['timeout' => $timeout]);
        $failed === null || Runner::error("Can't download '$url': $failed");
    }
}
