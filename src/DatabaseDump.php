<?php

declare(strict_types=1);

namespace MwCli;

use MediaWiki\Config\Config;
use MediaWiki\MainConfigNames;
use PDO;
use PDOException;
use Wikimedia\IPUtils;
use Wikimedia\Rdbms\DBQueryError;
use Wikimedia\Rdbms\IMaintainableDatabase;

/**
 * Dumps the wiki's database as SQL and loads such a dump, for `mw db export|import` and the
 * backup of `mw core update`.
 *
 * MySQL and MariaDB use their own clients, mysqldump and mysql, with the password in the
 * environment, which other users can't read, never in argv. For SQLite no client can be counted
 * on, so the dump is written and read here: one statement per line, so a line that ends with ;
 * ends a statement, and each value in its own storage class (see literal()).
 *
 * @internal
 */
final class DatabaseDump
{
    /** The last line of a complete dump, from mysqldump or from sqliteExport(). */
    private const COMPLETE = '-- Dump completed';
    private const UNWRITTEN = "the file can't be written";

    private ?PDO $pdo = null;

    /** The copy that an SQLite export reads, see sqliteExport(). */
    private ?PDO $snapshot = null;

    public function __construct(
        private readonly Config $config,
        private readonly IMaintainableDatabase $db
    ) {
    }

    /**
     * The tables with the wiki's table prefix, sorted. On SQLite without the shadow tables of a
     * full-text index, which creating the index makes again.
     *
     * @return list<string>
     */
    public function tables(): array
    {
        $tables = array_values(array_filter(
            $this->db->listTables(null, __METHOD__),
            fn (string $name): bool => str_starts_with($name, $this->db->tablePrefix())
        ));
        $virtual = array_filter($tables, fn (string $name): bool => $this->isVirtual($name));
        $tables = array_filter($tables, static function (string $name) use ($virtual): bool {
            foreach ($virtual as $index) {
                if (str_starts_with($name, "{$index}_")) {
                    return false;
                }
            }
            return true;
        });
        sort($tables);
        return $tables;
    }

    /**
     * Writes the tables to $file, or stdout for -; on MySQL and MariaDB no tables means the
     * whole database. Returns why it failed, without a period, or null if it worked; a failed
     * dump leaves no file. mysqldump has printed its own error then.
     *
     * @param list<string> $tables
     */
    public function export(array $tables, string $file): ?string
    {
        if ($file === '-') {
            return $this->dumpTo($tables, '-');
        }
        // Into a file next to the target, renamed over it when complete, so a failed export
        // keeps an older dump of the same name. The dump holds password hashes and tokens:
        // readable for its owner only.
        $temp = dirname($file) . '/.' . basename($file) . '.' . bin2hex(random_bytes(4));
        $umask = umask(0077);
        try {
            // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Reported by the caller.
            $failed = @touch($temp) ? $this->dumpTo($tables, $temp) : self::UNWRITTEN;
            // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Reported by the caller.
            return $failed ?? (@rename($temp, $file) ? null : self::UNWRITTEN);
        } finally {
            umask($umask);
            is_file($temp) && unlink($temp);
        }
    }

    /**
     * @param list<string> $tables
     */
    private function dumpTo(array $tables, string $file): ?string
    {
        return $this->db->getType() === 'sqlite'
            ? $this->sqliteDump($tables, $file)
            : $this->mysqldump($tables, $file);
    }

    /**
     * A consistent snapshot without locking InnoDB tables; the binary character set keeps text
     * as MediaWiki stored it.
     *
     * @param list<string> $tables
     */
    private function mysqldump(array $tables, string $file): ?string
    {
        $options = [
            '--single-transaction',
            '--no-tablespaces',
            '--default-character-set=binary',
        ];
        // MySQL 8's mysqldump reads column statistics, which MariaDB and older MySQL servers
        // don't have; MariaDB's mysqldump doesn't know the option.
        $help = (string) shell_exec('mysqldump --no-defaults --help 2>/dev/null');
        str_contains($help, 'column-statistics') && $options[] = '--column-statistics=0';
        $output = $file === '-' ? STDOUT : ['file', $file, 'w'];
        $command = [...$this->client('mysqldump', $options), ...$tables];
        return $this->run($command, [1 => $output]) ? null : 'mysqldump failed';
    }

    /**
     * @param list<string> $tables
     */
    private function sqliteDump(array $tables, string $file): ?string
    {
        // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Reported by the caller.
        $out = $file === '-' ? STDOUT : @fopen($file, 'wb');
        $failed = $out === false ? self::UNWRITTEN : $this->sqliteExport($tables, $out);
        // Closing flushes the last buffered data, which can fail too.
        return $file === '-' || $out === false || fclose($out) ? $failed : self::UNWRITTEN;
    }

    /**
     * Whether the dump in $file ends as a complete dump does, so a cut one isn't run: on MySQL a
     * failed import isn't rolled back.
     */
    public static function isComplete(string $file): bool
    {
        $in = fopen($file, 'rb') ?: Runner::error("Can't read '$file'.");
        fseek($in, -200, SEEK_END) === 0 || rewind($in);
        $tail = (string) stream_get_contents($in);
        fclose($in);
        return str_contains($tail, self::COMPLETE);
    }

    /**
     * Runs the statements of the dump in $file. Returns why it failed, without a period, or null
     * if it worked. The mysql client has printed its own error then.
     */
    public function import(string $file): ?string
    {
        if ($this->db->getType() !== 'sqlite') {
            $options = ['--default-character-set=binary'];
            $io = [0 => ['file', $file, 'r'], 1 => STDOUT];
            return $this->run($this->client('mysql', $options), $io) ? null : 'mysql failed';
        }
        $in = fopen($file, 'rb') ?: Runner::error("Can't read '$file'.");
        // All or nothing: a dump that fails halfway leaves the tables as they were.
        $this->db->startAtomic(__METHOD__, IMaintainableDatabase::ATOMIC_CANCELABLE);
        try {
            $this->db->sourceStream($in, null, null, __METHOD__);
        } catch (\Throwable $error) {
            $this->db->cancelAtomic(__METHOD__);
            return self::reason($error);
        } finally {
            fclose($in);
        }
        $this->db->endAtomic(__METHOD__);
        return null;
    }

    /**
     * What went wrong in the database, without a period. A query error's own message also holds
     * the query and the calling function.
     */
    public static function reason(\Throwable $error): string
    {
        return rtrim($error instanceof DBQueryError ? $error->error : $error->getMessage(), '.');
    }

    /**
     * The client's command line with the connection options, as MediaWiki reads $wgDBserver:
     * "host:/path" names a socket, else a host with an optional port, an IPv6 address in
     * brackets. No option file such as ~/.my.cnf is read: a password there would win over the
     * wiki's in the environment, and skip-comments would drop the last line of a dump that
     * import() looks for. --no-defaults only works as the first option; see run() for
     * ~/.mylogin.cnf, which it doesn't cover.
     *
     * @param list<string> $options
     * @return list<string>
     */
    private function client(string $binary, array $options): array
    {
        $server = (string) $this->setting('host', MainConfigNames::DBserver);
        $socket = str_contains($server, ':/') ? substr((string) strstr($server, ':/'), 1) : null;
        $server = $socket === null ? $server : (string) strstr($server, ':/', true);
        [$host, $port] = IPUtils::splitHostAndPort($server) ?: [$server, false];
        // PHP's socket for localhost, as the clients' own default can be another one.
        $server === 'localhost' && $socket ??= (string) ini_get('mysqli.default_socket');
        return array_values(array_filter([
            $binary,
            '--no-defaults',
            ...$options,
            '--user=' . $this->setting('user', MainConfigNames::DBuser),
            "--host=$host",
            $port !== false ? "--port=$port" : '',
            (string) $socket !== '' ? "--socket=$socket" : '',
            (string) $this->setting('dbname', MainConfigNames::DBname),
        ]));
    }

    /**
     * A connection setting of the primary database: from the first of $wgDBservers if the wiki
     * lists its servers there, as MediaWiki takes it, else from $wgDBserver and the like.
     * ponytail: $wgLBFactoryConf with several clusters isn't read.
     */
    private function setting(string $key, string $setting): mixed
    {
        $servers = $this->config->get(MainConfigNames::DBservers);
        $primary = is_array($servers) && is_array($servers[0] ?? null) ? $servers[0] : [];
        return $primary[$key] ?? $this->config->get($setting);
    }

    /**
     * @param list<string> $command
     * @param array<int,mixed> $io
     */
    private function run(array $command, array $io): bool
    {
        $password = (string) $this->setting('password', MainConfigNames::DBpassword);
        // MySQL's clients, unlike MariaDB's, read ~/.mylogin.cnf even with --no-defaults, and a
        // password there would win too. The variable names another file, here one that isn't there.
        $env = [
            'MYSQL_PWD' => $password,
            'MYSQL_TEST_LOGIN_FILE' => '/nonexistent/mylogin.cnf',
        ] + getenv();
        $pipes = [];
        $process = proc_open($command, $io + [2 => STDERR], $pipes, null, $env);
        return $process !== false && proc_close($process) === 0;
    }

    /**
     * Copies the SQLite database into the new file $copy, readable for its owner only. Returns why
     * it failed, without a period, or null if it worked. VACUUM INTO reads the database in one
     * short transaction and writes one file without a write-ahead log. Copying the files instead
     * could lose changes or tear the copy, as a checkpoint can move changes from the log into the
     * database meanwhile. It runs on a connection of its own, as VACUUM fails inside a
     * transaction. $command names the command in the error for an old SQLite.
     */
    public function copySqlite(string $copy, string $command): ?string
    {
        $umask = umask(0077);
        try {
            $result = $this->pdo()->query('SELECT sqlite_version()') ?: null;
            $version = (string) $result?->fetchColumn();
            // VACUUM refuses to run while a statement is open.
            $result?->closeCursor();
            version_compare($version, '3.27', '>=')
                || Runner::error("`$command` needs SQLite 3.27 or later, found $version.");
            $this->pdo()->exec('VACUUM INTO ' . $this->db->addQuotes($copy));
            // The copy starts in the default mode, so a wiki restored from it would lose WAL,
            // which MediaWiki's installer turns on.
            $mode = (string) ($this->column('PRAGMA journal_mode')[0] ?? 'delete');
            self::connect($copy)->exec("PRAGMA journal_mode = $mode");
            return null;
        } catch (PDOException $error) {
            return self::reason($error);
        } finally {
            umask($umask);
        }
    }

    /**
     * Writes each table: its schema, its rows and its indexes, from a copy, so writers wait for the
     * copy, not for the whole dump, which a read transaction would make them do without WAL. The
     * copy goes to $wgTmpDirectory and needs as much space as the database.
     *
     * @param list<string> $tables
     * @param resource $out
     */
    // phpcs:ignore Syde.Functions.ArgumentTypeDeclaration -- PHP has no type for resources.
    private function sqliteExport(array $tables, $out): ?string
    {
        $temp = (string) $this->config->get(MainConfigNames::TmpDirectory);
        $copy = "$temp/mw-cli-" . bin2hex(random_bytes(8)) . '.sqlite';
        try {
            $failed = $this->copySqlite($copy, 'mw db export');
            if ($failed !== null) {
                return $failed;
            }
            $this->snapshot = self::connect($copy);
            return $this->sqliteTables($tables, $out) ? null : self::UNWRITTEN;
        } catch (PDOException $error) {
            return self::reason($error);
        } finally {
            $this->snapshot = null;
            is_file($copy) && unlink($copy);
        }
    }

    /**
     * Writes each row as it's read, so a large table needn't fit into memory.
     *
     * @param list<string> $tables
     * @param resource $out
     */
    // phpcs:ignore Syde.Functions.ArgumentTypeDeclaration -- PHP has no type for resources.
    private function sqliteTables(array $tables, $out): bool
    {
        $written = true;
        $write = static function (string $line) use ($out, &$written): void {
            $written = $written && fwrite($out, "$line\n") === strlen($line) + 1;
        };
        foreach ($tables as $table) {
            $quoted = '"' . str_replace('"', '""', $table) . '"';
            $write("DROP TABLE IF EXISTS $quoted;");
            $write($this->schema('table', $table) . ';');
            // A full-text index keeps its rowid, which the table's columns don't include. Each
            // value comes with its storage class, which the literal keeps.
            $columns = [...($this->isVirtual($table) ? ['rowid'] : []), ...$this->columns($table)];
            $select = 'SELECT ' . implode(', ', array_map(
                static fn (string $column): string => "$column, typeof($column)",
                $columns
            )) . " FROM $quoted";
            $list = implode(', ', $columns);
            foreach ($this->rows($select, PDO::FETCH_NUM) as $row) {
                /** @var list<mixed> $row */
                $values = [];
                foreach (array_chunk($row, 2) as [$value, $type]) {
                    $values[] = self::literal($value, (string) $type);
                }
                $write("INSERT INTO $quoted ($list) VALUES (" . implode(', ', $values) . ');');
            }
            foreach ($this->indexes($table) as $index) {
                $write("$index;");
            }
            // The AUTOINCREMENT counter, which would otherwise restart after the highest ID left,
            // so new rows would take the IDs of deleted ones, such as those in the archive.
            $seq = $this->sequence($table);
            $name = $this->db->addQuotes($table);
            $seq === null || $write("DELETE FROM sqlite_sequence WHERE name = $name;");
            $seq === null || $write("INSERT INTO sqlite_sequence VALUES ($name, $seq);");
        }
        // The last line, which import() looks for, as mysqldump writes one.
        $write(self::COMPLETE);
        return $written;
    }

    /**
     * The CREATE statement of a table or index.
     */
    private function schema(string $type, string $name): string
    {
        $sql = 'SELECT sql FROM sqlite_master WHERE type = ' . $this->db->addQuotes($type)
            . ' AND name = ' . $this->db->addQuotes($name);
        $result = $this->pdo()->query($sql) ?: null;
        // No row gives false, which is no schema.
        return (string) $result?->fetchColumn();
    }

    /**
     * The rows a query returns.
     *
     * @return iterable<mixed>
     */
    private function rows(string $sql, int $mode = PDO::FETCH_OBJ): iterable
    {
        return $this->pdo()->query($sql, $mode) ?: [];
    }

    /**
     * The connection that reads: the snapshot while an export runs, else a connection to the
     * wiki's SQLite file of its own.
     */
    private function pdo(): PDO
    {
        $file = $this->setting('dbDirectory', MainConfigNames::SQLiteDataDir) . '/'
            . $this->setting('dbname', MainConfigNames::DBname) . '.sqlite';
        // PDO would create a missing file as an empty database.
        is_file($file) || Runner::error("Can't find the SQLite database '$file'.");
        $this->pdo ??= self::connect($file);
        return $this->snapshot ?? $this->pdo;
    }

    private static function connect(string $file): PDO
    {
        return new PDO("sqlite:$file", null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_TIMEOUT => 60,
        ]);
    }

    /**
     * The table's AUTOINCREMENT counter, if it has one.
     *
     */
    private function sequence(string $table): ?int
    {
        $exists = $this->schema('table', 'sqlite_sequence') !== '';
        $sql = 'SELECT seq FROM sqlite_sequence WHERE name = ' . $this->db->addQuotes($table);
        $seq = $exists ? ($this->column($sql)[0] ?? null) : null;
        return $seq === null ? null : (int) $seq;
    }

    /**
     * The values of one column of a query's rows.
     *
     * @return list<mixed>
     */
    private function column(string $sql, int $index = 0): array
    {
        $result = $this->pdo()->query($sql) ?: null;
        return array_values($result?->fetchAll(PDO::FETCH_COLUMN, $index) ?? []);
    }

    private function isVirtual(string $table): bool
    {
        return $this->db->getType() === 'sqlite'
            && str_starts_with($this->schema('table', $table), 'CREATE VIRTUAL TABLE');
    }

    /**
     * The quoted column names of a table.
     *
     * @return list<string>
     */
    private function columns(string $table): array
    {
        $sql = 'PRAGMA table_info(' . $this->db->addQuotes($table) . ')';
        return array_map(
            static fn (mixed $name): string => '"' . str_replace('"', '""', (string) $name) . '"',
            $this->column($sql, 1)
        );
    }

    /**
     * The CREATE statements of a table's own indexes; those of its primary and unique keys come
     * with the table.
     *
     * @return list<string>
     */
    private function indexes(string $table): array
    {
        $sql = "SELECT sql FROM sqlite_master WHERE type = 'index' AND sql IS NOT NULL"
            . ' AND tbl_name = ' . $this->db->addQuotes($table) . ' ORDER BY name';
        return array_map('strval', $this->column($sql));
    }

    /**
     * A value as an SQLite literal of its storage class, on one line.
     */
    private static function literal(mixed $value, string $type): string
    {
        return match ($type) {
            'null' => 'NULL',
            'integer' => (string) (int) $value,
            'real' => self::real((float) $value),
            'blob' => "X'" . bin2hex((string) $value) . "'",
            default => self::text((string) $value),
        };
    }

    /**
     * var_export() keeps every digit; SQLite reads 9e999 as infinity.
     */
    private static function real(float $value): string
    {
        return is_infinite($value) ? ($value > 0 ? '9e999' : '-9e999') : var_export($value, true);
    }

    /**
     * Text as a literal. A line break would split the statement, sourceStream() replaces /*_*\/
     * and {$…} even inside a quoted value, and bytes that aren't UTF-8 would be replaced on the
     * way: such text stays text through CAST of its bytes.
     */
    private static function text(string $value): string
    {
        $plain = preg_match('//u', $value) === 1
            && preg_match('/[\r\n\0]|\/\*|\{\$/', $value) !== 1;
        return $plain
            ? "'" . str_replace("'", "''", $value) . "'"
            : "CAST(X'" . bin2hex($value) . "' AS TEXT)";
    }
}
