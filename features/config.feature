Feature: Show and change the configuration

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

  Scenario: A key of an array is set without changing the rest of the array
    When I run "mw config set 'GroupPermissions[*][edit]' false --raw"
    Then STDOUT should be:
      """
      Success: Added 'wgGroupPermissions[*][edit]' to LocalSettings.php.
      """
    When I run "tail -n 1 /var/www/html/LocalSettings.php"
    Then STDOUT should be:
      """
      $wgGroupPermissions['*']['edit'] = false;
      """
    When I run "mw config get 'GroupPermissions[*][edit]'"
    Then STDOUT should be:
      """
      false
      """
    When I run "mw config get '$wgGroupPermissions[sysop][delete]' --format=json"
    Then STDOUT should be:
      """
      true
      """
    When I run "mw config set 'wgGroupPermissions[*][edit]' true --raw"
    Then STDOUT should be:
      """
      Success: Updated 'wgGroupPermissions[*][edit]' in LocalSettings.php.
      """
    When I run "mw config set 'NamespaceProtection[NS_TEMPLATE][0]' editinterface"
    And I run "tail -n 2 /var/www/html/LocalSettings.php"
    Then STDOUT should be:
      """
      $wgGroupPermissions['*']['edit'] = true;
      $wgNamespaceProtection[10][0] = 'editinterface';
      """
    When I run "mw config get 'NamespaceProtection[10]' --format=json"
    Then STDOUT should be:
      """
      [
          "editinterface"
      ]
      """

  Scenario Outline: An array key that can't be read or set fails
    When I try "mw config <command>"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: <error>
      """
    When I run "cmp /var/www/html/LocalSettings.php /var/www/LocalSettings.php.snapshot"
    Then STDOUT should be:
      """
      """

    Examples:
      | command                                   | error                                                                                                                                  |
      | get 'GroupPermissions[*][nope]'           | Unknown setting 'GroupPermissions[*][nope]'.                                                                                           |
      | get 'Sitename[0]'                         | Unknown setting 'Sitename[0]'.                                                                                                         |
      | get 'Nope[a]'                             | Unknown setting 'Nope[a]'.                                                                                                             |
      | get 'GroupPermissions[]'                  | Invalid keys in 'GroupPermissions[]'. Write them as in 'GroupPermissions[*][edit]'.                                                    |
      | set 'GroupPermissions[*' x                | Invalid keys in 'GroupPermissions[*'. Write them as in 'GroupPermissions[*][edit]'.                                                    |
      | set 'Sitename[a]' x                       | Can't set 'wgSitename[a]': the value around 'a' isn't an array.                                           |
      | set 'GroupPermissions[user][edit][a]' x   | Can't set 'wgGroupPermissions[user][edit][a]': the value around 'a' isn't an array.                       |
      | set 'GroupPermissions[newgroup][edit]' no | 'wgGroupPermissions[newgroup][edit]' isn't a string now, and 'no' would be stored                                                      |
      | set 'ServerName[a]' x                     | Can't set 'wgServerName[a]': the value around 'a' isn't an array.                                         |
      | set 'AbuseFilterIsCentral[a]' x           | Can't set 'wgAbuseFilterIsCentral[a]': the value around 'a' isn't an array.                               |
      | set 'FileExtensions[0]' php               | Can't set 'wgFileExtensions[0]': MediaWiki changes the array after LocalSettings.php, which can add, drop or renumber entries.         |
      | set 'AbuseFilterValidGroups[0]' x         | Can't set 'wgAbuseFilterValidGroups[0]': MediaWiki changes the array after LocalSettings.php, which can add, drop or renumber entries. |
      | set 'NamespaceProtection[NS_MEDIAWIKI]' x | Can't set 'wgNamespaceProtection[8]': MediaWiki changes the array after LocalSettings.php, which can add, drop or renumber entries. |
      | delete Server | Can't delete 'wgServer': MediaWiki doesn't start with the change. |
      | set 'GroupPermissions[sysop]' edit | 'wgGroupPermissions[sysop]' isn't a string now, and 'edit' would be stored as one. |
      | set 'GroupPermissions[sysop]' '(object)[]' --raw | Can't set 'wgGroupPermissions[sysop]': MediaWiki doesn't start with the change. |

  Scenario: A setting is deleted from LocalSettings.php, so its default applies again
    When I run "mw config set AllowExternalImages true --raw"
    And I run "mw config set 'GroupPermissions[user][edit]' false --raw"
    And I run "mw config delete AllowExternalImages"
    Then STDOUT should be:
      """
      Success: Deleted 'wgAllowExternalImages' from LocalSettings.php.
      """
    When I run "mw config get AllowExternalImages"
    Then STDOUT should be:
      """
      false
      """
    When I run "mw config get 'GroupPermissions[user][edit]'"
    Then STDOUT should be:
      """
      false
      """
    When I run "mw config delete 'GroupPermissions[user][edit]'"
    Then STDOUT should be:
      """
      Success: Deleted 'wgGroupPermissions[user][edit]' from LocalSettings.php.
      """
    When I run "mw config get 'GroupPermissions[user][edit]'"
    Then STDOUT should be:
      """
      true
      """
    When I run "cmp /var/www/html/LocalSettings.php /var/www/LocalSettings.php.snapshot"
    Then STDOUT should be:
      """
      """

  Scenario: A key of an extension's setting is set if that keeps the rest of its default
    When I run "mw config set 'AbuseFilterActions[rangeblock]' true --raw"
    And I run "mw config set 'NamespacesWithSubpages[10]' false --raw"
    And I run "mw config set 'GalleryOptions[mode]' packed"
    And I run "mw config set 'NamespacesToBeSearchedDefault[NS_HELP]' true --raw"
    And I run "mw config get 'AbuseFilterActions[rangeblock]'"
    Then STDOUT should be:
      """
      true
      """
    When I run "mw config get 'AbuseFilterActions[disallow]'"
    Then STDOUT should be:
      """
      true
      """
    When I run "mw config get 'NamespacesWithSubpages[10]'"
    Then STDOUT should be:
      """
      false
      """

  Scenario: A key is set with the files that LocalSettings.php includes in mind
    Given a file "/var/www/html/scenario/more.php" with:
      """
      <?php $wgGroupPermissions['*']['edit'] = true;
      """
    When I run "mw config set 'GroupPermissions[*][edit]' true --raw"
    And I run "printf 'require \047scenario/more.php\047;\n' >> LocalSettings.php"
    And I run "cd / && mw --user=Admin --path=/var/www/html config set 'GroupPermissions[*][createpage]' false --raw"
    Then STDOUT should be:
      """
      Success: Added 'wgGroupPermissions[*][createpage]' to LocalSettings.php.
      """
    # The included file would override it.
    When I try "mw config set 'GroupPermissions[*][edit]' false --raw"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: Can't set 'wgGroupPermissions[*][edit]': MediaWiki changes the array after LocalSettings.php
      """
    When I run "ls /tmp/mw-* | grep -c LocalSettings || true"
    Then STDOUT should be:
      """
      0
      """

  # MediaWiki 1.43 fills in the whole array after LocalSettings.php, so there the command fails.
  Scenario: Setting a key never drops a default that MediaWiki fills in later
    When I try "mw config set 'LocalFileRepo[hashLevels]' 3 --raw"
    And I run "mw config get 'LocalFileRepo[name]'"
    Then STDOUT should be:
      """
      local
      """

  Scenario: A setting that later lines use is only deleted if MediaWiki has a default
    When I run "mw config delete ScriptPath"
    Then STDOUT should be:
      """
      Success: Deleted 'wgScriptPath' from LocalSettings.php.
      """
    # Its default is filled in only after the file ran, and $wgLogos uses it there.
    When I try "mw config delete ResourceBasePath"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: Can't delete 'wgResourceBasePath': it has no default while LocalSettings.php runs, and later code uses it. See line
      """
    When I run "mw config set AbuseFilterIsCentral true --raw"
    And I run "mw config set AllowExternalImagesFrom '$wgAbuseFilterIsCentral' --raw"
    And I try "mw config delete AbuseFilterIsCentral"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: Can't delete 'wgAbuseFilterIsCentral': it has no default while LocalSettings.php runs, and later code uses it. See line
      """

  Scenario: A setting that LocalSettings.php doesn't assign once and plainly isn't deleted
    When I try "mw config delete Nope"
    Then STDERR should contain:
      """
      Error: Unknown setting 'Nope'.
      """
    When I try "mw config delete AllowExternalImages"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: Setting 'wgAllowExternalImages' isn't set in LocalSettings.php.
      """
    When I try "mw config delete ReadOnly"
    Then the return code should be 1
    And STDERR should contain:
      """
      of LocalSettings.php writes it, but not as a plain assignment outside of any block.
      """
    When I try "mw config delete GroupPermissions"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: Can't delete 'wgGroupPermissions': LocalSettings.php writes it more than once. See line
      """
    When I run "cmp /var/www/html/LocalSettings.php /var/www/LocalSettings.php.snapshot"
    Then STDOUT should be:
      """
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
