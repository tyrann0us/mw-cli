<?php

declare(strict_types=1);

namespace MwCli\Command;

use MediaWiki\Context\RequestContext;
use MediaWiki\Title\Title;
use MwCli\Command;
use MwCli\Formatter;
use MwCli\Runner;
use MwCli\SmwQuery;
use SMW\DataItems\Property;
use SMW\DataTypeRegistry;
use SMW\Query\PrintRequest;
use SMW\RequestOptions;
use SMW\Services\ServicesFactory;
use SMW\Setup;

/**
 * Queries, shows and rebuilds Semantic MediaWiki's data.
 */
class Smw extends Command
{
    public const GROUPS = ['property' => "Lists Semantic MediaWiki's properties."];

    /**
     * Runs a Semantic MediaWiki query and lists the pages it finds.
     *
     * The query uses #ask syntax: conditions, then printouts and parameters separated by `|`.
     * Each page is a row with its title and one field per printout. Multiple values are
     * joined with ", ".
     *
     * ## OPTIONS
     *
     * <query>
     * : The query, e.g. '[[Category:Building]]|?Street'.
     *
     * [--limit=<n>]
     * : Maximum number of results, up to Semantic MediaWiki's maximum. Defaults to its default
     * limit. A warning says when there are more.
     *
     * [--format=<format>]
     * : table, json, csv, yaml or count.
     *
     * [--fields=<fields>]
     * : Comma-separated fields to show.
     *
     * [--field=<field>]
     * : Prints only the value of this field.
     *
     * ## EXAMPLES
     *
     *     mw smw ask '[[Category:Building]]|?Street'
     *     mw smw ask '[[Street::Main Street]]' --limit=10 --field=title
     *
     * @param string[] $args
     * @param array<string,string|bool> $assocArgs
     */
    public function ask(array $args, array $assocArgs): void
    {
        $this->needsSmw('mw smw ask');
        // Split on single | outside [[ ]]. A double || is OR, as in [[A::x||y]] or
        // [[A::x]] || [[B::y]].
        $parts = preg_split('/(?<!\|)\|(?!\|)(?![^\[\]]*\]\])/', $args[0]) ?: [];
        $params = array_map('trim', $parts);
        // Output goes through --format. format=count or format=debug would change the query
        // mode and limit.
        $params = preg_grep('/^format\s*=/i', $params, PREG_GREP_INVERT) ?: [];
        $limit = $this->limit($assocArgs);
        if ($limit !== null) {
            $params[] = "limit=$limit";
        }
        $smw = new SmwQuery(ServicesFactory::getInstance()->getStore(), RequestContext::getMain());
        $result = $smw->fromParams($params);
        // One field per printout, so the columns are the same with no results.
        $fields = array_map(
            static fn (PrintRequest $printout): string => $printout->isMode(PrintRequest::PRINT_THIS)
                ? 'title'
                : $printout->getLabel(),
            $result->getPrintRequests()
        );
        $rows = [];
        // A row is [] with mainlabel=- and no printouts, so compare with false.
        for ($columns = $result->getNext(); $columns !== false; $columns = $result->getNext()) {
            $row = [];
            foreach ($columns as $i => $column) {
                $values = [];
                $value = $column->getNextDataValue();
                while ($value) {
                    $values[] = $value->getWikiValue();
                    $value = $column->getNextDataValue();
                }
                $row[$fields[$i]] = implode(', ', $values);
            }
            $rows[] = $row;
        }
        Formatter::items($rows, $assocArgs, $fields);
        // The limit may come from --limit, limit= or offset= in the query, or SMW's maximum.
        if ($result->hasFurtherResults()) {
            Runner::warning('There are more results than shown.');
        }
    }

    /**
     * Lists the properties with their type and how often they are used.
     *
     * Like Special:Properties, the list comes from Semantic MediaWiki's property statistics and
     * includes its predefined properties, such as Modification date. Unused properties are listed
     * with a count of 0. It is sorted by name. A type without a name shows as its ID, such as
     * __typ, and a property without a name as its key.
     *
     * ## OPTIONS
     *
     * [--limit=<n>]
     * : Maximum number of properties.
     *
     * [--format=<format>]
     * : table, json, csv, yaml or count.
     *
     * [--fields=<fields>]
     * : Comma-separated fields to show. Default: name,type,count.
     *
     * [--field=<field>]
     * : Prints only the value of this field.
     *
     * ## EXAMPLES
     *
     *     mw smw property list
     *     mw smw property list --format=csv
     *     mw smw property list --field=name
     *
     * @param string[] $args
     * @param array<string,string|bool> $assocArgs
     */
    public function propertyList(array $args, array $assocArgs): void
    {
        $this->needsSmw('mw smw property list');
        $options = new RequestOptions();
        $limit = $this->limit($assocArgs);
        $limit === null || $options->setLimit($limit);
        // Always current: SMW 7.4 writes this list to its cache but never reads it back, because
        // its settings don't resolve $smwgCacheUsage['special.properties'].
        $lookup = ServicesFactory::getInstance()->getStore()->getPropertiesSpecial($options);
        $types = DataTypeRegistry::getInstance();
        $rows = [];
        $skipped = "Skipped a property whose name Semantic MediaWiki can't resolve.";
        foreach ($lookup->fetchList() as [$property, $count]) {
            // An error item stands for a property whose name Semantic MediaWiki can't resolve.
            $known = $property instanceof Property;
            $known || Runner::warning($skipped);
            $type = $known ? $property->findPropertyValueType() : '';
            $known && $rows[] = [
                'name' => $property->getLabel() ?: $property->getKey(),
                'type' => $types->findTypeLabel($type) ?: $type,
                'count' => $count,
            ];
        }
        Formatter::items($rows, $assocArgs, ['name', 'type', 'count']);
    }

    /**
     * Rebuilds Semantic MediaWiki's data from the pages.
     *
     * Runs Semantic MediaWiki's rebuildData.php, which parses the pages again and stores their
     * annotations, e.g. after property types changed or after an upgrade. Without titles or
     * --query it rebuilds every page, after asking. For its other options, such as ID ranges,
     * run `mw maint SemanticMediaWiki:rebuildData`.
     *
     * ## OPTIONS
     *
     * [<title>...]
     * : Only these pages.
     *
     * [--query=<query>]
     * : Only the pages that a query finds, e.g. '[[Category:Building]]'.
     *
     * [--yes]
     * : Rebuild every page without asking.
     *
     * ## EXAMPLES
     *
     *     mw smw rebuild Main_Page Property:Street
     *     mw smw rebuild --query='[[Category:Building]]'
     *     mw smw rebuild --yes
     *
     * @param string[] $args
     * @param array<string,string|bool> $assocArgs
     */
    public function rebuild(array $args, array $assocArgs): void
    {
        $this->needsSmw('mw smw rebuild');
        // rebuildData.php runs in a PHP process of its own. This command loads MediaWiki anyway,
        // to check the setup, the pages and the query before it starts the script.
        // Until update.php has set up its tables, and while it runs, rebuildData.php does nothing
        // and exits with 0.
        $update = "Semantic MediaWiki's setup is out of date: run 'mw core update-db' first, "
            . 'or wait if an update is already running.';
        Setup::isValid(true) || Runner::error($update);
        $this->failIfReadOnly();
        $query = isset($assocArgs['query']) ? trim((string) $assocArgs['query']) : null;
        $args && $query !== null && Runner::error('Give either titles or --query, not both.');
        $query === '' && Runner::error('--query needs a value.');
        $titles = $this->existingPages($args);
        // rebuildData.php doesn't report query errors: it rebuilds only what the rest of the
        // query finds, or nothing.
        $smw = new SmwQuery(ServicesFactory::getInstance()->getStore(), RequestContext::getMain());
        $query === null || $smw->fromConditions($query)->getCount() > 0
            || Runner::error('The query finds no pages.');
        $args || $query !== null || Runner::confirm('Rebuild the data of every page?', $assocArgs);

        [$selection, $what] = match (true) {
            $titles !== [] => [
                ['--page=' . implode('|', $titles)],
                (count($titles) === 1 ? 'page ' : 'pages ') . self::quoted($titles),
            ],
            $query !== null => [["--query=$query"], "the pages that '$query' finds"],
            default => [[], 'every page'],
        };
        $this->maintenance(['SemanticMediaWiki:rebuildData', ...$selection]);
        Runner::success("Rebuilt Semantic MediaWiki's data of $what.");
    }

    /**
     * The names of these pages, without repeats. Fails naming every invalid title, then every
     * page that doesn't exist, such as a special page.
     *
     * @param string[] $names
     * @return list<string>
     */
    private function existingPages(array $names): array
    {
        $titles = array_map([$this->services()->getTitleFactory(), 'newFromText'], $names);
        // A fragment alone, such as '#Intro', gives a title without a page name.
        $invalid = array_keys(array_filter(
            $titles,
            static fn (?Title $title): bool => $title === null || $title->getDBkey() === ''
        ));
        $list = self::quoted(array_map(static fn (int $i): string => $names[$i], $invalid));
        $error = count($invalid) === 1 ? "Invalid title $list." : "Invalid titles $list.";
        $invalid === [] || Runner::error($error);
        $exists = [];
        foreach (array_filter($titles) as $title) {
            $exists[$title->getPrefixedText()] = $title->exists();
        }
        $missing = array_keys(array_filter($exists, static fn (bool $is): bool => !$is));
        $list = self::quoted(array_map('strval', $missing));
        $error = count($missing) === 1 ? "Page $list doesn't exist." : "Pages $list don't exist.";
        $missing === [] || Runner::error($error);
        return array_map('strval', array_keys($exists));
    }
}
