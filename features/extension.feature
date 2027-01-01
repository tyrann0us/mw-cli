Feature: List extensions

  Background:
    # Extensions of our own, so the test doesn't depend on what MediaWiki bundles.
    Given a file "/var/www/html/extensions/TestAlpha/extension.json" with:
      """
      {"name": "TestAlpha", "version": "1.2.3", "manifest_version": 2}
      """
    And a file "/var/www/html/extensions/TestBeta/extension.json" with:
      """
      {"manifest_version": 2}
      """

  Scenario: Loaded extensions are active, the others in the extensions directory inactive
    # The test wiki loads AbuseFilter and UserMerge, and Semantic MediaWiki with SMW=1.
    When I run "mw extension list --format=csv"
    Then STDOUT should contain:
      """
      name,status,version
      """
    And STDOUT should contain:
      """
      "Abuse Filter",active,
      """
    And STDOUT should contain:
      """
      UserMerge,active,
      """
    And STDOUT should contain:
      """
      TestAlpha,inactive,1.2.3
      """
    And STDOUT should contain:
      """
      TestBeta,inactive,
      """
    # Skins are loaded too, but they aren't extensions.
    And STDOUT should not contain:
      """
      Vector
      """
    When I run "mw extension list --status=active --fields=name,path --format=json"
    Then STDOUT should contain:
      """
      {"name":"UserMerge","path":"/var/www/html/extensions/UserMerge"}
      """
    When I run "mw extension list --status=inactive --field=name"
    Then STDOUT should not contain:
      """
      UserMerge
      """
    When I run "MW_CLI_TEST_NO_USERMERGE=1 mw extension list --status=inactive --field=name"
    Then STDOUT should contain:
      """
      UserMerge
      """
    When I run "mw extension list --limit=2 --format=count"
    Then STDOUT should be:
      """
      2
      """
    # A name can contain spaces, as Abuse Filter does.
    When I try "mw extension list --format=ids"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: Invalid format 'ids'. Use one of: table, json, csv, yaml, count.
      """
    When I try "mw extension list --status=loaded"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: Invalid status 'loaded'. Use one of: active, inactive.
      """
    When I run "rm -r /var/www/html/extensions/TestAlpha /var/www/html/extensions/TestBeta"

  Scenario: A broken extension.json is skipped with a warning
    Given a file "/var/www/html/extensions/TestBroken/extension.json" with:
      """
      {
      """
    When I run "mw extension list --field=name"
    Then STDERR should contain:
      """
      Warning: Skipped '/var/www/html/extensions/TestBroken/extension.json': it isn't valid JSON.
      """
    And STDOUT should not contain:
      """
      TestBroken
      """
    When I run "mw extension list --status=active --field=name 2>&1"
    Then STDOUT should not contain:
      """
      Warning
      """
    When I run "rm -r /var/www/html/extensions/TestAlpha /var/www/html/extensions/TestBeta /var/www/html/extensions/TestBroken"

  Scenario: Installed extensions are activated and deactivated
    Given a file "/var/www/html/extensions/MwCliTestNeeded/extension.json" with:
      """
      {"name": "MwCliTestNeeded", "manifest_version": 2, "Hooks": {"LoadExtensionSchemaUpdates": "MwCliTestNeeded::onSchema"}}
      """
    And a file "/var/www/html/extensions/MwCliTestNeedy/extension.json" with:
      """
      {"name": "MwCliTestNeedy", "manifest_version": 2, "requires": {"extensions": {"MwCliTestNeeded": "*"}}}
      """
    And a file "/var/www/html/extensions/MwCliTestNeededCopy/extension.json" with:
      """
      {"name": "MwCliTestNeeded", "manifest_version": 2}
      """
    When I try "mw extension activate MwCliTestNeeded MwCliTestNeededCopy"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: Extensions 'MwCliTestNeeded' and 'MwCliTestNeededCopy' are the same, 'MwCliTestNeeded'. Activate one of them.
      """
    When I try "mw extension activate MwCliTestNeedy"
    Then the return code should be 1
    And STDERR should contain:
      """
      MwCliTestNeeded
      """
    When I run "mw extension activate MwCliTestNeedy MwCliTestNeeded"
    Then STDOUT should be:
      """
      Activated extension 'MwCliTestNeedy'.
      Activated extension 'MwCliTestNeeded'.
      Success: Activated 2 of 2 extensions.
      """
    And STDERR should contain:
      """
      Warning: Extension 'MwCliTestNeeded' may need database changes: run `mw core update-db`.
      """
    When I run "grep -c '^wfLoadExtension( .MwCliTestNeed' /var/www/html/LocalSettings.php"
    Then STDOUT should be:
      """
      2
      """
    When I run "mw extension activate MwCliTestNeeded"
    Then STDERR should contain:
      """
      Warning: Extension 'MwCliTestNeeded' is already active.
      """
    And STDOUT should be:
      """
      """
    When I run "mw extension activate MwCliTestNeeded MwCliTestNeedy"
    Then STDOUT should be:
      """
      Success: Activated 0 of 2 extensions.
      """
    When I try "mw extension deactivate MwCliTestNeeded"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: 'MwCliTestNeedy' requires 'MwCliTestNeeded'. Deactivate 'MwCliTestNeedy' first.
      """
    # A copy with the same name in its manifest isn't what MediaWiki loaded.
    When I run "mw extension deactivate MwCliTestNeededCopy"
    Then STDERR should contain:
      """
      Warning: Extension 'MwCliTestNeededCopy' isn't active.
      """
    When I try "mw extension activate MwCliTestNeededCopy"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: Extension 'MwCliTestNeededCopy' is 'MwCliTestNeeded', which is active from '/var/www/html/extensions/MwCliTestNeeded'. Deactivate that one first.
      """
    # A load with a name built at runtime could load it too, as could a callback.
    When I run "printf 'foreach ( [] as $mwcliName ) {\n\twfLoadExtension( $mwcliName );\n}\n' >> /var/www/html/LocalSettings.php"
    And I try "mw extension deactivate MwCliTestNeedy"
    Then the return code should be 1
    When I run "head -n -3 /var/www/html/LocalSettings.php > /tmp/mw-cli-ls.php && cat /tmp/mw-cli-ls.php > /var/www/html/LocalSettings.php"
    And I run "printf 'array_map( \047wfLoadExtension\047, [] );\n' >> /var/www/html/LocalSettings.php"
    And I try "mw extension deactivate MwCliTestNeedy"
    Then the return code should be 1
    When I run "head -n -1 /var/www/html/LocalSettings.php > /tmp/mw-cli-ls.php && cat /tmp/mw-cli-ls.php > /var/www/html/LocalSettings.php"
    # A second load in a block would keep it loaded.
    When I run "printf 'if ( true ) {\n\twfLoadExtension( \047MwCliTestNeedy\047 );\n}\n' >> /var/www/html/LocalSettings.php"
    And I try "mw extension deactivate MwCliTestNeedy"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: mw can't change what loads extension 'MwCliTestNeedy'
      """
    When I run "head -n -3 /var/www/html/LocalSettings.php > /tmp/mw-cli-ls.php && cat /tmp/mw-cli-ls.php > /var/www/html/LocalSettings.php"
    # So would another mention, such as in wfLoadExtensions().
    When I run "printf '$mwcliKeep = [ \047MwCliTestNeedy\047 ];\n' >> /var/www/html/LocalSettings.php"
    And I try "mw extension deactivate MwCliTestNeedy"
    Then the return code should be 1
    When I run "head -n -1 /var/www/html/LocalSettings.php > /tmp/mw-cli-ls.php && cat /tmp/mw-cli-ls.php > /var/www/html/LocalSettings.php"
    When I run "mw extension deactivate MwCliTestNeedy MwCliTestNeeded MwCliTestNeededCopy"
    Then STDOUT should be:
      """
      Deactivated extension 'MwCliTestNeedy'.
      Deactivated extension 'MwCliTestNeeded'.
      Success: Deactivated 2 of 3 extensions.
      """
    When I run "grep -c MwCliTestNeed /var/www/html/LocalSettings.php || true"
    Then STDOUT should be:
      """
      0
      """
    When I run "mw extension deactivate MwCliTestNeeded"
    Then STDERR should contain:
      """
      Warning: Extension 'MwCliTestNeeded' isn't active.
      """

  Scenario: Extensions that can't be activated or deactivated are refused
    When I try "mw extension activate"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: Name an extension, or use --all.
      """
    When I try "mw extension deactivate"
    Then STDERR should contain:
      """
      Error: Name an extension, or use --all.
      """
    And a file "/var/www/html/extensions/123/extension.json" with:
      """
      {"name": "MwCliTestDigits", "manifest_version": 2}
      """
    When I try "mw extension activate 123"
    Then STDERR should contain:
      """
      Error: Extension '123' isn't installed in '/var/www/html/extensions'.
      """
    When I try "mw extension activate Nonsense"
    Then STDERR should contain:
      """
      Error: Extension 'Nonsense' isn't installed in '/var/www/html/extensions'.
      """
    # The test wiki loads AbuseFilter inside an if block.
    When I try "mw extension deactivate AbuseFilter"
    Then STDERR should contain:
      """
      Error: mw can't change what loads extension 'AbuseFilter': it isn't a wfLoadExtension( 'AbuseFilter' ); statement of its own in '/var/www/html/LocalSettings.php', outside any block. Remove it where it is loaded.
      """
    When I try "mw extension deactivate --all"
    Then STDERR should contain:
      """
      Error: mw can't change what loads extension
      """
    When I try "chmod a-w /var/www/html/LocalSettings.php && su www-data -s /bin/sh -c 'mw extension activate Poem'; rc=$?; chmod u+w /var/www/html/LocalSettings.php; exit $rc"
    Then the return code should be 1

  Scenario: Skins are activated and deactivated, except the default one
    Given a file "/var/www/html/skins/MwCliTestSkin/skin.json" with:
      """
      {"name": "MwCliTestSkin", "manifest_version": 2, "ValidSkinNames": {"mwclitest": "MwCliTestSkin"}}
      """
    And a file "/var/www/html/skins/MwCliTestBroken/skin.json" with:
      """
      {
      """
    And a file "/var/www/html/skins/MwCliTest Odd/skin.json" with:
      """
      {"name": "MwCliTestOdd", "manifest_version": 2}
      """
    When I run "mw skin activate --all"
    Then STDOUT should be:
      """
      Success: Activated skin 'MwCliTestSkin'.
      """
    And STDERR should contain:
      """
      Warning: Skipped '/var/www/html/skins/MwCliTestBroken/skin.json': it isn't valid JSON.
      """
    And STDERR should contain:
      """
      Warning: Skipped '/var/www/html/skins/MwCliTest Odd': mw can't load a directory named so.
      """
    When I run "mw skin activate --all"
    Then STDOUT should be:
      """
      Success: All skins are already active.
      """
    When I run "mw skin deactivate MwCliTestSkin"
    Then STDOUT should be:
      """
      Success: Deactivated skin 'MwCliTestSkin'.
      """
    When I try "mw skin deactivate Vector"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: Skin 'Vector' registers the default skin
      """
    When I try "MW_CLI_TEST_DEFAULT_SKIN=Vector-2022 mw skin deactivate Vector"
    Then STDERR should contain:
      """
      Error: Skin 'Vector' registers the default skin 'Vector-2022'.
      """
    When I try "mw skin deactivate --all"
    Then STDERR should contain:
      """
      registers the default skin
      """
