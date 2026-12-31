Feature: Show information about the wiki

  Scenario: Site info loads MediaWiki and reports the wiki
    When I run "mw site info --field=name"
    Then STDOUT should be:
      """
      Test Wiki
      """
    When I run "mw site info --fields=name,language --format=yaml"
    Then STDOUT should be:
      """
      ---
      name: Test Wiki
      language: en
      """
    When I run "mw site info --fields=name,language --format=csv"
    Then STDOUT should be:
      """
      Field,Value
      name,"Test Wiki"
      language,en
      """
    When I run "mw site info --format=json --fields=path"
    Then STDOUT should be:
      """
      {"path":"/var/www/html"}
      """

  Scenario: Site statistics are shown and rebuilt
    Given a file "/tmp/stats.sql" with:
      """
      UPDATE site_stats SET ss_good_articles = 98765432, ss_total_pages = 98765432, ss_total_edits = 98765432, ss_users = 98765432, ss_images = 98765432, ss_active_users = 0;
      """
    # An edit, so the rebuild finds an active user however old the test wiki is.
    When I run "echo Text | mw --user=Admin page create Stats"
    And I run "mw maint sql /tmp/stats.sql"
    And I run "mw site stats --format=json"
    Then STDOUT should be:
      """
      {"pages":98765432,"articles":98765432,"edits":98765432,"images":98765432,"users":98765432,"activeusers":0}
      """
    When I run "mw site stats --rebuild --field=images"
    Then STDOUT should be:
      """
      0
      """
    # Semantic MediaWiki adds pages, articles, edits and users of its own; {id} is any positive
    # number.
    When I run "mw site stats --fields=pages,edits,users,activeusers --format=csv"
    Then STDOUT should be like:
      """
      Field,Value
      pages,{id}
      edits,{id}
      users,{id}
      activeusers,{id}
      """
    When I run "mw site stats --format=json"
    Then STDOUT should not contain:
      """
      98765432
      """

  Scenario: Site info prints a box table on a terminal
    When I run "script -qec 'mw site info --fields=name' /dev/null"
    Then STDOUT should contain:
      """
      | name  | Test Wiki |
      """

  Scenario: Usage errors are reported before MediaWiki loads
    When I try "cd /tmp && mw site info --nope"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: Unknown parameter: --nope.
      """

  Scenario: The wiki is made read-only and editable again
    When I run "mw site read-only status"
    Then STDOUT should be:
      """
      The wiki isn't read-only.
      """
    When I try "mw site read-only is-active"
    Then the return code should be 1
    # MediaWiki ignores an empty lock file.
    When I try "mw site read-only activate --reason=' '"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: --reason needs a value.
      """
    When I run "mw site read-only activate --reason='Upgrading'"
    Then STDOUT should be:
      """
      Success: Activated read-only mode.
      """
    When I run "mw site read-only status && mw site read-only is-active"
    Then STDOUT should be:
      """
      The wiki is read-only: Upgrading.
      """
    When I try "echo x | mw page create Foo"
    Then the return code should be 1
    And STDERR should contain:
      """
      Upgrading
      """
    When I try "mw site read-only activate"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: The wiki is already read-only. Use --force to replace the reason.
      """
    When I run "mw site read-only activate --force && mw site read-only status"
    Then STDOUT should contain:
      """
      The wiki is read-only: The wiki is in read-only mode for maintenance.
      """
    When I run "mw site read-only deactivate"
    Then STDOUT should be:
      """
      Success: Deactivated read-only mode.
      """
    When I try "mw site read-only deactivate"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: The wiki isn't read-only through $wgReadOnlyFile.
      """
    When I run "echo x | mw page create Foo"
    And I run "MW_CLI_TEST_READ_ONLY='Set in LocalSettings' mw site read-only status"
    Then STDOUT should be:
      """
      The wiki is read-only: Set in LocalSettings.
      """
    When I run "MW_CLI_TEST_READ_ONLY='Back soon!' mw site read-only status"
    Then STDOUT should be:
      """
      The wiki is read-only: Back soon!
      """
    When I try "MW_CLI_TEST_READ_ONLY=Set mw site read-only deactivate"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: $wgReadOnly in LocalSettings.php decides whether the wiki is read-only.
      """
    When I try "MW_CLI_TEST_READ_ONLY=Set mw site read-only activate --force"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: $wgReadOnly in LocalSettings.php decides whether the wiki is read-only.
      """

  Scenario: Read-only mode fails if its file can't be written
    When I try "MW_CLI_TEST_UPLOAD_DIRECTORY=/proc/nope mw site read-only activate"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: Can't write '/proc/nope/lock_yBgMBwiR'.
      """
    # A directory in the place of the file: the rename fails, and the new file is removed.
    When I run "mkdir /var/www/html/images/lock_yBgMBwiR"
    And I try "mw site read-only activate"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: Can't write '/var/www/html/images/lock_yBgMBwiR'.
      """
    When I run "ls /var/www/html/images"
    Then STDOUT should be:
      """
      README
      lock_yBgMBwiR
      """

  Scenario: Site checks report the configuration and state of the wiki
    When I run "MW_CLI_TEST_CLOSED=1 mw site check --format=csv"
    Then STDOUT should be:
      """
      name,status,message
      captcha,success,"Anonymous visitors can't edit or create accounts."
      debug,success,"No debug output is shown to visitors."
      debug-log,success,"No log is written inside the wiki's directory."
      job-queue,success,"0 jobs are queued."
      read-only,success,"The wiki isn't read-only."
      secret-key,success,"$wgSecretKey is set."
      uploads,success,"The upload directory contains no PHP scripts."
      """
    When I run "mkdir -p /var/www/html/images/a/ab /var/www/html/images/cache /tmp/mw-cli-logs && touch /var/www/html/images/a/ab/Shell.php.png /var/www/html/images/x.PHP5 /var/www/html/images/cache/en.l10n.php"
    And I run "ln -sfn /tmp/mw-cli-logs /var/www/html/images/logs"
    And I try "MW_CLI_TEST_CACHE_DIRECTORY=/var/www/html/images/cache MW_CLI_TEST_DEBUG=all MW_CLI_TEST_DEBUG_LOG=images/a/../logs/debug.log MW_CLI_TEST_NO_SECRET_KEY=1 MW_CLI_TEST_READ_ONLY=Upgrading mw site check --format=csv"
    Then the return code should be 1
    And STDOUT should be:
      """
      name,status,message
      captcha,warning,"Anonymous visitors can edit and create accounts, and no captcha extension is loaded."
      debug,error,"$wgShowExceptionDetails, $wgShowDebug, $wgDebugComments and $wgDebugToolbar show debug output to visitors."
      debug-log,error,"Logs are written inside the wiki's directory, where visitors may download them: '/var/www/html/images/a/../logs/debug.log', '/var/www/html/images/mwcli.log'."
      job-queue,success,"0 jobs are queued."
      read-only,warning,"The wiki is read-only: Upgrading."
      secret-key,error,"$wgSecretKey isn't set."
      uploads,error,"The upload directory contains 2 PHP scripts, such as '/var/www/html/images/a/ab/Shell.php.png'."
      """
    And STDERR should contain:
      """
      Error: 4 checks report an error.
      """
    When I try "MW_CLI_TEST_DEBUG=1 mw site check secret-key debug --field=message"
    Then the return code should be 1
    And STDOUT should be:
      """
      $wgSecretKey is set.
      $wgDebugToolbar shows debug output to visitors.
      """
    And STDERR should contain:
      """
      Error: 1 check reports an error.
      """
    When I run "MW_CLI_TEST_DEBUG=cdn mw site check debug --field=status"
    Then STDOUT should be:
      """
      success
      """
    When I try "MW_CLI_TEST_DB_DOWN=1 mw site check job-queue --format=csv"
    Then the return code should be 1
    And STDOUT should contain:
      """
      job-queue,error,"The check failed:
      """
    When I try "mw site check debug nonsense"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: Invalid check 'nonsense'. Use one of: captcha, debug, debug-log, job-queue, read-only, secret-key, uploads.
      """

  Scenario: A long job queue makes the site check warn
    Given a file "/tmp/jobs.php" with:
      """
      $services = MediaWiki\MediaWikiServices::getInstance();
      $jobs = array_map(static fn () => $services->getJobFactory()->newJob('null', []), range(1, 1001));
      $services->getJobQueueGroup()->push($jobs);
      """
    When I run "mw maint eval < /tmp/jobs.php"
    And I run "mw site check job-queue --field=message"
    Then STDOUT should be:
      """
      1001 jobs are queued, more than 1000. Check that a job runner runs them.
      """
    When I run "mw job run --limit=1000"
    And I run "mw site check job-queue --field=message"
    Then STDOUT should be:
      """
      1 job is queued.
      """

  Scenario: Jobs that failed too often make the site check warn
    Given a file "/tmp/abandoned.php" with:
      """
      $services = MediaWiki\MediaWikiServices::getInstance();
      $services->getJobQueueGroup()->push($services->getJobFactory()->newJob('null', []));
      $queue = $services->getJobQueueGroup()->get('null');
      $db = Closure::bind(fn () => $this->getPrimaryDB(), $queue, get_class($queue))();
      $db->newUpdateQueryBuilder()->update('job')->set(['job_attempts' => 3, 'job_token' => 'mwcli'])->where(['job_cmd' => 'null'])->caller('test')->execute();
      """
    When I run "mw maint eval < /tmp/abandoned.php"
    And I run "mw site check job-queue --format=csv"
    Then STDOUT should be:
      """
      name,status,message
      job-queue,warning,"0 jobs are queued. 1 job failed too often to be run again."
      """

  Scenario: Folders the site check can't read make it warn
    When I run "su www-data -s /bin/sh -c 'MW_CLI_TEST_UPLOAD_DIRECTORY=/root mw site check uploads --field=message'"
    Then STDOUT should be:
      """
      Can't read '/root' to look for PHP scripts.
      """
    When I run "mkdir -m 700 /var/www/html/images/private"
    And I run "su www-data -s /bin/sh -c 'mw site check uploads --field=message'"
    Then STDOUT should be:
      """
      Can't read '/var/www/html/images/private' to look for PHP scripts.
      """
