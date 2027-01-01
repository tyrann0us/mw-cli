<?php

declare(strict_types=1);

namespace MwCli\Command;

use MediaWiki\Settings\SettingsBuilder;
use MwCli\Command;
use MwCli\Formatter;
use MwCli\LocalSettings;
use MwCli\Runner;
use MwCli\SettingName;

/**
 * Shows and changes the wiki's configuration.
 */
class Config extends Command
{
    private const GET_FORMATS = ['var_export', 'json'];
    private const PLACEMENTS = ['before', 'after'];
    private const JSON = JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
        | JSON_PARTIAL_OUTPUT_ON_ERROR;

    /**
     * Deletes a setting from LocalSettings.php, so that its default applies again.
     *
     * Only a setting that the file assigns once, outside of any block, can be deleted. Otherwise
     * the command names the lines to change. That also happens if later lines use the setting and
     * it has no default there, as with the settings of extensions.
     *
     * ## OPTIONS
     *
     * <name>
     * : Setting name, e.g. wgSitename, or Sitename without the wg prefix. Extensions with a
     * prefix of their own need it, e.g. smwgQEnabled. Keys of an array follow in brackets, with or
     * without quotes, e.g. 'GroupPermissions[sysop][edit]' or 'NamespaceProtection[NS_TEMPLATE]'.
     *
     * ## EXAMPLES
     *
     *     mw config delete EnableUploads
     *     mw config delete 'GroupPermissions[*][edit]'
     *
     * @param string[] $args
     */
    public function delete(array $args): void
    {
        [$name] = self::setting($args[0]);
        // Null and false can stand for a default that MediaWiki works out after the file ran.
        $default = self::find(self::coreDefaults(), [$name->global, ...$name->keys])[0] ?? false;
        $hasDefault = $default !== false;
        LocalSettings::deleteFrom(MW_CONFIG_FILE, $name, $hasDefault, fn (string $updated): array
            => $this->tryOut("Can't delete '$name'", $updated, [$name->global]));
        Runner::success("Deleted '$name' from " . basename(MW_CONFIG_FILE) . '.');
    }

    /**
     * Shows the value of one setting.
     *
     * Strings and numbers are printed as they are, other values as PHP code (var_export) or JSON.
     *
     * ## OPTIONS
     *
     * <name>
     * : Setting name, e.g. wgSitename, or Sitename without the wg prefix. Extensions with a
     * prefix of their own need it, e.g. smwgQEnabled. Keys of an array follow in brackets, with or
     * without quotes, e.g. 'GroupPermissions[sysop][edit]' or 'NamespaceProtection[NS_TEMPLATE]'.
     *
     * [--format=<format>]
     * : var_export or json. Default: var_export.
     *
     * ## EXAMPLES
     *
     *     mw config get Sitename
     *     mw config get wgGroupPermissions --format=json
     *     mw config get 'GroupPermissions[*][edit]'
     *
     * @param string[] $args
     * @param array<string,string|bool> $assocArgs
     */
    public function get(array $args, array $assocArgs): void
    {
        $format = (string) ($assocArgs['format'] ?? 'var_export');
        self::known([$format], self::GET_FORMATS, 'format');
        [$name, $value] = self::setting($args[0]);
        [$value] = self::find($value, $name->keys)
            ?? Runner::error("Unknown setting '{$args[0]}'.");
        Runner::line(match (true) {
            $format === 'json' => (string) json_encode($value, self::JSON),
            is_string($value), is_int($value), is_float($value) => (string) $value,
            default => var_export($value, true),
        });
    }

    /**
     * Lists the settings, sorted by name.
     *
     * Settings are the globals that LocalSettings.php, MediaWiki and its extensions set, such as
     * $wgSitename or Semantic MediaWiki's $smwgQEnabled; a few of them hold MediaWiki's state at
     * runtime instead. Arrays are shown as JSON in tables and CSV. Values are shown as they are,
     * passwords and secret keys included.
     *
     * ## OPTIONS
     *
     * [<filter>...]
     * : Only settings whose name contains one of these, ignoring case.
     *
     * [--strict]
     * : The name must match a filter exactly, with or without the wg prefix. Needs a filter.
     *
     * [--limit=<n>]
     * : List at most this many settings.
     *
     * [--format=<format>]
     * : table, json, csv, yaml, ids or count.
     *
     * [--fields=<fields>]
     * : Comma-separated fields to show: name, value.
     *
     * [--field=<field>]
     * : Prints only the value of this field.
     *
     * ## EXAMPLES
     *
     *     mw config list
     *     mw config list Upload --field=name
     *     mw config list Sitename Server --strict
     *
     * @param string[] $args
     * @param array<string,string|bool> $assocArgs
     */
    public function list(array $args, array $assocArgs): void
    {
        $limit = $this->limit($assocArgs);
        $strict = !empty($assocArgs['strict']);
        if ($strict && !$args) {
            Runner::error('--strict needs a filter.');
        }
        $filters = $strict
            ? [...$args, ...array_map(static fn (string $arg): string => "wg$arg", $args)]
            : array_map('strtolower', $args);
        $rows = [];
        foreach (self::settings() as $name => $value) {
            $matches = !$filters || ($strict
                ? in_array($name, $filters, true)
                : array_filter($filters, static fn (string $filter): bool
                    => str_contains(strtolower($name), $filter)));
            if ($matches) {
                $rows[] = ['name' => $name, 'value' => $value];
            }
        }
        // A wiki has a few thousand settings, so they are cut here.
        Formatter::items(array_slice($rows, 0, $limit), $assocArgs, ['name', 'value'], ids: 'name');
    }

    /**
     * Sets a setting in LocalSettings.php.
     *
     * Updates the setting in place when safe, or adds a new line at the end (or at `--anchor`).
     * An array as the value replaces MediaWiki's whole default, such as the rights of all groups;
     * to change one entry, name its key, as in 'GroupPermissions[*][edit]'.
     *
     * ## OPTIONS
     *
     * <name>
     * : Setting name, e.g. wgSitename, or Sitename without the wg prefix. Extensions with a
     * prefix of their own need it, e.g. smwgQEnabled. Keys of an array follow in brackets, with or
     * without quotes, e.g. 'GroupPermissions[sysop][edit]' or 'NamespaceProtection[NS_TEMPLATE]'.
     *
     * <value>
     * : New value, written as a PHP string unless --raw is passed. If the setting is
     * true, false, null or an integer now, words such as true, false, null, yes and no need PHP
     * code and --raw, and so do numbers if it is an integer.
     *
     * [--raw]
     * : Write <value> as raw PHP code without quoting (for booleans, numbers, null, arrays).
     *
     * [--anchor=<text>]
     * : Literal text matching a single line where a newly added setting is placed.
     *
     * [--placement=<placement>]
     * : Where to place the setting relative to --anchor: before or after. Default: after.
     *
     * ## EXAMPLES
     *
     *     mw config set Sitename 'My Wiki'
     *     mw config set EnableUploads true --raw
     *     mw config set 'GroupPermissions[*][edit]' false --raw
     *     mw config set EnotifMinorEdits true --raw --anchor='$wgEnotifWatchlist = true;'
     *
     * @param string[] $args
     * @param array<string,string|bool> $assocArgs
     */
    public function set(array $args, array $assocArgs): void
    {
        $raw = !empty($assocArgs['raw']);
        $anchor = isset($assocArgs['anchor']) ? (string) $assocArgs['anchor'] : null;
        if ($anchor === null && isset($assocArgs['placement'])) {
            Runner::error('--placement needs --anchor.');
        }
        // After, because the anchor is always a line the user names, often a setting that the new
        // one builds on, and PHP runs LocalSettings.php from top to bottom. Another default would
        // silently move lines in the settings of scripts that rely on this one.
        $placement = (string) ($assocArgs['placement'] ?? 'after');
        self::known([$placement], self::PLACEMENTS, 'placement');
        [$name, $current] = self::setting($args[0]);
        $check = $name->keys === [] ? null : $this->keyCheck($name, $current);
        $value = self::find($current, $name->keys)[0] ?? null;
        if (!$raw && self::needsRaw($value, $args[1])) {
            Runner::error(
                "'$name' isn't a string now, and '$args[1]' would be stored as one. "
                . 'Pass PHP code such as true, false, null or a number with --raw.'
            );
        }
        $expr = LocalSettings::formatValue($args[1], $raw);
        $file = MW_CONFIG_FILE;
        $added = LocalSettings::updateFile($file, $name, $expr, $anchor, $placement, $check);
        $base = basename($file);
        Runner::success($added ? "Added '$name' to $base." : "Updated '$name' in $base.");
    }

    /**
     * A check for updateFile() that fails unless the new contents change only this entry. MediaWiki
     * and its extensions merge, number anew, fill in or overwrite arrays after LocalSettings.php
     * ran, each in its own way, so the contents are tried out instead of predicting that.
     *
     * @param mixed $current The value of the whole setting.
     * @return \Closure(string):void
     */
    private function keyCheck(SettingName $name, mixed $current): \Closure
    {
        $inner = $current;
        foreach ($name->keys as $key) {
            if (!is_array($inner)) {
                Runner::error("Can't set '$name': the value around '$key' isn't an array.");
            }
            if (!array_key_exists($key, $inner)) {
                break;
            }
            $inner = $inner[$key];
        }
        return function (string $updated) use ($name, $current): void {
            $names = [$name->global, LocalSettings::TRIAL];
            $values = $this->tryOut("Can't set '$name'", $updated, $names);
            $expected = $current;
            $entry = &$expected;
            foreach ($name->keys as $key) {
                $entry = &$entry[$key];
            }
            $entry = $values[LocalSettings::TRIAL] ?? null;
            if (self::comparable($expected) !== self::comparable($values[$name->global] ?? null)) {
                Runner::error("Can't set '$name': MediaWiki changes the array after "
                    . 'LocalSettings.php, which can add, drop or renumber entries.');
            }
        };
    }

    /**
     * Loads the wiki with these contents of LocalSettings.php in a process of its own, and returns
     * the settings with these global names. Fails if MediaWiki, and so `mw`, wouldn't start.
     *
     * @param list<string> $names
     * @return array<string,mixed>
     */
    private function tryOut(string $failure, string $contents, array $names): array
    {
        $copy = LocalSettings::copy(MW_CONFIG_FILE, $contents);
        $errors = "$copy.errors";
        $settings = dirname((string) realpath(MW_CONFIG_FILE));
        // A Phar without the ending .phar can't be read from outside.
        $script = \Phar::running(false) ?: dirname(__DIR__, 2) . '/bin/mw';
        // For `require 'more.php'`, which PHP otherwise looks for next to the copy.
        $include = 'include_path=' . $settings . PATH_SEPARATOR . get_include_path();
        $path = '--path=' . realpath($this->cli->wikiPath());
        $user = $this->cli->flag('user');
        $flags = [$path, '--skip-packages', ...($user === null ? [] : ["--user=$user"])];
        $cmd = [PHP_BINARY, '-d', 'display_errors=stderr', '-d', $include, $script, ...$flags];
        $cmd = [...$cmd, 'config', 'list', ...$names, '--strict', '--format=json'];
        $run = implode(' ', array_map(escapeshellarg(...), $cmd));
        [$file, $log] = array_map(escapeshellarg(...), [$copy, $errors]);
        $lines = [];
        $code = 1;
        exec("MW_CONFIG_FILE=$file $run 2> $log < /dev/null", $lines, $code);
        $output = implode("\n", $lines);
        $error = trim($output . "\n" . file_get_contents($errors));
        array_map(unlink(...), [$copy, $errors]);
        rmdir(dirname($copy));
        // PHP may print warnings before the JSON.
        $found = preg_match('/^\[(\s*\{.*)?\]\s*\z/ms', $output, $match) === 1;
        $rows = $found ? json_decode($match[0], true) : null;
        if ($code !== 0 || !is_array($rows)) {
            Runner::error("$failure: MediaWiki doesn't start with the change. $error");
        }
        return array_column($rows, 'value', 'name');
    }

    /**
     * The value as JSON with sorted keys, because a new line can change the order of entries.
     */
    private static function comparable(mixed $value): string
    {
        $value = json_decode((string) json_encode($value, self::JSON), true);
        $sort = static function (mixed &$value) use (&$sort): void {
            if (is_array($value)) {
                ksort($value);
                array_walk($value, $sort);
            }
        };
        $sort($value);
        return (string) json_encode($value, self::JSON);
    }

    /**
     * MediaWiki's own defaults by global name, which exist before LocalSettings.php runs.
     *
     * @return array<string,mixed>
     */
    private static function coreDefaults(): array
    {
        $defaults = [];
        foreach (SettingsBuilder::getInstance()->getConfigSchema()->getDefaults() as $key => $value) {
            $defaults["wg$key"] = $value;
        }
        return $defaults;
    }

    /**
     * The value at $keys in $value, in an array of its own, or null if there is none.
     *
     * @param list<int|string> $keys
     * @return array{0:mixed}|null
     */
    private static function find(mixed $value, array $keys): ?array
    {
        foreach ($keys as $key) {
            if (!is_array($value) || !array_key_exists($key, $value)) {
                return null;
            }
            $value = $value[$key];
        }
        return [$value];
    }

    /**
     * Whether the value, written as a string, would do harm in a setting with this current value.
     * PHP treats strings such as 'false' and 'no' as true, so they would turn a setting on, and
     * $wgReadOnly = 'null' makes the wiki read-only. Some integers break every request as a
     * string, and `mw` with it: MediaWiki finds no cache for $wgMainCacheType = '-1'. The same goes
     * for a string where an extension adds to an array. Other values pass, because false and null
     * also mean "unset" for text such as $wgCacheDirectory.
     */
    private static function needsRaw(mixed $current, string $value): bool
    {
        $word = preg_match('/^(true|false|null|yes|no|on|off)$/i', $value) === 1;
        return match (true) {
            is_int($current) => $word || is_numeric($value),
            is_bool($current), $current === null => $word,
            is_array($current) => true,
            default => false,
        };
    }

    /**
     * The setting an argument names, and the value of its global, without regard to the keys.
     *
     * @return array{0:SettingName,1:mixed}
     */
    private static function setting(string $arg): array
    {
        $name = SettingName::parse($arg);
        $settings = self::settings();
        if (!array_key_exists($name->global, $settings)) {
            $name = new SettingName("wg$name->global", $name->keys);
        }
        if (!array_key_exists($name->global, $settings)) {
            Runner::error("Unknown setting '$arg'.");
        }
        return [$name, $settings[$name->global]];
    }

    /**
     * The settings by global name, sorted: globals with a prefix that ends in g, such as wg,
     * smwg or eg, followed by a capital letter.
     *
     * @return array<string,mixed>
     */
    private static function settings(): array
    {
        $settings = [];
        foreach ($GLOBALS as $name => $value) {
            // Objects such as $wgUser and the hook handlers in $wgHooks aren't settings, as in
            // maintenance/getConfiguration.php.
            $setting = preg_match('/^[a-z]{0,4}g[A-Z]/', (string) $name) === 1;
            if ($setting && !is_object($value) && $name !== 'wgHooks') {
                $settings[(string) $name] = $value;
            }
        }
        ksort($settings);
        return $settings;
    }
}
