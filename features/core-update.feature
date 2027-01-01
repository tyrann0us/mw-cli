Feature: Update MediaWiki

  # The scenarios update a copy of the test wiki in /tmp/mw-cli-wiki, made of hard links: the
  # update replaces each file by a rename, so the test wiki keeps its own. release.sh turns the
  # copy into a tarball install of a release (a master build becomes one too) and makes two
  # stand-in releases, the copy's version and the next patch, with a few files each. The
  # scenarios change their sources in src/old and src/new, and pack.sh packs them. They're served
  # through MW_CLI_TEST_EXTDIST; nobody can sign them with the release keys, so the scenarios run
  # without gpgv, with only PHP's directory and mysqldump on the PATH.
  Background:
    Given a wiki
    And a file "/var/www/html/scenario/release.sh" with:
      """
      set -e
      W=/tmp/mw-cli-wiki S=/var/www/html/scenario
      cp -al /var/www/html $W
      rm -rf $W/.git $W/composer.local.json
      cur=$(sed -n "s/.*'MW_VERSION', '\([0-9]*\.[0-9]*\.[0-9]*\).*/\1/p" $W/includes/Defines.php)
      next=$(echo $cur | awk -F. '{print $1 "." $2 "." $3 + 1}')
      sed -i "s/'MW_VERSION', '[^']*'/'MW_VERSION', '$cur'/" $W/includes/Defines.php
      mkdir -p $S/src/mediawiki-$cur/includes $S/src/mediawiki-$cur/skins/Vector $S/src/mediawiki-$next/includes $S/releases/${cur%.*} $S/bin
      ln -s mediawiki-$cur $S/src/old && ln -s mediawiki-$next $S/src/new && ln -s /usr/bin/mysqldump $S/bin/
      cp $W/index.php $S/src/old/
      echo '<?php // gone' | tee $W/includes/MwCliGone.php > $S/src/old/includes/MwCliGone.php
      cp $W/skins/Vector/skin.json $S/src/old/skins/Vector/
      sed '$a // updated' $W/index.php > $S/src/new/index.php
      sed "s/'MW_VERSION', '$cur'/'MW_VERSION', '$next'/" $W/includes/Defines.php > $S/src/new/includes/Defines.php
      echo '<?php // new' > $S/src/new/includes/MwCliNew.php
      mkdir $S/src/new/includes/mwcli && echo '<?php // new' > $S/src/new/includes/mwcli/New.php
      cp $W/composer.json $S/src/new/
      # includes/Installer/ from MediaWiki 1.44 on.
      I=$(basename $(dirname $W/includes/*/SqliteInstaller.php)) && mkdir $S/src/new/includes/$I
      cp $W/includes/$I/SqliteInstaller.php $W/includes/$I/MysqlInstaller.php $S/src/new/includes/$I/
      printf '<?php echo json_encode(["query" => ["pages" => [["revisions" => [["slots" => ["main" => ["content" => "releases[\\"%s\\"] = \\"2099-01-01\\""]]]]]]]]);' $next > $S/api.php
      """
    And a file "/var/www/html/scenario/pack.sh" with:
      """
      set -e
      S=/var/www/html/scenario
      for dir in $(readlink $S/src/old $S/src/new); do
        branch=$(echo $dir | sed 's/mediawiki-\([0-9]*\.[0-9]*\).*/\1/')
        tar -czf $S/releases/$branch/$dir.tar.gz -C $S/src $dir
        echo none > $S/releases/$branch/$dir.tar.gz.sig
      done
      """
    And I run "sh /var/www/html/scenario/release.sh"

  Scenario: update replaces the files of the release and runs update.php
    When I run "sh /var/www/html/scenario/pack.sh"
    And I run "MW_CLI_TEST_EXTDIST=1 PATH=/usr/local/bin:/var/www/html/scenario/bin mw --path=/tmp/mw-cli-wiki core update --dry-run"
    Then STDOUT should contain:
      """
      Success: MediaWiki can be updated from
      """
    And STDERR should contain:
      """
      no longer bundles Vector, which stays at its current version.
      """
    # Older tarballs and backups, of which the 3 newest stay with the update's own. The time
    # orders the backups, so the newest is the one of the oldest version. Another wiki's backups
    # don't count. An unpacked copy that a stopped run left behind goes after a day.
    When I run "cd /root/.mw/cache && touch mediawiki-1.40.0.tar.gz mediawiki-1.40.0.tar.gz.sig mediawiki-1.41.0.tar.gz"
    And I run "mkdir /root/.mw/cache/mediawiki-1.40.0-0123abcd && touch -d '2 days ago' /root/.mw/cache/mediawiki-1.40.0-0123abcd"
    And I run "mkdir -p /root/.mw/backups/other/mediawiki-1.39.0-20190101000000 && cd /root/.mw/backups && mkdir -p tmp%2Fmw-cli-wiki/mediawiki-1.42.0-20200101000000 tmp%2Fmw-cli-wiki/mediawiki-1.41.0-20210101000000 tmp%2Fmw-cli-wiki/mediawiki-1.40.0-20220101000000"
    And I run "MW_CLI_TEST_EXTDIST=1 PATH=/usr/local/bin:/var/www/html/scenario/bin mw --path=/tmp/mw-cli-wiki core update --yes"
    Then STDOUT should contain:
      """
      Success: Updated MediaWiki from
      """
    And STDOUT should contain:
      """
      Making the wiki read-only...
      """
    And STDOUT should not contain:
      """
      read-only mode.
      """
    And I run "test ! -e /root/.mw/cache/mediawiki-1.40.0.tar.gz && test ! -e /root/.mw/cache/mediawiki-1.40.0.tar.gz.sig && test -e /root/.mw/cache/mediawiki-1.41.0.tar.gz"
    And I run "test ! -e /root/.mw/backups/*/mediawiki-1.42.0-20200101000000 && test -e /root/.mw/backups/*/mediawiki-1.41.0-20210101000000 && test -e /root/.mw/backups/other/mediawiki-1.39.0-20190101000000"
    And I run "! ls -d /root/.mw/cache/*/ 2>/dev/null"
    # The test wiki's own files stay as they were.
    And I run "grep -q updated /tmp/mw-cli-wiki/index.php && ! grep -q updated /var/www/html/index.php"
    And I run "test -e /tmp/mw-cli-wiki/includes/MwCliNew.php && test -e /tmp/mw-cli-wiki/includes/mwcli/New.php && test ! -e /tmp/mw-cli-wiki/includes/MwCliGone.php"
    And I run "test -e /root/.mw/backups/*/*/files/includes/MwCliGone.php && ls /root/.mw/backups/*/*/database.*"
    When I try "mw --path=/tmp/mw-cli-wiki site read-only is-active"
    Then the return code should be 1
    When I run "MW_CLI_TEST_EXTDIST=1 PATH=/usr/local/bin mw --path=/tmp/mw-cli-wiki core update"
    Then STDOUT should be:
      """
      Success: MediaWiki is at the latest minor release.
      """
    When I run "mw --path=/tmp/mw-cli-wiki core update --version=$(awk -F\' '/MW_VERSION/ {print $4}' /tmp/mw-cli-wiki/includes/Defines.php)"
    Then STDOUT should contain:
      """
      Success: MediaWiki is up to date at version 1.
      """

  Scenario: update puts the files back and leaves the wiki read-only if update.php fails
    When I run "mkdir /var/www/html/scenario/src/new/maintenance && echo '<?php exit(1);' > /var/www/html/scenario/src/new/maintenance/update.php && sh /var/www/html/scenario/pack.sh"
    And I try "MW_CLI_TEST_EXTDIST=1 PATH=/usr/local/bin mw --quiet --path=/tmp/mw-cli-wiki core update --skip-db-backup --yes"
    Then the return code should be 1
    And STDERR should contain:
      """
      . update.php failed. Its files are back at
      """
    And STDERR should contain:
      """
      , and the wiki is read-only. The backup is in
      """
    And STDOUT should not contain:
      """
      Success:
      """
    And I run "! grep -q updated /tmp/mw-cli-wiki/index.php && grep -q UpdateMediaWiki /tmp/mw-cli-wiki/maintenance/update.php"
    And I run "test ! -e /tmp/mw-cli-wiki/includes/MwCliNew.php && test -e /tmp/mw-cli-wiki/includes/MwCliGone.php"
    And I run "mw --path=/tmp/mw-cli-wiki site read-only is-active"
    # With LOCK, the failing update.php puts a directory where the read-only file goes. It also
    # makes a new file impossible to remove: sysfs, which has one of that name, is read-only.
    Given a file "/var/www/html/scenario/src/new/maintenance/update.php" with:
      """
      <?php
      getenv('LOCK') && mkdir(getenv('LOCK'));
      rename('/tmp/mw-cli-wiki/includes/mwcli', '/tmp/mw-cli-wiki/includes/mwcli-old');
      symlink('/sys/kernel', '/tmp/mw-cli-wiki/includes/mwcli');
      exit(1);
      """
    # Out of the cache, so the update downloads the release again.
    When I run "touch /var/www/html/scenario/src/new/includes/mwcli/uevent_seqnum && sh /var/www/html/scenario/pack.sh && mv /root/.mw/cache /tmp/mw-cli-wiki/old-cache"
    And I run "mw --path=/tmp/mw-cli-wiki site read-only deactivate"
    And I try "LOCK=$(mw --path=/tmp/mw-cli-wiki config get ReadOnlyFile) MW_CLI_TEST_EXTDIST=1 PATH=/usr/local/bin mw --path=/tmp/mw-cli-wiki core update --skip-db-backup --yes"
    Then the return code should be 1
    And STDERR should contain:
      """
      , but the wiki isn't read-only. The backup is in
      """
    And STDERR should contain:
      """
      . Not all of its files are back at
      """

  Scenario: The backup restores the database after a failed update, as the help describes
    # An update.php that renames a page, drops a table and adds one before it fails.
    Given a file "/var/www/html/scenario/src/new/maintenance/update.php" with:
      """
      <?php
      foreach (["UPDATE page SET page_title = 'Half' WHERE page_namespace = 0 AND page_title = 'Main_Page'", 'DROP TABLE updatelog', 'CREATE TABLE half (a INT)'] as $sql) {
          passthru('mw --path=/tmp/mw-cli-wiki db query ' . escapeshellarg($sql));
      }
      exit(1);
      """
    And a file "/var/www/html/scenario/title.sql" with:
      """
      SELECT page_title FROM page WHERE page_namespace = 0 AND page_title IN ('Main_Page', 'Half');
      """
    And a file "/var/www/html/scenario/restore.sh" with:
      """
      set -e
      cd /tmp/mw-cli-wiki
      B=$(echo /root/.mw/backups/*/*)
      if [ "$(mw config get DBtype)" = sqlite ]; then
        cp $B/database.sqlite $(mw config get SQLiteDataDir)/$(mw config get DBname).sqlite
      else
        cat $B/database.sql | mysql --host=db --user=root --password=root wiki
      fi
      mw site read-only deactivate
      mw cache flush
      """
    When I run "sh /var/www/html/scenario/pack.sh"
    And I try "MW_CLI_TEST_EXTDIST=1 PATH=/usr/local/bin:/var/www/html/scenario/bin mw --path=/tmp/mw-cli-wiki core update --yes"
    Then the return code should be 1
    And STDERR should contain:
      """
      , and the wiki is read-only. The backup is in
      """
    When I run "mw db query --field=page_title < /var/www/html/scenario/title.sql"
    Then STDOUT should be:
      """
      Half
      """
    When I run "sh /var/www/html/scenario/restore.sh"
    And I run "mw db query --field=page_title < /var/www/html/scenario/title.sql"
    Then STDOUT should be:
      """
      Main_Page
      """
    And I run "echo Restored | mw page update Main_Page"
    And I run "mw core update-db --yes"

  Scenario: update keeps read-only mode that someone switches on while it asks
    # Answers the question only once the wiki is read-only.
    Given a file "/var/www/html/scenario/answer.sh" with:
      """
      for i in $(seq 300); do grep -q y/n /tmp/mw-cli-wiki/prompt && break; sleep 0.1; done
      mw --path=/tmp/mw-cli-wiki site read-only activate --reason=Maintenance > /dev/null
      echo y
      """
    When I run "sh /var/www/html/scenario/pack.sh && touch /tmp/mw-cli-wiki/prompt"
    And I try "sh /var/www/html/scenario/answer.sh | MW_CLI_TEST_EXTDIST=1 PATH=/usr/local/bin mw --path=/tmp/mw-cli-wiki core update --skip-db-backup 2> /tmp/mw-cli-wiki/prompt; code=$?; cat /tmp/mw-cli-wiki/prompt >&2; exit $code"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: The wiki has become read-only, so update.php can't run. Make it editable first.
      """
    When I run "mw --path=/tmp/mw-cli-wiki site read-only status"
    Then STDOUT should be:
      """
      The wiki is read-only: Maintenance.
      """

  Scenario: update leaves the wiki editable if a step fails before update.php runs
    # A file where the directory of the backups goes, so the backup fails.
    When I run "sh /var/www/html/scenario/pack.sh && mkdir -p /root/.mw && touch /root/.mw/backups"
    And I try "MW_CLI_TEST_EXTDIST=1 PATH=/usr/local/bin:/var/www/html/scenario/bin mw --quiet --path=/tmp/mw-cli-wiki core update --yes"
    Then the return code should be 1
    And STDERR should contain:
      """
      . Can't create '/root/.mw/backups/
      """
    And STDERR should contain:
      """
      . Nothing was changed, and the wiki isn't read-only.
      """
    When I try "mw --path=/tmp/mw-cli-wiki site read-only is-active"
    Then the return code should be 1
    # A file that can't be read, so copying the files into the backup fails.
    When I run "mv /root/.mw/backups /tmp/mw-cli-wiki/no-backups && ln -s /proc/self/mem /tmp/mw-cli-wiki/includes/MwCliNew.php"
    And I try "MW_CLI_TEST_EXTDIST=1 PATH=/usr/local/bin:/var/www/html/scenario/bin mw --path=/tmp/mw-cli-wiki core update --yes"
    Then the return code should be 1
    And STDERR should contain:
      """
      . Nothing was changed, and the wiki isn't read-only. An incomplete backup is in '/root/.mw/backups/
      """
    And I run "ls /root/.mw/backups/*/*/database.*"
    # A directory where a file of the release goes, so replacing the files fails.
    When I run "unlink /tmp/mw-cli-wiki/includes/MwCliNew.php && mkdir -p /tmp/mw-cli-wiki/includes/MwCliNew.php/dir"
    And I try "MW_CLI_TEST_EXTDIST=1 PATH=/usr/local/bin mw --path=/tmp/mw-cli-wiki core update --skip-db-backup --yes"
    Then the return code should be 1
    And STDERR should contain:
      """
      , and the wiki isn't read-only. The backup is in
      """
    And I run "! grep -q updated /tmp/mw-cli-wiki/index.php && test -e /tmp/mw-cli-wiki/includes/MwCliGone.php"
    When I try "mw --path=/tmp/mw-cli-wiki site read-only is-active"
    Then the return code should be 1

  Scenario: update checks everything first and changes nothing if a check fails
    # A changed core file, a release that needs a newer PHP and database, an extension that
    # excludes the release, an installed extension that the release starts bundling, a directory
    # it can't write to (sysfs is read-only even for root), and a read-only wiki.
    Given a file "/var/www/html/scenario/break.sh" with:
      """
      set -e
      W=/tmp/mw-cli-wiki S=/var/www/html/scenario
      cp $W/index.php /tmp/x && echo '// changed' >> /tmp/x && mv /tmp/x $W/index.php
      sed -i 's/"php": "[^"]*"/"php": ">=99"/' $S/src/new/composer.json
      sed -i "s/minimumVersion = '[0-9.]*'/minimumVersion = '99.0'/; s/'MariaDB' => '[0-9.]*'/'MariaDB' => '99.0'/" $S/src/new/includes/*/*Installer.php
      cur=$(sed -n "s/.*'MW_VERSION', '\([^']*\)'.*/\1/p" $W/includes/Defines.php)
      sed -i "s/\"MediaWiki\": \"[^\"]*\"/\"MediaWiki\": \"<= $cur\"/" $W/extensions/UserMerge/extension.json
      ln -s /sys/kernel $W/extensions/MwCliReadOnly
      mkdir -p $S/src/new/extensions/MwCliReadOnly && echo x > $S/src/new/extensions/MwCliReadOnly/README
      mkdir -p $S/src/new/extensions/AbuseFilter && cp $W/extensions/AbuseFilter/extension.json $S/src/new/extensions/AbuseFilter/
      """
    When I run "sh /var/www/html/scenario/break.sh"
    And I run "sh /var/www/html/scenario/pack.sh"
    And I try "MW_CLI_TEST_READ_ONLY=Maintenance MW_CLI_TEST_EXTDIST=1 PATH=/usr/local/bin mw --quiet --path=/tmp/mw-cli-wiki core update --yes"
    Then the return code should be 1
    And STDERR should contain:
      """
      File doesn't verify against checksum: index.php
      The update would replace the changed files. Use --force to replace them anyway; the backup keeps them.
      The release needs PHP >=99, but this is PHP
      """
    And STDERR should contain:
      """
      The release needs
      """
    And STDERR should contain:
      """
      99.0 or later, but the database is
      """
    And STDERR should contain:
      """
      UserMerge needs MediaWiki <=
      """
    And STDERR should contain:
      """
      bundles extensions/AbuseFilter, which is already installed. Use --force to replace its files with those of the release.
      """
    And STDERR should contain:
      """
      Can't write to '/tmp/mw-cli-wiki/extensions/MwCliReadOnly'.
      """
    And STDERR should contain:
      """
      The wiki is read-only, so update.php can't run. Make it editable first.
      """
    And STDERR should contain:
      """
      Error: MediaWiki can't be updated to
      """
    And STDERR should contain:
      """
      Warning: gpgv isn't installed, so the signature of MediaWiki
      """
    And I run "grep -q changed /tmp/mw-cli-wiki/index.php && test ! -e /tmp/mw-cli-wiki/includes/MwCliNew.php && test ! -e /root/.mw/backups"

  Scenario: The backup of an SQLite database is one complete file
    # A connection whose change is only in the write-ahead log, and stays there because of its
    # open transaction, while the update runs. MySQL and MariaDB have no such log.
    Given a file "/var/www/html/scenario/hold.php" with:
      """
      <?php
      [, $file, $dir] = $argv;
      $db = new PDO("sqlite:$file", null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
      $db->exec("UPDATE page SET page_title = 'Only_in_log' WHERE page_namespace = 0 AND page_title = 'Main_Page'");
      $db->exec('BEGIN');
      $open = $db->query('SELECT * FROM page');
      $open->fetch();
      touch("$dir/held");
      for ($i = 0; $i < 6000 && !file_exists("$dir/done"); $i++) {
          usleep(100000);
      }
      """
    And a file "/var/www/html/scenario/check.php" with:
      """
      <?php
      $db = new PDO("sqlite:$argv[1]");
      foreach (['PRAGMA integrity_check', 'PRAGMA journal_mode', "SELECT page_title FROM page WHERE page_title = 'Only_in_log'"] as $sql) {
          echo $db->query($sql)->fetchColumn(), "\n";
      }
      """
    And a file "/var/www/html/scenario/backup.sh" with:
      """
      S=/var/www/html/scenario
      if [ "$(mw config get DBtype)" != sqlite ]; then
        printf 'database.sqlite\n600\nok\nwal\nOnly_in_log\n'
        exit
      fi
      D=$(mw config get SQLiteDataDir)/$(mw config get DBname).sqlite
      # However this ends, hold.php ends too.
      trap 'touch $S/done; wait' EXIT
      php -d auto_prepend_file= $S/hold.php $D $S > $S/hold.log 2>&1 &
      for i in $(seq 600); do test -e $S/held && break; sleep 0.1; done
      test -e $S/held || { cat $S/hold.log >&2; exit 1; }
      MW_CLI_TEST_EXTDIST=1 PATH=/usr/local/bin:$S/bin mw --quiet --path=/tmp/mw-cli-wiki core update --yes 2> $S/err || cat $S/err
      test -s $D-wal || echo 'The change is not in the log.'
      touch $S/done
      wait
      cd /root/.mw/backups/*/* && ls -d database.* && stat -c %a database.sqlite && php -d auto_prepend_file= $S/check.php database.sqlite
      """
    When I run "sh /var/www/html/scenario/pack.sh"
    And I run "sh /var/www/html/scenario/backup.sh"
    Then STDOUT should be:
      """
      database.sqlite
      600
      ok
      wal
      Only_in_log
      """

  Scenario: update checks for free disk space for the backup
    # A file of 2 MB that the new release drops, so the backup needs more space than unpacking it.
    When I run "head -c 2000000 /dev/zero | tee /tmp/mw-cli-wiki/includes/MwCliBig.php > /var/www/html/scenario/src/old/includes/MwCliBig.php"
    And I run "sh /var/www/html/scenario/pack.sh"
    And I run "MW_CLI_TEST_EXTDIST=1 HOME=/dev/shm PATH=/usr/local/bin:/var/www/html/scenario/bin mw --path=/tmp/mw-cli-wiki core update --dry-run"
    # The releases are in the cache now; 1 MB is left.
    And I run "dd if=/dev/zero of=/dev/shm/fill bs=1024 count=$(( $(df -k /dev/shm | awk 'NR == 2 {print $4}') - 1000 )) 2>/dev/null"
    And I try "MW_CLI_TEST_EXTDIST=1 HOME=/dev/shm PATH=/usr/local/bin:/var/www/html/scenario/bin mw --path=/tmp/mw-cli-wiki core update --dry-run"
    Then the return code should be 1
    And STDERR should contain:
      """
      '/dev/shm/.mw' needs
      """

  Scenario: update refuses git checkouts, Composer-managed vendor/, builds that aren't releases and older versions
    When I run "mkdir /tmp/mw-cli-wiki/.git"
    And I try "mw --path=/tmp/mw-cli-wiki core update"
    Then STDERR should contain:
      """
      Error: '/tmp/mw-cli-wiki' is a git checkout. Update it with git.
      """
    When I run "rmdir /tmp/mw-cli-wiki/.git && touch /tmp/mw-cli-wiki/composer.local.json"
    And I try "mw --path=/tmp/mw-cli-wiki core update"
    Then STDERR should contain:
      """
      Error: composer.local.json adds packages to vendor/, which the update would replace. Update MediaWiki with Composer.
      """
    When I run "mv /tmp/mw-cli-wiki/composer.local.json /tmp/mw-cli-wiki/composer.local.json.off"
    And I try "mw --path=/tmp/mw-cli-wiki core update --version=1.2.3"
    Then STDERR should contain:
      """
      Error: MediaWiki 1.2.3 isn't newer than
      """
    Given a file "/tmp/mw-cli-wiki/mw.ini" with:
      """
      keep = all
      """
    When I try "cd /tmp/mw-cli-wiki && MW_CLI_TEST_EXTDIST=1 mw core update"
    Then STDERR should contain:
      """
      Error: keep in the config file must be 0 or a larger number.
      """
    When I run "mv /tmp/mw-cli-wiki/mw.ini /tmp/mw-cli-wiki/mw.ini.off"
    # The list of supported releases lacks the wiki's branch.
    Given a file "/var/www/html/scenario/api.php" with:
      """
      <?php
      echo json_encode(['query' => ['pages' => [['revisions' => [['slots' => ['main' => ['content' => 'releases["1.99.0"] = "2099-01-01"']]]]]]]]);
      """
    When I try "MW_CLI_TEST_EXTDIST=1 mw --path=/tmp/mw-cli-wiki core update"
    Then STDERR should contain:
      """
      is no longer supported. Use --version to update to a supported release; `mw core check-update` lists them.
      """
    Given a file "/var/www/html/scenario/alpha.sh" with:
      """
      sed -i "s/'MW_VERSION', '[^']*'/'MW_VERSION', '1.99.0-alpha'/" /tmp/mw-cli-wiki/includes/Defines.php
      """
    When I run "sh /var/www/html/scenario/alpha.sh"
    And I try "mw --path=/tmp/mw-cli-wiki core update"
    Then STDERR should contain:
      """
      Error: MediaWiki 1.99.0-alpha isn't a release, so it can't be updated.
      """
