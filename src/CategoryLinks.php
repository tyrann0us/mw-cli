<?php

declare(strict_types=1);

namespace MwCli;

use MediaWiki\Content\WikitextContent;
use MediaWiki\MediaWikiServices;
use MediaWiki\Revision\RevisionAccessException;
use MediaWiki\Revision\RevisionRecord;
use MediaWiki\Title\Title;
use Wikimedia\Rdbms\IDBAccessObject;

/**
 * Reads a page's wikitext and changes the category links in it. Used by `mw page category` and
 * `mw category move`.
 *
 * @internal
 */
final class CategoryLinks
{
    public function __construct(private readonly MediaWikiServices $services)
    {
    }

    /**
     * The current wikitext of an existing page and the revision it comes from, for the edit
     * conflict check, or why there is none.
     *
     * @return array{string, int}|string
     */
    public function read(Title $title): array|string
    {
        $page = $this->services->getWikiPageFactory()->newFromTitle($title);
        $page->loadPageData(IDBAccessObject::READ_LATEST);
        // The model from the page table, so one that isn't installed any more ends here.
        if ($page->getContentModel() !== CONTENT_MODEL_WIKITEXT) {
            return "it isn't wikitext";
        }
        try {
            $text = (string) $page->getContent(RevisionRecord::RAW)?->serialize();
        } catch (RevisionAccessException) {
            return "its text can't be read";
        }
        return [$text, $page->getLatest()];
    }

    /**
     * Calls $replace with the DB key and the sort key part ('|key' or '') of each category link
     * in the wikitext, and puts what it returns in the link's place, unless that is null. A line
     * that held only links replaced with '' goes, too.
     *
     * Links in comments and in nowiki, pre, syntaxhighlight, source and includeonly tags are
     * skipped: they don't put the page in the category. Nor does a link that starts with a
     * colon, as in [[:Category:Fruit]], which links to the category page.
     *
     * @param callable(string, string): ?string $replace
     */
    public function replace(string $text, callable $replace): string
    {
        $titles = $this->services->getTitleFactory();
        // Comments and includeonly run to the end if they aren't closed; the other tags are only
        // tags if they are, and <nowiki/> holds nothing.
        $skip = '<!--.*?(?:-->|$)|<includeonly\b[^>\/]*>.*?(?:<\/includeonly\s*>|$)'
            . '|<(nowiki|pre|syntaxhighlight|source)\b[^>\/]*>.*?<\/\1\s*>';
        $text = preg_replace_callback(
            "/$skip|\\[\\[([^\\[\\]|]*)(\\|[^\\[\\]]*)?\\]\\]/is",
            static function (array $match) use ($titles, $replace): string {
                // Percent escapes count, as in [[Category:Red%20fruit]].
                $target = rawurldecode($match[2] ?? '');
                $link = $target === '' || str_starts_with(ltrim($target, ' _'), ':')
                    ? null
                    : $titles->newFromText($target);
                $new = $link?->getNamespace() === NS_CATEGORY
                    ? $replace($link->getDBkey(), $match[3] ?? '')
                    : null;
                // A NUL marks a removed link, so a line left empty can go below.
                return $new === null ? $match[0] : ($new === '' ? "\0" : $new);
            },
            $text
        ) ?? Runner::error('Reading the category links failed: ' . preg_last_error_msg() . '.');
        // A line left empty goes; so do spaces after a link at the start of a line, which would
        // make the line preformatted.
        $text = (string) preg_replace('/^[ \t]*\0[ \t\0]*(?:\n|$)|^\0[ \t\0]*/m', '', $text);
        return str_replace("\0", '', $text);
    }

    /**
     * The DB keys of the categories that the wikitext puts the page in, through links and
     * templates, as MediaWiki would save them.
     *
     * @return array<string,true>
     */
    public function categories(Title $title, string $text): array
    {
        $output = $this->services->getContentRenderer()->getParserOutput(
            new WikitextContent($text),
            $title,
            null,
            null,
            ['generate-html' => false]
        );
        return array_fill_keys($output->getCategoryNames(), true);
    }
}
