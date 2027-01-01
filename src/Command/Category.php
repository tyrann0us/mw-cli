<?php

declare(strict_types=1);

namespace MwCli\Command;

use MediaWiki\Category\Category as MwCategory;
use MediaWiki\Content\WikitextContent;
use MediaWiki\Page\MovePage;
use MediaWiki\Title\Title;
use MwCli\CategoryLinks;
use MwCli\Command;
use MwCli\Formatter;
use MwCli\PageMoves;
use MwCli\Runner;
use stdClass;

/**
 * Lists and moves categories.
 */
class Category extends Command
{
    /**
     * Lists the categories that have members, sorted by name.
     *
     * The counts come from MediaWiki's category table, as on Special:Categories. Newer
     * MediaWiki versions update them in a job, so they can lag behind recent edits until the
     * job queue has run. A category can have members without having a page.
     *
     * ## OPTIONS
     *
     * [--prefix=<prefix>]
     * : Only categories whose name starts with this, without the namespace.
     *
     * [--limit=<n>]
     * : List at most this many categories.
     *
     * [--format=<format>]
     * : table, json, csv, yaml or count.
     *
     * [--fields=<fields>]
     * : Comma-separated fields to show: title, members, pages, subcats, files. members is the
     * sum of the other three. Default: title, pages, subcats, files.
     *
     * [--field=<field>]
     * : Prints only the value of this field.
     *
     * ## EXAMPLES
     *
     *     mw category list
     *     mw category list --prefix=Fruit --field=title
     *     mw category list --limit=10 --format=csv
     *
     * @param string[] $args
     * @param array<string,string|bool> $assocArgs
     */
    public function list(array $args, array $assocArgs): void
    {
        $db = $this->services()->getConnectionProvider()->getReplicaDatabase();
        $query = $db->newSelectQueryBuilder()
            ->select(['cat_title', 'cat_pages', 'cat_subcats', 'cat_files'])
            ->from('category')
            ->where('cat_pages > 0')
            ->orderBy('cat_title')
            ->caller(__METHOD__);
        $this->applyLimit($query, $assocArgs);
        if (isset($assocArgs['prefix'])) {
            $prefix = (string) $assocArgs['prefix'];
            $query->andWhere($this->titlePrefix($db, 'cat_title', $prefix, NS_CATEGORY));
        }

        $titles = $this->services()->getTitleFactory();
        $rows = [];
        foreach ($query->fetchResultSet() as $row) {
            /** @var stdClass $row */
            // cat_pages counts all members, like Category::getMemberCount().
            $members = (int) $row->cat_pages;
            $subcats = (int) $row->cat_subcats;
            $files = (int) $row->cat_files;
            $rows[] = [
                'title' => $titles->makeTitle(NS_CATEGORY, $row->cat_title)->getText(),
                'members' => $members,
                // The counts can drift apart, so never below 0, as in Category::getPageCount().
                'pages' => max(0, $members - $subcats - $files),
                'subcats' => $subcats,
                'files' => $files,
            ];
        }
        Formatter::items($rows, $assocArgs, ['title', 'pages', 'subcats', 'files']);
    }

    /**
     * Moves (renames) a category: its page and the category links of its members.
     *
     * The category page moves and leaves a redirect, unless a page exists at the new name already.
     * When it moves, its talk page and the talk page's subpages move along, unless --no-talk is
     * given; the category's own subpages don't, since their members would stay behind. Each member
     * whose wikitext links to the category gets a link to the new one with the same sort key, in
     * one edit per page. Members that get the category from a template and members that aren't
     * wikitext are listed and left alone. A member that stays in the category after its edit is
     * listed, too. A template that is itself a member is edited like any other, and the pages that
     * use it follow once the job queue has run; a link inside <includeonly> has to be changed by
     * hand. All members are read before the first change. If an edit fails, the command stops; run
     * it again to finish the rest.
     *
     * ## OPTIONS
     *
     * <from>
     * : Current category, e.g. Fruit or Category:Fruit.
     *
     * <to>
     * : New category.
     *
     * [--reason=<reason>]
     * : Reason for the move log and the edit summaries. Default: "Move category 'from' to 'to'".
     *
     * [--no-talk]
     * : Leave the category's talk page where it is.
     *
     * [--minor]
     * : Mark the edits of the members as minor.
     *
     * [--yes]
     * : Don't ask for confirmation.
     *
     * ## EXAMPLES
     *
     *     mw category move Fruits Fruit
     *     mw category move Category:Vegetables Category:Greens --reason='Shorter name' --yes
     *
     * @param string[] $args
     * @param array<string,string|bool> $assocArgs
     */
    public function move(array $args, array $assocArgs): void
    {
        $from = $this->category($args[0]);
        $to = $this->category($args[1]);
        [$old, $new] = [$from->getText(), $to->getText()];
        $from->equals($to) && Runner::error("'$old' and '$new' are the same category.");
        $move = $this->pageMove($from, $to);
        $pageMoves = new PageMoves($this->services(), $this->statusText(...));
        $withTalk = ($assocArgs['talk'] ?? true) !== false;
        $moves = $move ? [[$move, $from, $to], ...($withTalk ? $pageMoves->talk($from, $to) : [])] : [];
        $subpages = $pageMoves->subpages(array_slice($moves, 1), false);
        $targets = [...array_column($moves, 2), ...array_filter(array_column($subpages, 1))];
        $edits = $this->memberEdits($from, $to, $targets);
        $move || $edits || Runner::error("Nothing to move: category '$old' has no page that can"
            . ' move and no member that can be edited.');

        $pages = self::plural(count($edits), 'page');
        Runner::confirm("Move category '$old' to '$new' and edit $pages?", $assocArgs);
        $performer = $this->performer();
        $reason = (string) ($assocArgs['reason'] ?? '') ?: "Move category '$old' to '$new'";
        // The members first: the category page can be one of them.
        foreach ($edits as [$member, $text, $latest]) {
            $content = new WikitextContent($text);
            $flags = EDIT_UPDATE | self::minorFlag($assocArgs);
            $revision = $this->saveContent($member, $content, $performer, $reason, $flags, $latest);
            // Like maintenance scripts, so a long run doesn't leave replicas behind.
            $this->services()->getDBLoadBalancerFactory()->waitForReplication();
            $revision && Runner::progress(
                "Updated page '{$member->getPrefixedText()}' (revision {$revision->getId()})."
            );
        }
        if ($move) {
            $pageMoves->run($moves, $subpages, $performer, $reason, true);
            Runner::progress(
                "Moved page '{$from->getPrefixedText()}' to '{$to->getPrefixedText()}'."
            );
        }
        // After all edits, so a template edited above counts with its new text.
        $links = new CategoryLinks($this->services());
        foreach ($edits as [$member, $text]) {
            isset($links->categories($member, $text)[$from->getDBkey()])
                && Runner::warning("Page '{$member->getPrefixedText()}' stays in category"
                    . " '$old', which a template or a link that can't be changed adds.");
        }
        Runner::success("Moved category '$old' to '$new'.");
    }

    /**
     * The move of the category page, checked, or null if there is no page or the new one exists.
     */
    private function pageMove(Title $from, Title $to): ?MovePage
    {
        if (!$from->exists()) {
            return null;
        }
        $move = $this->services()->getMovePageFactory()->newMovePage($from, $to);
        $status = $move->isValidMove();
        // A redirect back to the old page, as a move leaves, doesn't count; other ones do.
        if ($status->hasMessage('articleexists') || $status->hasMessage('redirectexists')) {
            Runner::warning("Page '{$to->getPrefixedText()}' exists, so page"
                . " '{$from->getPrefixedText()}' doesn't move.");
            return null;
        }
        $this->checkStatus($status);
        return $move;
    }

    /**
     * Each member's title, new wikitext and the revision it was made from, for the members whose
     * text links to the category. The others get a warning. The titles that pages move to are left
     * out: the moves replace redirects there, and an edit would stop them.
     *
     * @param list<Title> $targets
     * @return list<array{Title, string, int}>
     */
    private function memberEdits(Title $from, Title $to, array $targets): array
    {
        $links = new CategoryLinks($this->services());
        $key = $from->getDBkey();
        $link = $to->getPrefixedText();
        $edits = [];
        foreach (MwCategory::newFromTitle($from)->getMembers() as $member) {
            if (array_filter($targets, static fn (Title $target): bool => $target->equals($member))) {
                continue;
            }
            $name = $member->getPrefixedText();
            $read = $links->read($member);
            if (is_string($read)) {
                Runner::warning("Skipped page '$name': $read.");
                continue;
            }
            [$text, $latest] = $read;
            $new = $links->replace(
                $text,
                static fn (string $linked, string $sortKey): ?string => $linked === $key
                    ? "[[$link$sortKey]]"
                    : null
            );
            if ($new === $text) {
                Runner::warning("Skipped page '$name': category '{$from->getText()}' comes from"
                    . ' a template or a link that can\'t be changed.');
                continue;
            }
            $edits[] = [$member, $new, $latest];
        }
        return $edits;
    }
}
