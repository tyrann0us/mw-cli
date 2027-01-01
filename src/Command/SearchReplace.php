<?php

declare(strict_types=1);

namespace MwCli\Command;

use MediaWiki\Category\Category;
use MediaWiki\CommentStore\CommentStoreComment;
use MediaWiki\Content\Content;
use MediaWiki\Page\PageIdentity;
use MediaWiki\Revision\SlotRecord;
use MediaWiki\Title\Title;
use MediaWiki\User\User;
use MwCli\Command;
use MwCli\Runner;
use StatusValue;
use Wikimedia\Rdbms\IDBAccessObject;

/**
 * Replaces text in many pages.
 */
class SearchReplace extends Command
{
    // A byte that UTF-8 never uses, so no pattern contains it and has to escape it.
    private const DELIMITER = "\xF7";

    /**
     * Replaces text in many pages.
     *
     * Searches for the text as it is written, with case, unless --regex is given.
     *
     * Without --category or --namespace, it searches the content namespaces
     * ($wgContentNamespaces, usually only the main namespace). With both, it searches the
     * category's members in that namespace. Every page is read and checked before the first
     * save. A page whose text can't be read or isn't valid UTF-8, that was edited in the
     * meantime, or that fails to save, is skipped with a warning, and the command exits with 1
     * at the end.
     *
     * ## OPTIONS
     *
     * <old>
     * : Text to search for or, with --regex, a pattern.
     *
     * <new>
     * : Replacement text. With --regex, $1, $2 … insert the groups the pattern captured.
     *
     * [--regex]
     * : Read <old> as a PCRE pattern without delimiters, e.g. 'colou?r'.
     *
     * [--regex-flags=<flags>]
     * : PCRE modifiers for the pattern, e.g. i to ignore case. u is always on, so that
     * characters such as ä count as one.
     *
     * [--category=<category>]
     * : Only pages in this category, e.g. Fruit or Category:Fruit. The prefix can be in the
     * wiki's language.
     *
     * [--namespace=<namespace>]
     * : Only pages in this namespace, by number or name.
     *
     * [--dry-run]
     * : Print a unified diff for each page that would change, but save nothing.
     *
     * [--summary=<summary>]
     * : Edit summary. If left out or empty:
     * 'Replace "<old>" with "<new>" (mw search-replace)'.
     *
     * [--minor]
     * : Mark the edits as minor.
     *
     * [--yes]
     * : Don't ask for confirmation.
     *
     * ## EXAMPLES
     *
     *     mw search-replace 'http://example.org' 'https://example.org' --dry-run
     *     mw search-replace '[[Category:Old]]' '[[Category:New]]' --category=Old --yes
     *     mw search-replace '\bcolou?r\b' 'color' --regex --regex-flags=i --dry-run
     *     mw --user=Admin search-replace '(\d+) EUR' '€$1' --regex --namespace=Help --minor
     *
     * @param string[] $args
     * @param array<string,string|bool> $assocArgs
     */
    public function __invoke(array $args, array $assocArgs): void
    {
        mb_check_encoding($args, 'UTF-8')
            || Runner::error('The search text and the replacement must be valid UTF-8.');
        [$old, $new] = $args;
        $regex = self::regex($old, $assocArgs);
        $pages = $this->pages($assocArgs);
        $dryRun = !empty($assocArgs['dry-run']);
        [$changes, $total, $unread] = $this->changes($pages, $regex, $old, $new, $dryRun);

        if (!$changes) {
            self::finish($dryRun ? '0 replacements to be made' : 'Made 0 replacements', $unread);
            return;
        }
        $summary = self::plural($total, 'replacement') . ' in '
            . self::plural(count($changes), 'page');
        if ($dryRun) {
            self::finish("$summary to be made", $unread);
            return;
        }
        Runner::confirm("Make $summary?", $assocArgs);
        $performer = $this->performer();

        $comment = CommentStoreComment::newUnsavedComment((string) (
            ($assocArgs['summary'] ?? '')
                ?: "Replace \"$old\" with \"$new\" (mw search-replace)"
        ));
        $flags = EDIT_UPDATE | (!empty($assocArgs['minor']) ? EDIT_MINOR : 0);
        $results = ['saved' => 0, 'skipped' => $unread, 'unchanged' => 0];
        $made = 0;
        foreach ($changes as $change) {
            $result = $this->save($change, $performer, $comment, $flags);
            $results[$result]++;
            $made += $result === 'saved' ? $change[4] : 0;
        }
        $changed = 'Made ' . self::plural($made, 'replacement') . ' in '
            . self::plural($results['saved'], 'page');
        self::finish($changed, $results['skipped']);
    }

    /**
     * Ends with the result, as an error if pages were skipped.
     */
    private static function finish(string $result, int $skipped): void
    {
        $skipped && Runner::error("$result, skipped " . self::plural($skipped, 'page') . '.');
        Runner::success("$result.");
    }

    /**
     * The regular expression for the search text, or null without --regex. Fails with the
     * compiler's message if the pattern doesn't compile. Always with the u modifier, as a pattern
     * that matches single bytes could cut a character in half.
     *
     * @param array<string,string|bool> $assocArgs
     */
    private static function regex(string $old, array $assocArgs): ?string
    {
        $old === '' && Runner::error('The search text is empty.');
        if (empty($assocArgs['regex'])) {
            isset($assocArgs['regex-flags']) && Runner::error('--regex-flags needs --regex.');
            return null;
        }
        $regex = self::DELIMITER . $old . self::DELIMITER . 'u'
            . ($assocArgs['regex-flags'] ?? '');
        set_error_handler(static function (int $errno, string $message) use ($old): never {
            $message = str_replace('preg_match(): ', '', $message);
            // Only a \ at the end, which escapes the delimiter, can hide it.
            str_starts_with($message, 'No ending delimiter') && $message = '\ at end of pattern';
            Runner::error("Invalid regex '$old': $message.");
        });
        try {
            preg_match($regex, '');
        } finally {
            restore_error_handler();
        }
        return $regex;
    }

    /**
     * Reads every page and replaces in memory, $search as it is written if $regex is null. With
     * $dryRun, prints a diff per changed page.
     *
     * @param iterable<PageIdentity> $pages
     * @return array{list<array{PageIdentity, string, int, Content, int}>, int, int}
     *     Page, name, revision ID read, new content and replacement count per changed page, the
     *     total number of replacements, and the number of pages skipped with a warning.
     */
    private function changes(
        iterable $pages,
        ?string $regex,
        string $search,
        string $replacement,
        bool $dryRun
    ): array {

        $factory = $this->services()->getWikiPageFactory();
        $changes = [];
        $total = 0;
        $skipped = 0;
        foreach ($pages as $page) {
            $wikiPage = $factory->newFromTitle($page);
            // From the primary, like the edit conflict check in save().
            $wikiPage->loadPageData(IDBAccessObject::READ_LATEST);
            $name = $wikiPage->getTitle()->getPrefixedText();
            $revision = $wikiPage->getRevisionRecord();
            $content = $revision ? $this->content($revision) : null;
            $old = $content?->serialize() ?? '';
            $problem = match (true) {
                // A page deleted since the query isn't in scope any more.
                $content === null && $wikiPage->exists() => "its text can't be read",
                !mb_check_encoding($old, 'UTF-8') => "its text isn't valid UTF-8",
                default => null,
            };
            if ($problem !== null) {
                Runner::warning("Skipped page '$name': $problem.");
                $skipped++;
                continue;
            }
            $new = $regex === null
                ? str_replace($search, $replacement, $old, $count)
                : preg_replace($regex, $replacement, $old, -1, $count)
                    ?? Runner::error("Regex failed on '$name': " . preg_last_error_msg() . '.');
            if ($content === null || $new === $old) {
                continue;
            }
            $newContent = $content->getContentHandler()->unserializeContent($new);
            // Even with the u modifier, \C matches a single byte.
            if (!mb_check_encoding($new, 'UTF-8') || !$newContent->isValid()) {
                Runner::error(
                    "The replacement would make '$name' invalid {$content->getModel()} content."
                );
            }
            $changes[] = [$page, $name, $wikiPage->getLatest(), $newContent, $count];
            $total += $count;
            $dryRun && Runner::line(self::diff($name, $old, $name, $new));
        }
        return [$changes, $total, $skipped];
    }

    /**
     * Saves one change from changes().
     *
     * @param array{0: PageIdentity, 1: string, 2: int, 3: Content, 4: int} $change
     * @return 'saved'|'skipped'|'unchanged'
     */
    private function save(
        array $change,
        User $performer,
        CommentStoreComment $comment,
        int $flags
    ): string {

        [$page, $name, $revisionId, $content, $count] = $change;
        // A new WikiPage, so the conflict check reads the current revision, not the one cached
        // in changes().
        $updater = $this->services()->getPageUpdaterFactory()->newPageUpdater(
            $this->services()->getWikiPageFactory()->newFromTitle($page),
            $performer
        );
        $revision = null;
        $conflict = $updater->hasEditConflict($revisionId);
        if (!$conflict) {
            $updater->setContent(SlotRecord::MAIN, $content);
            $revision = $updater->saveRevision($comment, $flags);
        }
        $status = $conflict ? StatusValue::newFatal('edit-conflict') : $updater->getStatus();
        // Earlier pages are saved already, so a failed page doesn't stop the others.
        if (!$status->isOK()) {
            Runner::warning("Skipped page '$name': " . $this->statusText($status));
            return 'skipped';
        }
        if ($revision === null) {
            // Pre-save transform, e.g. trimming trailing spaces, can undo the change.
            Runner::warning("No change: page '$name' would be saved with the same text.");
            return 'unchanged';
        }
        // Like maintenance scripts, so a long run doesn't leave replicas behind.
        $this->services()->getDBLoadBalancerFactory()->waitForReplication();
        $replaced = self::plural($count, 'replacement');
        // Progress only: the one Success line comes at the end.
        Runner::progress("Updated page '$name' (revision {$revision->getId()}, $replaced).");
        return 'saved';
    }

    /**
     * The pages in scope: category members, optionally in one namespace, or all pages in a
     * namespace or the content namespaces.
     *
     * @param array<string,string|bool> $assocArgs
     * @return iterable<PageIdentity>
     */
    private function pages(array $assocArgs): iterable
    {
        $namespace = isset($assocArgs['namespace'])
            ? $this->namespace((string) $assocArgs['namespace'])
            : null;
        if (isset($assocArgs['category'])) {
            $category = Category::newFromTitle($this->category((string) $assocArgs['category']));
            $members = iterator_to_array($category->getMembers(), false);
            return array_filter(
                $members,
                static fn (Title $member): bool => $namespace === null
                    || $member->inNamespace($namespace)
            );
        }
        $namespaces = $namespace ?? $this->services()->getNamespaceInfo()->getContentNamespaces();
        $db = $this->services()->getConnectionProvider()->getReplicaDatabase();
        return $this->services()->getPageStore()->newSelectQueryBuilder($db)
            ->where(['page_namespace' => $namespaces])
            ->orderBy(['page_namespace', 'page_title'])
            ->caller(__METHOD__)
            ->fetchPageRecords();
    }
}
