<?php

declare(strict_types=1);

namespace MwCli\Command;

use MediaWiki\Content\Content;
use MediaWiki\Content\WikitextContent;
use MediaWiki\ExternalLinks\LinkFilter;
use MediaWiki\Revision\RevisionAccessException;
use MediaWiki\Revision\RevisionRecord;
use MediaWiki\Revision\SlotRecord;
use MediaWiki\Title\Title;
use MwCli\Command;
use MwCli\Runner;
use Wikimedia\Rdbms\IDBAccessObject;

/**
 * Removes spam links.
 */
class Spam extends Command
{
    /**
     * Removes links to domains from the pages that have them.
     *
     * Each page whose text links to one of the domains goes back to its last revision without
     * such a link. If every revision has one, the page is blanked. Revisions are passed over if
     * their text is hidden or can't be read, or if their content model differs from the latest
     * revision's. Only http, https and protocol-relative links count. A page that gets the link
     * from a template, with none in its own text, is skipped with a warning. Every page is read
     * before the first change. If an edit fails, the command ends; run it again to finish the
     * rest. To delete the pages a spammer created, pass the titles from
     * `mw page list --author=<user> --field=title` to `mw page delete`.
     *
     * ## OPTIONS
     *
     * <domain>...
     * : Domains without a protocol, e.g. example.com. A domain also matches its subdomains, as
     * in the wiki's own link search.
     *
     * [--dry-run]
     * : List what would change, but change nothing.
     *
     * [--yes]
     * : Don't ask for confirmation.
     *
     * ## EXAMPLES
     *
     *     mw spam cleanup spam.example.com --dry-run
     *     mw spam cleanup '*.example.com' example.net --yes
     *
     * @param string[] $args
     * @param array<string,string|bool> $assocArgs
     */
    public function cleanup(array $args, array $assocArgs): void
    {
        $domains = array_values(array_unique($args));
        $prefixes = array_merge(...array_map(self::prefixes(...), $domains));
        $cleanups = [];
        foreach ($this->pages($domains) as $title) {
            $cleanup = $this->cleanupOf($title, $prefixes);
            $cleanup && $cleanups[] = $cleanup;
        }
        $count = self::plural(count($cleanups), 'page');
        if (!empty($assocArgs['dry-run'])) {
            foreach ($cleanups as [$title, , , $good]) {
                Runner::line(self::describe($title, $good, true));
            }
            Runner::success("$count to be cleaned up.");
            return;
        }
        if (!$cleanups) {
            Runner::success('Cleaned up 0 pages.');
            return;
        }
        Runner::confirm("Clean up $count?", $assocArgs);
        $performer = $this->performer();
        $links = 'removing links to ' . implode(', ', $domains);
        foreach ($cleanups as [$title, $latest, $content, $good]) {
            $summary = $good ? "Revert to revision $good, $links" : "Blank page, $links";
            $flags = EDIT_UPDATE;
            $revision = $this->saveContent($title, $content, $performer, $summary, $flags, $latest);
            $done = self::describe($title, $good, false);
            Runner::progress("$done (revision {$revision?->getId()}).");
        }
        Runner::success("Cleaned up $count.");
    }

    /**
     * What a cleanup does, for its message: "Reverted page 'X' to revision N", "Blanked page 'X'"
     * or, with $would, "Would revert page 'X' to revision N".
     */
    private static function describe(Title $title, ?int $good, bool $would): string
    {
        $name = $title->getPrefixedText();
        if ($good === null) {
            return ($would ? 'Would blank' : 'Blanked') . " page '$name'";
        }
        return ($would ? 'Would revert' : 'Reverted') . " page '$name' to revision $good";
    }

    /**
     * The beginnings of the indexed host and path that a link to the domain has, one pair per
     * protocol, as the links table query compares them. Fails on an invalid domain.
     *
     * @return list<array{string, string}>
     */
    private static function prefixes(string $domain): array
    {
        // LinkFilter would take a protocol for part of the host, and drop a user name before @
        // and with it a mailto: prefix, so it would match the wrong links. A port is fine.
        $like = preg_match('~^[a-z][a-z0-9+.-]*:(?!\d)|^//|@~i', $domain) ? [] : array_filter([
            LinkFilter::makeLikeArray($domain, 'http://'),
            LinkFilter::makeLikeArray($domain, 'https://'),
        ]);
        $like || Runner::error("Invalid domain '$domain'. Give a host name, e.g. example.com.");
        $prefix = static fn (array $parts): string => implode(
            '',
            array_filter(LinkFilter::keepOneWildcard($parts), 'is_string')
        );
        return array_map(
            static fn (array $pair): array => [$prefix($pair[0]), $prefix($pair[1])],
            array_values($like)
        );
    }

    /**
     * The pages that link to one of the domains, by the links table, sorted by title.
     *
     * @param list<string> $domains
     * @return list<Title>
     */
    private function pages(array $domains): array
    {
        // The links tables have a database domain of their own from MediaWiki 1.44 on.
        $virtual = 'MediaWiki\Deferred\LinksUpdate\LinksTable::VIRTUAL_DOMAIN';
        $db = $this->services()->getConnectionProvider()
            ->getReplicaDatabase(defined($virtual) ? constant($virtual) : false);
        $ids = [];
        foreach ($domains as $domain) {
            // Checked by prefixes().
            $where = (array) LinkFilter::getQueryConditions($domain, ['db' => $db]);
            $ids += array_flip($db->newSelectQueryBuilder()
                ->select('el_from')
                ->distinct()
                ->from('externallinks')
                ->where($where)
                ->caller(__METHOD__)
                ->fetchFieldValues());
        }
        $titles = $this->services()->getTitleFactory();
        $pages = [];
        foreach (array_keys($ids) as $id) {
            $title = $titles->newFromID((int) $id, IDBAccessObject::READ_LATEST);
            $title && $pages[] = $title;
        }
        // strcmp(), as in the database: <=> would compare numeric titles as numbers.
        usort($pages, static fn (Title $left, Title $right): int => $left->getNamespace()
            <=> $right->getNamespace() ?: strcmp($left->getDBkey(), $right->getDBkey()));
        return $pages;
    }

    /**
     * A page's cleanup: its title, the revision it was read at, its new content and the revision
     * it goes back to (null to blank it), or null with a warning if it can't be cleaned up.
     *
     * @param list<array{string, string}> $prefixes
     * @return array{Title, int, Content, ?int}|null
     */
    private function cleanupOf(Title $title, array $prefixes): ?array
    {
        $name = $title->getPrefixedText();
        $lookup = $this->services()->getRevisionLookup();
        $latest = $lookup->getRevisionByTitle($title, 0, IDBAccessObject::READ_LATEST);
        $content = $latest ? $this->content($latest) : null;
        if ($latest === null || $content === null) {
            Runner::warning("Skipped page '$name': its text can't be read.");
            return null;
        }
        if ($this->clean($latest, $prefixes)) {
            Runner::warning("Skipped page '$name': its link comes from a template, not its text.");
            return null;
        }
        // A revision of another content model is passed over: the page may not take it any more.
        $good = $latest;
        do {
            $good = $lookup->getPreviousRevision($good);
            $clean = $good ? $this->clean($good, $prefixes) : null;
            $clean = $clean?->getModel() === $content->getModel() ? $clean : null;
        } while ($good && !$clean);
        $new = $clean ?? $content->getContentHandler()->makeEmptyContent();
        return [$title, (int) $latest->getId(), $new, $good?->getId()];
    }

    /**
     * A revision's content if its text has no link to the domains, or null if it has one or its
     * text is hidden or can't be read. The parser finds the links, as for the links table, in
     * wikitext whose template and parser function calls are taken apart into plain text: a link
     * passed to a template counts, one the template or function adds from elsewhere doesn't.
     * Links that extension tags such as <rss> fetch still count.
     *
     * @param list<array{string, string}> $prefixes
     */
    private function clean(RevisionRecord $revision, array $prefixes): ?Content
    {
        $content = $revision->isDeleted(RevisionRecord::DELETED_TEXT)
            ? null : $this->content($revision);
        if ($content === null) {
            return null;
        }
        $parsed = $content instanceof WikitextContent
            ? new WikitextContent(self::takeApartCalls($content->getText()))
            : $content;
        $output = $this->services()->getContentRenderer()->getParserOutput(
            $parsed,
            $revision->getPage(),
            null,
            null,
            ['generate-html' => false]
        );
        foreach (array_keys($output->getExternalLinks()) as $url) {
            foreach (LinkFilter::makeIndexes((string) $url) as [$host, $path]) {
                foreach ($prefixes as [$hostPrefix, $pathPrefix]) {
                    if (str_starts_with($host, $hostPrefix) && str_starts_with($path, $pathPrefix)) {
                        return null;
                    }
                }
            }
        }
        return $content;
    }

    /**
     * Wikitext with each {{…}} call, innermost first, turned into its name and arguments as plain
     * text. A | inside [[…]] stays, so file links keep their options. A protocol-relative URL
     * gets http:, as the parser links one in plain text only with a protocol.
     */
    private static function takeApartCalls(string $text): string
    {
        do {
            $text = (string) preg_replace_callback(
                // A single { or } may be part of an argument.
                '/\{\{((?:[^{}]|\{(?!\{)|\}(?!\}))*+)\}\}/',
                static fn (array $call): string => ' ' . preg_replace(
                    ['/\[\[[^\[\]]*\]\](*SKIP)(*F)|\|/', '~(?<![\w:/])//~'],
                    [' ', 'http://'],
                    $call[1]
                ) . ' ',
                $text,
                -1,
                $count
            );
        } while ($count);
        return $text;
    }

    /**
     * A revision's main content, or null if its text can't be read or its content model isn't
     * installed.
     */
    private function content(RevisionRecord $revision): ?Content
    {
        try {
            $slot = $revision->getSlot(SlotRecord::MAIN, RevisionRecord::RAW);
            $known = $this->services()->getContentHandlerFactory()->isDefinedModel($slot->getModel());
            return $known ? $slot->getContent() : null;
        } catch (RevisionAccessException) {
            return null;
        }
    }
}
