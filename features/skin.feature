Feature: List skins

  Scenario: Loaded skins are active, and the one with $wgDefaultSkin is the default
    # A skin of our own for the inactive case. The test wiki has Vector, also on MediaWiki master.
    Given a file "/var/www/html/skins/TestSkin/skin.json" with:
      """
      {"name": "TestSkin", "version": "2.0", "ValidSkinNames": {"testskin": {}}, "manifest_version": 2}
      """
    When I run "mw skin list --format=csv --fields=name,status,version,default,skins"
    Then STDOUT should contain:
      """
      name,status,version,default,skins
      """
    And STDOUT should contain:
      """
      TestSkin,inactive,2.0,false,testskin
      """
    When I run "mw skin list --format=csv --fields=name,status,default"
    Then STDOUT should contain:
      """
      Vector,active,true
      """
    When I run "mw skin list --status=active --field=skins"
    Then STDOUT should contain:
      """
      vector-2022
      """
    When I run "mw skin list --status=active --format=json --fields=name,path"
    Then STDOUT should contain:
      """
      {"name":"Vector","path":"/var/www/html/skins/Vector"}
      """
    When I run "mw skin list --limit=1 --format=count"
    Then STDOUT should be:
      """
      1
      """
    When I run "mw skin list --status=inactive --field=name"
    Then STDOUT should contain:
      """
      TestSkin
      """
    And STDOUT should not contain:
      """
      Vector
      """
    When I try "mw skin list --format=ids"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: Invalid format 'ids'. Use one of: table, json, csv, yaml, count.
      """
    When I try "mw skin list --status=default"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: Invalid status 'default'. Use one of: active, inactive.
      """
    When I run "rm -r /var/www/html/skins/TestSkin"
