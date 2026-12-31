<?php

declare(strict_types=1);

namespace MwCli\Command;

use MwCli\Command;
use MwCli\Formatter;

/**
 * Lists and shows namespaces.
 */
// phpcs:ignore Squiz.Classes.ValidClassName.NotCamelCaps -- `namespace` is reserved; Runner drops the _.
class Namespace_ extends Command
{
    private const FIELDS = ['id', 'name', 'canonical', 'aliases', 'content', 'subpages'];

    /**
     * Lists the namespaces, sorted by number.
     *
     * The name field is the name in the wiki's content language; canonical is the English name,
     * which works on every wiki. The main namespace has no name. content says whether pages in
     * the namespace count as articles, and subpages whether a slash in a title creates a subpage.
     *
     * ## OPTIONS
     *
     * [--limit=<n>]
     * : List at most this many namespaces.
     *
     * [--format=<format>]
     * : table, json, csv, yaml, ids or count.
     *
     * [--fields=<fields>]
     * : Comma-separated fields to show: id, name, canonical, aliases, content, subpages.
     *
     * [--field=<field>]
     * : Prints only the value of this field.
     *
     * ## EXAMPLES
     *
     *     mw namespace list
     *     mw namespace list --fields=id,name --format=csv
     *
     * @param string[] $args
     * @param array<string,string|bool> $assocArgs
     */
    public function list(array $args, array $assocArgs): void
    {
        $namespaces = $this->services()->getContentLanguage()->getFormattedNamespaces();
        // The LanguageGetNamespaces hook can add namespaces after MediaWiki sorted them.
        ksort($namespaces);
        // A wiki has a few dozen namespaces at most, so they are cut here, not in a query.
        $ids = array_slice(array_keys($namespaces), 0, $this->limit($assocArgs));
        Formatter::items(array_map([$this, 'row'], $ids), $assocArgs, self::FIELDS, ids: 'id');
    }

    /**
     * Shows one namespace.
     *
     * ## OPTIONS
     *
     * <namespace>
     * : Number, name, English name or alias, e.g. 6, File or Image.
     *
     * [--format=<format>]
     * : table, json, csv or yaml.
     *
     * [--fields=<fields>]
     * : Comma-separated fields to show: id, name, canonical, aliases, content, subpages.
     *
     * [--field=<field>]
     * : Prints only the value of this field.
     *
     * ## EXAMPLES
     *
     *     mw namespace get Project
     *     mw namespace get 4 --field=name
     *
     * @param string[] $args
     * @param array<string,string|bool> $assocArgs
     */
    public function get(array $args, array $assocArgs): void
    {
        Formatter::item($this->row($this->namespace($args[0])), $assocArgs);
    }

    /**
     * @return array<string,mixed>
     */
    private function row(int $id): array
    {
        $language = $this->services()->getContentLanguage();
        $info = $this->services()->getNamespaceInfo();
        // Language aliases, gender forms and $wgNamespaceAliases, as MediaWiki resolves them.
        // Variant conversion can repeat the name itself.
        $name = $language->getFormattedNsText($id);
        $aliases = str_replace('_', ' ', array_keys($language->getNamespaceAliases(), $id, true));
        $aliases = array_unique(array_diff($aliases, [$name, '']));
        sort($aliases);
        return array_combine(self::FIELDS, [
            $id,
            $name,
            strtr((string) $info->getCanonicalName($id), '_', ' '),
            implode(', ', $aliases),
            $info->isContent($id),
            $info->hasSubpages($id),
        ]);
    }
}
