Feature: Maintain the MediaWiki installation

  Scenario: update-db asks before it updates the database
    Given a wiki
    When I run "echo n | mw core update-db"
    Then STDERR should contain:
      """
      Update the database? [y/n]
      """
    # update.php didn't run.
    And STDOUT should be:
      """
      """
    When I run "echo y | mw core update-db"
    Then STDOUT should contain:
      """
      Success: Updated the database.
      """

  Scenario: update-db passes --quiet on to update.php
    Given a wiki
    When I run "mw --quiet core update-db --yes"
    Then STDOUT should be:
      """
      """

  Scenario: update-db fails outside a wiki before it asks
    When I try "cd /tmp && echo y | mw core update-db 2>&1"
    Then the return code should be 1
    And STDOUT should be:
      """
      Error: This does not seem to be a MediaWiki installation. Pass --path=<path> or run mw inside one.
      """

  # A stand-in for the Module:Version source on mediawiki.org, which MW_CLI_TEST_EXTDIST makes the
  # test wiki ask for. It fills the wiki's version into the scenario's releases.lua: {current}, and
  # {next} for the next release of its branch.
  Scenario: check-update lists the newest release of the wiki's branch and the newest release
    Given a wiki
    And a file "/var/www/html/scenario/api.php" with:
      """
      <?php
      preg_match("/'MW_VERSION', '((\d+\.\d+)\.(\d+)[^']*)'/", file_get_contents('/var/www/html/includes/Defines.php'), $m);
      $lua = strtr((string) @file_get_contents(__DIR__ . '/releases.lua'), ['{current}' => $m[1], '{next}' => "$m[2]." . ($m[3] + 1)]);
      header('Content-Type: application/json');
      echo json_encode(['query' => ['pages' => [['revisions' => [['slots' => ['main' => ['content' => $lua]]]]]]]]);
      """
    And a file "/var/www/html/scenario/releases.lua" with:
      """
      local releases = {}
      releases["1.98.2"] = "2099-01-01"
      releases["{next}"] = "2099-01-01"
      releases["1.99.0"] = "2099-01-01"
      releases["1.98.3"] = "2099-01-01"
      """
    When I run "MW_CLI_TEST_EXTDIST=1 mw core check-update --format=csv"
    Then STDOUT should contain:
      """
      version,update_type,package_url
      1.99.0,major,https://releases.wikimedia.org/mediawiki/1.99/mediawiki-1.99.0.tar.gz
      """
    And STDOUT should contain:
      """
      ,minor,https://releases.wikimedia.org/mediawiki/
      """
    When I run "MW_CLI_TEST_EXTDIST=1 mw core check-update --minor --field=update_type"
    Then STDOUT should be:
      """
      minor
      """
    When I run "MW_CLI_TEST_EXTDIST=1 mw core check-update --major --field=version"
    Then STDOUT should be:
      """
      1.99.0
      """
    # The wiki's branch is missing from the list and older than the newest one, so it isn't
    # supported.
    Given a file "/var/www/html/scenario/releases.lua" with:
      """
      releases["1.99.0"] = "2099-01-01"
      """
    When I run "MW_CLI_TEST_EXTDIST=1 mw core check-update --minor 2>&1"
    Then STDOUT should be like:
      """
      Warning: MediaWiki 1.{id} is no longer supported.
      """
    # The wiki runs the newest release of its branch. A master build such as 1.48.0-alpha isn't
    # listed (the regex reads no suffix) and is newer than every release.
    Given a file "/var/www/html/scenario/releases.lua" with:
      """
      releases["{current}"] = "2099-01-01"
      releases["1.1.0"] = "2001-01-01"
      """
    When I run "MW_CLI_TEST_EXTDIST=1 mw core check-update 2>&1"
    Then STDOUT should be:
      """
      Success: MediaWiki is at the latest version.
      """
    When I run "MW_CLI_TEST_EXTDIST=1 mw core check-update --minor"
    Then STDOUT should be:
      """
      Success: MediaWiki is at the latest minor release.
      """
    When I run "MW_CLI_TEST_EXTDIST=1 mw core check-update --format=json"
    Then STDOUT should be:
      """
      []
      """
    When I run "MW_CLI_TEST_EXTDIST=1 mw core check-update --field=version"
    Then STDOUT should be:
      """
      """
    # A minor update, but no major one.
    Given a file "/var/www/html/scenario/releases.lua" with:
      """
      releases["{next}"] = "2099-01-01"
      """
    When I run "MW_CLI_TEST_EXTDIST=1 mw core check-update --major"
    Then STDOUT should be:
      """
      Success: There is no major update.
      """
    Given a file "/var/www/html/scenario/releases.lua" with:
      """
      return {}
      """
    When I try "MW_CLI_TEST_EXTDIST=1 mw core check-update"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: Can't read the MediaWiki releases from mediawiki.org.
      """
    Given a file "/var/www/html/scenario/api.php" with:
      """
      <?php
      http_response_code(503);
      """
    When I try "MW_CLI_TEST_EXTDIST=1 mw core check-update"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: Can't look up the MediaWiki releases:
      """

  # A stand-in release 1.2.3, served through MW_CLI_TEST_EXTDIST like the releases on
  # releases.wikimedia.org. Nobody can sign it with the release key, so the scenarios that compare
  # files run without gpgv, with only PHP's directory on the PATH.
  Scenario: verify-checksums passes when the wiki's files match the release
    Given a wiki
    When I run "mkdir -p /var/www/html/scenario/src/mediawiki-1.2.3/includes /var/www/html/scenario/releases/1.2 && cp /var/www/html/index.php /var/www/html/scenario/src/mediawiki-1.2.3/ && echo changed > /var/www/html/scenario/src/mediawiki-1.2.3/includes/Defines.php && tar -czf /var/www/html/scenario/releases/1.2/mediawiki-1.2.3.tar.gz -C /var/www/html/scenario/src mediawiki-1.2.3 && echo none > /var/www/html/scenario/releases/1.2/mediawiki-1.2.3.tar.gz.sig"
    And I run "MW_CLI_TEST_EXTDIST=1 PATH=/usr/local/bin mw core verify-checksums --version=1.2.3 --exclude=api.php,includes/Defines.php"
    Then STDOUT should be:
      """
      Success: MediaWiki installation verifies against checksums.
      """
    And STDERR should contain:
      """
      Warning: gpgv isn't installed, so the signature of MediaWiki 1.2.3 isn't checked.
      """
    # The tarball is cached, so the second run doesn't download it again.
    When I run "mv /var/www/html/scenario/releases/1.2 /var/www/html/scenario/gone"
    And I run "MW_CLI_TEST_EXTDIST=1 PATH=/usr/local/bin mw core verify-checksums --version=1.2.3 --exclude=includes/Defines.php --format=json"
    Then STDOUT should be:
      """
      []
      """

  Scenario: verify-checksums lists changed and missing files
    Given a wiki
    When I run "mkdir -p /var/www/html/scenario/src/mediawiki-1.2.3/includes /var/www/html/scenario/src/mediawiki-1.2.3/vendor /var/www/html/scenario/releases/1.2 && echo changed > /var/www/html/scenario/src/mediawiki-1.2.3/includes/Defines.php && echo new > /var/www/html/scenario/src/mediawiki-1.2.3/includes/MwCliGone.php && echo new > /var/www/html/scenario/src/mediawiki-1.2.3/includes/MwCliLongNameMwCliLongNameMwCliLongNameMwCliLongNameMwCliLongNameMwCliLongNameMwCliLongNameMwCliLongName.php && echo changed > /var/www/html/scenario/src/mediawiki-1.2.3/vendor/autoload.php && tar --format=pax -czf /var/www/html/scenario/releases/1.2/mediawiki-1.2.3.tar.gz -C /var/www/html/scenario/src mediawiki-1.2.3 && echo none > /var/www/html/scenario/releases/1.2/mediawiki-1.2.3.tar.gz.sig"
    And I try "MW_CLI_TEST_EXTDIST=1 PATH=/usr/local/bin mw core verify-checksums --version=1.2.3"
    Then the return code should be 1
    And STDERR should contain:
      """
      Warning: File doesn't verify against checksum: includes/Defines.php
      """
    And STDERR should contain:
      """
      Warning: File doesn't exist: includes/MwCliGone.php
      """
    And STDERR should contain:
      """
      Warning: File doesn't exist: includes/MwCliLongNameMwCliLongNameMwCliLongNameMwCliLongNameMwCliLongNameMwCliLongNameMwCliLongNameMwCliLongName.php
      """
    And STDERR should contain:
      """
      Error: MediaWiki installation doesn't verify against checksums.
      """
    # vendor/autoload.php differs too, but a directory can be left out.
    When I try "MW_CLI_TEST_EXTDIST=1 PATH=/usr/local/bin mw core verify-checksums --version=1.2.3 --exclude=vendor --format=count"
    Then the return code should be 1
    And STDOUT should be:
      """
      3
      """

  Scenario: verify-checksums removes a tarball only when its signature is bad
    Given a wiki
    When I run "mkdir -p /var/www/html/scenario/src/mediawiki-1.2.3 /var/www/html/scenario/releases/1.2 && cp /var/www/html/index.php /var/www/html/scenario/src/mediawiki-1.2.3/ && tar -czf /var/www/html/scenario/releases/1.2/mediawiki-1.2.3.tar.gz -C /var/www/html/scenario/src mediawiki-1.2.3 && echo none > /var/www/html/scenario/releases/1.2/mediawiki-1.2.3.tar.gz.sig"
    # gpgv can't read this signature, so it can't check the tarball, which stays in the cache.
    # The signature doesn't, so the next run downloads it again.
    And I try "MW_CLI_TEST_EXTDIST=1 mw core verify-checksums --version=1.2.3"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: Can't check the signature of MediaWiki 1.2.3: gpgv: no valid OpenPGP data found.
      """
    And I run "test -e /root/.mw/cache/mediawiki-1.2.3.tar.gz && test ! -e /root/.mw/cache/mediawiki-1.2.3.tar.gz.sig"
    # The release key's signature of another file, mediawiki-core-1.43.14.tar.gz: a bad signature.
    When I run "echo iF0EABECAB0WIQQdmIZ+gpgsj+Crwl+babMQnTu3sAUCayGiegAKCRCbabMQnTu3sFdzAKCHLz1aDUCIOl6LmJ8xy5LCaVmT5wCg8sVyDoYVEx6KKbzwF/xTgUlKxSw= | base64 -d > /root/.mw/cache/mediawiki-1.2.3.tar.gz.sig"
    And I try "MW_CLI_TEST_EXTDIST=1 mw core verify-checksums --version=1.2.3"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: MediaWiki 1.2.3 doesn't match its signature and was removed from the cache.
      """
    And I run "test ! -e /root/.mw/cache/mediawiki-1.2.3.tar.gz && test ! -e /root/.mw/cache/mediawiki-1.2.3.tar.gz.sig"

  Scenario: verify-checksums fails without a download or with a version that isn't a release
    Given a wiki
    When I try "MW_CLI_TEST_EXTDIST=1 mw core verify-checksums --version=1.2.4"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: Can't download MediaWiki
      """
    # The signature is there, the tarball isn't: no partial download stays in the cache.
    When I run "mkdir -p /var/www/html/scenario/releases/1.2 && echo none > /var/www/html/scenario/releases/1.2/mediawiki-1.2.3.tar.gz.sig"
    And I try "MW_CLI_TEST_EXTDIST=1 mw core verify-checksums --version=1.2.3"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: Can't download MediaWiki 1.2.3:
      """
    And I run "test ! -e /root/.mw/cache/mediawiki-1.2.3.tar.gz.part"
    # A tarball cut short must not pass as a release with fewer files.
    When I run "mkdir -p /var/www/html/scenario/src/mediawiki-1.2.3 && cp /var/www/html/index.php /var/www/html/scenario/src/mediawiki-1.2.3/ && tar -cz -C /var/www/html/scenario/src mediawiki-1.2.3 | head -c 300 > /var/www/html/scenario/releases/1.2/mediawiki-1.2.3.tar.gz"
    And I try "MW_CLI_TEST_EXTDIST=1 PATH=/usr/local/bin mw core verify-checksums --version=1.2.3"
    Then the return code should be 1
    And STDERR should contain:
      """
      mediawiki-1.2.3.tar.gz' is incomplete and was removed from the cache.
      """
    And I run "test ! -e /root/.mw/cache/mediawiki-1.2.3.tar.gz"
    When I try "mw core verify-checksums --version=1.43"
    Then STDERR should contain:
      """
      Error: '1.43' isn't the version of a MediaWiki release.
      """
    When I try "HOME=/proc mw core verify-checksums --version=1.2.3"
    Then STDERR should contain:
      """
      Error: Can't create '/proc/.mw/cache'.
      """

  # tests/docker/test-download runs mw from a test phar against a local server with stand-in
  # releases: 1.42.9 and 1.43.99 are listed as supported, 1.43.98 is only downloadable.
  Scenario: The newest release, the newest of a branch or a given release is downloaded
    When I run "sh /mw-cli/tests/docker/test-download ok --path=/tmp/mw-cli-download core download"
    Then STDOUT should be:
      """
      Downloading MediaWiki 1.43.99...
      Success: Downloaded MediaWiki 1.43.99 to '/tmp/mw-cli-download'.
      """
    And STDERR should contain:
      """
      Warning: gpgv isn't installed, so the signature of MediaWiki 1.43.99 isn't checked.
      """
    When I run "cat /tmp/mw-cli-download/includes/Defines.php"
    Then STDOUT should contain:
      """
      'MW_VERSION', '1.43.99'
      """
    When I try "mw --path=/tmp/mw-cli-download core download"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: '/tmp/mw-cli-download' isn't empty. Use --force to unpack into it anyway.
      """
    # A link at a file is replaced, not followed. A link, a file or a folder in the way stops the
    # download before it writes anything.
    When I run "echo victim > /tmp/mw-cli-download-victim && ln -sf /tmp/mw-cli-download-victim /tmp/mw-cli-download/index.php && mv /tmp/mw-cli-download/includes /tmp/mw-cli-download-includes && ln -s /tmp/mw-cli-download-includes /tmp/mw-cli-download/includes"
    And I try "sh /mw-cli/tests/docker/test-download ok --path=/tmp/mw-cli-download core download --force"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: '/tmp/mw-cli-download/includes' is a symbolic link. Remove it first.
      """
    When I run "test -L /tmp/mw-cli-download/index.php && unlink /tmp/mw-cli-download/includes && touch /tmp/mw-cli-download/includes"
    And I try "sh /mw-cli/tests/docker/test-download ok --path=/tmp/mw-cli-download core download --force"
    Then STDERR should contain:
      """
      Error: '/tmp/mw-cli-download/includes' isn't a directory.
      """
    When I run "unlink /tmp/mw-cli-download/includes && mv /tmp/mw-cli-download-includes /tmp/mw-cli-download/includes && unlink /tmp/mw-cli-download/includes/Defines.php && mkdir /tmp/mw-cli-download/includes/Defines.php"
    And I try "sh /mw-cli/tests/docker/test-download ok --path=/tmp/mw-cli-download core download --force"
    Then STDERR should contain:
      """
      Error: '/tmp/mw-cli-download/includes/Defines.php' is a directory.
      """
    When I run "rmdir /tmp/mw-cli-download/includes/Defines.php && sh /mw-cli/tests/docker/test-download ok --path=/tmp/mw-cli-download core download --force"
    And I run "cat /tmp/mw-cli-download-victim && test ! -L /tmp/mw-cli-download/index.php && ls -A /tmp/mw-cli-download"
    Then STDOUT should be:
      """
      victim
      includes
      index.php
      """
    When I run "echo mine > /tmp/mw-cli-download/LocalSettings.php"
    And I try "mw --path=/tmp/mw-cli-download core download --force"
    Then STDERR should contain:
      """
      Error: '/tmp/mw-cli-download' holds a wiki. Use mw core update to update it.
      """
    When I run "echo changed > /tmp/mw-cli-download/index.php && mv /tmp/mw-cli-download/LocalSettings.php /tmp/mw-cli-download/notes.txt"
    And I run "sh /mw-cli/tests/docker/test-download ok --path=/tmp/mw-cli-download core download --version=1.42 --force"
    Then STDOUT should contain:
      """
      Success: Downloaded MediaWiki 1.42.9 to '/tmp/mw-cli-download'.
      """
    When I run "cat /tmp/mw-cli-download/index.php /tmp/mw-cli-download/notes.txt"
    Then STDOUT should be:
      """
      <?php
      mine
      """
    When I run "cd /tmp && mkdir mw-cli-download-here && cd mw-cli-download-here && sh /mw-cli/tests/docker/test-download ok core download --version=1.43.98"
    Then STDOUT should contain:
      """
      Success: Downloaded MediaWiki 1.43.98 to '/tmp/mw-cli-download-here'.
      """
    # The path in mw.ini names a wiki, not where to download.
    When I run "mkdir -p /tmp/mw-cli-download-cfg/here && printf 'path = /var/www/html\n' > /tmp/mw-cli-download-cfg/mw.ini && cd /tmp/mw-cli-download-cfg/here && sh /mw-cli/tests/docker/test-download ok core download"
    Then STDOUT should contain:
      """
      Success: Downloaded MediaWiki 1.43.99 to '/tmp/mw-cli-download-cfg/here'.
      """
    When I try "sh /mw-cli/tests/docker/test-download ok --path=/tmp/mw-cli-download-other core download --version=1.9"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: MediaWiki 1.9 isn't a supported branch. Supported: 1.42, 1.43.
      """
    When I try "mw --path=/etc/hostname core download"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: '/etc/hostname' isn't a directory.
      """
    When I try "sh /mw-cli/tests/docker/test-download ok --path=/proc/mw-cli-download core download"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: Can't create '/proc/mw-cli-download'.
      """

  Scenario Outline: A failed download is reported
    When I try "sh /mw-cli/tests/docker/test-download <case> --path=/tmp/mw-cli-download core download"
    Then the return code should be 1
    And STDERR should contain:
      """
      <error>
      """

    Examples:
      | case     | error                                                                                                  |
      | down     | Error: Can't look up the MediaWiki releases: Can't download it: can't connect to localhost.           |
      | empty    | Error: Can't read the MediaWiki releases from mediawiki.org.                                           |
      | insecure | Error: Can't download MediaWiki 1.43.99: Can't download it: it redirects to 'http://localhost/', which isn't secure. |
      | loop     | Error: Can't download MediaWiki 1.43.99: Can't download it: it redirects too often, or nowhere.        |
      | gone     | Error: Can't download MediaWiki 1.43.99: Can't download it: the server answered with HTTP status 404.  |
      | short    | Error: Can't download MediaWiki 1.43.99: Can't download it: the connection ended early.                |

  Scenario: A redirect to the release is followed
    When I run "sh /mw-cli/tests/docker/test-download redirect --path=/tmp/mw-cli-download core download"
    Then STDOUT should contain:
      """
      Success: Downloaded MediaWiki 1.43.99 to '/tmp/mw-cli-download'.
      """

  # The test wiki's files without its LocalSettings.php, hard-linked, stand in for a download.
  Scenario: A downloaded MediaWiki is installed
    When I run "cp -al /var/www/html /tmp/mw-cli-install && mv /tmp/mw-cli-install/LocalSettings.php /tmp/mw-cli-install-settings.php"
    # A title that starts with - isn't an option, and --dbpath counts from the current directory.
    And I run "cd /tmp && printf 'Install-Admin-Secret-7\n' | mw --path=/tmp/mw-cli-install core install --url=https://wiki.example.org/w/ --title='-Install Test' --admin-user=Boss --lang=de --skins=Vector --dbtype=sqlite --dbpath=mw-cli-install-data --dbname=wiki"
    Then STDOUT should contain:
      """
      Success: Installed the wiki '-Install Test' at 'https://wiki.example.org/w/'.
      """
    When I run "grep -E '^(\$wgSitename|\$wgServer|\$wgScriptPath|\$wgLanguageCode|\$wgDBtype|\$wgSQLiteDataDir) |^wfLoadSkin' /tmp/mw-cli-install/LocalSettings.php"
    Then STDOUT should be:
      """
      $wgSitename = "-Install Test";
      $wgScriptPath = "/w";
      $wgServer = "https://wiki.example.org";
      $wgDBtype = "sqlite";
      $wgSQLiteDataDir = "/tmp/mw-cli-install-data";
      $wgLanguageCode = "de";
      wfLoadSkin( 'Vector' );
      """
    When I run "mw --path=/tmp/mw-cli-install user get Boss --field=groups"
    Then STDOUT should contain:
      """
      sysop
      """
    When I run "mw --path=/tmp/mw-cli-install core install --url=http://localhost --title=T --admin-user=A"
    Then STDOUT should be:
      """
      Success: The wiki in '/tmp/mw-cli-install' is installed already.
      """

  Scenario: An install that can't run is refused, and a failing installer is reported
    When I run "cp -al /var/www/html /tmp/mw-cli-install && mv /tmp/mw-cli-install/LocalSettings.php /tmp/mw-cli-install-settings.php && mkdir /tmp/mw-cli-install-empty"
    And I try "printf 'x\n' | mw --path=/tmp/mw-cli-install-empty core install --url=http://localhost --title=T --admin-user=A"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: '/tmp/mw-cli-install-empty' has no MediaWiki files. Run mw core download first.
      """
    When I try "printf 'x\n' | mw --path=/tmp/mw-cli-install core install --url=http://localhost --title=' ' --admin-user=A"
    Then STDERR should contain:
      """
      Error: --title needs a value.
      """
    When I try "printf 'x\n' | mw --path=/tmp/mw-cli-install core install --url=http://localhost --title=T --admin-user=0"
    Then STDERR should contain:
      """
      Error: --admin-user needs a value.
      """
    When I try "printf 'x\n' | mw --path=/tmp/mw-cli-install core install --url=wiki.example.org --title=T --admin-user=A"
    Then STDERR should contain:
      """
      Error: Invalid URL 'wiki.example.org'.
      """
    When I try "printf '\n' | mw --path=/tmp/mw-cli-install core install --url=http://localhost --title=T --admin-user=A"
    Then STDERR should contain:
      """
      Error: The administrator's password is empty.
      """
    When I try "script -qec 'mw --path=/tmp/mw-cli-install core install --url=http://localhost --title=T --admin-user=A' /dev/null"
    Then STDOUT should contain:
      """
      Error: The passwords are read from stdin: the administrator's on the first line, the database user's on the second. Pipe them in.
      """
    When I try "printf 'Install-Admin-Secret-7\nDb-Secret\n' | mw --path=/tmp/mw-cli-install core install --url=http://localhost --title=T --admin-user=A --dbhost=nonexistent.invalid --dbuser=wiki --dbprefix=mw_"
    Then the return code should be 1
    And STDOUT should contain:
      """
      Cannot access the database
      """
    And I run "test ! -e /tmp/mw-cli-install/LocalSettings.php"
