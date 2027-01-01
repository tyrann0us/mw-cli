<?php

declare(strict_types=1);

namespace MwCli;

use Closure;
use MediaWiki\MediaWikiServices;
use MediaWiki\Page\MovePage;
use MediaWiki\Title\Title;
use MediaWiki\User\User;

/**
 * Moves a page together with its talk page and subpages. Used by `mw page move` and
 * `mw category move`.
 *
 * @internal
 */
final class PageMoves
{
    /**
     * @param Closure $statusText Command::statusText(), for MediaWiki's error messages.
     */
    public function __construct(
        private readonly MediaWikiServices $services,
        private readonly Closure $statusText
    ) {
    }

    /**
     * The move of a page's talk page along with the page, checked, or none if it has none. As on
     * Special:MovePage, nothing moves along when either title is a talk page itself. A talk page
     * that can't move ends the command, before anything moves.
     *
     * @return list<array{MovePage, Title, Title}>
     */
    public function talk(Title $from, Title $to): array
    {
        $fromTalk = $from->isTalkPage() ? null : $from->getTalkPageIfDefined();
        $toTalk = $to->isTalkPage() ? null : $to->getTalkPageIfDefined();
        if (!$fromTalk?->exists() || $toTalk === null) {
            return [];
        }
        $move = $this->services->getMovePageFactory()->newMovePage($fromTalk, $toTalk);
        $status = $move->isValidMove();
        $status->isOK() || Runner::error("Talk page '{$fromTalk->getPrefixedText()}' can't move: "
            . ($this->statusText)($status) . ' Use --no-talk to leave it.');
        return [[$move, $fromTalk, $toTalk]];
    }

    /**
     * The subpages that move along with the first of the checked moves, none without moves, each
     * with its new title, or null if that would be too long: the page's own and, if $talk and
     * neither title is a talk page, those of its talk page, even if that doesn't exist. As on
     * Special:MovePage, subpages that move between a subject and a talk namespace go to the
     * namespace of the target, and none go into a namespace without subpages. Read before anything
     * moves.
     *
     * @param list<array{MovePage, Title, Title}> $moves
     * @return list<array{Title, ?Title}>
     */
    public function subpages(array $moves, bool $talk): array
    {
        if (!$moves) {
            return [];
        }
        [[, $from, $to]] = $moves;
        $targets = array_map(static fn (array $move): string => $move[2]->getPrefixedText(), $moves);
        $info = $this->services->getNamespaceInfo();
        $titles = $this->services->getTitleFactory();
        $pages = [$from];
        $talk && !$from->isTalkPage() && !$to->isTalkPage()
            && $pages[] = $titles->makeTitle($info->getTalk($from->getNamespace()), $from->getDBkey());
        $moves = [];
        foreach ($pages as $page) {
            foreach ($page->getSubpages() as $old) {
                $namespace = match (true) {
                    $from->isTalkPage() !== $to->isTalkPage() => $to->getNamespace(),
                    $old->isTalkPage() => $info->getTalk($to->getNamespace()),
                    default => $info->getSubject($to->getNamespace()),
                };
                $name = $to->getDBkey() . substr($old->getDBkey(), strlen($from->getDBkey()));
                // A page can move to one of its own subpages, and its talk page along with it.
                in_array($old->getPrefixedText(), $targets, true) || !$info->hasSubpages($namespace)
                    || $moves[] = [$old, $titles->makeTitleSafe($namespace, $name)];
            }
        }
        return $moves;
    }

    /**
     * Runs checked moves, the page's own first, and then the subpage moves, and names every page it
     * moves after the first. A subpage that can't move gets a warning, as on Special:MovePage: the
     * pages before it have moved already.
     *
     * @param list<array{MovePage, Title, Title}> $moves
     * @param list<array{Title, ?Title}> $subpages
     */
    public function run(
        array $moves,
        array $subpages,
        User $performer,
        string $reason,
        bool $redirect
    ): void {

        foreach ($moves as $index => [$move, $from, $to]) {
            $status = $move->move($performer, $reason, $redirect);
            if (!$status->isOK()) {
                // Rare after isValidMove(), so not tested.
                // @codeCoverageIgnoreStart
                $problem = "Can't move page '{$from->getPrefixedText()}'";
                Runner::error("$problem: " . ($this->statusText)($status));
                // @codeCoverageIgnoreEnd
            }
            $index > 0 && Runner::progress(
                "Moved page '{$from->getPrefixedText()}' to '{$to->getPrefixedText()}'."
            );
        }
        $factory = $this->services->getMovePageFactory();
        foreach ($subpages as [$old, $new]) {
            $name = $old->getPrefixedText();
            if ($new === null) {
                Runner::warning("Page '$name' wasn't moved: its new title would be too long.");
                continue;
            }
            $status = $factory->newMovePage($old, $new)->move($performer, $reason, $redirect);
            $status->isOK()
                ? Runner::progress("Moved page '$name' to '{$new->getPrefixedText()}'.")
                : Runner::warning("Page '$name' wasn't moved: " . ($this->statusText)($status));
        }
    }
}
