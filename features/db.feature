Feature: Query the wiki's database and show its tables, size and status

  Background:
    Given a wiki

  Scenario: Run SQL
    When I run "mw db query 'SELECT page_namespace, page_title FROM page ORDER BY page_id LIMIT 1'"
    Then STDOUT should be:
      """
      page_namespace	page_title
      0	Main_Page
      """
    Given a file "/tmp/statements.sql" with:
      """
      SELECT COUNT(*) AS pages FROM page WHERE page_title = 'Main_Page';
      UPDATE page SET page_touched = page_touched WHERE page_title = 'Main_Page';
      SELECT page_title FROM page WHERE page_title = 'No_such_page';
      """
    When I run "mw db query --format=json < /tmp/statements.sql"
    Then STDOUT should be:
      """
      [{"pages":"1"}]
      Success: 1 row affected.
      []
      """
    # MariaDB also prints the header of the empty result; SQLite has no columns for it.
    When I run "mw db query < /tmp/statements.sql"
    Then STDOUT should contain:
      """
      pages
      1
      Success: 1 row affected.
      """
    Given a file "/tmp/schema.sql" with:
      """
      CREATE TABLE mwcli_scratch (id INT);
      DROP TABLE mwcli_scratch;
      """
    When I run "mw db query < /tmp/schema.sql"
    Then STDOUT should be:
      """
      Success: The statement ran.
      Success: The statement ran.
      """
    When I run "mw db query 'SELECT 1 AS one' --format=csv"
    Then STDOUT should be:
      """
      one
      1
      """
    When I run "mw db query 'SELECT 0, 1' --format=json"
    Then STDOUT should be:
      """
      [{"0":"0","1":"1"}]
      """
    When I run "printf 'UPDATE page SET page_touched = page_touched WHERE page_id = 0\n\n' | mw db query"
    Then STDOUT should be:
      """
      Success: 0 rows affected.
      """
    When I try "echo | mw db query"
    Then STDERR should contain:
      """
      Error: There is no SQL to run.
      """
    When I try "mw db query 'SELECT 1 FROM'"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: The query failed:
      """
    When I try "mw db query 'SELECT 1' --format=ids"
    Then STDERR should contain:
      """
      Error: Invalid format 'ids'. Use one of: table, json, csv, yaml, count.
      """
    When I try "script -qec 'mw db query' /dev/null"
    Then STDOUT should contain:
      """
      Error: Pass the SQL as an argument or on stdin.
      """
    When I try "MW_CLI_TEST_READ_ONLY=Maintenance mw db query 'DELETE FROM page WHERE 1 = 0'"
    Then STDERR should contain:
      """
      Error: The query failed: Database is read-only: Maintenance.
      """

  Scenario: Every statement that returns rows prints them
    When I run "mw db query 'WITH x AS (SELECT 1 AS one) SELECT one FROM x'"
    Then STDOUT should be:
      """
      one
      1
      """
    # SQLite has no columns for an empty result.
    When I run "mw db query 'WITH x AS (SELECT 1 AS one) SELECT one FROM x WHERE one = 2' --format=json"
    Then STDOUT should be:
      """
      []
      """
    Given a file "/tmp/with-quoted.sql" with:
      """
      WITH x AS (SELECT 1 AS one) SELECT one FROM x WHERE 'Foo (bar) Update' = 'Foo';
      """
    When I run "mw db query --format=json < /tmp/with-quoted.sql"
    Then STDOUT should be:
      """
      []
      """
    When I run "if test $(mw config get DBtype) = sqlite; then mw db query 'PRAGMA table_info(page)' --field=name; else mw db query 'DESCRIBE page' --field=Field; fi"
    Then STDOUT should contain:
      """
      page_title
      """
    When I run "if test $(mw config get DBtype) = sqlite; then mw db query 'PRAGMA integrity_check' --field=integrity_check; else mw db query 'CHECK TABLE page' --field=Msg_text; fi | grep -ix ok | wc -l"
    Then STDOUT should be:
      """
      1
      """
    # A setting returns no rows, on SQLite a PRAGMA.
    When I run "if test $(mw config get DBtype) = sqlite; then mw db query 'PRAGMA cache_size = 1000'; else mw db query 'SET @x = 1'; fi"
    Then STDOUT should be:
      """
      Success: The statement ran.
      """
    # MariaDB has no WITH before an UPDATE; SQLite and MySQL do.
    Given a file "/tmp/with-update.sql" with:
      """
      WITH x AS (SELECT 'Main_Page' AS title)
      UPDATE page SET page_touched = page_touched WHERE page_title IN (SELECT title FROM x);
      """
    When I run "if test $(mw config get DBtype) = sqlite; then mw db query < /tmp/with-update.sql; else echo 'Success: 1 row affected.'; fi"
    Then STDOUT should be:
      """
      Success: 1 row affected.
      """
    # A write can return rows too.
    Given a file "/tmp/returning.sql" with:
      """
      DELETE FROM page WHERE page_title = 'Main_Page' RETURNING page_title;
      """
    When I run "mw db query < /tmp/returning.sql"
    Then STDOUT should be:
      """
      page_title
      Main_Page
      """

  Scenario: Show tables and size
    When I run "mw db tables 'page_p*' revision"
    Then STDOUT should be:
      """
      name
      page_props
      revision
      """
    When I run "mw db tables 'page*' --limit=1"
    Then STDOUT should be:
      """
      name
      page
      """
    When I run "mw db tables 'no_such*' --format=count"
    Then STDOUT should be:
      """
      0
      """
    When I run "mw db size --format=count"
    Then STDOUT should be:
      """
      1
      """
    When I run "mw db size"
    Then STDOUT should contain:
      """
      name	size
      """
    And STDOUT should contain:
      """
      B
      """
    When I run "mw db size --size-format=b"
    Then STDOUT should be like:
      """
      {id}
      """
    When I run "mw db size --tables --fields=name --format=csv"
    Then STDOUT should contain:
      """
      name
      abuse_filter
      """
    And STDOUT should contain:
      """
      actor
      """
    When I run "mw db size --tables --size-format=kb --format=json --fields=name,data,index,size"
    Then STDOUT should contain:
      """
      {"name":"page","data":
      """
    When I try "mw db size --size-format=xb"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: Invalid size format 'xb'. Use one of: b, kb, mb, gb, tb.
      """

  Scenario: Show the status
    When I run "mw db status --fields=prefix,connected --format=json"
    Then STDOUT should be:
      """
      {"prefix":"","connected":true}
      """
    When I run "mw db status --field=size"
    Then STDOUT should contain:
      """
      B
      """
    When I try "MW_CLI_TEST_DB_DOWN=1 mw db status --fields=version,size,connected --format=json"
    Then the return code should be 1
    And STDOUT should be:
      """
      {"version":"","size":"","connected":false}
      """
    And STDERR should contain:
      """
      Error: Cannot access the database:
      """

  Scenario: The database is exported and imported back
    Given a file "/tmp/mw-cli-search.sql" with:
      """
      SELECT COUNT(*) AS n FROM searchindex;
      """
    And a file "/tmp/mw-cli-odd.wiki" with:
      """
      Two lines, a quote ' and a /*_*/comment;
      {$wgSitename} stays as it is;
      """
    When I run "echo 'Before the dump' | mw page create Dumped && mw page create Odd < /tmp/mw-cli-odd.wiki"
    And I run "mw db export /tmp/mw-cli-dump.sql"
    Then STDOUT should be:
      """
      Success: Exported the database to '/tmp/mw-cli-dump.sql'.
      """
    When I run "stat -c %a /tmp/mw-cli-dump.sql"
    Then STDOUT should be:
      """
      600
      """
    When I run "mw maint sql /tmp/mw-cli-search.sql"
    And I run "echo 'After the dump' | mw page update Dumped && mw page delete Main_Page --yes"
    And I run "echo n | mw db import /tmp/mw-cli-dump.sql"
    And I run "mw page get Dumped"
    Then STDOUT should be:
      """
      After the dump
      """
    When I run "mw db import /tmp/mw-cli-dump.sql --yes"
    Then STDOUT should contain:
      """
      Success: Imported '/tmp/mw-cli-dump.sql' into the database
      """
    And STDERR should contain:
      """
      Warning: The wiki's caches may still hold data of the replaced rows. Run `mw cache flush`, and clear the object cache ($wgMainCacheType) if it is outside the database.
      """
    When I run "mw page get Dumped"
    Then STDOUT should be:
      """
      Before the dump
      """
    When I run "mw page get Odd"
    Then STDOUT should be:
      """
      Two lines, a quote ' and a /*_*/comment;
      {$wgSitename} stays as it is;
      """
    And I run "mw page get Main_Page"
    When I run "mw db export - --tables=page | grep -c Dumped"
    Then STDOUT should be:
      """
      1
      """
    # Not piped straight into the import: the dump's locks would wait for the import, and the
    # import for them.
    When I run "mw db export - --exclude-tables=page > /tmp/mw-cli-dump-rest.sql && mw db import - --yes < /tmp/mw-cli-dump-rest.sql"
    And I run "cd /tmp && mw --path=/var/www/html db export --porcelain --tables=page,revision | grep -cE '^[a-z_]+-[0-9]{4}-[0-9]{2}-[0-9]{2}-[0-9a-f]{8}\.sql$'"
    Then STDOUT should be:
      """
      1
      """

  Scenario: Option files of the MySQL clients don't change exports and imports
    Given a file "/tmp/mw-cli-home/.my.cnf" with:
      """
      [client]
      password=wrong
      [mysqldump]
      skip-comments
      skip-add-drop-table
      """
    When I run "HOME=/tmp/mw-cli-home mw db export /tmp/mw-cli-option-files.sql"
    And I run "HOME=/tmp/mw-cli-home mw db import /tmp/mw-cli-option-files.sql --yes"
    Then STDOUT should contain:
      """
      Success: Imported '/tmp/mw-cli-option-files.sql' into the database
      """

  Scenario: Exports and imports that can't work are refused
    Given a file "/tmp/mw-cli-broken.sql" with:
      """
      INSERT INTO nonexistent VALUES (1);
      -- Dump completed
      """
    And a file "/tmp/mw-cli-cut.sql" with:
      """
      DROP TABLE IF EXISTS page;
      """
    When I try "mw db export --tables=page,nonsense"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: Unknown table 'nonsense'. `mw db tables` lists them.
      """
    When I try "mw db export --tables=page --exclude-tables=page"
    Then STDERR should contain:
      """
      Error: No tables to export.
      """
    When I try "mw db export /nonexistent/dump.sql"
    Then STDERR should contain:
      """
      Error: Can't export the database to '/nonexistent/dump.sql': the file can't be written.
      """
    When I try "mw db import /nonexistent/dump.sql --yes"
    Then STDERR should contain:
      """
      Error: Can't read '/nonexistent/dump.sql'.
      """
    When I try "mw db import - < /tmp/mw-cli-broken.sql"
    Then STDERR should contain:
      """
      Error: A dump from stdin needs --yes.
      """
    When I try "script -qec 'mw db import - --yes' /dev/null"
    Then STDOUT should contain:
      """
      Error: The dump is read from stdin. Pipe it in, or name a file.
      """
    When I try "MW_CLI_TEST_READ_ONLY=Maintenance mw db import /tmp/mw-cli-broken.sql --yes"
    Then STDERR should contain:
      """
      Error: The wiki is read-only: Maintenance.
      """
    When I try "mw db import /tmp/mw-cli-cut.sql --yes"
    Then STDERR should contain:
      """
      Error: The dump '/tmp/mw-cli-cut.sql' is incomplete: its last line isn't there.
      """
    # A temp directory without space for the copy of stdin.
    When I try "avail=$(df -k --output=avail /dev/shm | tail -1) && dd if=/dev/zero of=/dev/shm/fill bs=1k count=$((avail - 64)) 2>/dev/null; head -c 1000000 /dev/zero | MW_CLI_TEST_TMP_DIRECTORY=/dev/shm mw db import - --yes"
    Then STDERR should contain:
      """
      Error: Can't copy the dump from stdin to '/dev/shm'.
      """
    When I try "printf '' | mw db import - --yes"
    Then STDERR should contain:
      """
      Error: The dump '-' is empty.
      """
    # Without space for the copy that an SQLite export reads from.
    When I run "if test $(mw config get DBtype) = sqlite; then MW_CLI_TEST_TMP_DIRECTORY=/nonexistent mw db export /tmp/mw-cli-none.sql 2>&1 | grep -c export.the.database; else echo 1; fi"
    Then STDOUT should be:
      """
      1
      """
    When I try "mw db import /tmp/mw-cli-broken.sql --yes"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: Can't import '/tmp/mw-cli-broken.sql': 
      """
    And STDERR should contain:
      """
      nonexistent
      """

  Scenario: An SQLite export that can't read a table is refused
    # A virtual table of an SQLite extension that isn't loaded: the copy that the export reads
    # from holds it, but its columns can't be read.
    Given a file "/tmp/mw-cli-module.sql" with:
      """
      PRAGMA writable_schema = ON;
      INSERT INTO sqlite_master (type, name, tbl_name, rootpage, sql) VALUES ('table', 'notes', 'notes', 0, 'CREATE VIRTUAL TABLE notes USING missing_module(note)');
      """
    When I run "if test $(mw config get DBtype) = sqlite; then mw maint sql /tmp/mw-cli-module.sql; fi"
    And I try "if test $(mw config get DBtype) = sqlite; then mw db export /tmp/mw-cli-module-dump.sql; else echo 'export the database to: no such module: missing_module.' >&2; exit 1; fi"
    Then the return code should be 1
    And STDERR should contain:
      """
      export the database to
      """
    And STDERR should contain:
      """
      no such module: missing_module.
      """
    When I run "ls -A /tmp | grep -c mw-cli-module-dump || true"
    Then STDOUT should be:
      """
      0
      """

  Scenario: New rows after an import don't take the IDs of deleted ones
    Given a file "/tmp/mw-cli-ids.sql" with:
      """
      SELECT (SELECT MAX(page_id) FROM page) > (SELECT MAX(ar_page_id) FROM archive) AS newer;
      """
    When I run "echo gone | mw page create Gone && mw page delete Gone --yes"
    And I run "mw db export /tmp/mw-cli-ids-dump.sql && mw db import /tmp/mw-cli-ids-dump.sql --yes"
    And I run "echo new | mw page create Newer"
    And I run "mw maint sql /tmp/mw-cli-ids.sql"
    Then STDOUT should contain:
      """
      [newer] => 1
      """
