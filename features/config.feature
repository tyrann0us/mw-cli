Feature: Show the configuration

  Scenario: One setting is shown with or without the wg prefix
    When I run "mw config get Sitename"
    Then STDOUT should be:
      """
      Test Wiki
      """
    When I run "mw config get wgSitename --format=json"
    Then STDOUT should be:
      """
      "Test Wiki"
      """
    When I run "mw config get wgNamespacesWithSubpages --format=json"
    Then STDOUT should contain:
      """
      "1": true
      """
    When I run "mw config get NamespacesWithSubpages"
    Then STDOUT should contain:
      """
      array (
        1 => true,
      """
    When I run "mw config get EnableUploads"
    Then STDOUT should be:
      """
      false
      """
    When I try "mw config get Nope"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: Unknown setting 'Nope'.
      """
    When I try "mw config get Sitename --format=yaml"
    Then STDERR should contain:
      """
      Error: Invalid format 'yaml'. Use one of: var_export, json.
      """

  Scenario: Settings are listed, filtered by name
    When I run "mw config list Sitename Server --strict"
    Then STDOUT should be:
      """
      name	value
      wgServer	http://localhost
      wgSitename	Test Wiki
      """
    When I run "mw config list Sitename Server --strict --format=ids"
    Then STDOUT should be:
      """
      wgServer wgSitename
      """
    When I run "mw config list wgsitename --strict --field=name"
    Then STDOUT should be:
      """
      """
    When I run "mw config list SITENAME --field=name"
    Then STDOUT should contain:
      """
      wgSitename
      """
    When I run "mw config list NamespacesWithSubpages --strict --format=csv"
    Then STDOUT should contain:
      """
      wgNamespacesWithSubpages,"{""1"":true,
      """
    When I run "mw config list NamespacesWithSubpages --strict --format=json"
    Then STDOUT should contain:
      """
      [{"name":"wgNamespacesWithSubpages","value":{"1":true,
      """
    When I try "mw config list --strict"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: --strict needs a filter.
      """
    When I run "mw config list --limit=2 --format=count"
    Then STDOUT should be:
      """
      2
      """
    # Objects such as $wgRequest and the hook handlers aren't settings.
    When I run "mw config list Request Hooks --strict --format=count"
    Then STDOUT should be:
      """
      0
      """

  @smw
  Scenario: Settings of extensions with a prefix of their own are listed
    When I run "mw config get smwgQEnabled"
    Then STDOUT should be:
      """
      true
      """
    When I run "mw config list smwgQEnabled --strict --field=name"
    Then STDOUT should be:
      """
      smwgQEnabled
      """

  Scenario: Settings can be updated and added in LocalSettings.php
    When I run "mw config set Sitename 'Updated Wiki'"
    Then STDOUT should be:
      """
      Success: Updated 'wgSitename' in LocalSettings.php.
      """
    When I run "mw config get Sitename"
    Then STDOUT should be:
      """
      Updated Wiki
      """
    When I run "mw config set EnableUploads true --raw"
    Then STDOUT should be:
      """
      Success: Updated 'wgEnableUploads' in LocalSettings.php.
      """
    When I run "mw config get EnableUploads"
    Then STDOUT should be:
      """
      true
      """
    When I run "mw config set EnotifMinorEdits true --raw --anchor='$wgSitename =' --placement=before"
    Then STDOUT should be:
      """
      Success: Added 'wgEnotifMinorEdits' to LocalSettings.php.
      """
    When I run "mw config get EnotifMinorEdits"
    Then STDOUT should be:
      """
      true
      """
    When I run "mw config set ScriptPath /wiki"
    Then STDOUT should be:
      """
      Success: Updated 'wgScriptPath' in LocalSettings.php.
      """
    When I run "mw config get ScriptPath"
    Then STDOUT should be:
      """
      /wiki
      """
    When I try "mw config set Nope foo"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: Unknown setting 'Nope'.
      """
    When I try "mw config set AllowExternalImages true --raw --placement=before"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: --placement needs --anchor.
      """
    When I try "mw config set AllowExternalImages true --raw --anchor='does-not-exist'"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: Anchor 'does-not-exist' not found.
      """
    When I try "mw config set AllowExternalImages true --raw --anchor='$wg'"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: Anchor '$wg' matched multiple lines.
      """
    When I try "mw config set DefaultSkin vector --anchor='$wgSitename =' --placement=top"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: Invalid placement 'top'. Use one of: before, after.
      """
    When I try "mw config set MaxUploadSize '5 // broken' --raw"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: The change would make 'LocalSettings.php' invalid PHP, so it wasn't written: syntax error, unexpected
      """
    When I try "mw config set EnableUploads yes --raw"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: Undefined constant 'yes'. Leave out --raw for a string.
      """
    When I run "mw config get EnableUploads"
    Then STDOUT should be:
      """
      true
      """

  Scenario Outline: A boolean, null or a number needs --raw if the setting isn't a string
    When I try "mw config set <name> <value>"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: 'wg<name>' isn't a string now, and '<value>' would be stored as one. Pass PHP code such as true, false, null or a number with --raw.
      """
    When I run "cmp /var/www/html/LocalSettings.php /var/www/LocalSettings.php.snapshot"
    And I run "mw config set <name> <code> --raw"
    And I run "mw config get <name>"
    Then STDOUT should be:
      """
      <shown>
      """

    Examples:
      | name          | value | code  | shown |
      | EnableUploads | FALSE | FALSE | false |
      | EnableUploads | no    | false | false |
      | ReadOnly      | null  | null  | NULL  |
      | MainCacheType | false | 0     | 0     |
      | MainCacheType | -1    | -1    | -1    |

  # $wgCacheDirectory is false until it is set.
  Scenario: Other strings are set without --raw
    When I run "mw config set Sitename true"
    And I run "mw config set MetaNamespace 1984"
    And I run "mw config set CacheDirectory /tmp/x"
    And I run "mw config list Sitename MetaNamespace CacheDirectory --strict --format=csv"
    Then STDOUT should be:
      """
      name,value
      wgCacheDirectory,/tmp/x
      wgMetaNamespace,1984
      wgSitename,true
      """
