<?php

declare(strict_types=1);

namespace MwCli;

use MediaWiki\Title\Title;
use MediaWiki\Title\TitleFactory;

/**
 * How `mw export` writes pages and `mw import` reads them: as an XML dump, or as one file of
 * wikitext per page, named after its title.
 */
enum PageFormat: string
{
    case Xml = 'xml';
    case Wikitext = 'wikitext';

    /**
     * The --format option, xml if it's left out. Fails if an option of the other format is
     * given.
     *
     * @param array<string,string|bool> $assocArgs
     * @param list<string> $xmlOnly
     * @param list<string> $wikitextOnly
     */
    public static function fromOption(array $assocArgs, array $xmlOnly, array $wikitextOnly): self
    {
        $value = (string) ($assocArgs['format'] ?? 'xml');
        $formats = implode(', ', array_column(self::cases(), 'value'));
        $format = self::tryFrom($value)
            ?? Runner::error("Invalid format '$value'. Use one of: $formats.");
        foreach ($format === self::Xml ? $wikitextOnly : $xmlOnly as $option) {
            isset($assocArgs[$option])
                && Runner::error("--$option can't be used with --format={$format->value}.");
        }
        return $format;
    }

    /**
     * The file name of a page's wikitext: its title with underscores, as in its URL, and .wiki.
     * A / would start a directory, and so would a \ on Windows, and % starts an escape, so these
     * are escaped, and so is a leading dot, which would hide the file from `*.wiki`; the rest of
     * the title stays readable.
     */
    public static function fileName(Title $title): string
    {
        $escapes = ['%' => '%25', '/' => '%2F', '\\' => '%5C'];
        return preg_replace('/^\./', '%2E', strtr($title->getPrefixedDBkey(), $escapes)) . '.wiki';
    }

    /**
     * The title of a file that fileName() named, or null if its name isn't one.
     */
    public static function title(TitleFactory $titles, string $file): ?Title
    {
        $title = str_ends_with($file, '.wiki')
            ? $titles->newFromText(rawurldecode(basename($file, '.wiki')))
            : null;
        // A # would start a section of the page, which isn't a page of its own.
        return $title !== null && $title->canExist() && !$title->hasFragment() ? $title : null;
    }
}
