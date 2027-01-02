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
 * Installs and lists extensions.
 */
class Extension extends Command
{
    /**
     * Activates installed extensions: loads them with wfLoadExtension() in LocalSettings.php.
     *
     * Checks what they require, and what the active extensions require, as `mw extension install
     * --activate` does. Warns about extensions that are active already, and about those that may
     * need `mw core update-db`.
     *
     * ## OPTIONS
     *
     * [<extension>...]
     * : Extension names, as their directories are named.
     *
     * [--all]
     * : Activate every installed extension that isn't active.
     *
     * ## EXAMPLES
     *
     *     mw extension activate Cargo
     *     mw extension activate --all
     *
     * @param string[] $args
     * @param array<string,string|bool> $assocArgs
     */
    public function activate(array $args, array $assocArgs): void
    {
        $all = !empty($assocArgs['all']);
        $args === [] && !$all && Runner::error('Name an extension, or use --all.');
        $this->installer()->activateInstalled(array_values($args), $all, MW_CONFIG_FILE);
    }

    /**
     * Deactivates extensions: removes their wfLoadExtension() lines from LocalSettings.php.
     *
     * Fails if an active extension or skin requires one of them, or if LocalSettings.php loads
     * one some other way or names it anywhere else, which mw can't change. Files that
     * LocalSettings.php includes aren't read. The extensions' files and database tables stay.
     *
     * ## OPTIONS
     *
     * [<extension>...]
     * : Extension names, as their directories are named.
     *
     * [--all]
     * : Deactivate every active extension.
     *
     * ## EXAMPLES
     *
     *     mw extension deactivate Cargo
     *
     * @param string[] $args
     * @param array<string,string|bool> $assocArgs
     */
    public function deactivate(array $args, array $assocArgs): void
    {
        $all = !empty($assocArgs['all']);
        $args === [] && !$all && Runner::error('Name an extension, or use --all.');
        $this->installer()->deactivate(array_values($args), $all, MW_CONFIG_FILE, null);
    }

    /**
     * Installs extensions from mediawiki.org, an archive, a git repository or a directory.
     *
     * A name is downloaded from mediawiki.org's ExtensionDistributor, for the branch of the
     * installed MediaWiki, such as REL1_43. Any other source goes into the directory its
     * extension.json names. It checks all of them, and the MediaWiki and PHP versions they require,
     * before it installs the first.
     * Extensions that need Composer, such as Semantic MediaWiki, are installed with Composer
     * instead.
     *
     * ## OPTIONS
     *
     * <extension>...
     * : Extension name as on mediawiki.org (e.g. Cargo), .zip or .tar.gz file or https URL, git
     * URL, or the path of a local directory starting with /, ./ or ../.
     *
     * [--branch=<branch>]
     * : Branch of a name or git URL, e.g. master. Default: the branch of the installed MediaWiki
     * for a name, the default branch of a git repository. `mw extension update` keeps a name on the
     * branch given here.
     *
     * [--with-dependencies]
     * : Also install the extensions they require that aren't active, by name from mediawiki.org.
     *
     * [--activate]
     * : Load the extensions with wfLoadExtension() in LocalSettings.php.
     *
     * [--force]
     * : Replace an extension directory that exists.
     *
     * ## EXAMPLES
     *
     *     mw extension install Cargo
     *     mw extension install Cargo --activate --with-dependencies
     *     mw extension install Cargo --branch=master --force
     *     mw extension install https://git.example.org/vendor/MyExtension.git
     *     mw extension install ~/Downloads/MyExtension.zip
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
     * Lists the installed extensions, sorted by name.
     *
     * Active extensions are loaded with wfLoadExtension(). Inactive ones have an extension.json in
     * the extensions directory but aren't loaded with it. An extension loaded the old way, with
     * require_once, therefore shows as inactive, or isn't listed if it has no extension.json.
     *
     * ## OPTIONS
     *
     * [--status=<status>]
     * : Only extensions with this status: active or inactive.
     *
     * [--update=<update>]
     * : Only extensions with this update field: available, none or unavailable.
     *
     * [--limit=<n>]
     * : List at most this many extensions.
     *
     * [--format=<format>]
     * : table, json, csv, yaml or count.
     *
     * [--fields=<fields>]
     * : Comma-separated fields to show: name, status, version, path (the extension's
     * directory), update and update_version (see `mw extension update`, which they ask
     * mediawiki.org for).
     * Default: name, status, version.
     *
     * [--field=<field>]
     * : Prints only the value of this field.
     *
     * ## EXAMPLES
     *
     *     mw extension list
     *     mw extension list --status=active --field=name
     *     mw extension list --format=json
     *     mw extension list --update=available --fields=name,version,update_version
     *
     * @param string[] $args
     * @param array<string,string|bool> $assocArgs
     */
    public function list(array $args, array $assocArgs): void
    {
        $limit = $this->limit($assocArgs);
        $status = ExtensionStatus::fromOption($assocArgs);
        $directory = $this->services()->getMainConfig()->get(MainConfigNames::ExtensionDirectory);
        $registry = $this->services()->getExtensionRegistry();
        $rows = Extensions::extensions($registry, (string) $directory)->rows($status);
        $rows = $this->installer()->withUpdates(array_values($rows), $assocArgs);
        // A wiki has a few dozen extensions at most, so they are cut here.
        Formatter::items(array_slice($rows, 0, $limit), $assocArgs, ['name', 'status', 'version']);
    }

    /**
     * Updates extensions installed from mediawiki.org to the newest download of their branch.
     *
     * mediawiki.org's downloads include a gitinfo.json with their commit. When the download for
     * the branch has another commit, there is an update. Each extension with an update is replaced
     * as `mw extension install --force` replaces it, after the same checks. The new directory holds
     * only the download, so local changes and a vendor/ directory from composer install are only
     * in the backup. A named extension without such a download, such as a git checkout, is refused;
     * git pull updates a checkout. Warns about extensions that may need `mw core update-db`.
     *
     * Before the first extension is replaced, the old version of each one is copied into
     * ~/.mw/backups/. If that fails, none is updated. If the update fails later and puts the old
     * versions back, it removes their backups. To go back, move the new version out of
     * extensions/ and copy the backup to its place:
     *
     *       mv /var/www/w/extensions/Cite /tmp/
     *       cp -Rp ~/.mw/backups/var%2Fwww%2Fw/extensions/Cite/Cite-1.0.0-20260102030405 \
     *           /var/www/w/extensions/Cite
     *
     * That doesn't undo the changes `mw core update-db` made to the database. Back it up with
     * `mw db export` before you run that.
     *
     * After an update, only the newest 3 backups of each updated extension stay. `keep = 5` in
     * ~/.mw/config.ini or mw.ini changes that number; `keep = 0` keeps everything.
     *
     * ## OPTIONS
     *
     * [<extension>...]
     * : Directory names of installed extensions.
     *
     * [--all]
     * : Update every installed extension that has an update.
     *
     * [--branch=<branch>]
     * : The branch to compare with and download, e.g. master. Default: the branch `mw extension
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
     *     mw extension update --all --dry-run
     *     mw extension update --all
     *     mw extension update Cite
     *
     * @param string[] $args
     * @param array<string,string|bool> $assocArgs
     */
    public function update(array $args, array $assocArgs): void
    {
        $all = !empty($assocArgs['all']);
        $args === [] && !$all && Runner::error('Name an extension, or use --all.');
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

    private function installer(): ExtensionInstaller
    {
        $config = $this->services()->getMainConfig();
        $directory = (string) $config->get(MainConfigNames::ExtensionDirectory);
        return ExtensionInstaller::extensions(
            new Download($this->services()->getHttpRequestFactory(), $this->statusText(...), true),
            $this->services()->getExtensionRegistry(),
            $directory,
            (string) $config->get(MainConfigNames::TmpDirectory)
        );
    }
}
