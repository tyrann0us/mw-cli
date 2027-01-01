<?php

declare(strict_types=1);

namespace MwCli\Command;

use MediaWiki\Content\Content;
use MediaWiki\Revision\RevisionAccessException;
use MediaWiki\Revision\RevisionRecord;
use MediaWiki\Revision\SlotRecord;
use MediaWiki\Title\Title;
use MwCli\Command;
use MwCli\Formatter;
use MwCli\Runner;
use stdClass;
use Wikimedia\Rdbms\IDBAccessObject;
use Wikimedia\Rdbms\IReadableDatabase;
use Wikimedia\Rdbms\IResultWrapper;

/**
 * Lists and fixes double and broken redirects.
 */
class Redirect extends Command
{
    private const TYPES = ['double', 'broken'];

    /**
     * Lists double and broken redirects, sorted by title.
     *
     * A double redirect points to another redirect; final is where the chain ends, empty for a
     * loop. A broken redirect points to a page that doesn't exist. Redirects to other wikis and to
     * special pages count as neither, and neither do redirects to files from another repository or
     * to messages that have a default text. The list comes from MediaWiki's redirect table, which
     * the job queue keeps up to date.
     *
     * ## OPTIONS
     *
     * [--type=<type>]
     * : Only double or broken redirects.
     *
     * [--limit=<n>]
     * : List at most this many redirects.
     *
     * [--format=<format>]
     * : table, json, csv, yaml, ids or count.
     *
     * [--fields=<fields>]
     * : Comma-separated fields to show: id, title, type, target, final. Default: title, type,
     * target.
     *
     * [--field=<field>]
     * : Prints only the value of this field.
     *
     * ## EXAMPLES
     *
     *     mw redirect list
     *     mw redirect list --type=double --fields=title,target,final
     *     mw redirect list --type=broken --field=title
     *
     * @param string[] $args
     * @param array<string,string|bool> $assocArgs
     */
    public function list(array $args, array $assocArgs): void
    {
        $rows = [];
        foreach ($this->redirects($assocArgs, $this->limit($assocArgs)) as $redirect) {
            $rows[] = [
                'id' => $redirect['title']->getArticleID(),
                'title' => $redirect['title']->getPrefixedText(),
                'type' => $redirect['type'],
                'target' => $redirect['target']->getPrefixedText(),
                'final' => $redirect['final']?->getPrefixedText() ?? '',
            ];
        }
        Formatter::items($rows, $assocArgs, ['title', 'type', 'target'], ids: 'id');
    }

    /**
     * Points double redirects at the end of their chain and deletes broken redirects.
     *
     * A double redirect keeps its own section link, if it has one. Some redirects are skipped with
     * a warning: those in a loop, those whose chain ends at a page that doesn't exist, those marked
     * __STATICREDIRECT__, those whose text can't be read or whose target can't be changed, and
     * those that changed since the redirect table was read. Double redirects are fixed first, so a
     * chain that ends in a broken redirect is left for the next run. Every redirect is read before
     * the first change, and a broken one again just before it is deleted. If a change fails, the
     * command ends; run it again to finish the rest.
     *
     * ## OPTIONS
     *
     * [--type=<type>]
     * : Only double or broken redirects.
     *
     * [--dry-run]
     * : List what would change, but change nothing.
     *
     * [--yes]
     * : Don't ask for confirmation.
     *
     * ## EXAMPLES
     *
     *     mw redirect fix --dry-run
     *     mw redirect fix --type=double --yes
     *
     * @param string[] $args
     * @param array<string,string|bool> $assocArgs
     */
    public function fix(array $args, array $assocArgs): void
    {
        $fixes = [];
        foreach ($this->redirects($assocArgs, null) as $redirect) {
            $fix = $redirect['type'] === 'double'
                ? $this->doubleFix($redirect['title'], $redirect['target'], $redirect['final'])
                : $this->brokenFix($redirect['title'], $redirect['target']);
            $fix && $fixes[] = $fix;
        }
        // Double redirects first: a deletion can't break a chain that is fixed after it.
        usort($fixes, static fn (array $left, array $right): int => ($left[1] === null)
            <=> ($right[1] === null));
        $count = self::plural(count($fixes), 'redirect');
        if (!empty($assocArgs['dry-run'])) {
            foreach ($fixes as [$title, $content, , $target]) {
                Runner::line(self::describe($title, $content, $target, true));
            }
            Runner::success("$count to be fixed.");
            return;
        }
        if (!$fixes) {
            Runner::success('Fixed 0 redirects.');
            return;
        }
        Runner::confirm("Fix $count?", $assocArgs);
        $performer = $this->performer();
        $fixed = 0;
        foreach ($fixes as [$title, $content, $latest, $target]) {
            $done = self::describe($title, $content, $target, false);
            if ($content === null) {
                // Checked again: a deletion has no edit conflict to stop it if the page or its
                // target changed while the question waited.
                $still = $this->brokenFix($title, $target) !== null;
                $still && $this->checkStatus($this->services()->getDeletePageFactory()
                    ->newDeletePage($title->toPageIdentity(), $performer)
                    // Not in a job, which MediaWiki uses for a long history.
                    ->forceImmediate(true)
                    ->deleteUnsafe("Broken redirect to '{$target->getPrefixedText()}'"));
                $still && Runner::progress("$done.");
                $fixed += (int) $still;
                continue;
            }
            $summary = "Fix double redirect to '{$target->getPrefixedText()}'";
            $flags = EDIT_UPDATE | EDIT_MINOR;
            $revision = $this->saveContent($title, $content, $performer, $summary, $flags, $latest);
            Runner::progress("$done (revision {$revision?->getId()}).");
            $fixed++;
        }
        Runner::success('Fixed ' . self::plural($fixed, 'redirect') . '.');
    }

    /**
     * What a fix does, for its message: "Pointed redirect 'A' at 'C'" or, with $would,
     * "Would point redirect 'A' at 'C'".
     */
    private static function describe(
        Title $title,
        ?Content $content,
        Title $target,
        bool $would
    ): string {

        $name = $title->getPrefixedText();
        // With the section link, if any.
        $to = $target->getFullText();
        if ($content === null) {
            $verb = $would ? 'Would delete' : 'Deleted';
            return "$verb redirect '$name' to missing page '$to'";
        }
        return ($would ? 'Would point' : 'Pointed') . " redirect '$name' at '$to'";
    }

    /**
     * A broken redirect to delete, or null with a warning if it changed since the redirect table
     * was read.
     *
     * @return array{Title, null, int, Title}|null
     */
    private function brokenFix(Title $title, Title $target): ?array
    {
        $current = $this->latest($title)[1]?->getRedirectTarget();
        $broken = !$current?->isExternal() && $current?->getNamespace() === $target->getNamespace()
            && $current->getDBkey() === $target->getDBkey()
            && !$target->exists(IDBAccessObject::READ_LATEST) && !$target->isKnown();
        $broken || Runner::warning("Skipped redirect '{$title->getPrefixedText()}': it changed.");
        return $broken ? [$title, null, 0, $target] : null;
    }

    /**
     * The new content of a double redirect, the revision it was made from, and its new target, or
     * null with a warning if it can't be fixed. A redirect whose target changed since the redirect
     * table was read is left alone, so an edit isn't reverted.
     *
     * @return array{Title, Content, int, Title}|null
     */
    private function doubleFix(Title $title, Title $listed, ?Title $final): ?array
    {
        $name = $title->getPrefixedText();
        [$revision, $content] = $this->latest($title);
        $current = $content?->getRedirectTarget();
        // Its own section link stays, as when MediaWiki fixes double redirects after a move.
        $target = $final && $current ? $this->services()->getTitleFactory()
            ->makeTitle(
                $final->getNamespace(),
                $final->getDBkey(),
                $current->getFragment(),
                $final->getInterwiki()
            ) : null;
        $new = $target ? $content?->updateRedirect($target) : null;
        // updateRedirect() can garble a title with $ or \ in it, so the result is checked.
        $stuck = $new === null || $new->equals($content)
            || $new->getRedirectTarget()?->getFullText() !== $target?->getFullText();
        $changed = $current?->isExternal() || $current?->getNamespace() !== $listed->getNamespace()
            || $current->getDBkey() !== $listed->getDBkey();
        $reason = match (true) {
            $final === null => 'it is part of a loop',
            $revision && $content === null => "its text can't be read",
            $current === null => "it isn't a redirect any more",
            $changed => 'it changed',
            !$final->isKnown() => "its chain ends at missing page '{$final->getPrefixedText()}'",
            $content->matchMagicWord($this->services()->getMagicWordFactory()->get('staticredirect'))
                => 'it is marked __STATICREDIRECT__',
            // A content model without redirects of its own keeps the old target, and a chain whose
            // next page can't be read ends there.
            $stuck => "its target can't be changed",
            default => null,
        };
        if ($reason !== null) {
            Runner::warning("Skipped redirect '$name': $reason.");
            return null;
        }
        return [$title, $new, (int) $revision?->getId(), $target];
    }

    /**
     * The double and broken redirects, sorted by title, each with its title, type, target and,
     * for a double one, the end of its chain (null for a loop).
     *
     * @param array<string,string|bool> $assocArgs
     * @return list<array{title: Title, type: string, target: Title, final: ?Title}>
     */
    private function redirects(array $assocArgs, ?int $limit): array
    {
        $types = self::TYPES;
        if (isset($assocArgs['type'])) {
            $type = (string) $assocArgs['type'];
            in_array($type, self::TYPES, true) || Runner::error(
                "Invalid type '$type'. Use one of: " . implode(', ', self::TYPES) . '.'
            );
            $types = [$type];
        }
        $db = $this->services()->getConnectionProvider()->getReplicaDatabase();
        $titles = $this->services()->getTitleFactory();
        $redirects = [];
        foreach ($types as $type) {
            foreach ($this->query($db, $type, $limit) as $row) {
                /** @var stdClass $row */
                $title = $titles->newFromRow($row);
                $target = $titles->makeTitle((int) $row->rd_namespace, $row->rd_title);
                // Files from another repository and messages with a default text have no page.
                if ($type === 'broken' && $target->isKnown()) {
                    continue;
                }
                $redirects[] = [
                    'title' => $title,
                    'type' => $type,
                    'target' => $target,
                    'final' => $type === 'double' ? $this->finalTarget($target) : null,
                ];
            }
        }
        // strcmp(), as in the database: <=> would compare numeric titles as numbers.
        $order = static fn (Title $left, Title $right): int => $left->getNamespace()
            <=> $right->getNamespace() ?: strcmp($left->getDBkey(), $right->getDBkey());
        usort($redirects, static fn (array $left, array $right): int => $order(
            $left['title'],
            $right['title']
        ));
        return $limit === null ? $redirects : array_slice($redirects, 0, $limit);
    }

    /**
     * The redirects of one type: double ones point to a page that is a redirect, broken ones to a
     * page that doesn't exist.
     */
    private function query(IReadableDatabase $db, string $type, ?int $limit): IResultWrapper
    {
        $query = $db->newSelectQueryBuilder()
            ->select([
                'page_id' => 'source.page_id',
                'page_namespace' => 'source.page_namespace',
                'page_title' => 'source.page_title',
                'rd_namespace',
                'rd_title',
            ])
            ->from('redirect')
            ->join('page', 'source', 'source.page_id = rd_from')
            ->where([
                'source.page_is_redirect' => 1,
                // Other wikis and special pages have no pages here.
                $db->expr('rd_interwiki', '=', null)->or('rd_interwiki', '=', ''),
                'rd_namespace >= 0',
            ])
            ->orderBy(['source.page_namespace', 'source.page_title'])
            ->caller(__METHOD__);
        $on = ['target.page_namespace = rd_namespace', 'target.page_title = rd_title'];
        $query->leftJoin('page', 'target', $on)->andWhere($type === 'double'
            ? ['target.page_is_redirect' => 1]
            : ['target.page_id' => null]);
        // Broken ones are filtered afterwards, so a limit here could hide some.
        $limit === null || $type === 'broken' || $query->limit($limit);
        return $query->fetchResultSet();
    }

    /**
     * Where a chain of redirects ends, or null for a loop. A link to another wiki, to a page that
     * can't exist, such as a special page, or to a page whose text can't be read ends it. Each
     * step reads the latest text, as the redirect table can lag behind an edit.
     */
    private function finalTarget(Title $title): ?Title
    {
        $seen = [];
        while (!isset($seen[$title->getPrefixedDBkey()])) {
            $seen[$title->getPrefixedDBkey()] = true;
            $next = $title->isExternal() || !$title->canExist()
                ? null
                : $this->latest($title)[1]?->getRedirectTarget();
            if ($next === null) {
                return $title;
            }
            $title = $next;
        }
        return null;
    }

    /**
     * A page's latest revision and its content, without content if its text can't be read or its
     * content model isn't installed.
     *
     * @return array{?RevisionRecord, ?Content}
     */
    private function latest(Title $title): array
    {
        $revision = $this->services()->getRevisionLookup()
            ->getRevisionByTitle($title, 0, IDBAccessObject::READ_LATEST);
        $models = $this->services()->getContentHandlerFactory();
        try {
            $slot = $revision?->getSlot(SlotRecord::MAIN, RevisionRecord::RAW);
            $known = $slot && $models->isDefinedModel($slot->getModel());
            return [$revision, $known ? $slot->getContent() : null];
        } catch (RevisionAccessException) {
            return [$revision, null];
        }
    }
}
