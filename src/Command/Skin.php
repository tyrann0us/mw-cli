<?php

declare(strict_types=1);

namespace MwCli\Command;

use MediaWiki\MainConfigNames;
use MwCli\Backups;
use MwCli\Command;
use MwCli\Download;
use MwCli\ExtensionInstaller;
use MwCli\Extensions;
use MwCli\ExtensionStatus;
use MwCli\Formatter;
use MwCli\Runner;

/**
 * Installs and lists skins.
 */
class Skin extends Command
{
    /**
     * Activates installed skins: loads them with wfLoadSkin() in LocalSettings.php.
     *
     * Checks what they require, and what the active skins require, as `mw skin install
     * --activate` does. Warns about skins that are active already, and about those that may
     * need `mw core update-db`.
     *
     * ## OPTIONS
     *
     * [<skin>...]
     * : Skin names, as their directories are named.
     *
     * [--all]
     * : Activate every installed skin that isn't active.
     *
     * ## EXAMPLES
     *
     *     mw skin activate Timeless
     *     mw skin activate --all
     *
     * @param string[] $args
     * @param array<string,string|bool> $assocArgs
     */
    public function activate(array $args, array $assocArgs): void
    {
        $all = !empty($assocArgs['all']);
        $args === [] && !$all && Runner::error('Name a skin, or use --all.');
        $this->installer()->activateInstalled(array_values($args), $all, MW_CONFIG_FILE);
    }

    /**
     * Deactivates skins: removes their wfLoadSkin() lines from LocalSettings.php.
     *
     * Fails if an active extension or skin requires one of them, or if LocalSettings.php loads
     * one some other way or names it anywhere else, which mw can't change. Files that
     * LocalSettings.php includes aren't read. The skin of $wgDefaultSkin can't be deactivated;
     * change it first with `mw config set DefaultSkin`. The skins' files stay.
     *
     * ## OPTIONS
     *
     * [<skin>...]
     * : Skin names, as their directories are named.
     *
     * [--all]
     * : Deactivate every active skin.
     *
     * ## EXAMPLES
     *
     *     mw skin deactivate Timeless
     *
     * @param string[] $args
     * @param array<string,string|bool> $assocArgs
     */
    public function deactivate(array $args, array $assocArgs): void
    {
        $all = !empty($assocArgs['all']);
        $args === [] && !$all && Runner::error('Name a skin, or use --all.');
        $default = (string) $this->services()->getMainConfig()->get(MainConfigNames::DefaultSkin);
        $this->installer()->deactivate(array_values($args), $all, MW_CONFIG_FILE, $default);
    }

    /**
     * Installs skins from mediawiki.org, an archive, a git repository or a directory.
     *
     * A name is downloaded from mediawiki.org's ExtensionDistributor, for the branch of the
     * installed MediaWiki, such as REL1_43. Any other source goes into the directory its
     * skin.json names. It checks all of them, and the MediaWiki and PHP versions they require,
     * before it installs the first.
     *
     * ## OPTIONS
     *
     * <skin>...
     * : Skin name as on mediawiki.org (e.g. Timeless), .zip or .tar.gz file or https URL, git URL,
     * or the path of a local directory starting with /, ./ or ../.
     *
     * [--branch=<branch>]
     * : Branch of a name or git URL, e.g. master. Default: the branch of the installed MediaWiki
     * for a name, the default branch of a git repository. `mw skin update` keeps a name on the
     * branch given here.
     *
     * [--with-dependencies]
     * : Also install the skins they require that aren't active, by name from mediawiki.org.
     *
     * [--activate]
     * : Load the skins with wfLoadSkin() in LocalSettings.php.
     *
     * [--force]
     * : Replace a skin directory that exists.
     *
     * ## EXAMPLES
     *
     *     mw skin install Timeless
     *     mw skin install Timeless --activate --with-dependencies
     *     mw skin install Timeless --branch=master --force
     *     mw skin install https://git.example.org/vendor/MySkin.git
     *     mw skin install ~/Downloads/MySkin.zip
     *
     * @param string[] $args
     * @param array<string,string|bool> $assocArgs
     */
    public function install(array $args, array $assocArgs): void
    {
        $installer = $this->installer();
        $branch = isset($assocArgs['branch']) ? (string) $assocArgs['branch'] : null;
        $activate = !empty($assocArgs['activate']);
        $force = !empty($assocArgs['force']);
        $withDependencies = !empty($assocArgs['with-dependencies']);
        $installer->install($args, $branch, $force, $activate, $withDependencies, MW_CONFIG_FILE);
    }

    /**
     * Lists the installed skins, sorted by name.
     *
     * Active skins are loaded with wfLoadSkin(), and users can pick them in their preferences
     * unless $wgSkipSkins hides them.
     * Inactive ones have a skin.json in the skins directory but aren't loaded. One skin can
     * register several skin names, the names that $wgDefaultSkin and ?useskin= take. The default
     * field is true for the active skin that registers $wgDefaultSkin.
     *
     * ## OPTIONS
     *
     * [--status=<status>]
     * : Only skins with this status: active or inactive.
     *
     * [--update=<update>]
     * : Only skins with this update field: available, none or unavailable.
     *
     * [--limit=<n>]
     * : List at most this many skins.
     *
     * [--format=<format>]
     * : table, json, csv, yaml or count.
     *
     * [--fields=<fields>]
     * : Comma-separated fields to show: name, status, version, default, skins, path (the skin's
     * directory), update and update_version (see `mw skin update`, which they ask mediawiki.org
     * for). Default: name, status, version, default.
     *
     * [--field=<field>]
     * : Prints only the value of this field.
     *
     * ## EXAMPLES
     *
     *     mw skin list
     *     mw skin list --status=active --fields=name,skins
     *     mw skin list --format=json
     *     mw skin list --update=available --fields=name,version,update_version
     *
     * @param string[] $args
     * @param array<string,string|bool> $assocArgs
     */
    public function list(array $args, array $assocArgs): void
    {
        $limit = $this->limit($assocArgs);
        $status = ExtensionStatus::fromOption($assocArgs);
        $config = $this->services()->getMainConfig();
        $directory = (string) $config->get(MainConfigNames::StyleDirectory);
        $registry = $this->services()->getExtensionRegistry();
        // MediaWiki reads skin names in lower case.
        $defaultSkin = strtolower((string) $config->get(MainConfigNames::DefaultSkin));
        $rows = [];
        foreach (Extensions::skins($registry, $directory)->rows($status) as $row) {
            $skins = self::skinNames("{$row['path']}/skin.json");
            $default = in_array($defaultSkin, array_map('strtolower', $skins), true);
            $rows[] = $row + [
                'default' => $row['status'] === ExtensionStatus::Active->value && $default,
                'skins' => implode(', ', $skins),
            ];
        }
        $rows = $this->installer()->withUpdates($rows, $assocArgs);
        // A wiki has a few skins at most, so they are cut here.
        $fields = ['name', 'status', 'version', 'default'];
        Formatter::items(array_slice($rows, 0, $limit), $assocArgs, $fields);
    }

    /**
     * Updates skins installed from mediawiki.org to the newest download of their branch.
     *
     * mediawiki.org's downloads include a gitinfo.json with their commit. When the download for
     * the branch has another commit, there is an update. Each skin with an update is replaced
     * as `mw skin install --force` replaces it, after the same checks. The new directory holds
     * only the download, so local changes and a vendor/ directory from composer install are only
     * in the backup. A named skin without such a download, such as a git checkout, is refused;
     * git pull updates a checkout. Warns about skins that may need `mw core update-db`.
     *
     * Before the first skin is replaced, the old version of each one is copied into
     * ~/.mw/backups/. If that fails, none is updated. If the update fails later and puts the old
     * versions back, it removes their backups. To go back, move the new version out of
     * skins/ and copy the backup to its place:
     *
     *       mv /var/www/w/skins/Vector /tmp/
     *       cp -Rp ~/.mw/backups/var%2Fwww%2Fw/skins/Vector/Vector-1.0.0-20260102030405 \
     *           /var/www/w/skins/Vector
     *
     * That doesn't undo the changes `mw core update-db` made to the database. Back it up with
     * `mw db export` before you run that.
     *
     * After an update, only the newest 3 backups of each updated skin stay. `keep = 5` in
     * ~/.mw/config.ini or mw.ini changes that number; `keep = 0` keeps everything.
     *
     * ## OPTIONS
     *
     * [<skin>...]
     * : Directory names of installed skins.
     *
     * [--all]
     * : Update every installed skin that has an update.
     *
     * [--branch=<branch>]
     * : The branch to compare with and download, e.g. master. Default: the branch `mw skin
     * install --branch` downloaded, or else the branch of the installed MediaWiki.
     *
     * [--dry-run]
     * : List the updates without installing them.
     *
     * [--skip-backup]
     * : Don't back up the old versions, which are lost then. Needed if the home directory isn't
     * writable, as for some web server users.
     *
     * [--format=<format>]
     * : Format of the --dry-run list: table, json, csv, yaml, ids or count.
     *
     * ## EXAMPLES
     *
     *     mw skin update --all --dry-run
     *     mw skin update --all
     *     mw skin update Vector
     *
     * @param string[] $args
     * @param array<string,string|bool> $assocArgs
     */
    public function update(array $args, array $assocArgs): void
    {
        $all = !empty($assocArgs['all']);
        $args === [] && !$all && Runner::error('Name a skin, or use --all.');
        $branch = isset($assocArgs['branch']) ? (string) $assocArgs['branch'] : null;
        $dryRun = !empty($assocArgs['dry-run']);
        $installer = $this->installer();
        $backups = empty($assocArgs['skip-backup'])
            ? fn (): Backups => Backups::forWiki($this->cli)
            : null;
        $args = array_values($args);
        $rows = $installer->update($args, $all, $branch, $dryRun, MW_CONFIG_FILE, $backups);
        $fields = ['name', 'version', 'update_version'];
        $dryRun && Formatter::items($rows, $assocArgs, $fields, ids: 'name');
    }

    /**
     * The skin names a skin.json registers in ValidSkinNames.
     *
     * @return string[]
     */
    private static function skinNames(string $file): array
    {
        $json = json_decode((string) @file_get_contents($file), true);
        $names = is_array($json) ? $json['ValidSkinNames'] ?? null : null;
        return array_map('strval', array_keys(is_array($names) ? $names : []));
    }

    private function installer(): ExtensionInstaller
    {
        $config = $this->services()->getMainConfig();
        $directory = (string) $config->get(MainConfigNames::StyleDirectory);
        return ExtensionInstaller::skins(
            new Download($this->services()->getHttpRequestFactory(), $this->statusText(...), true),
            $this->services()->getExtensionRegistry(),
            $directory,
            (string) $config->get(MainConfigNames::TmpDirectory)
        );
    }
}
