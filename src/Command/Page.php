<?php

declare(strict_types=1);

namespace MwCli\Command;

use Generator;
use IteratorAggregate;
use MediaWiki\Category\Category;
use MediaWiki\Content\WikitextContent;
use MediaWiki\Linker\LinksMigration;
use MediaWiki\MainConfigNames;
use MediaWiki\Page\PageSelectQueryBuilder;
use MediaWiki\Page\UndeletePage;
use MediaWiki\Revision\RevisionRecord;
use MediaWiki\Revision\SlotRecord;
use MediaWiki\Title\Title;
use MwCli\CategoryLinks;
use MwCli\Command;
use MwCli\ExitException;
use MwCli\Format;
use MwCli\Formatter;
use MwCli\LinkingPages;
use MwCli\PageMoves;
use MwCli\Runner;
use StatusValue;
use stdClass;
use Wikimedia\Rdbms\IDBAccessObject;
use Wikimedia\Rdbms\IReadableDatabase;

/**
 * Reads, edits, lists, moves, deletes and protects pages, with history, links and categories.
 */
class Page extends Command
{
    public const GROUPS = [
        'category' => 'Lists, adds and removes the categories of a page.',
        'revision' => 'Prints a revision of a page, or the diff between two.',
    ];

    /** Link types of `page links` and their tables. */
    private const LINK_TYPES = [
        'link' => 'pagelinks',
        'template' => 'templatelinks',
        'file' => 'imagelinks',
        'category' => 'categorylinks',
    ];

    /**
     * Old columns ("from", title) and namespace of link tables that LinksMigration doesn't know in
     * 1.43 and may still read in 1.44 and 1.45.
     */
    private const OLD_LINK_TABLES = [
        'imagelinks' => ['il_from', 'il_to', NS_FILE],
        'categorylinks' => ['cl_from', 'cl_to', NS_CATEGORY],
    ];

    // Rows per query of `page list`.
    private const LIST_BATCH = 500;
    private const SEARCH_LIMIT = 10000;

    /**
     * Prints the wikitext of a page.
     *
     * ## OPTIONS
     *
     * <title>
     * : Page title.
     *
     * ## EXAMPLES
     *
     *     mw page get Main_Page
     *     mw page get 'Help:Contents' > contents.wiki
     *
     * @param string[] $args
     * @param array<string,string|bool> $assocArgs
     */
    public function get(array $args, array $assocArgs): void
    {
        $title = $this->title($args[0]);
        $revision = $this->services()->getRevisionLookup()->getRevisionByTitle($title);
        Runner::line($this->revisionText($revision ?? $this->missing($title)));
    }

    /**
     * Lists the revisions of a page, newest first.
     *
     * Parts of a revision that were hidden with revision deletion or suppression are left empty.
     *
     * ## OPTIONS
     *
     * <title>
     * : Page title.
     *
     * [--limit=<n>]
     * : How many revisions to list. Default: 50, or all for --format=count.
     *
     * [--format=<format>]
     * : table, json, csv, yaml, ids or count.
     *
     * [--fields=<fields>]
     * : Comma-separated fields to show: id, timestamp, user, size, minor, comment, parent.
     * Default: id, timestamp, user, size, comment.
     *
     * [--field=<field>]
     * : Prints only the value of this field.
     *
     * ## EXAMPLES
     *
     *     mw page history Main_Page --limit=10
     *     mw page history Sandbox --fields=id,timestamp,user,minor --format=json
     *
     * @param string[] $args
     * @param array<string,string|bool> $assocArgs
     */
    public function history(array $args, array $assocArgs): void
    {
        $title = $this->existing($args)[0];
        $dbr = $this->services()->getConnectionProvider()->getReplicaDatabase();
        $query = $this->services()->getRevisionStore()->newSelectQueryBuilder($dbr)
            ->joinComment()
            ->where(['rev_page' => $title->getArticleID()])
            ->orderBy(['rev_timestamp', 'rev_id'], 'DESC')
            ->caller(__METHOD__);
        $count = $this->limitLatest($query, $assocArgs);
        $rows = [];
        foreach ($query->fetchResultSet() as $row) {
            /** @var stdClass $row */
            $hidden = (int) $row->rev_deleted;
            $rows[] = [
                'id' => (int) $row->rev_id,
                'timestamp' => self::timestamp($row->rev_timestamp),
                'user' => $hidden & RevisionRecord::DELETED_USER ? null : $row->rev_user_text,
                'size' => (int) $row->rev_len,
                'minor' => (bool) $row->rev_minor_edit,
                'comment' => $hidden & RevisionRecord::DELETED_COMMENT
                    ? null
                    : $row->rev_comment_text,
                'parent' => (int) $row->rev_parent_id ?: null,
            ];
        }
        $fields = ['id', 'timestamp', 'user', 'size', 'comment'];
        Formatter::items($rows, $assocArgs, $fields, $count, ids: 'id');
    }

    /**
     * Creates a page with text read from a file or stdin.
     *
     * ## OPTIONS
     *
     * <title>
     * : Page title.
     *
     * [<file>]
     * : File with the text. Reads stdin if left out or -.
     *
     * [--summary=<summary>]
     * : Edit summary. If left out, MediaWiki fills one in.
     *
     * [--porcelain]
     * : Print only the page ID, for scripts.
     *
     * ## EXAMPLES
     *
     *     mw page create Sandbox sandbox.wiki --summary='New sandbox'
     *     echo 'Hello' | mw --user=Admin page create Sandbox
     *
     * @param string[] $args
     * @param array<string,string|bool> $assocArgs
     */
    public function create(array $args, array $assocArgs): void
    {
        $title = $this->title($args[0]);
        $page = $this->services()->getWikiPageFactory()->newFromTitle($title);
        $name = $title->getPrefixedText();
        if ($page->exists()) {
            Runner::error("Page '$name' already exists.");
        }
        $content = $this->newContent($page->getContentModel(), $args[1] ?? '-');
        // After all checks: the performer can be a system user that gets created.
        $performer = $this->performer();
        $summary = (string) ($assocArgs['summary'] ?? '');
        /** @var RevisionRecord $revision A new page always gets a revision. */
        $revision = $this->saveContent($page, $content, $performer, $summary, EDIT_NEW);
        if (!empty($assocArgs['porcelain'])) {
            Runner::line((string) $revision->getPageId());
            return;
        }
        Runner::success("Created page '$name' (revision {$revision->getId()}).");
    }

    /**
     * Replaces the text of a page, read from a file or stdin.
     *
     * ## OPTIONS
     *
     * <title>
     * : Page title.
     *
     * [<file>]
     * : File with the new text. Reads stdin if left out or -.
     *
     * [--summary=<summary>]
     * : Edit summary. If left out, MediaWiki fills one in for blanked or replaced pages.
     *
     * [--minor]
     * : Mark the edit as minor.
     *
     * ## EXAMPLES
     *
     *     mw page update Sandbox sandbox.wiki --summary='Reset sandbox'
     *     echo 'Hello' | mw --user=Admin page update Sandbox --minor
     *
     * @param string[] $args
     * @param array<string,string|bool> $assocArgs
     */
    public function update(array $args, array $assocArgs): void
    {
        $title = $this->title($args[0]);
        $page = $this->services()->getWikiPageFactory()->newFromTitle($title);
        if (!$page->exists()) {
            $this->missing($title);
        }
        $content = $this->newContent($page->getContentModel(), $args[1] ?? '-');
        // After all checks: the performer can be a system user that gets created.
        $performer = $this->performer();
        $name = $title->getPrefixedText();
        $summary = (string) ($assocArgs['summary'] ?? '');
        $flags = EDIT_UPDATE | self::minorFlag($assocArgs);
        $revision = $this->saveContent($page, $content, $performer, $summary, $flags);
        if ($revision === null) {
            Runner::warning("No change: page '$name' already has this text.");
            return;
        }
        Runner::success("Updated page '$name' (revision {$revision->getId()}).");
    }

    /**
     * Restores deleted pages with all their deleted revisions.
     *
     * A page that was recreated since gets the old revisions back in its history. Revisions hidden
     * with revision deletion stay hidden, but MediaWiki refuses to restore a page whose new current
     * revision would have hidden text, as on Special:Undelete. File pages get their deleted file
     * versions back, too. Old file versions deleted on their own aren't found. Their deleted talk
     * pages stay deleted, as on Special:Undelete by default, unless --talk is given.
     *
     * ## OPTIONS
     *
     * <title>...
     * : Page titles.
     *
     * [--talk]
     * : Restore their talk pages, too, if they have deleted revisions.
     *
     * [--reason=<reason>]
     * : Reason for the deletion log.
     *
     * [--yes]
     * : Don't ask for confirmation.
     *
     * ## EXAMPLES
     *
     *     mw page undelete Sandbox --reason='Deleted by mistake' --yes
     *
     * @param string[] $args
     * @param array<string,string|bool> $assocArgs
     */
    public function undelete(array $args, array $assocArgs): void
    {
        $archive = $this->services()->getArchivedRevisionLookup();
        $titles = $this->titlesWhere(
            $args,
            static fn (Title $title): bool => $archive->hasArchivedRevisions($title),
            'has no deleted revisions',
            'have no deleted revisions'
        );
        empty($assocArgs['talk']) || $titles = $this->withTalkPages(
            $titles,
            static fn (Title $talk): bool => $archive->hasArchivedRevisions($talk)
        );
        $question = count($titles) === 1
            ? "Restore page '{$titles[0]->getPrefixedText()}'?"
            : 'Restore ' . count($titles) . ' pages?';
        // MediaWiki throws instead of returning a status when the wiki is read-only.
        $this->failIfReadOnly();
        $performer = $this->performer();
        Runner::confirm($question, $assocArgs);
        $factory = $this->services()->getUndeletePageFactory();
        foreach ($titles as $title) {
            $undelete = $factory->newUndeletePage($title->toPageIdentity(), $performer);
            $status = $undelete->undeleteUnsafe((string) ($assocArgs['reason'] ?? ''));
            $name = $title->getPrefixedText();
            $this->checkStatus($status, "Can't restore page '$name'");
            if (!$status->isGood()) {
                // Rare (a hook, or a file version that can't be restored), so not tested.
                Runner::warning($this->statusText($status)); // @codeCoverageIgnore
            }
            // No value if a hook stopped the restore with a warning.
            $count = (int) ($status->getValue()[UndeletePage::REVISIONS_RESTORED] ?? 0);
            if ($count === 0) {
                // Only after such a warning, so not tested either.
                Runner::error("Page '$name' wasn't restored."); // @codeCoverageIgnore
            }
            Runner::success("Restored page '$name' (" . self::plural($count, 'revision') . ').');
        }
    }

    /**
     * Lists pages.
     *
     * Pages are sorted by namespace, then title, unless --orderby says otherwise. Subcategories and
     * files in a category are pages in the Category (14) and File (6) namespaces, so --namespace
     * picks them out.
     *
     * ## OPTIONS
     *
     * [--namespace=<namespace>]
     * : Namespace number or name. All namespaces if left out.
     *
     * [--prefix=<prefix>]
     * : Only titles that start with this, without the namespace.
     *
     * [--category=<category>]
     * : Only pages in this category, e.g. Fruit or Category:Fruit. The prefix can be in the
     * wiki's language.
     *
     * [--search=<query>]
     * : Only pages that the wiki's search engine finds for this query, by text or title. They are
     * sorted by --orderby, not by relevance. Only the first 10,000 matches count, and the search
     * index can lag behind recent edits.
     *
     * [--author=<username>]
     * : Only pages this user created, that is, whose earliest revision is theirs: a name, an ID
     * if no user has that name, or an IP address. Pages whose first revision hides the user don't
     * count.
     *
     * [--redirect]
     * : Only redirects. --no-redirect lists only pages that aren't redirects.
     *
     * [--min-size=<bytes>]
     * : Only pages at least this long.
     *
     * [--max-size=<bytes>]
     * : Only pages at most this long.
     *
     * [--orderby=<field>]
     * : Sort by title (namespace, then title), id, size or touched. Default: title.
     *
     * [--order=<order>]
     * : asc or desc. Default: asc.
     *
     * [--limit=<n>]
     * : List at most this many pages.
     *
     * [--format=<format>]
     * : table, json, csv, yaml, ids or count.
     *
     * [--fields=<fields>]
     * : Comma-separated fields to show: id, title, namespace, redirect, size (in bytes), touched
     * (last change, including cache updates), latest (revision ID) and model (content model).
     * Default: id, title.
     *
     * [--field=<field>]
     * : Prints only the value of this field.
     *
     * ## EXAMPLES
     *
     *     mw page list --namespace=Help
     *     mw page list --prefix=Sandbox/ --format=ids
     *     mw page list --category=Fruit --namespace=Category --field=title
     *     mw page list --author=Spammer --namespace=0 --field=title
     *     mw page list --search='opening hours' --namespace=Help --field=title
     *     mw page list --no-redirect --orderby=size --order=desc --limit=10 --fields=title,size
     *
     * @param string[] $args
     * @param array<string,string|bool> $assocArgs
     */
    public function list(array $args, array $assocArgs): void
    {
        $db = $this->services()->getConnectionProvider()->getReplicaDatabase();
        $store = $this->services()->getPageStore();
        // Only fetchPageRecords() selects the columns itself.
        $query = $store->newSelectQueryBuilder($db)->caller(__METHOD__);
        $limit = $this->limit($assocArgs);
        [$columns, $direction] = self::pageOrder($assocArgs);
        $this->filterPages($query, $db, $assocArgs);
        // Counted in the database. With --field or --fields, Formatter checks the field names.
        $fields = isset($assocArgs['field']) || isset($assocArgs['fields']);
        if (Format::fromOption($assocArgs) === Format::Count && !$fields) {
            $this->applyLimit($query, $assocArgs);
            Runner::line((string) $query->fetchRowCount());
            return;
        }
        $query->select($store->getSelectFields())->orderBy($columns, $direction);
        $rows = $this->pageRows($db, $query, $columns, $direction, $limit);
        Formatter::items($rows, $assocArgs, ['id', 'title'], ids: 'id');
    }

    /**
     * Yields the rows of `page list`, in batches that each continue after the last row of the
     * one before. Every order ends in a unique column, so no row repeats or goes missing, as
     * long as no page changes its sort columns while the list runs.
     *
     * @param string[] $columns
     * @return Generator<int,array<string,mixed>>
     */
    private function pageRows(
        IReadableDatabase $db,
        PageSelectQueryBuilder $query,
        array $columns,
        string $direction,
        ?int $limit
    ): Generator {

        $titles = $this->services()->getTitleFactory();
        $after = null;
        $count = 0;
        do {
            $batch = clone $query;
            if ($after) {
                $batch->andWhere($db->buildComparison($direction === 'ASC' ? '>' : '<', $after));
            }
            $size = $limit === null ? self::LIST_BATCH : min(self::LIST_BATCH, $limit - $count);
            $result = $batch->limit($size)->fetchResultSet();
            foreach ($result as $row) {
                /** @var stdClass $row */
                $title = $titles->makeTitle((int) $row->page_namespace, $row->page_title);
                yield [
                    'id' => (int) $row->page_id,
                    'title' => $title->getPrefixedText(),
                    'namespace' => (int) $row->page_namespace,
                    'redirect' => (bool) $row->page_is_redirect,
                    'size' => (int) $row->page_len,
                    'touched' => self::timestamp($row->page_touched),
                    'latest' => (int) $row->page_latest,
                    // Pages from before content models were stored use their title's default.
                    'model' => $row->page_content_model ?? $title->getContentModel(),
                ];
                $after = array_combine(
                    $columns,
                    array_map(static fn (string $column): mixed => $row->$column, $columns)
                );
                $count++;
            }
        } while ($result->numRows() === $size && ($limit === null || $count < $limit));
    }

    /**
     * Adds the conditions of `page list`.
     *
     * @param array<string,string|bool> $assocArgs
     */
    private function filterPages(
        PageSelectQueryBuilder $query,
        IReadableDatabase $db,
        array $assocArgs
    ): void {

        $namespace = isset($assocArgs['namespace'])
            ? $this->namespace((string) $assocArgs['namespace'])
            : null;
        if ($namespace !== null) {
            $query->whereNamespace($namespace);
        }
        if (isset($assocArgs['prefix'])) {
            $prefix = (string) $assocArgs['prefix'];
            $query->where($this->titlePrefix($db, 'page_title', $prefix, $namespace ?? NS_MAIN));
        }
        if (isset($assocArgs['category'])) {
            // No page has ID 0, and an empty list would be invalid SQL.
            $query->where(['page_id' => $this->memberIds((string) $assocArgs['category']) ?: [0]]);
        }
        if (isset($assocArgs['search'])) {
            $ids = $this->searchIds((string) $assocArgs['search'], $namespace);
            $query->where(['page_id' => $ids ?: [0]]);
        }
        if (isset($assocArgs['author'])) {
            $query->where($this->createdBy($db, (string) $assocArgs['author']));
        }
        if (isset($assocArgs['redirect'])) {
            $query->where(['page_is_redirect' => $assocArgs['redirect'] ? 1 : 0]);
        }
        // Strings, as PHPStan misreads the operators expr() accepts; bytes() returns an int.
        if (isset($assocArgs['min-size'])) {
            $query->where('page_len >= ' . self::bytes($assocArgs, 'min-size'));
        }
        if (isset($assocArgs['max-size'])) {
            $query->where('page_len <= ' . self::bytes($assocArgs, 'max-size'));
        }
    }

    /**
     * The IDs of a category's members. getMembers() hides the categorylinks schema change after
     * 1.43. It only collects the IDs, so the page query still sorts, filters and limits.
     *
     * @return int[]
     */
    private function memberIds(string $category): array
    {
        $ids = [];
        foreach (Category::newFromTitle($this->category($category))->getMembers() as $member) {
            $ids[] = $member->getArticleID();
        }
        return $ids;
    }

    /**
     * The IDs of the pages that the search engine finds by text or by title. Results for pages
     * that no longer exist have ID 0, which matches no page.
     *
     * One request per search, not batches: offsets over results ranked by relevance can skip
     * or repeat pages that rank the same, and CirrusSearch refuses offsets past 10,000 anyway.
     *
     * @return list<int>
     */
    private function searchIds(string $query, ?int $namespace): array
    {
        $query = trim($query);
        $query === '' && Runner::error('--search needs a query.');
        $engine = $this->services()->getSearchEngineFactory()->create();
        // The engine searches only the namespaces that users search by default otherwise, and
        // the main namespace in place of one it can't search.
        $searchable = $this->services()->getSearchEngineConfig()->searchableNamespaces();
        $namespace === null || isset($searchable[$namespace])
            || Runner::error("The search engine can't search namespace $namespace.");
        $engine->setNamespaces($namespace === null ? array_keys($searchable) : [$namespace]);
        $engine->setLimitOffset(self::SEARCH_LIMIT);
        $ids = [];
        $searched = false;
        $more = false;
        foreach ([$engine->searchText(...), $engine->searchTitle(...)] as $search) {
            $result = $this->searchResult($search($query));
            $searched = $searched || $result !== null;
            $ids += array_fill_keys($result[0] ?? [], true);
            $more = $more || ($result[1] ?? false);
        }
        // Otherwise no page would look the same as no search.
        $searched || Runner::error("This wiki's search engine can't search for '$query'.");
        $more && Runner::warning('Only the first 10,000 matches are listed.');
        return array_keys($ids);
    }

    /**
     * The page IDs of search results and whether more follow, or null if the engine didn't
     * search.
     *
     * @return array{list<int>, bool}|null
     */
    private function searchResult(mixed $result): ?array
    {
        // CirrusSearch wraps its results in a status, as it can fail.
        $failed = $result instanceof StatusValue && !$result->isOK();
        $failed && Runner::error($this->statusText($result));
        $result = $result instanceof StatusValue ? $result->getValue() : $result;
        // A result set, whose interface has another name from MediaWiki 1.44 on, or null if the
        // engine doesn't search this way, as CirrusSearch doesn't by title.
        if (!$result instanceof IteratorAggregate) {
            return null;
        }
        $ids = [];
        foreach ($result as $match) {
            // No title if it no longer parses, e.g. after its namespace was removed.
            $ids[] = $match->getTitle()?->getArticleID() ?? 0;
        }
        // A full set counts too: CirrusSearch can't return the extra result that would tell.
        $more = count($ids) >= self::SEARCH_LIMIT
            || (method_exists($result, 'hasMoreResults') && $result->hasMoreResults());
        return [$ids, $more];
    }

    /**
     * @param array<string,string|bool> $assocArgs
     */
    private static function bytes(array $assocArgs, string $option): int
    {
        $bytes = (string) $assocArgs[$option];
        if (!ctype_digit($bytes)) {
            Runner::error("--$option must be a number of bytes.");
        }
        return (int) $bytes;
    }

    /**
     * The ORDER BY of `page list`: columns and direction.
     *
     * @param array<string,string|bool> $assocArgs
     * @return array{string[], string}
     */
    private static function pageOrder(array $assocArgs): array
    {
        $columns = [
            'title' => ['page_namespace', 'page_title'],
            'id' => ['page_id'],
            // The ID breaks ties, so the order is the same on every run.
            'size' => ['page_len', 'page_id'],
            'touched' => ['page_touched', 'page_id'],
        ];
        $orderBy = (string) ($assocArgs['orderby'] ?? 'title');
        $order = (string) ($assocArgs['order'] ?? 'asc');
        self::known([$orderBy], array_keys($columns), 'orderby');
        self::known([$order], ['asc', 'desc'], 'order');
        return [$columns[$orderBy], strtoupper($order)];
    }

    /**
     * Adds a page to categories.
     *
     * Appends a [[Category:…]] link for each category to the end of the page's wikitext, in one
     * edit. A category the page is already in, through a link or a template, is skipped with a
     * warning. Links added to a template also put the pages that use it into the categories,
     * unless you move them into a <noinclude> tag.
     *
     * ## OPTIONS
     *
     * <title>
     * : Page title.
     *
     * <category>...
     * : Categories, e.g. Fruit or Category:Fruit.
     *
     * [--summary=<summary>]
     * : Edit summary.
     *
     * [--minor]
     * : Mark the edit as minor.
     *
     * ## EXAMPLES
     *
     *     mw page category add Apple Fruit 'Red things'
     *     mw page category add Apple Category:Fruit --summary='Sort fruit'
     *
     * @param string[] $args
     * @param array<string,string|bool> $assocArgs
     */
    public function categoryAdd(array $args, array $assocArgs): void
    {
        [$title, $text, $latest] = $this->wikitextPage(array_shift($args));
        $name = $title->getPrefixedText();
        $before = (new CategoryLinks($this->services()))->categories($title, $text);
        $added = [];
        foreach ($this->categories($args) as $key => $category) {
            if (isset($before[$key])) {
                Runner::warning("Page '$name' is already in category '{$category->getText()}'.");
                continue;
            }
            $added[$key] = $category;
            $text = rtrim($text) . "\n[[{$category->getPrefixedText()}]]";
        }
        $after = $added ? (new CategoryLinks($this->services()))->categories($title, $text) : [];
        foreach (array_diff_key($added, $after) as $category) {
            Runner::error("A link to category '{$category->getText()}' at the end of page '$name'"
                . " would have no effect: the text ends in a comment or <includeonly> tag.");
        }
        $this->saveCategories($title, $text, $latest, $added, $assocArgs, 'Added');
    }

    /**
     * Lists the categories of a page.
     *
     * Categories are sorted by name. Hidden categories are included.
     *
     * ## OPTIONS
     *
     * <title>
     * : Page title.
     *
     * [--limit=<n>]
     * : List at most this many categories.
     *
     * [--format=<format>]
     * : table, json, csv, yaml or count.
     *
     * [--fields=<fields>]
     * : Comma-separated fields to show: title (the category's title, as in `mw category list`).
     *
     * [--field=<field>]
     * : Prints only the value of this field.
     *
     * ## EXAMPLES
     *
     *     mw page category list Main_Page
     *     mw page category list Apple --field=title
     *
     * @param string[] $args
     * @param array<string,string|bool> $assocArgs
     */
    public function categoryList(array $args, array $assocArgs): void
    {
        $limit = $this->limit($assocArgs);
        $title = $this->title($args[0]);
        if (!$title->exists()) {
            $this->missing($title);
        }
        $categories = [];
        foreach ($this->services()->getWikiPageFactory()->newFromTitle($title)->getCategories() as $category) {
            $categories[] = $category->getText();
        }
        sort($categories);
        $rows = [];
        // getCategories() takes no limit, and a page has few categories.
        foreach (array_slice($categories, 0, $limit) as $category) {
            $rows[] = ['title' => $category];
        }
        Formatter::items($rows, $assocArgs, ['title']);
    }

    /**
     * Removes a page from categories.
     *
     * Removes the [[Category:…]] links to each category from the page's wikitext, in one edit,
     * whatever their spelling or sort key. A line that held only such links is removed as well.
     * Links in comments and in nowiki, pre and includeonly tags are left alone. If a template
     * adds the category, or the page isn't in it, the command warns and leaves it.
     *
     * ## OPTIONS
     *
     * <title>
     * : Page title.
     *
     * <category>...
     * : Categories, e.g. Fruit or Category:Fruit.
     *
     * [--summary=<summary>]
     * : Edit summary.
     *
     * [--minor]
     * : Mark the edit as minor.
     *
     * ## EXAMPLES
     *
     *     mw page category remove Apple Vegetables
     *     mw page category remove Apple Category:Stubs --summary='Not a stub'
     *
     * @param string[] $args
     * @param array<string,string|bool> $assocArgs
     */
    public function categoryRemove(array $args, array $assocArgs): void
    {
        [$title, $text, $latest] = $this->wikitextPage(array_shift($args));
        $name = $title->getPrefixedText();
        $targets = $this->categories($args);
        $before = (new CategoryLinks($this->services()))->categories($title, $text);
        $removed = [];
        $text = (new CategoryLinks($this->services()))->replace(
            $text,
            // Only categories MediaWiki counts, so not a redirect's target or a link in an
            // extension tag.
            static function (string $key) use ($targets, $before, &$removed): ?string {
                $remove = isset($targets[$key], $before[$key]);
                $remove && $removed[$key] = $targets[$key];
                return $remove ? '' : null;
            }
        );
        // The page can stay in a category through a template or a link this can't read.
        $after = $removed ? (new CategoryLinks($this->services()))->categories($title, $text) : $before;
        foreach ($targets as $key => $category) {
            $label = $category->getText();
            isset($after[$key]) && Runner::warning("Page '$name' stays in category '$label',"
                . ' which a template or a link that wasn\'t removed adds.');
            isset($before[$key])
                || Runner::warning("Page '$name' isn't in category '$label'.");
        }
        // In the order given, not the order in the text.
        $removed = array_intersect_key($targets, $removed);
        $this->saveCategories($title, $text, $latest, $removed, $assocArgs, 'Removed');
    }

    /**
     * Lists the pages a page links to or transcludes, and its files and categories.
     *
     * Reads MediaWiki's link tables. After a template changes, they can lag behind until the job
     * queue has run.
     *
     * ## OPTIONS
     *
     * <title>
     * : Page title.
     *
     * [--type=<type>]
     * : Only list links of this type: link, template (a transcluded page), file (a file the page
     * uses) or category.
     *
     * [--limit=<n>]
     * : List at most this many links.
     *
     * [--format=<format>]
     * : table, json, csv, yaml or count.
     *
     * [--fields=<fields>]
     * : Comma-separated fields to show: type, title, namespace. Default: type, title.
     *
     * [--field=<field>]
     * : Prints only the value of this field.
     *
     * ## EXAMPLES
     *
     *     mw page links Main_Page
     *     mw page links Main_Page --type=template --field=title
     *
     * @param string[] $args
     * @param array<string,string|bool> $assocArgs
     */
    public function links(array $args, array $assocArgs): void
    {
        $limit = $this->limit($assocArgs);
        $types = self::LINK_TYPES;
        if (isset($assocArgs['type'])) {
            $type = (string) $assocArgs['type'];
            self::known([$type], array_keys($types), 'type');
            $types = [$type => $types[$type]];
        }
        $title = $this->existing($args)[0];

        $db = $this->linksDatabase();
        $formatter = $this->services()->getTitleFormatter();
        $rows = [];
        foreach ($types as $type => $table) {
            $remaining = $limit === null ? null : $limit - count($rows);
            if ($remaining === 0) {
                break;
            }
            [$from, $info, $nsField, $titleField] = $this->linkQuery($table);
            $query = $db->newSelectQueryBuilder()->queryInfo($info)
                ->where([$from => $title->getId()])
                ->orderBy([$nsField, $titleField])
                ->caller(__METHOD__);
            if ($remaining !== null) {
                $query->limit($remaining);
            }
            foreach ($query->fetchResultSet() as $row) {
                /** @var stdClass $row */
                $namespace = (int) $row->$nsField;
                $rows[] = [
                    'type' => $type,
                    'title' => $formatter->formatTitle($namespace, $row->$titleField),
                    'namespace' => $namespace,
                ];
            }
        }
        Formatter::items($rows, $assocArgs, ['type', 'title']);
    }

    /**
     * The "from" column, query info, namespace and title fields to read a link table.
     *
     * @return array{string, array<string,mixed>, string, string}
     */
    private function linkQuery(string $table): array
    {
        $migration = $this->services()->getLinksMigration();
        $old = self::OLD_LINK_TABLES[$table] ?? null;
        $fields = isset(LinksMigration::$mapping[$table]) ? $migration->getTitleFields($table) : [];
        // In 1.44 and 1.45, imagelinks and categorylinks can still read their old columns, and
        // LinksMigration gives their namespace as a number instead of a field.
        if ($old === null || is_string($fields[0] ?? null)) {
            [$nsField, $titleField] = $fields;
            $from = LinksMigration::$mapping[$table]['page_id'];
            return [$from, $migration->getQueryInfo($table), $nsField, $titleField];
        }
        [$from, $column, $namespace] = $old;
        $fields = ['link_namespace' => (string) $namespace, 'link_title' => $column];
        $info = ['tables' => [$table], 'fields' => $fields, 'joins' => []];
        return [$from, $info, 'link_namespace', 'link_title'];
    }

    /**
     * Lists pages that link to a page.
     *
     * ## OPTIONS
     *
     * <title>
     * : The page that is linked to.
     *
     * [--namespace=<ns>]
     * : Only list pages in this namespace: a number (0 for main) or a name.
     *
     * [--limit=<n>]
     * : List at most this many pages.
     *
     * [--format=<format>]
     * : table, json, csv, yaml, ids or count.
     *
     * [--fields=<fields>]
     * : Comma-separated fields to show: id, title, namespace. Default: id, title.
     *
     * [--field=<field>]
     * : Prints only the value of this field.
     *
     * ## EXAMPLES
     *
     *     mw page backlinks Main_Page
     *     mw page backlinks "Help:Contents" --namespace=Help --field=title
     *
     * @param string[] $args
     * @param array<string,string|bool> $assocArgs
     */
    public function backlinks(array $args, array $assocArgs): void
    {
        $this->printLinkingPages('pagelinks', $args[0], $assocArgs);
    }

    /**
     * Lists pages that transclude a page, usually a template.
     *
     * ## OPTIONS
     *
     * <title>
     * : The transcluded page. Without a namespace it's a template (Infobox is Template:Infobox).
     *
     * [--namespace=<ns>]
     * : Only list pages in this namespace: a number (0 for main) or a name.
     *
     * [--limit=<n>]
     * : List at most this many pages.
     *
     * [--format=<format>]
     * : table, json, csv, yaml, ids or count.
     *
     * [--fields=<fields>]
     * : Comma-separated fields to show: id, title, namespace. Default: id, title.
     *
     * [--field=<field>]
     * : Prints only the value of this field.
     *
     * ## EXAMPLES
     *
     *     mw page transclusions Infobox
     *     mw page transclusions Template:Stub --format=count
     *
     * @param string[] $args
     * @param array<string,string|bool> $assocArgs
     */
    public function transclusions(array $args, array $assocArgs): void
    {
        $this->printLinkingPages('templatelinks', $args[0], $assocArgs);
    }

    /**
     * Lists the pages with an entry for the title in the links table.
     *
     * @param 'pagelinks'|'templatelinks' $table
     * @param array<string,string|bool> $assocArgs
     */
    private function printLinkingPages(string $table, string $title, array $assocArgs): void
    {
        $namespace = isset($assocArgs['namespace'])
            ? $this->namespace((string) $assocArgs['namespace']) : null;
        $pages = new LinkingPages($this->services(), $this->linksDatabase());
        $rows = $pages->find($table, $title, $namespace, $this->limit($assocArgs));
        Formatter::items($rows, $assocArgs, ['id', 'title'], ids: 'id');
    }

    /**
     * Prints the wikitext of a revision.
     *
     * ## OPTIONS
     *
     * <id>
     * : Revision ID, as in `mw page history`.
     *
     * ## EXAMPLES
     *
     *     mw page revision get 42
     *     mw page revision get 42 > old.wiki
     *
     * @param string[] $args
     * @param array<string,string|bool> $assocArgs
     */
    public function revisionGet(array $args, array $assocArgs): void
    {
        Runner::line($this->revisionText($this->revision($args[0])));
    }

    /**
     * Prints a unified diff between two revisions.
     *
     * ## OPTIONS
     *
     * <from>
     * : Revision ID.
     *
     * [<to>]
     * : Revision ID to compare with, of any page. Default: the current revision of the page.
     *
     * ## EXAMPLES
     *
     *     mw page revision diff 40
     *     mw page revision diff 40 42
     *
     * @param string[] $args
     * @param array<string,string|bool> $assocArgs
     */
    public function revisionDiff(array $args, array $assocArgs): void
    {
        $from = $this->revision($args[0]);
        $to = isset($args[1])
            ? $this->revision($args[1])
            // From the primary database, so a lagging replica can't hide newer revisions.
            : $this->services()->getRevisionLookup()
                ->getRevisionByTitle($from->getPage(), 0, IDBAccessObject::READ_LATEST) ?? $from;
        $old = $this->revisionText($from);
        $new = $this->revisionText($to);
        if ($old === $new) {
            Runner::success("Revisions {$from->getId()} and {$to->getId()} have the same text.");
            return;
        }
        Runner::line(self::diff($this->revisionName($from), $old, $this->revisionName($to), $new));
    }

    /**
     * The revision with this ID, or fails.
     */
    private function revision(string $id): RevisionRecord
    {
        if (!ctype_digit($id) || (int) $id < 1) {
            Runner::error("Invalid revision ID '$id'.");
        }
        return $this->services()->getRevisionLookup()->getRevisionById((int) $id)
            ?? Runner::error("Revision $id doesn't exist.");
    }

    /**
     * The main slot's text, or fails if it was hidden with revision deletion or suppression.
     */
    private function revisionText(RevisionRecord $revision): string
    {
        $content = $revision->getContent(SlotRecord::MAIN)
            ?? Runner::error("The text of revision {$revision->getId()} is hidden.");
        return $content->serialize();
    }

    /**
     * "Title (timestamp) - ID n" for a diff header.
     */
    private function revisionName(RevisionRecord $revision): string
    {
        return sprintf(
            '%s (%s) - ID %d',
            $this->services()->getTitleFormatter()->getPrefixedText($revision->getPage()),
            self::timestamp($revision->getTimestamp()),
            $revision->getId()
        );
    }

    /**
     * Deletes pages.
     *
     * Their talk pages stay, as on Special:Delete by default, unless --talk is given. On a file
     * page, the file and its old versions go, too, as when deleting it on the wiki, and
     * `mw page undelete` brings both back.
     *
     * ## OPTIONS
     *
     * <title>...
     * : Page titles.
     *
     * [--talk]
     * : Delete their talk pages, too, if they have any.
     *
     * [--reason=<reason>]
     * : Reason for the deletion log.
     *
     * [--yes]
     * : Don't ask for confirmation.
     *
     * ## EXAMPLES
     *
     *     mw page delete Sandbox 'Old page' --reason=Cleanup --yes
     *     mw page delete Draft --talk
     *
     * @param string[] $args
     * @param array<string,string|bool> $assocArgs
     */
    public function delete(array $args, array $assocArgs): void
    {
        $titles = $this->existing($args);
        empty($assocArgs['talk'])
            || $titles = $this->withTalkPages($titles, static fn (Title $talk): bool => $talk->exists());
        $repo = $this->services()->getRepoGroup()->getLocalRepo();
        $files = array_map(
            static fn (Title $title) => $title->inNamespace(NS_FILE)
                ? $repo->findFile($title, ['latest' => true]) ?: null : null,
            $titles
        );
        array_filter($files) && $this->failIfStorageReadOnly();
        $question = count($titles) === 1
            ? "Delete page '{$titles[0]->getPrefixedText()}'?"
            : 'Delete ' . count($titles) . ' pages?';
        Runner::confirm($question, $assocArgs);
        $performer = $this->performer();
        $reason = (string) ($assocArgs['reason'] ?? '');
        $factory = $this->services()->getDeletePageFactory();
        $dbw = $this->services()->getConnectionProvider()->getPrimaryDatabase();
        foreach ($titles as $i => $title) {
            $page = $title->toPageIdentity();
            $name = $title->getPrefixedText();
            $problem = "Can't delete page '$name'";
            $status = null;
            // Not in a job, which MediaWiki uses for a long history. It commits after each batch of
            // revisions, so this can't be in an atomic section.
            $files[$i] || $this->checkStatus($factory->newDeletePage($page, $performer)
                ->forceImmediate(true)->deleteUnsafe($reason), $problem);
            if ($files[$i]) {
                // MediaWiki leaves revisions above this number to a job. That job would run after the
                // file is gone, and would delete the page again if it was restored in the meantime.
                // DeletePage can't be told to take all at once in an atomic section, and it reads
                // the setting when it is created, so it is raised only for that.
                $batch = $GLOBALS['wgDeleteRevisionsBatchSize'];
                $GLOBALS['wgDeleteRevisionsBatchSize'] = 1_000_000_000;
                $deletion = $factory->newDeletePage($page, $performer);
                $GLOBALS['wgDeleteRevisionsBatchSize'] = $batch;
                // Page and file go together, or neither does, as on the wiki: a file that can't be
                // deleted brings back the page's rows. As on the wiki, the page's deferred updates
                // (link tables, site stats, search index) still run then.
                $dbw->startAtomic(__METHOD__, $dbw::ATOMIC_CANCELABLE);
                try {
                    $this->checkStatus($deletion->deleteUnsafe($reason), $problem);
                    // A version whose stored file couldn't be moved is still deleted, with a warning.
                    $status = $files[$i]->deleteFile($reason, $performer);
                    $this->checkStatus($status, $problem);
                } catch (ExitException $exception) {
                    $dbw->cancelAtomic(__METHOD__);
                    throw $exception;
                }
                $dbw->endAtomic(__METHOD__);
            }
            $status?->isGood() === false && Runner::warning($this->statusText($status));
            Runner::success("Deleted page '$name'" . ($files[$i] ? ' and its file.' : '.'));
        }
    }

    /**
     * Moves (renames) a page.
     *
     * Its talk page and the subpages of both move along, as on Special:MovePage by default,
     * unless --no-talk or --no-subpages is given. Asks for confirmation if subpages move along. A
     * talk page that can't move stops the command before anything moves; a subpage that can't move
     * gets a warning.
     *
     * ## OPTIONS
     *
     * <from>
     * : Current title.
     *
     * <to>
     * : New title.
     *
     * [--reason=<reason>]
     * : Reason for the move log.
     *
     * [--no-redirect]
     * : Don't leave a redirect at the old titles.
     *
     * [--no-talk]
     * : Leave the talk page where it is.
     *
     * [--no-subpages]
     * : Leave the subpages where they are.
     *
     * [--yes]
     * : Don't ask for confirmation before moving subpages.
     *
     * ## EXAMPLES
     *
     *     mw page move Sandbox 'Help:Sandbox' --reason='Belongs in Help' --no-redirect
     *     mw page move Draft Article --no-subpages
     *
     * @param string[] $args
     * @param array<string,string|bool> $assocArgs
     */
    public function move(array $args, array $assocArgs): void
    {
        $from = $this->title($args[0]);
        $to = $this->title($args[1]);
        $move = $this->services()->getMovePageFactory()->newMovePage($from, $to);
        $this->checkStatus($move->isValidMove());
        $pageMoves = new PageMoves($this->services(), $this->statusText(...));
        $withTalk = ($assocArgs['talk'] ?? true) !== false;
        $moves = [[$move, $from, $to], ...($withTalk ? $pageMoves->talk($from, $to) : [])];
        $withSubpages = ($assocArgs['subpages'] ?? true) !== false;
        $subpages = $withSubpages ? $pageMoves->subpages($moves, $withTalk) : [];
        $this->failIfReadOnly();
        // Without those whose new title would be too long, which stay. MediaWiki can still refuse
        // others, so "up to".
        $count = count(array_filter(array_column($subpages, 1)));
        $question = "Move page '{$from->getPrefixedText()}' to '{$to->getPrefixedText()}' with up "
            . 'to ' . self::plural($count, 'subpage') . '?';
        $count === 0 || Runner::confirm($question, $assocArgs);
        $pageMoves->run(
            $moves,
            $subpages,
            $this->performer(),
            (string) ($assocArgs['reason'] ?? ''),
            ($assocArgs['redirect'] ?? true) !== false
        );
        Runner::success("Moved page '{$from->getPrefixedText()}' to '{$to->getPrefixedText()}'.");
    }

    /**
     * Changes who may edit, move or create a page, or upload a file.
     *
     * Levels come from $wgRestrictionLevels, e.g. autoconfirmed or sysop. Use `all` to lift a
     * restriction. Restrictions you don't pass stay as they are.
     *
     * A page that doesn't exist can only be protected against creation, with --create.
     *
     * ## OPTIONS
     *
     * <title>
     * : Page title.
     *
     * [--create=<level>]
     * : Who may create the page. Only for a page that doesn't exist.
     *
     * [--edit=<level>]
     * : Who may edit.
     *
     * [--move=<level>]
     * : Who may move.
     *
     * [--upload=<level>]
     * : Who may upload a new version of the file. Only for an existing file page.
     *
     * [--expiry=<expiry>]
     * : When the new restrictions end, e.g. "1 week" or a date. Default: infinite.
     *
     * [--reason=<reason>]
     * : Reason for the protection log.
     *
     * ## EXAMPLES
     *
     *     mw page protect Main_Page --edit=sysop --move=sysop --reason='High traffic'
     *     mw page protect Sandbox --edit=autoconfirmed --expiry='2 weeks'
     *     mw page protect Sandbox --edit=all
     *     mw page protect 'Cheap pills' --create=sysop --reason='Repeatedly recreated'
     *     mw page protect File:Logo.png --upload=sysop
     *
     * @param string[] $args
     * @param array<string,string|bool> $assocArgs
     */
    public function protect(array $args, array $assocArgs): void
    {
        $title = $this->title($args[0]);
        // It would protect the page named before the #, a different one.
        str_contains($args[0], '#') && Runner::error("Invalid title '{$args[0]}': it has a #.");
        // MediaWiki reads protections from a replica, also when it saves. Without the latest state,
        // a level set just before would be lost, or a page just deleted would still exist.
        $this->services()->getDBLoadBalancerFactory()->waitForReplication();
        $this->checkRestrictionTypes($title, $assocArgs);
        $expiry = self::expiry((string) ($assocArgs['expiry'] ?? 'infinity'));
        [$limit, $expiries] = $this->restrictions($title, $assocArgs, $expiry);
        $cascade = $this->services()->getRestrictionStore()->areRestrictionsCascading($title);
        $page = $this->services()->getWikiPageFactory()->newFromTitle($title);
        $status = $page->doUpdateRestrictions(
            $limit,
            $expiries,
            $cascade,
            (string) ($assocArgs['reason'] ?? ''),
            $this->performer()
        );
        $this->checkStatus($status);
        $name = $title->getPrefixedText();
        // The ID of the log entry, or null if there was nothing to change or a hook stopped it.
        if ($status->getValue() === null) {
            Runner::warning("No change: the protection of page '$name' stays as it is.");
            return;
        }
        $now = [];
        foreach ($limit as $action => $level) {
            $end = $level === '' ? null : $expiries[$action];
            $end = is_int($end) ? "@$end" : $end;
            $forever = $end === null || $end === 'infinity';
            $now[] = "$action=" . ($level ?: 'all')
                . ($forever ? '' : ' until ' . self::timestamp($end));
        }
        Runner::success("Changed the protection of page '$name': " . implode(', ', $now) . '.');
    }

    /**
     * Fails unless there is a restriction option and each one applies to the page. MediaWiki
     * ignores those that don't, so the command would say that nothing changed.
     *
     * @param array<string,string|bool> $assocArgs
     */
    private function checkRestrictionTypes(Title $title, array $assocArgs): void
    {
        $given = array_values(array_intersect(
            ['create', 'edit', 'move', 'upload'],
            array_keys($assocArgs)
        ));
        $name = $title->getPrefixedText();
        $exists = $title->exists();
        $problem = match (true) {
            !$given => 'Use --create, --edit, --move or --upload.',
            !$exists && $given !== ['create'] =>
                "Page '$name' doesn't exist. Only --create applies to a missing page.",
            $exists && in_array('create', $given, true) =>
                "Page '$name' already exists. Use --edit or --move instead of --create.",
            in_array('upload', $given, true) && !$title->inNamespace(NS_FILE) =>
                "Page '$name' isn't a file page. Use --edit or --move instead of --upload.",
            default => null,
        };
        $problem === null || Runner::error($problem);
        // $wgRestrictionTypes or an extension can leave out more types.
        $types = $this->services()->getRestrictionStore()->listApplicableRestrictionTypes($title);
        self::known($given, $types, 'restriction type');
    }

    /**
     * The levels and expiries for doUpdateRestrictions(). It replaces all restrictions, so the
     * ones without an option are passed on unchanged.
     *
     * @param array<string,string|bool> $assocArgs
     * @return array{0: array<string,string>, 1: array<string,string|int|null>}
     */
    private function restrictions(Title $title, array $assocArgs, string|int $expiry): array
    {
        $config = $this->services()->getMainConfig();
        $levels = array_diff($config->get(MainConfigNames::RestrictionLevels), ['']);
        $store = $this->services()->getRestrictionStore();
        $limit = [];
        $expiries = [];
        foreach ($store->listApplicableRestrictionTypes($title) as $action) {
            $level = $assocArgs[$action] ?? null;
            if ($level === null) {
                $limit[$action] = implode(',', $store->getRestrictions($title, $action));
                $expiries[$action] = $store->getRestrictionExpiry($title, $action);
                continue;
            }
            [$level] = self::known([(string) $level], ['all', ...$levels], "--$action level");
            $limit[$action] = $level === 'all' ? '' : $level;
            $expiries[$action] = $expiry;
        }
        return [$limit, $expiries];
    }

    /**
     * Clears the parser and page caches of pages.
     *
     * Exits with 1 if an extension stopped the purge of a page.
     *
     * ## OPTIONS
     *
     * <title>...
     * : Page titles.
     *
     * ## EXAMPLES
     *
     *     mw page purge Main_Page 'Help:Contents'
     *
     * @param string[] $args
     * @param array<string,string|bool> $assocArgs
     */
    public function purge(array $args, array $assocArgs): void
    {
        $titles = $this->existing($args);
        $count = 0;
        foreach ($titles as $title) {
            $name = $title->getPrefixedText();
            $purged = $this->services()->getWikiPageFactory()->newFromTitle($title)->doPurge();
            $stopped = "A hook stopped purging page '$name'.";
            $purged ? Runner::success("Purged page '$name'.") : Runner::warning($stopped);
            $count += $purged ? 1 : 0;
        }
        $total = count($titles);
        $count === $total
            || Runner::error("Only purged $count of $total pages.");
    }

    /**
     * The page, its current wikitext and the revision of that text, for the category
     * subcommands, which edit the text.
     *
     * @return array{Title, string, int}
     */
    private function wikitextPage(?string $name): array
    {
        $title = $this->title((string) $name);
        $title->exists(IDBAccessObject::READ_LATEST) || $this->missing($title);
        $read = (new CategoryLinks($this->services()))->read($title);
        is_string($read) && Runner::error("Can't edit page '{$title->getPrefixedText()}': $read.");
        return [$title, ...$read];
    }

    /**
     * The categories given, by their DB key, without duplicates.
     *
     * @param string[] $names
     * @return array<string,Title>
     */
    private function categories(array $names): array
    {
        $categories = [];
        foreach ($names as $name) {
            $category = $this->category($name);
            $categories[$category->getDBkey()] = $category;
        }
        return $categories;
    }

    /**
     * Saves the page's new text, if a category changed, and names each one.
     *
     * @param array<string,Title> $changed
     * @param array<string,string|bool> $assocArgs
     */
    private function saveCategories(
        Title $title,
        string $text,
        int $latest,
        array $changed,
        array $assocArgs,
        string $done
    ): void {

        if (!$changed) {
            return;
        }
        // After all checks: the performer can be a system user that gets created.
        $performer = $this->performer();
        $summary = (string) ($assocArgs['summary'] ?? '');
        $content = new WikitextContent($text);
        $flags = EDIT_UPDATE | self::minorFlag($assocArgs);
        $revision = $this->saveContent($title, $content, $performer, $summary, $flags, $latest);
        $name = $title->getPrefixedText();
        $to = $done === 'Added' ? 'to' : 'from';
        foreach ($changed as $category) {
            Runner::success("$done page '$name' $to category '{$category->getText()}'"
                . " (revision {$revision?->getId()}).");
        }
    }

    private function title(string $name): Title
    {
        $title = $this->services()->getTitleFactory()->newFromText($name);
        if ($title === null || !$title->canExist()) {
            Runner::error("Invalid title '$name'.");
        }
        return $title;
    }

    /**
     * Titles for these names, duplicates removed. Fails before anything changes if a page
     * doesn't exist.
     *
     * @param string[] $names
     * @return list<Title>
     */
    private function existing(array $names): array
    {
        return $this->titlesWhere(
            $names,
            static fn (Title $title): bool => $title->exists(),
            "doesn't exist",
            "don't exist"
        );
    }

    /**
     * The titles, without repeats, if the check holds for all of them, or fails naming the others:
     * "Page 'X' $one." or "Pages 'X', 'Y' $many."
     *
     * @param string[] $names
     * @param callable(Title): bool $check
     * @return list<Title>
     */
    private function titlesWhere(array $names, callable $check, string $one, string $many): array
    {
        $titles = [];
        foreach ($names as $name) {
            $title = $this->title($name);
            $titles[$title->getPrefixedText()] = $title;
        }
        $failed = array_keys(array_filter($titles, static fn (Title $title): bool => !$check($title)));
        if ($failed) {
            $list = self::quoted($failed);
            Runner::error(count($failed) === 1 ? "Page $list $one." : "Pages $list $many.");
        }
        return array_values($titles);
    }

    /**
     * The titles and, after them, the talk pages of those that aren't talk pages, where the check
     * holds, without repeats.
     *
     * @param list<Title> $titles
     * @param callable(Title): bool $check
     * @return list<Title>
     */
    private function withTalkPages(array $titles, callable $check): array
    {
        $names = array_map(static fn (Title $title): string => $title->getPrefixedText(), $titles);
        $all = array_combine($names, $titles);
        foreach ($titles as $title) {
            $talk = $title->isTalkPage() ? null : $title->getTalkPageIfDefined();
            $talk && $check($talk) && $all += [$talk->getPrefixedText() => $talk];
        }
        return array_values($all);
    }

    private function missing(Title $title): never
    {
        Runner::error("Page '{$title->getPrefixedText()}' doesn't exist.");
    }

    /**
     * A condition for pages whose first revision, the earliest one, is by this user, unless the
     * revision hides the user. rev_parent_id doesn't tell: it can be NULL on old wikis, and imports
     * or history merges can leave several revisions without a parent. It starts from the user's
     * revisions, so it doesn't look at every page.
     */
    private function createdBy(IReadableDatabase $db, string $author): string
    {
        $first = $db->newSelectQueryBuilder()
            ->select('first.rev_id')
            ->from('revision', 'first')
            ->where('first.rev_page = created.rev_page')
            ->orderBy(['first.rev_timestamp', 'first.rev_id'])
            ->limit(1)
            ->caller(__METHOD__);
        $created = $db->newSelectQueryBuilder()
            // Aliased, as a table prefix would change the bare table name.
            ->select('created.rev_page')
            ->from('revision', 'created')
            ->join('actor', null, 'actor_id = created.rev_actor')
            ->where([
                'actor_name' => $this->userName('author', $author),
                $db->bitAnd('created.rev_deleted', RevisionRecord::DELETED_USER) . ' = 0',
                'created.rev_id = (' . $first->getSQL() . ')',
            ])
            ->caller(__METHOD__);
        return 'page_id IN (' . $created->getSQL() . ')';
    }
}
