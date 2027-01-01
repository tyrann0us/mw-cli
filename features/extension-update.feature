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

  Scenario: An update keeps the old versions as backups
    # With a local change and a link in the old version, and one whose version has a slash.
    Given a file "/var/www/html/extensions/MwCliTestUp/extension.json" with:
      """
      {"name": "MwCliTestUp", "version": "1.0/beta 2", "manifest_version": 2}
      """
    And a file "/var/www/html/extensions/MwCliTestUp/local.txt" with:
      """
      local change
      """
    And I run "chmod 640 /var/www/html/extensions/MwCliTestUp/local.txt && ln -s ../MwCliTestSame /var/www/html/extensions/MwCliTestUp/link"
    When I run "MW_CLI_TEST_EXTDIST=1 mw extension update --all"
    Then STDOUT should contain:
      """
      Backing up extension 'MwCliTestMaster'...
      Backing up extension 'MwCliTestUp'...
      Success: Updated 2 of 2 extensions. The backups are in '/root/.mw/backups/var%2Fwww%2Fhtml/extensions'.
      """
    # MwCliTestMaster has no version, so its commit is in the name.
    When I run "cd /root/.mw/backups/var%2Fwww%2Fhtml && ls -d */*/* | sed 's/-[0-9]\{14\}$/-TIME/'"
    Then STDOUT should be:
      """
      extensions/MwCliTestMaster/MwCliTestMaster-5555555-TIME
      extensions/MwCliTestUp/MwCliTestUp-1.0%2Fbeta%202-TIME
      """
    When I run "cd /root/.mw/backups/*/extensions/MwCliTestUp/*/ && cat local.txt && stat -c %a local.txt && readlink link && stat -c %a /root/.mw/backups/*/extensions/MwCliTestUp"
    Then STDOUT should be:
      """
      local change
      640
      ../MwCliTestSame
      700
      """
    And I run "test ! -e /var/www/html/extensions/MwCliTestUp/local.txt && test -e /var/www/html/extensions/MwCliTestSame/extension.json"
    # Back to the old version, as the help describes.
    When I run "mv /var/www/html/extensions/MwCliTestUp /var/www/html/scenario/ && cp -Rp /root/.mw/backups/*/extensions/MwCliTestUp/MwCliTestUp-* /var/www/html/extensions/MwCliTestUp"
    And I run "MW_CLI_TEST_EXTDIST=1 mw extension list --update=available --fields=name,version --format=csv"
    Then STDOUT should be:
      """
      name,version
      MwCliTestUp,"1.0/beta 2"
      """
    When I run "MW_CLI_TEST_EXTDIST=1 mw skin update MwCliTestUpSkin | sed 's/-[0-9]\{14\}/-TIME/'"
    Then STDOUT should contain:
      """
      Success: Updated 1 of 1 skins. The backup is in '/root/.mw/backups/var%2Fwww%2Fhtml/skins/MwCliTestUpSkin/MwCliTestUpSkin-1.0.0-TIME'.
      """
    And I run "grep -q 1.0.0 /root/.mw/backups/*/skins/MwCliTestUpSkin/*/skin.json"

  Scenario: An update removes only the oldest backups of the same extension
    # Older backups, one of them a link, and what has to stay: other extensions whose names start
    # alike, a skin of the same name, MediaWiki, another wiki, and what isn't a backup.
    Given a file "/var/www/html/scenario/backups.sh" with:
      """
      set -e
      mkdir -p /var/www/html/scenario/target/dir /root/.mw/backups/other/extensions/MwCliTestUp/MwCliTestUp-1-20190101000000
      mkdir -p /root/.mw/backups/var%2Fwww%2Fhtml && cd /root/.mw/backups/var%2Fwww%2Fhtml
      mkdir mediawiki-1.42.0-20190101000000
      mkdir -p skins/MwCliTestUp/MwCliTestUp-1-20190101000000 extensions/MwCliTestUp-Bar/MwCliTestUp-Bar-1-20190101000000
      cd extensions && mkdir MwCliTestUp && cd MwCliTestUp
      mkdir -p MwCliTestUp-9.0-20200101000000/sub/.hidden MwCliTestUp-3.0-20220101000000 MwCliTestUp-2.0-20230101000000
      ln -s /var/www/html/scenario/target MwCliTestUp-8.0-20210101000000
      mkdir MwCliTestUp-mine MwCliTestUp-7.0-20180101000000.part
      ln -s /var/www/html/scenario/target MwCliTestUp-9.0-20200101000000/sub/link
      """
    And I run "sh /var/www/html/scenario/backups.sh && cd /root/.mw/backups && find . | sort > /var/www/html/scenario/before"
    When I run "MW_CLI_TEST_EXTDIST=1 mw extension update MwCliTestUp"
    And I try "cd /root/.mw/backups && find . | sort | diff /var/www/html/scenario/before - | grep '^[<>]' | sed 's/1.0.0-[0-9]\{14\}/1.0.0-TIME/'"
    Then STDOUT should be:
      """
      > ./var%2Fwww%2Fhtml/extensions/MwCliTestUp/MwCliTestUp-1.0.0-TIME
      > ./var%2Fwww%2Fhtml/extensions/MwCliTestUp/MwCliTestUp-1.0.0-TIME/extension.json
      > ./var%2Fwww%2Fhtml/extensions/MwCliTestUp/MwCliTestUp-1.0.0-TIME/gitinfo.json
      < ./var%2Fwww%2Fhtml/extensions/MwCliTestUp/MwCliTestUp-8.0-20210101000000
      < ./var%2Fwww%2Fhtml/extensions/MwCliTestUp/MwCliTestUp-9.0-20200101000000
      < ./var%2Fwww%2Fhtml/extensions/MwCliTestUp/MwCliTestUp-9.0-20200101000000/sub
      < ./var%2Fwww%2Fhtml/extensions/MwCliTestUp/MwCliTestUp-9.0-20200101000000/sub/.hidden
      < ./var%2Fwww%2Fhtml/extensions/MwCliTestUp/MwCliTestUp-9.0-20200101000000/sub/link
      """
    And I run "test -d /var/www/html/scenario/target/dir"

  Scenario: Without a backup, nothing is updated
    # A file where the directory of the backups goes.
    When I run "mkdir -p /root/.mw && touch /root/.mw/backups"
    And I try "MW_CLI_TEST_EXTDIST=1 mw extension update MwCliTestUp"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: Can't create '/root/.mw/backups/var%2Fwww%2Fhtml/extensions/MwCliTestUp/MwCliTestUp-1.0.0-
      """
    And STDERR should contain:
      """
      .part'. Use --skip-backup to update without a backup.
      """
    # A disk with room for the first backup, but not for the second.
    When I run "head -c 2000000 /dev/zero > /var/www/html/extensions/MwCliTestUp/big && dd if=/dev/zero of=/dev/shm/fill bs=1024 count=$(( $(df -k /dev/shm | awk 'NR == 2 {print $4}') - 1000 )) 2>/dev/null"
    And I try "MW_CLI_TEST_EXTDIST=1 HOME=/dev/shm mw extension update --all"
    Then the return code should be 1
    And STDOUT should contain:
      """
      Backing up extension 'MwCliTestUp'...
      """
    And STDOUT should not contain:
      """
      Success:
      """
    And STDERR should contain:
      """
      Error: Can't back up '/var/www/html/extensions/MwCliTestUp' to '/dev/shm/.mw/backups/
      """
    And STDERR should contain:
      """
      No space left on device. Use --skip-backup to update without a backup.
      """
    When I run "find /dev/shm/.mw/backups -mindepth 4; ls -A /var/www/html/extensions | grep '^.mw-'; mw extension list --fields=name,version --format=csv | grep MwCliTest"
    Then STDOUT should be:
      """
      MwCliTestFork,
      MwCliTestGit,
      MwCliTestLocal,
      MwCliTestMaster,
      MwCliTestSame,1.0.0
      MwCliTestUp,1.0.0
      """
    # The same disk, without a backup.
    When I run "MW_CLI_TEST_EXTDIST=1 HOME=/dev/shm mw extension update MwCliTestUp --skip-backup"
    Then STDOUT should contain:
      """
      Success: Updated 1 of 1 extensions.
      """
    And STDOUT should not contain:
      """
      ack
      """
    And I run "test ! -e /var/www/html/extensions/MwCliTestUp/big && ! ls -d /var/www/html/extensions/.mw-* 2>/dev/null"

  Scenario: Only an update that replaces something needs the directory of the backups
    When I run "MW_CLI_TEST_EXTDIST=1 env -u HOME mw extension update --all --dry-run --format=count"
    Then STDOUT should be:
      """
      2
      """
    When I run "MW_CLI_TEST_EXTDIST=1 env -u HOME mw extension update MwCliTestSame"
    Then STDOUT should be:
      """
      Success: Extension 'MwCliTestSame' is up to date.
      """
    When I try "MW_CLI_TEST_EXTDIST=1 env -u HOME mw skin update MwCliTestUpSkin"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: HOME is not set. Use --skip-backup to update without a backup.
      """
    And I run "grep -q 1.0.0 /var/www/html/skins/MwCliTestUpSkin/skin.json"
    When I run "MW_CLI_TEST_EXTDIST=1 env -u HOME mw skin update MwCliTestUpSkin --skip-backup"
    Then STDOUT should contain:
      """
      Success: Updated 1 of 1 skins.
      """
    And I run "grep -q 2.0.0 /var/www/html/skins/MwCliTestUpSkin/skin.json"

  Scenario: A backup doesn't need a file system that keeps owners and permissions
    # A cp that copies everything and then fails with -p, as one does that can't store them.
    Given a file "/var/www/html/scenario/bin/cp" with:
      """
      #!/bin/sh
      [ "$1" = -RPp ] || exec /bin/cp "$@"
      /bin/cp -RP "$2" "$3" && touch "$3/first-try"
      echo "cp: preserving permissions: Operation not supported" >&2
      exit 1
      """
    When I run "chmod +x /var/www/html/scenario/bin/cp && MW_CLI_TEST_EXTDIST=1 PATH=/var/www/html/scenario/bin:$PATH mw extension update MwCliTestUp"
    Then STDOUT should contain:
      """
      Success: Updated 1 of 1 extensions. The backup is in '
      """
    And STDERR should contain:
      """
      ' doesn't keep owners and permissions.
      """
    When I run "ls -A /root/.mw/backups/*/extensions/MwCliTestUp | wc -l && stat -c %a /root/.mw/backups/*/extensions/MwCliTestUp/* && ls -A /root/.mw/backups/*/extensions/MwCliTestUp/*/"
    Then STDOUT should be:
      """
      1
      755
      extension.json
      gitinfo.json
      """

  Scenario: An update that fails after the backup removes only its own backups
    # A cp that removes the new version of MwCliTestUp after the backup, so that the update can't
    # put it in place after that of MwCliTestMaster.
    Given a file "/var/www/html/scenario/bin/cp" with:
      """
      #!/bin/sh
      /bin/cp "$@" || exit 1
      case $2 in */MwCliTestUp/.) rm -r /var/www/html/extensions/.mw-install-*/new/MwCliTestUp ;; esac
      """
    And I run "mkdir -p /root/.mw/backups/var%2Fwww%2Fhtml/extensions/MwCliTestUp/MwCliTestUp-0.9-20200101000000"
    When I try "chmod +x /var/www/html/scenario/bin/cp && MW_CLI_TEST_EXTDIST=1 PATH=/var/www/html/scenario/bin:$PATH mw extension update --all"
    Then the return code should be 1
    And STDOUT should contain:
      """
      Backing up extension 'MwCliTestUp'...
      """
    And STDERR should contain:
      """
      ' to '/var/www/html/extensions/MwCliTestUp'.
      """
    When I run "cd /root/.mw/backups/*/extensions && ls -d */*; ls -A /var/www/html/extensions | grep '^.mw-'; cat /var/www/html/extensions/MwCliTestUp/extension.json; grep -c 3.0.0 /var/www/html/extensions/MwCliTestMaster/extension.json || true"
    Then STDOUT should be:
      """
      MwCliTestUp/MwCliTestUp-0.9-20200101000000
      {"name": "MwCliTestUp", "version": "1.0.0", "manifest_version": 2}
      0
      """

  Scenario: The backup of an update stays even if older ones have later times
    # As after a change of the clock or the time zone.
    When I run "mkdir -p /root/.mw/backups/var%2Fwww%2Fhtml/extensions/MwCliTestUp && cd /root/.mw/backups/*/extensions/MwCliTestUp && mkdir MwCliTestUp-0.7-20990101000000 MwCliTestUp-0.8-20990102000000 MwCliTestUp-0.9-20990103000000"
    And I run "MW_CLI_TEST_EXTDIST=1 mw extension update MwCliTestUp"
    And I run "ls /root/.mw/backups/*/extensions/MwCliTestUp | sed 's/1.0.0-[0-9]\{14\}/1.0.0-TIME/'"
    Then STDOUT should be:
      """
      MwCliTestUp-0.8-20990102000000
      MwCliTestUp-0.9-20990103000000
      MwCliTestUp-1.0.0-TIME
      """
