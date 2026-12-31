<?php

declare(strict_types=1);

namespace MwCli\Command;

use MediaWiki\MainConfigNames;
use MwCli\Command;
use MwCli\DatabaseDump;
use MwCli\Format;
use MwCli\Formatter;
use MwCli\Runner;
use stdClass;
use Wikimedia\Rdbms\DBConnectionError;
use Wikimedia\Rdbms\DBError;
use Wikimedia\Rdbms\DBQueryError;
use Wikimedia\Rdbms\IMaintainableDatabase;
use Wikimedia\Rdbms\IResultWrapper;

/**
 * Queries the wiki's database and shows its tables, size and status.
 */
class Db extends Command
{
    /**
     * The size of each table, as name, data and index, by database type. One SQL query per type,
     * so every type runs the same PHP and the SQLite tests cover it.
     */
    private const SIZES = [
        // The same tables as listTables(): no views, no SQLite internals.
        'mysql' => 'SELECT table_name AS name, data_length AS data, index_length AS idx'
            . " FROM information_schema.tables WHERE table_schema = DATABASE()"
            . " AND table_type = 'BASE TABLE'",
        'sqlite' => "SELECT m.tbl_name AS name,"
            . " SUM(CASE WHEN m.type = 'table' THEN d.pgsize ELSE 0 END) AS data,"
            . " SUM(CASE WHEN m.type = 'index' THEN d.pgsize ELSE 0 END) AS idx"
            . ' FROM dbstat d JOIN sqlite_master m ON m.name = d.name'
            . " WHERE m.tbl_name NOT LIKE 'sqlite\\_%' ESCAPE '\\' GROUP BY m.tbl_name",
    ];

    /**
     * Statements that return rows, if there are any. Only for SQLite, where a read without rows
     * and a write have the same empty result. A PRAGMA with = changes a setting.
     */
    private const READS = '/^\s*((SELECT|VALUES|WITH|EXPLAIN)\b|PRAGMA\b[^=]*$)/i';

    /**
     * Statements that change rows, so they have a count of changed rows. In one that starts with
     * WITH, the verb follows the parenthesis that closes the last common table expression.
     */
    private const CHANGES = '/^\s*(WITH\b.*\)\s*)?(INSERT|UPDATE|DELETE|REPLACE)\b/is';

    /** The units of --size-format, as powers of 1024. */
    private const UNITS = ['b' => 0, 'kb' => 1, 'mb' => 2, 'gb' => 3, 'tb' => 4];

    /**
     * Exports the wiki's database as an SQL dump.
     *
     * Writes the tables with the wiki's table prefix. MySQL and MariaDB use mysqldump in one
     * transaction, without option files such as ~/.my.cnf; on SQLite, mw writes the SQL
     * statements itself, and `mw db import` reads them back. The dump drops and creates each
     * table before it fills it. Tables of another wiki whose prefix starts with this wiki's
     * prefix are included too. Without a file, the dump goes to <database>-<date>-<random>.sql
     * in the current directory; with -, to stdout. Only its owner can read the file, because it
     * holds password hashes.
     *
     * ## OPTIONS
     *
     * [<file>]
     * : The file to write, or - for stdout.
     *
     * [--tables=<tables>]
     * : Only these tables, comma-separated, with their prefix as `mw db tables` lists them.
     *
     * [--exclude-tables=<tables>]
     * : Leave out these tables, comma-separated.
     *
     * [--porcelain]
     * : Print only the file name.
     *
     * ## EXAMPLES
     *
     *     mw db export
     *     mw db export backup.sql --exclude-tables=objectcache,l10n_cache
     *     mw db export - | gzip > backup.sql.gz
     *
     * @param string[] $args
     * @param array<string,string|bool> $assocArgs
     */
    public function export(array $args, array $assocArgs): void
    {
        $dump = $this->dump();
        $known = $dump->tables();
        $tables = isset($assocArgs['tables'])
            ? self::tableList($assocArgs['tables'], $known)
            : $known;
        $excluded = self::tableList($assocArgs['exclude-tables'] ?? '', $known);
        $tables = array_values(array_diff($tables, $excluded));
        $tables !== [] || Runner::error('No tables to export.');
        $name = (string) $this->services()->getMainConfig()->get(MainConfigNames::DBname);
        $file = $args[0]
            ?? sprintf('%s-%s-%s.sql', $name, date('Y-m-d'), bin2hex(random_bytes(4)));
        $dump->export($tables, $file) || Runner::error("Can't export the database to '$file'.");
        if ($file === '-') {
            return;
        }
        empty($assocArgs['porcelain'])
            ? Runner::success("Exported the database to '$file'.")
            : Runner::line($file);
    }

    /**
     * Imports an SQL dump into the wiki's database, after a confirmation.
     *
     * Runs the statements of a dump that `mw db export` wrote, which replace the tables it
     * holds. A dump without its last line is refused. On SQLite it runs in one transaction, so a
     * dump that fails halfway changes nothing; on MySQL and MariaDB the mysql client runs it,
     * without option files such as ~/.my.cnf, and tables before a failed statement stay replaced.
     * A dump from stdin needs --yes, as stdin can't also answer the question. Import only dumps
     * you trust: their statements run as they are, and the mysql client runs client commands in
     * them too.
     *
     * ## OPTIONS
     *
     * <file>
     * : The dump, or - for stdin.
     *
     * [--yes]
     * : Don't ask for confirmation.
     *
     * ## EXAMPLES
     *
     *     mw db import backup.sql
     *     gunzip -c backup.sql.gz | mw db import - --yes
     *
     * @param string[] $args
     * @param array<string,string|bool> $assocArgs
     */
    public function import(array $args, array $assocArgs): void
    {
        $file = $args[0];
        $stdin = $file === '-';
        $stdin && stream_isatty(STDIN)
            && Runner::error('The dump is read from stdin. Pipe it in, or name a file.');
        $stdin && empty($assocArgs['yes']) && Runner::error('A dump from stdin needs --yes.');
        $stdin || is_file($file) && is_readable($file) || Runner::error("Can't read '$file'.");
        $dump = $this->dump();
        $this->failIfReadOnly();
        // A dump from stdin goes into a file readable for its owner only first, so an empty
        // one, such as from a failed gunzip, is refused before it counts as imported.
        $temp = (string) $this->services()->getMainConfig()->get(MainConfigNames::TmpDirectory);
        $path = $stdin ? self::stdinFile($temp) : $file;
        try {
            filesize($path) > 0 || Runner::error("The dump '$file' is empty.");
            DatabaseDump::isComplete($path)
                || Runner::error("The dump '$file' is incomplete: its last line isn't there.");
            $name = (string) $this->services()->getMainConfig()->get(MainConfigNames::DBname);
            $question = "Import '$file' into the database '$name', replacing its tables?";
            Runner::confirm($question, $assocArgs);
            $dump->import($path) || Runner::error("Can't import '$file'.");
        } finally {
            $stdin && unlink($path);
        }
        // Cached data of the old rows, by their IDs, which new rows now take again: the object
        // cache, the parser cache and, on SQLite, the separate cache database.
        Runner::warning(
            "The wiki's caches may still hold data of the replaced rows. Run mw cache flush, and "
            . 'clear the object cache ($wgMainCacheType) if it is outside the database.'
        );
        Runner::success("Imported '$file' into the database '$name'.");
    }

    /**
     * Stdin in a temporary file readable for its owner only.
     */
    private static function stdinFile(string $dir): string
    {
        $path = (string) tempnam($dir, 'mw-cli-');
        $out = fopen($path, 'wb') ?: Runner::error("Can't write '$path'.");
        // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Reported below.
        $copied = @stream_copy_to_stream(STDIN, $out) !== false && feof(STDIN);
        if (!(fclose($out) && $copied)) {
            unlink($path);
            Runner::error("Can't copy the dump from stdin to '$dir'.");
        }
        return $path;
    }

    /**
     * Runs SQL statements against the wiki's database, with the connection the wiki uses.
     *
     * A statement ends with a semicolon at the end of a line, so several statements need a line
     * each. Table names need the wiki's table prefix, if it has one. A statement that returns rows
     * prints them. Otherwise, INSERT, UPDATE, DELETE and REPLACE print how many rows they changed,
     * and other statements print that they ran. If a statement fails, the ones before it stay done.
     *
     * ## OPTIONS
     *
     * [<sql>]
     * : SQL statements. Reads stdin if left out.
     *
     * [--format=<format>]
     * : table, json, csv, yaml or count.
     *
     * [--fields=<fields>]
     * : Comma-separated columns to show.
     *
     * [--field=<field>]
     * : Prints only the value of this column.
     *
     * ## EXAMPLES
     *
     *     mw db query 'SELECT page_title FROM page LIMIT 5'
     *     mw db query < cleanup.sql
     *     mw db query 'SELECT COUNT(*) AS pages FROM page' --format=json
     *
     * @param string[] $args
     * @param array<string,string|bool> $assocArgs
     */
    public function query(array $args, array $assocArgs): void
    {
        $formats = [Format::Table, Format::Json, Format::Csv, Format::Yaml, Format::Count];
        $format = Format::fromOption($assocArgs, $formats);
        if (!isset($args[0]) && stream_isatty(STDIN)) {
            Runner::error('Pass the SQL as an argument or on stdin.');
        }
        $sql = rtrim($args[0] ?? (string) stream_get_contents(STDIN));
        $sql === '' && Runner::error('There is no SQL to run.');
        $stream = fopen('php://temp', 'r+') ?: Runner::error('Reading the SQL failed.');
        // sourceStream() skips a last statement without a semicolon if lines follow it.
        fwrite($stream, str_ends_with($sql, ';') ? $sql : "$sql;");
        rewind($stream);
        $statement = '';
        // Keeps each statement, because on SQLite writes also return an (empty) result.
        $read = static function (string $sql) use (&$statement): string {
            $statement = $sql;
            return $sql;
        };
        $print = static function (
            IResultWrapper|bool $result,
            IMaintainableDatabase $db
        ) use (
            &$statement,
            $assocArgs,
            $format
        ): void {

            self::printResult($result, $db, $statement, $assocArgs, $format);
        };
        try {
            $this->connection()->sourceStream($stream, null, $print, __METHOD__, $read);
        } catch (DBError $error) {
            // A query error's message also holds the query and the calling function.
            $text = $error instanceof DBQueryError ? $error->error : $error->getMessage();
            Runner::error('The query failed: ' . rtrim($text, '.') . '.');
        }
    }

    /**
     * Shows the size of the wiki's database, or of each of its tables.
     *
     * The size is the data plus the indexes. Only tables with the wiki's table prefix count, if it
     * has one. On SQLite, it leaves out free pages of the database file.
     *
     * ## OPTIONS
     *
     * [--tables]
     * : Shows each table instead of the whole database.
     *
     * [--size-format=<unit>]
     * : Shows sizes as numbers in this unit: b, kb, mb, gb or tb. Without --tables, prints only
     * the number.
     *
     * [--limit=<n>]
     * : With --tables, list at most this many tables.
     *
     * [--format=<format>]
     * : table, json, csv, yaml or count.
     *
     * [--fields=<fields>]
     * : Comma-separated fields to show: name, size, data, index. Default: name, size.
     *
     * [--field=<field>]
     * : Prints only the value of this field.
     *
     * ## EXAMPLES
     *
     *     mw db size
     *     mw db size --tables --fields=name,data,index,size
     *     mw db size --size-format=mb
     *
     * @param string[] $args
     * @param array<string,string|bool> $assocArgs
     */
    public function size(array $args, array $assocArgs): void
    {
        $limit = $this->limit($assocArgs);
        $unit = isset($assocArgs['size-format']) ? (string) $assocArgs['size-format'] : null;
        if ($unit !== null && !isset(self::UNITS[$unit])) {
            Runner::error("Invalid size format '$unit'. Use one of: "
                . implode(', ', array_keys(self::UNITS)) . '.');
        }
        $db = $this->connection();
        $type = $db->getType();
        $tables = $this->sizes($db) ?? Runner::error("Unsupported database type '$type'.");
        if (empty($assocArgs['tables'])) {
            $total = [array_sum(array_column($tables, 0)), array_sum(array_column($tables, 1))];
            if ($unit !== null) {
                Runner::line((string) self::bytes(array_sum($total), $unit));
                return;
            }
            $tables = [$db->getDBname() => $total];
        }
        $rows = [];
        foreach (array_slice($tables, 0, $limit, true) as $name => [$data, $index]) {
            $rows[] = [
                'name' => (string) $name,
                'size' => self::bytes($data + $index, $unit),
                'data' => self::bytes($data, $unit),
                'index' => self::bytes($index, $unit),
            ];
        }
        Formatter::items($rows, $assocArgs, ['name', 'size']);
    }

    /**
     * Shows the database the wiki uses and whether the wiki can connect to it.
     *
     * Fails with exit code 1 if it can't connect.
     *
     * ## OPTIONS
     *
     * [--format=<format>]
     * : table, json, csv or yaml.
     *
     * [--fields=<fields>]
     * : Comma-separated fields to show: type, server, name, prefix, version, size, connected.
     *
     * [--field=<field>]
     * : Prints only the value of this field.
     *
     * ## EXAMPLES
     *
     *     mw db status
     *     mw db status --field=connected
     *
     * @param string[] $args
     * @param array<string,string|bool> $assocArgs
     */
    public function status(array $args, array $assocArgs): void
    {
        $db = $this->connection();
        // None of these connect; the connection's getServer() would. So they are reported even
        // when the database is down. Server 0 is the primary.
        $row = [
            'type' => $db->getType(),
            'server' => $this->services()->getDBLoadBalancerFactory()->getMainLB()
                ->getServerName(0),
            'name' => (string) $db->getDBname(),
            'prefix' => $db->tablePrefix(),
            'version' => '',
            'size' => '',
            'connected' => false,
        ];
        try {
            $row['version'] = $db->getServerVersion();
            $bytes = array_sum(array_map('array_sum', $this->sizes($db) ?? []));
            $row['size'] = isset(self::SIZES[$row['type']]) ? self::bytes($bytes) : '';
            $row['connected'] = true;
        } catch (DBConnectionError $error) {
            Formatter::item($row, $assocArgs);
            Runner::error(rtrim($error->getMessage(), '.') . '.');
        }
        Formatter::item($row, $assocArgs);
    }

    /**
     * Lists the tables of the wiki's database, sorted by name.
     *
     * Only tables with the wiki's table prefix, if it has one.
     *
     * ## OPTIONS
     *
     * [<table>...]
     * : Only tables that match one of these patterns. * matches any characters, e.g. 'page*'.
     *
     * [--limit=<n>]
     * : List at most this many tables.
     *
     * [--format=<format>]
     * : table, json, csv, yaml or count.
     *
     * ## EXAMPLES
     *
     *     mw db tables
     *     mw db tables 'user*' --format=json
     *
     * @param string[] $args
     * @param array<string,string|bool> $assocArgs
     */
    public function tables(array $args, array $assocArgs): void
    {
        $limit = $this->limit($assocArgs);
        $db = $this->connection();
        $names = [];
        foreach ($db->listTables(null, __METHOD__) as $name) {
            $matches = $args === [];
            foreach ($args as $pattern) {
                $matches = $matches || fnmatch($pattern, $name);
            }
            if ($matches && str_starts_with($name, $db->tablePrefix())) {
                $names[] = ['name' => $name];
            }
        }
        sort($names);
        Formatter::items(array_slice($names, 0, $limit), $assocArgs, ['name']);
    }

    /**
     * Prints the rows a statement returned, or how many rows it changed.
     *
     * @param array<string,string|bool> $assocArgs
     */
    private static function printResult(
        IResultWrapper|bool $result,
        IMaintainableDatabase $db,
        string $statement,
        array $assocArgs,
        Format $format
    ): void {

        // SQLite keeps the count of the last INSERT, UPDATE or DELETE for other statements.
        // Quoted text could look like a write.
        $unquoted = preg_replace('/\'[^\']*+\'|"[^"]*+"/', '', $statement) ?? $statement;
        $counted = preg_match(self::CHANGES, $unquoted) === 1;
        // Only a result with rows has columns on SQLite; on MySQL, every result has.
        if (
            $result instanceof IResultWrapper
            && ($result->getFieldNames() || (!$counted && preg_match(self::READS, $statement)))
        ) {
            $rows = [];
            foreach ($result as $row) {
                /** @var stdClass $row */
                $rows[] = (array) $row;
            }
            // MySQL also names the columns of an empty result; SQLite doesn't. A column named
            // like a number (SELECT 1) is an integer key in the rows.
            $columns = $rows ? array_keys($rows[0]) : $result->getFieldNames();
            $columns = array_map('strval', $columns);
            // Without columns, a table or CSV would be an empty line.
            $empty = $columns === [] && in_array($format, [Format::Table, Format::Csv], true);
            $empty || Formatter::items($rows, $assocArgs, $columns);
            return;
        }
        Runner::success($counted
            ? self::plural($db->affectedRows(), 'row') . ' affected.'
            : 'The statement ran.');
    }

    /**
     * The dump of the wiki's database; fails for PostgreSQL, which needs other client tools.
     */
    private function dump(): DatabaseDump
    {
        $db = $this->connection();
        in_array($db->getType(), ['mysql', 'sqlite'], true)
            || Runner::error('mw db export and import work with MySQL, MariaDB and SQLite.');
        return new DatabaseDump($this->services()->getMainConfig(), $db);
    }

    /**
     * A comma-separated list of table names, each of which must be one of $known.
     *
     * @param list<string> $known
     * @return list<string>
     */
    private static function tableList(string|bool $list, array $known): array
    {
        $names = array_values(array_filter(array_map('trim', explode(',', (string) $list))));
        foreach (array_diff($names, $known) as $name) {
            Runner::error("Unknown table '$name'. `mw db tables` lists them.");
        }
        return $names;
    }

    /**
     * The connection to the wiki's primary database.
     */
    private function connection(): IMaintainableDatabase
    {
        return $this->services()->getDBLoadBalancerFactory()->getMainLB()
            ->getMaintenanceConnectionRef(DB_PRIMARY);
    }

    /**
     * The data and index size in bytes of each table with the wiki's table prefix, by name, or
     * null if this database type isn't supported.
     *
     * @return array<string,array{int,int}>|null
     */
    private function sizes(IMaintainableDatabase $db): ?array
    {
        $sql = self::SIZES[$db->getType()] ?? null;
        $tables = [];
        // ponytail: no PostgreSQL query; add one when a PostgreSQL test wiki exists.
        $result = $sql === null ? [] : $db->query($sql, __METHOD__);
        foreach (is_iterable($result) ? $result : [] as $row) {
            /** @var stdClass $row */
            if (str_starts_with($row->name, $db->tablePrefix())) {
                $tables[$row->name] = [(int) $row->data, (int) $row->idx];
            }
        }
        ksort($tables, SORT_STRING);
        return $sql === null ? null : $tables;
    }

    /**
     * A size as a number in a unit, or readable like '6 MB' without one.
     */
    private static function bytes(int $bytes, ?string $unit = null): int|string
    {
        if ($unit !== null) {
            return (int) round($bytes / 1024 ** self::UNITS[$unit]);
        }
        $power = $bytes > 0 ? min(4, (int) floor(log($bytes, 1024))) : 0;
        // 1048575 bytes round to 1024 KB, which is 1 MB.
        $power += (int) ($power < 4 && round($bytes / 1024 ** $power) >= 1024);
        $name = strtoupper((string) array_search($power, self::UNITS, true));
        return round($bytes / 1024 ** $power) . " $name";
    }
}
