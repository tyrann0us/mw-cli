<?php

declare(strict_types=1);

namespace MwCli;

use MediaWiki\Linker\LinksMigration;
use MediaWiki\MediaWikiServices;
use stdClass;
use Wikimedia\Rdbms\IReadableDatabase;

/**
 * Finds the pages that link to a page, transclude it or show it as a file. Used by
 * `mw page backlinks`, `mw page transclusions` and `mw media usage`.
 *
 * @internal
 */
final class LinkingPages
{
    /** The "from" column of each links table, and the namespace of a target given without one. */
    private const TABLES = [
        'pagelinks' => ['pl_from', NS_MAIN],
        'templatelinks' => ['tl_from', NS_TEMPLATE],
        'imagelinks' => ['il_from', NS_FILE],
    ];

    /**
     * @param IReadableDatabase $db The database with the link tables.
     */
    public function __construct(
        private readonly MediaWikiServices $services,
        private readonly IReadableDatabase $db
    ) {
    }

    /**
     * The pages with an entry for the target in the links table, sorted by namespace and title.
     *
     * @param key-of<self::TABLES> $table
     * @param ?int $namespace Only pages in this namespace.
     * @return list<array{id: int, title: string, namespace: int}>
     */
    public function find(string $table, string $name, ?int $namespace, ?int $limit): array
    {
        [$from, $defaultNamespace] = self::TABLES[$table];
        $target = $this->services->getTitleFactory()->newFromText($name, $defaultNamespace);
        // Interwiki and special pages have no link table entries, and a bare "#fragment" names no page.
        if (!$target || $target->isExternal() || $target->getNamespace() < 0 || $target->getDBkey() === '') {
            Runner::error("Invalid title '$name'.");
        }
        $table !== 'imagelinks' || $target->inNamespace(NS_FILE)
            || Runner::error("Invalid file name '$target'.");
        // MediaWiki 1.43 has no link targets for file links.
        $conditions = isset(LinksMigration::$mapping[$table])
            ? $this->services->getLinksMigration()->getLinksConditions($table, $target)
            : ['il_to' => $target->getDBkey()];
        $query = $this->db->newSelectQueryBuilder()
            ->select(['page_id', 'page_namespace', 'page_title'])
            ->from($table)
            ->join('page', null, "page_id = $from")
            ->where($conditions)
            ->orderBy(['page_namespace', 'page_title'])
            ->caller(__METHOD__);
        $namespace === null || $query->andWhere(["{$from}_namespace" => $namespace]);
        $limit === null || $query->limit($limit);

        $formatter = $this->services->getTitleFormatter();
        $rows = [];
        foreach ($query->fetchResultSet() as $row) {
            /** @var stdClass $row */
            $rows[] = [
                'id' => (int) $row->page_id,
                'title' => $formatter->formatTitle((int) $row->page_namespace, $row->page_title),
                'namespace' => (int) $row->page_namespace,
            ];
        }
        return $rows;
    }
}
