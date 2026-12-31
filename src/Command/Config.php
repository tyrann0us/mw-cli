<?php

declare(strict_types=1);

namespace MwCli\Command;

use MwCli\Command;
use MwCli\Formatter;
use MwCli\LocalSettings;
use MwCli\Runner;

/**
 * Shows and updates the wiki's configuration.
 */
class Config extends Command
{
    private const GET_FORMATS = ['var_export', 'json'];
    private const PLACEMENTS = ['before', 'after'];
    private const JSON = JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
        | JSON_PARTIAL_OUTPUT_ON_ERROR;

    /**
     * Shows the value of one setting.
     *
     * Strings and numbers are printed as they are, other values as PHP code (var_export) or JSON.
     *
     * ## OPTIONS
     *
     * <name>
     * : Setting name, e.g. wgSitename, or Sitename without the wg prefix. Extensions with a
     * prefix of their own need it, e.g. smwgQEnabled.
     *
     * [--format=<format>]
     * : var_export or json. Default: var_export.
     *
     * ## EXAMPLES
     *
     *     mw config get Sitename
     *     mw config get wgGroupPermissions --format=json
     *
     * @param string[] $args
     * @param array<string,string|bool> $assocArgs
     */
    public function get(array $args, array $assocArgs): void
    {
        $format = (string) ($assocArgs['format'] ?? 'var_export');
        self::known([$format], self::GET_FORMATS, 'format');
        $settings = self::settings();
        $name = array_key_exists($args[0], $settings) ? $args[0] : "wg{$args[0]}";
        if (!array_key_exists($name, $settings)) {
            Runner::error("Unknown setting '{$args[0]}'.");
        }
        $value = $settings[$name];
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
     *
     * ## OPTIONS
     *
     * <name>
     * : Setting name, e.g. wgSitename, or Sitename without the wg prefix. Extensions with a
     * prefix of their own need it, e.g. smwgQEnabled.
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
        $settings = self::settings();
        $name = array_key_exists($args[0], $settings) ? $args[0] : "wg{$args[0]}";
        if (!array_key_exists($name, $settings)) {
            Runner::error("Unknown setting '{$args[0]}'.");
        }
        if (!$raw && self::needsRaw($settings[$name], $args[1])) {
            Runner::error(
                "'$name' isn't a string now, and '$args[1]' would be stored as one. "
                . 'Pass PHP code such as true, false, null or a number with --raw.'
            );
        }
        $expr = LocalSettings::formatValue($args[1], $raw);
        $file = MW_CONFIG_FILE;
        $added = LocalSettings::updateFile($file, $name, $expr, $anchor, $placement);
        $base = basename($file);
        Runner::success($added ? "Added '$name' to $base." : "Updated '$name' in $base.");
    }

    /**
     * Whether the value, written as a string, would do harm in a setting with this current value.
     * PHP treats strings such as 'false' and 'no' as true, so they would turn a setting on, and
     * $wgReadOnly = 'null' makes the wiki read-only. Some integers break every request as a
     * string, and `mw` with it: MediaWiki finds no cache for $wgMainCacheType = '-1'. Other values
     * pass, because false and null also mean "unset" for text such as $wgCacheDirectory.
     */
    private static function needsRaw(mixed $current, string $value): bool
    {
        $word = preg_match('/^(true|false|null|yes|no|on|off)$/i', $value) === 1;
        return match (true) {
            is_int($current) => $word || is_numeric($value),
            is_bool($current), $current === null => $word,
            default => false,
        };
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
