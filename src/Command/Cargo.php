<?php

declare(strict_types=1);

namespace MwCli\Command;

use CargoSQLQuery;
use CargoUtils;
use MediaWiki\Parser\Sanitizer;
use MwCli\Command;
use MwCli\Formatter;
use MwCli\Runner;
use Throwable;

/**
 * Manages and queries Cargo tables.
 */
class Cargo extends Command
{
    /**
     * Lists the fields of a Cargo table with their types.
     *
     * ## OPTIONS
     *
     * <table>
     * : The Cargo table.
     *
     * [--format=<format>]
     * : table, json, csv, yaml or count.
     *
     * [--fields=<fields>]
     * : Comma-separated fields to show: name, type, list.
     *
     * [--field=<field>]
     * : Prints only the value of this field.
     *
     * ## EXAMPLES
     *
     *     mw cargo fields Books
     *     mw cargo fields Books --format=json
     *
     * @param string[] $args
     * @param array<string,string|bool> $assocArgs
     */
    public function fields(array $args, array $assocArgs): void
    {
        $this->needsCargo('fields');
        $table = $args[0];
        in_array($table, CargoUtils::getTables(), true)
            || Runner::error("Unknown Cargo table '$table'.");
        $items = [];
        $schema = CargoUtils::getTableSchemas([$table])[$table];
        foreach ($schema->mFieldDescriptions as $name => $field) {
            $items[] = [
                'name' => (string) $name,
                'type' => (string) $field->mType,
                'list' => (bool) $field->mIsList,
            ];
        }
        Formatter::items($items, $assocArgs, ['name', 'type', 'list']);
    }

    /**
     * Runs a Cargo query and lists its rows.
     *
     * The options are those of {{#cargo_query:}}, with the same checks. Cargo returns at most
     * $wgCargoMaxQueryLimit rows, also with a higher --limit. The columns are the query's fields,
     * under their aliases.
     *
     * ## OPTIONS
     *
     * --tables=<tables>
     * : Comma-separated Cargo tables, each optionally with an alias: Books=B.
     *
     * [--fields=<fields>]
     * : Comma-separated fields or expressions, each optionally with an alias: _pageName=Page.
     * Default: _pageName.
     *
     * [--where=<condition>]
     * : SQL condition, e.g. "Author = 'Le Guin'".
     *
     * [--join-on=<joins>]
     * : Comma-separated join conditions for several tables, e.g. B.Author=A._pageName.
     *
     * [--group-by=<fields>]
     * : Comma-separated fields to group by.
     *
     * [--orderby=<fields>]
     * : Comma-separated fields to sort by, each optionally followed by ASC or DESC.
     *
     * [--limit=<n>]
     * : List at most this many rows.
     *
     * [--format=<format>]
     * : table, json, csv, yaml or count.
     *
     * [--field=<field>]
     * : Prints only the value of this column.
     *
     * ## EXAMPLES
     *
     *     mw cargo query --tables=Books --fields=_pageName=Book,Author --where="Year > 2000"
     *     mw cargo query --tables=Books --fields=Author,COUNT(*)=Books --group-by=Author
     *
     * @param string[] $args
     * @param array<string,string|bool> $assocArgs
     */
    public function query(array $args, array $assocArgs): void
    {
        $this->needsCargo('query');
        // Cargo returns at most $wgCargoMaxQueryLimit rows. One more than asked for shows whether
        // there are more.
        $max = (int) $GLOBALS['wgCargoMaxQueryLimit'];
        $limit = $this->limit($assocArgs) ?? $max;
        $option = static fn (string $name): string => (string) ($assocArgs[$name] ?? '');
        // --fields names the query's fields, so the output's columns are chosen with --field only.
        $output = array_diff_key($assocArgs, ['fields' => true]);
        try {
            $query = CargoSQLQuery::newFromValues(
                $option('tables'),
                $option('fields'),
                $option('where'),
                $option('join-on'),
                $option('group-by'),
                '',
                $option('orderby'),
                (string) ($limit + 1),
                ''
            );
            $rows = $query->run();
        } catch (Throwable $error) {
            // Cargo's messages can hold HTML, and some start with "Error: " themselves.
            $message = Sanitizer::stripAllTags($error->getMessage());
            Runner::error(rtrim((string) preg_replace('/^Error: /', '', $message), '.') . '.');
        }
        $more = count($rows) > min($limit, $max - 1);
        $more && Runner::warning('There are more results than shown.');
        // Only the fields asked for: Cargo adds some, e.g. the precision of dates.
        $columns = array_values($query->mFieldStringAliases);
        // Cargo keeps one value per alias, e.g. Name for both Books.Name and Authors.Name.
        $shared = array_unique(array_diff_assoc($columns, array_unique($columns)));
        $shared && Runner::error(
            'Fields share the alias ' . self::quoted($shared) . '. Give each its own.'
        );
        $items = [];
        foreach (array_slice($rows, 0, $limit) as $row) {
            $item = [];
            foreach ($columns as $column) {
                // Cargo escapes the values for HTML.
                $item[$column] = htmlspecialchars_decode((string) $row[$column], ENT_QUOTES);
            }
            $items[] = $item;
        }
        Formatter::items($items, $output, $columns);
    }

    /**
     * Recreates a Cargo table, or every Cargo table, from the pages that store data in it.
     *
     * Runs Cargo's cargoRecreateData.php, which drops the table, creates it again from the
     * template that declares it and parses every page that calls the template. Without a table, it
     * asks first. For the script's other options, run `mw maint Cargo:cargoRecreateData`.
     *
     * ## OPTIONS
     *
     * [<table>]
     * : The Cargo table. Without it, every Cargo table.
     *
     * [--yes]
     * : Recreate every table without asking.
     *
     * ## EXAMPLES
     *
     *     mw cargo recreate Books
     *     mw cargo recreate --yes
     *
     * @param string[] $args
     * @param array<string,string|bool> $assocArgs
     */
    public function recreate(array $args, array $assocArgs): void
    {
        $this->needsCargo('recreate');
        $this->failIfReadOnly();
        $table = $args[0] ?? null;
        // The script skips a table that no template declares and still exits with 0.
        $table === null || CargoUtils::getTemplateIDForDBTable($table) !== null
            || Runner::error("No template declares the Cargo table '$table'.");
        // The script also exits with 0 when it can't recreate a table: it prints "Error:" and goes
        // on with the next one. A replacement table that wasn't switched in is the one such error
        // mw can see before it starts. The script skips tables that no template declares, such as
        // _pageData, so mw doesn't check them either.
        foreach ($table === null ? CargoUtils::getTables() : [$table] as $name) {
            $replaced = CargoUtils::getTemplateIDForDBTable($name) !== null
                && CargoUtils::tableFullyExists("{$name}__NEXT");
            $replaced && Runner::error(
                "The Cargo table '$name' has a replacement table that wasn't switched in. "
                . 'Switch it in or delete it first.'
            );
        }
        $table === null && Runner::confirm('Recreate every Cargo table?', $assocArgs);

        $flags = $table === null ? [] : ["--table=$table"];
        $this->maintenance(['Cargo:cargoRecreateData', ...$flags]);
        Runner::success(
            $table === null ? 'Recreated every Cargo table.' : "Recreated the Cargo table '$table'."
        );
    }

    /**
     * Lists the Cargo tables with their numbers of rows and fields.
     *
     * Replacement tables that weren't switched in are left out.
     *
     * ## OPTIONS
     *
     * [--format=<format>]
     * : table, json, csv, yaml or count.
     *
     * [--fields=<fields>]
     * : Comma-separated fields to show: name, rows, fields.
     *
     * [--field=<field>]
     * : Prints only the value of this field.
     *
     * ## EXAMPLES
     *
     *     mw cargo tables
     *     mw cargo tables --field=name
     *
     * @param string[] $args
     * @param array<string,string|bool> $assocArgs
     */
    public function tables(array $args, array $assocArgs): void
    {
        $this->needsCargo('tables');
        $db = CargoUtils::getDB();
        $tables = CargoUtils::getTables();
        sort($tables);
        // Cargo fails on an empty list.
        $schemas = $tables ? CargoUtils::getTableSchemas($tables) : [];
        $items = [];
        foreach ($tables as $table) {
            $items[] = [
                'name' => $table,
                'rows' => $db->newSelectQueryBuilder()
                    ->from($table)
                    ->caller(__METHOD__)
                    ->fetchRowCount(),
                'fields' => count($schemas[$table]->mFieldDescriptions),
            ];
        }
        Formatter::items($items, $assocArgs, ['name', 'rows', 'fields']);
    }

    private function needsCargo(string $subcommand): void
    {
        $this->services()->getExtensionRegistry()->isLoaded('Cargo')
            || Runner::error("`mw cargo $subcommand` needs the Cargo extension.");
    }
}
