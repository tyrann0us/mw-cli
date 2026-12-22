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
      Success: MediaWiki is at the latest version.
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
