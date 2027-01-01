Feature: Update extensions and skins

  Background:
    Given a wiki
    # A stand-in for mediawiki.org's ExtensionDistributor API, which MW_CLI_TEST_EXTDIST makes the
    # test wiki use. Its file names end with the first seven characters of the commit, as there.
    And a file "/var/www/html/scenario/api.php" with:
      """
      <?php
      $dist = 'https://extdist.wmflabs.org/dist/';
      $branches = static fn (string $url): array => [
          'REL1_43' => $url, 'REL1_47' => $url, 'master' => $url, 'source' => 'https://example.org/x.git',
      ];
      header('Content-Type: application/json');
      echo json_encode(['query' => ['extdistbranches' => [
          'extensions' => [
              'MwCliTestUp' => $branches("{$dist}extensions/MwCliTestUp-REL1_43-7777777.tar.gz"),
              'MwCliTestSame' => $branches("{$dist}extensions/MwCliTestSame-REL1_43-8888888.tar.gz"),
              'MwCliTestFork' => $branches("{$dist}extensions/MwCliTestFork-REL1_43-7777777.tar.gz"),
              'MwCliTestGit' => $branches("{$dist}extensions/MwCliTestGit-REL1_43-7777777.tar.gz"),
              'MwCliTestMaster' => ['master' => "{$dist}extensions/MwCliTestMaster-master-9999999.tar.gz"]
                  + $branches("{$dist}extensions/MwCliTestMaster-REL1_43-7777777.tar.gz"),
          ],
          'skins' => ['MwCliTestUpSkin' => $branches("{$dist}skins/MwCliTestUpSkin-REL1_43-7777777.tar.gz")],
      ]]]);
      """
    # The downloads, with the gitinfo.json of the new commit.
    And a file "/tmp/dist/MwCliTestUp/extension.json" with:
      """
      {"name": "MwCliTestUp", "version": "2.0.0", "manifest_version": 2}
      """
    And a file "/tmp/dist/MwCliTestUp/gitinfo.json" with:
      """
      {"remoteURL": "https://gerrit-replica.wikimedia.org/r/mediawiki/extensions/MwCliTestUp", "headSHA1": "7777777222222233333334444444555555566666\n"}
      """
    And a file "/tmp/dist/MwCliTestUpSkin/skin.json" with:
      """
      {"name": "MwCliTestUpSkin", "version": "2.0.0", "manifest_version": 2}
      """
    And a file "/tmp/dist/MwCliTestUpSkin/gitinfo.json" with:
      """
      {"remoteURL": "https://gerrit-replica.wikimedia.org/r/mediawiki/skins/MwCliTestUpSkin", "headSHA1": "7777777222222233333334444444555555566666\n"}
      """
    And a file "/tmp/dist/MwCliTestMaster/extension.json" with:
      """
      {"name": "MwCliTestMaster", "version": "3.0.0", "manifest_version": 2}
      """
    And a file "/tmp/dist/MwCliTestMaster/gitinfo.json" with:
      """
      {"remoteURL": "https://gerrit-replica.wikimedia.org/r/mediawiki/extensions/MwCliTestMaster", "headSHA1": "9999999222222233333334444444555555566666\n"}
      """
    And a file "/tmp/dist/pack.sh" with:
      """
      set -e
      mkdir -p /var/www/html/scenario/dist/extensions /var/www/html/scenario/dist/skins
      cd /tmp/dist
      tar czf /var/www/html/scenario/dist/extensions/MwCliTestUp-REL1_43-7777777.tar.gz MwCliTestUp
      tar czf /var/www/html/scenario/dist/extensions/MwCliTestMaster-master-9999999.tar.gz MwCliTestMaster
      tar czf /var/www/html/scenario/dist/skins/MwCliTestUpSkin-REL1_43-7777777.tar.gz MwCliTestUpSkin
      """
    And I run "sh /tmp/dist/pack.sh"
    # What is installed: an older download, the current one, a git checkout, and a copy from
    # elsewhere.
    And a file "/var/www/html/extensions/MwCliTestUp/extension.json" with:
      """
      {"name": "MwCliTestUp", "version": "1.0.0", "manifest_version": 2}
      """
    And a file "/var/www/html/extensions/MwCliTestUp/gitinfo.json" with:
      """
      {"remoteURL": "https://gerrit-replica.wikimedia.org/r/mediawiki/extensions/MwCliTestUp", "headSHA1": "1111111222222233333334444444555555566666\n"}
      """
    And a file "/var/www/html/extensions/MwCliTestSame/extension.json" with:
      """
      {"name": "MwCliTestSame", "version": "1.0.0", "manifest_version": 2}
      """
    And a file "/var/www/html/extensions/MwCliTestSame/gitinfo.json" with:
      """
      {"remoteURL": "https://gerrit-replica.wikimedia.org/r/mediawiki/extensions/MwCliTestSame", "headSHA1": "8888888222222233333334444444555555566666\n"}
      """
    And a file "/var/www/html/extensions/MwCliTestGit/extension.json" with:
      """
      {"name": "MwCliTestGit", "manifest_version": 2}
      """
    And a file "/var/www/html/extensions/MwCliTestGit/gitinfo.json" with:
      """
      {"remoteURL": "https://gerrit-replica.wikimedia.org/r/mediawiki/extensions/MwCliTestGit", "headSHA1": "1111111222222233333334444444555555566666\n"}
      """
    # A submodule has a .git file.
    And a file "/var/www/html/extensions/MwCliTestGit/.git" with:
      """
      gitdir: ../../.git/modules/MwCliTestGit
      """
    # mw writes a branch other than MediaWiki's into gitinfo.json when it downloads one.
    And a file "/var/www/html/extensions/MwCliTestMaster/extension.json" with:
      """
      {"name": "MwCliTestMaster", "manifest_version": 2}
      """
    And a file "/var/www/html/extensions/MwCliTestMaster/gitinfo.json" with:
      """
      {"remoteURL": "https://gerrit-replica.wikimedia.org/r/mediawiki/extensions/MwCliTestMaster", "branch": "master", "headSHA1": "5555555222222233333334444444555555566666\n"}
      """
    # A fork with a gitinfo.json of its own build.
    And a file "/var/www/html/extensions/MwCliTestFork/extension.json" with:
      """
      {"name": "MwCliTestFork", "manifest_version": 2}
      """
    And a file "/var/www/html/extensions/MwCliTestFork/gitinfo.json" with:
      """
      {"remoteURL": "https://git.example.org/MwCliTestFork", "headSHA1": "1111111222222233333334444444555555566666\n"}
      """
    And a file "/var/www/html/extensions/MwCliTestLocal/extension.json" with:
      """
      {"name": "MwCliTestLocal", "manifest_version": 2}
      """
    And a file "/var/www/html/skins/MwCliTestUpSkin/skin.json" with:
      """
      {"name": "MwCliTestUpSkin", "version": "1.0.0", "manifest_version": 2}
      """
    And a file "/var/www/html/skins/MwCliTestUpSkin/gitinfo.json" with:
      """
      {"remoteURL": "https://gerrit-replica.wikimedia.org/r/mediawiki/skins/MwCliTestUpSkin", "headSHA1": "1111111222222233333334444444555555566666\n"}
      """

  Scenario: The list shows which extensions and skins have an update
    When I run "MW_CLI_TEST_EXTDIST=1 mw extension list --fields=name,update,update_version --format=csv"
    Then STDOUT should contain:
      """
      MwCliTestFork,unavailable,
      MwCliTestGit,unavailable,
      MwCliTestLocal,unavailable,
      MwCliTestMaster,available,9999999
      MwCliTestSame,none,
      MwCliTestUp,available,7777777
      """
    When I run "MW_CLI_TEST_EXTDIST=1 mw extension list --update=available --field=name"
    Then STDOUT should be:
      """
      MwCliTestMaster
      MwCliTestUp
      """
    When I run "MW_CLI_TEST_EXTDIST=1 mw skin list --update=available --fields=name,version,update_version --format=csv"
    Then STDOUT should be:
      """
      name,version,update_version
      MwCliTestUpSkin,1.0.0,7777777
      """
    When I try "mw extension list --update=maybe"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: Invalid --update 'maybe'. Use one of: available, none, unavailable.
      """

  Scenario: Updates fail before they change anything
    # A link to a download shared with other wikis.
    Given I run "cp -R /var/www/html/extensions/MwCliTestUp /tmp/MwCliTestLinked"
    And I run "ln -s /tmp/MwCliTestLinked /var/www/html/extensions/MwCliTestLinked"
    When I try "mw extension update"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: Name an extension, or use --all.
      """
    When I try "MW_CLI_TEST_EXTDIST=1 mw extension update MwCliTestNowhere"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: Extension 'MwCliTestNowhere' isn't installed in '/var/www/html/extensions'.
      """
    When I try "MW_CLI_TEST_EXTDIST=1 mw extension update MwCliTestUp MwCliTestGit"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: Extension 'MwCliTestGit' can't be updated: it wasn't installed from mediawiki.org, or mediawiki.org has no download of it for
      """
    When I try "MW_CLI_TEST_EXTDIST=1 mw extension update --all --branch=REL1_10"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: mediawiki.org has no downloads for REL1_10.
      """
    When I try "MW_CLI_TEST_EXTDIST=1 mw extension update MwCliTestLinked"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: Extension 'MwCliTestLinked' can't be updated
      """
    When I try "MW_CLI_TEST_EXTDIST=1 mw extension update MwCliTestUp --branch=REL1_10"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: mediawiki.org has no downloads for REL1_10.
      """
    When I run "cat /var/www/html/extensions/MwCliTestUp/extension.json"
    Then STDOUT should contain:
      """
      "version": "1.0.0"
      """

  Scenario: Extensions and skins are updated to the download of their branch
    When I run "MW_CLI_TEST_EXTDIST=1 mw extension update --all --dry-run --format=csv"
    Then STDOUT should be:
      """
      name,version,update_version
      MwCliTestMaster,,9999999
      MwCliTestUp,1.0.0,7777777
      """
    When I run "MW_CLI_TEST_EXTDIST=1 mw extension update --all --dry-run --format=ids"
    Then STDOUT should be:
      """
      MwCliTestMaster MwCliTestUp
      """
    When I run "MW_CLI_TEST_EXTDIST=1 mw extension update MwCliTestSame"
    Then STDOUT should be:
      """
      Success: Extension 'MwCliTestSame' is up to date.
      """
    When I run "MW_CLI_TEST_EXTDIST=1 mw extension update --all"
    Then STDOUT should contain:
      """
      Updating extension 'MwCliTestMaster' (master)...
      """
    And STDOUT should contain:
      """
      Updating extension 'MwCliTestUp' (
      """
    And STDOUT should contain:
      """
      Success: Updated 2 of 2 extensions.
      """
    When I run "MW_CLI_TEST_EXTDIST=1 mw extension list --fields=name,version,update --format=csv"
    Then STDOUT should contain:
      """
      MwCliTestMaster,3.0.0,none
      """
    And STDOUT should contain:
      """
      MwCliTestUp,2.0.0,none
      """
    When I run "MW_CLI_TEST_EXTDIST=1 mw extension update --all"
    Then STDOUT should be:
      """
      Success: All extensions are up to date.
      """
    When I run "MW_CLI_TEST_EXTDIST=1 mw extension update --all --dry-run --format=count"
    Then STDOUT should be:
      """
      0
      """
    # MediaWiki's own branch isn't recorded.
    When I run "cat /var/www/html/extensions/MwCliTestUp/gitinfo.json"
    Then STDOUT should not contain:
      """
      "branch"
      """
    Given a file "/var/www/html/extensions/MwCliTestUp/gitinfo.json" with:
      """
      {"remoteURL": "https://gerrit-replica.wikimedia.org/r/mediawiki/extensions/MwCliTestUp", "headSHA1": "1111111222222233333334444444555555566666\n"}
      """
    When I run "MW_CLI_TEST_EXTDIST=1 mw extension update MwCliTestUp MwCliTestSame"
    Then STDOUT should contain:
      """
      Extension 'MwCliTestSame' is up to date.
      Updating extension 'MwCliTestUp' (
      """
    And STDOUT should contain:
      """
      Success: Updated 1 of 1 extensions.
      """
    And STDOUT should not contain:
      """
      Success: Extension
      """
    When I run "MW_CLI_TEST_EXTDIST=1 mw skin update MwCliTestUpSkin"
    Then STDOUT should contain:
      """
      Success: Updated 1 of 1 skins.
      """
    When I run "cat /var/www/html/skins/MwCliTestUpSkin/skin.json"
    Then STDOUT should contain:
      """
      "version": "2.0.0"
      """
