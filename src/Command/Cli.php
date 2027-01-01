<?php

declare(strict_types=1);

namespace MwCli\Command;

use MwCli\Command;
use MwCli\ExitException;
use MwCli\Format;
use MwCli\Formatter;
use MwCli\Package as PackageManager;
use MwCli\PharUpdater;
use MwCli\Runner;
use MwCli\Synopsis;
use Phar;
use ReflectionMethod;

/**
 * Shows information about MW-CLI, updates it and manages its command packages.
 *
 * Command packages are Composer packages that add commands to MW-CLI. They are installed into
 * ~/.mw/packages/, or into the directory that MW_CLI_PACKAGES_DIR names.
 */
class Cli extends Command
{
    public const NEEDS_WIKI = false;
    public const GROUPS = [
        'package' => 'Manages command packages: Composer packages that add commands to MW-CLI.',
    ];
    public const NAMES = ['packageIsInstalled' => 'package is-installed'];

    private const LIST_FIELDS = ['name', 'authors', 'version', 'update', 'update_version'];

    /**
     * Prints the MW-CLI version.
     *
     * ## EXAMPLES
     *
     *     mw cli version
     *
     * @param string[] $args
     * @param array<string,string|bool> $assocArgs
     */
    public function version(array $args, array $assocArgs): void
    {
        // `mw cli update` of the installed version looks for this line in the new version's output.
        Runner::line('MW-CLI ' . Runner::VERSION);
    }

    /**
     * Prints the completions for a partly typed command line, one per line.
     *
     * Completes aliases, commands, subcommands and options, also those of installed command
     * packages.
     * Commands and flags end in a space, options that take a value in "=". The script
     * bin/mw-completion.bash calls it for bash and zsh; the README says how to load it.
     *
     * ## OPTIONS
     *
     * --line=<line>
     * : The command line, starting with mw.
     *
     * [--point=<point>]
     * : The cursor position in the line. Default: its end.
     *
     * ## EXAMPLES
     *
     *     mw cli completions --line="mw page li"
     *
     * @param string[] $args
     * @param array<string,string|bool> $assocArgs
     */
    public function completions(array $args, array $assocArgs): void
    {
        $line = (string) $assocArgs['line'];
        $point = isset($assocArgs['point']) ? (int) $assocArgs['point'] : strlen($line);
        // ponytail: splits at spaces, so a quoted value with spaces counts as several words.
        $words = preg_split('/\s+/', ltrim(substr($line, 0, $point))) ?: [];
        $current = (string) array_pop($words);
        // bash's line starts with any variable assignments before mw.
        while ($words && preg_match('/^\w+=/', $words[0])) {
            array_shift($words);
        }
        if (str_contains($current, '=')) {
            // An option's value. The shell completes the text after "=" as a word of its own, so
            // a whole option here would end up twice; file names are the better guess.
            return;
        }
        $positional = [];
        $used = [];
        $alias = false;
        foreach (array_slice($words, 1) as $word) {
            match (true) {
                str_starts_with($word, '--') => $used[] = explode('=', substr($word, 2))[0],
                str_starts_with($word, '@') => $alias = true,
                default => $positional[] = $word,
            };
        }
        $completions = $this->completionsFor($positional, $current);
        if (!$positional && !$alias) {
            // An alias goes before the command, and only one.
            $aliases = $this->cli->aliases();
            $aliases = array_map(static fn (string $name): string => "$name ", $aliases);
            $completions = [...$aliases, ...$completions];
        }
        foreach ($completions as $completion) {
            $done = in_array(substr(rtrim($completion, ' ='), 2), $used, true);
            if (!$done && str_starts_with($completion, $current)) {
                Runner::line($completion);
            }
        }
    }

    /**
     * Shows the PHP binary, MW-CLI version and config files in use.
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
     *     mw cli info --format=json
     *
     * @param string[] $args
     * @param array<string,string|bool> $assocArgs
     */
    public function info(array $args, array $assocArgs): void
    {
        Formatter::item([
            'os' => php_uname('s') . ' ' . php_uname('r'),
            'php_binary' => PHP_BINARY,
            'php_version' => PHP_VERSION,
            // In a phar, the directory is a phar:// URL and the phar's own path is separate.
            'mw_cli_dir' => dirname(__DIR__, 2),
            'mw_cli_phar_path' => Phar::running(false),
            'mw_cli_version' => Runner::VERSION,
            'config_files' => implode(', ', $this->cli->configFiles()),
        ], $assocArgs);
    }

    /**
     * Updates the MW-CLI phar archive to the latest release.
     *
     * Updates to the newest release when no version flag is given. If the new version doesn't run
     * with the current PHP, the installed one stays.
     *
     * ## OPTIONS
     *
     * [--patch]
     * : Limit updates to patch releases within the current minor version.
     *
     * [--minor]
     * : Limit updates to minor releases within the current major version.
     *
     * [--major]
     * : Limit updates to newer major releases.
     *
     * [--yes]
     * : Update without asking.
     *
     * ## EXAMPLES
     *
     *     mw cli update
     *     mw cli update --patch
     *     mw cli update --minor --yes
     *
     * @param string[] $args
     * @param array<string,string|bool> $assocArgs
     */
    public function update(array $args, array $assocArgs): void
    {
        $pharPath = Phar::running(false);
        if ($pharPath === '') {
            Runner::error('`mw cli update` only works when running from a phar archive.');
        }
        (new PharUpdater())->update($pharPath, $assocArgs);
    }

    /**
     * Shows one installed command package.
     *
     * ## OPTIONS
     *
     * <package>
     * : Package name (vendor/name).
     *
     * [--format=<format>]
     * : table, json, csv or yaml.
     *
     * [--fields=<fields>]
     * : Comma-separated fields to show: name, authors, version, update, update_version,
     * description, commands.
     *
     * [--field=<field>]
     * : Prints only the value of this field.
     *
     * [--skip-update-check]
     * : Don't ask the package's repository for a newer version.
     *
     * ## EXAMPLES
     *
     *     mw cli package get vendor/mw-cli-hello
     *     mw cli package get vendor/mw-cli-hello --field=version
     *
     * @param string[] $args
     * @param array<string,string|bool> $assocArgs
     */
    public function packageGet(array $args, array $assocArgs): void
    {
        $checkUpdates = self::checksUpdates($assocArgs, PackageManager::FIELDS);
        $row = PackageManager::get($this->cli->packagesDir(), $args[0], $checkUpdates);
        Formatter::item($row, $assocArgs);
    }

    /**
     * Installs a command package.
     *
     * A name that Packagist doesn't know is looked up as vendor/name on GitHub, then on GitLab.
     * A package from a git repository, a .zip file or a directory is installed with its newest
     * version, development versions included. Composer has to be installed, and the plugins a
     * package depends on don't run.
     *
     * ## OPTIONS
     *
     * <package>
     * : Package name (vendor/name[:version]), git URL, .zip file or URL, or the path of a local
     * package directory starting with /, ./ or ../.
     *
     * ## EXAMPLES
     *
     *     mw cli package install vendor/mw-cli-hello
     *     mw cli package install vendor/mw-cli-hello:^1.0
     *     mw cli package install https://git.example.org/vendor/mw-cli-hello.git
     *     mw cli package install ~/Downloads/mw-cli-hello.zip
     *     mw cli package install ./my-package
     *
     * @param string[] $args
     * @param array<string,string|bool> $assocArgs
     */
    public function packageInstall(array $args, array $assocArgs): void
    {
        $installed = PackageManager::install($this->cli->packagesDir(), $args[0]);
        $commands = $installed['commands']
            ? ' (commands: ' . implode(', ', $installed['commands']) . ')'
            : '';
        Runner::success("Installed package '{$installed['name']}'$commands.");
    }

    /**
     * Exits with 0 if the package is installed and 1 if not, without output, for scripts.
     *
     * ## OPTIONS
     *
     * <package>
     * : Package name (vendor/name).
     *
     * ## EXAMPLES
     *
     *     mw cli package is-installed vendor/mw-cli-hello && echo 'Installed'
     *
     * @param string[] $args
     * @param array<string,string|bool> $assocArgs
     */
    public function packageIsInstalled(array $args, array $assocArgs): void
    {
        PackageManager::isInstalled($this->cli->packagesDir(), $args[0]) || Runner::error('');
    }

    /**
     * Lists the installed command packages, without their dependencies.
     *
     * ## OPTIONS
     *
     * [--limit=<n>]
     * : List at most this many packages.
     *
     * [--format=<format>]
     * : table, json, csv, yaml, ids or count.
     *
     * [--fields=<fields>]
     * : Comma-separated fields to show: name, authors, version, update, update_version,
     * description, commands. Default: name, authors, version, update, update_version.
     *
     * [--field=<field>]
     * : Prints only the value of this field.
     *
     * [--skip-update-check]
     * : Don't ask the packages' repositories for newer versions.
     *
     * ## EXAMPLES
     *
     *     mw cli package list
     *     mw cli package list --fields=name,commands --skip-update-check
     *
     * @param string[] $args
     * @param array<string,string|bool> $assocArgs
     */
    public function packageList(array $args, array $assocArgs): void
    {
        $checkUpdates = self::checksUpdates($assocArgs, self::LIST_FIELDS);
        $rows = PackageManager::rows($this->cli->packagesDir(), $checkUpdates);
        $limit = $this->limit($assocArgs);
        if ($limit !== null) {
            $rows = array_slice($rows, 0, $limit);
        }
        Formatter::items($rows, $assocArgs, self::LIST_FIELDS, ids: 'name');
    }

    /**
     * Prints the packages directory, or the directory of an installed package.
     *
     * ## OPTIONS
     *
     * [<package>]
     * : Package name (vendor/name).
     *
     * ## EXAMPLES
     *
     *     mw cli package path
     *     mw cli package path vendor/mw-cli-hello
     *
     * @param string[] $args
     * @param array<string,string|bool> $assocArgs
     */
    public function packagePath(array $args, array $assocArgs): void
    {
        Runner::line(PackageManager::path($this->cli->packagesDir(), $args[0] ?? null));
    }

    /**
     * Uninstalls a command package.
     *
     * ## OPTIONS
     *
     * <package>
     * : Package name (vendor/name).
     *
     * ## EXAMPLES
     *
     *     mw cli package uninstall vendor/mw-cli-hello
     *
     * @param string[] $args
     * @param array<string,string|bool> $assocArgs
     */
    public function packageUninstall(array $args, array $assocArgs): void
    {
        PackageManager::uninstall($this->cli->packagesDir(), $args[0]);
        Runner::success("Uninstalled package '{$args[0]}'.");
    }

    /**
     * Updates installed command packages within the versions they were installed with.
     *
     * Composer doesn't notice changed files in a directory or .zip file a package was
     * installed from; install the package again to get them.
     *
     * ## OPTIONS
     *
     * [<package>...]
     * : Package names (vendor/name). Default: all packages.
     *
     * ## EXAMPLES
     *
     *     mw cli package update
     *     mw cli package update vendor/mw-cli-hello
     *
     * @param string[] $args
     * @param array<string,string|bool> $assocArgs
     */
    public function packageUpdate(array $args, array $assocArgs): void
    {
        $updated = PackageManager::update($this->cli->packagesDir(), array_values($args));
        if (!$args) {
            Runner::success($updated ? 'Updated all packages.' : 'All packages are up to date.');
        }
        foreach ($args as $name) {
            Runner::success(in_array(strtolower($name), $updated, true)
                ? "Updated package '$name'."
                : "Package '$name' is up to date.");
        }
    }

    /**
     * Whether to ask Composer for updates, which takes the network: only when an update field
     * is shown.
     *
     * @param array<string,string|bool> $assocArgs
     * @param list<string> $defaultFields
     */
    private static function checksUpdates(array $assocArgs, array $defaultFields): bool
    {
        $format = Format::fromOption($assocArgs);
        $noUpdates = in_array($format, [Format::Count, Format::Ids], true);
        if (!empty($assocArgs['skip-update-check']) || $noUpdates) {
            return false;
        }
        $fields = $assocArgs['field'] ?? $assocArgs['fields'] ?? implode(',', $defaultFields);
        return (bool) preg_match('/(^|,)\s*update(_version)?\s*(,|$)/', (string) $fields);
    }

    /**
     * The words that may follow the positional words: commands, subcommands or, after a whole
     * subcommand, its options and the global flags.
     *
     * @param string[] $positional
     * @return string[]
     */
    private function completionsFor(array $positional, string $current): array
    {
        if (!$positional) {
            $names = array_keys($this->cli->commands());
            return array_map(static fn (string $name): string => "$name ", $names);
        }
        try {
            [$class, $method, $rest] = $this->cli->resolve($positional);
        } catch (ExitException) {
            return [];
        }
        if ($method === null) {
            $next = array_map(
                static fn (string $name): string => explode(' ', $name)[0] . ' ',
                array_keys(Runner::groupSubcommands($class, $rest))
            );
            return array_values(array_unique($next));
        }
        if ($class === Help::class) {
            // `mw help` takes command words.
            return $this->completionsFor($rest, '');
        }
        if (!str_starts_with($current, '-')) {
            // An argument: the shell completes file names.
            return [];
        }
        $doc = (new ReflectionMethod($class, $method))->getDocComment() ?: '';
        $synopsis = Synopsis::parse($doc)['synopsis'];
        preg_match_all('/--([\w-]+)(=)?/', $synopsis, $matches, PREG_SET_ORDER);
        $options = array_map(
            static fn (array $match): string => "--$match[1]" . (isset($match[2]) ? '=' : ' '),
            $matches
        );
        return [...$options, '--path=', '--ssh=', '--user=', '--quiet ', '--skip-packages '];
    }
}
