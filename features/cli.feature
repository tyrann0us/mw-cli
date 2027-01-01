Feature: Run mw, get help and use global flags

  Scenario: Help lists the commands
    When I run "mw help"
    Then STDOUT should contain:
      """
      Runs a MediaWiki maintenance script.
      """

  Scenario: Help opens in a pager on a terminal
    When I run "script -qec 'PAGER=rev mw help cli version' /dev/null"
    Then STDOUT should contain:
      """
      EMAN
      """

  Scenario: Help is printed when the pager is missing
    When I run "script -qec 'PAGER=no-such-pager mw help cli version' /dev/null"
    Then STDOUT should contain:
      """
      NAME
      """

  Scenario: Help for a subcommand shows its usage
    When I run "mw cli version --help"
    Then STDOUT should contain:
      """
      mw cli version
      """

  Scenario: A command group without subcommand lists its subcommands
    When I run "mw cli"
    Then STDOUT should be:
      """
      usage: mw cli completions --line=<line> [--point=<point>]
         or: mw cli info [--format=<format>] [--fields=<fields>] [--field=<field>]
         or: mw cli package get <package> [--format=<format>] [--fields=<fields>] [--field=<field>] [--skip-update-check]
         or: mw cli package install <package>
         or: mw cli package is-installed <package>
         or: mw cli package list [--limit=<n>] [--format=<format>] [--fields=<fields>] [--field=<field>] [--skip-update-check]
         or: mw cli package path [<package>]
         or: mw cli package uninstall <package>
         or: mw cli package update [<package>...]
         or: mw cli update [--patch] [--minor] [--major] [--yes]
         or: mw cli version

      See 'mw help cli <command>' for more information on a specific command.
      """
    When I run "mw help cli"
    Then STDOUT should contain:
      """
        version      Prints the MW-CLI version.
      """

  Scenario: Subcommands of several words are typed and shown as separate words
    When I run "mw help page category list"
    Then STDOUT should contain:
      """
      mw page category list <title> [--limit=<n>]
      """
    When I run "mw page category list --help"
    Then STDOUT should contain:
      """
      Lists the categories of a page.
      """
    When I run "mw page category"
    Then STDOUT should contain:
      """
         or: mw page category list <title>
      """
    When I run "mw help page category"
    Then STDOUT should contain:
      """
      SYNOPSIS

        mw page category <command>

      SUBCOMMANDS

        add     Adds a page to categories.
        list    Lists the categories of a page.
        remove  Removes a page from categories.
      """
    When I run "mw page"
    Then STDOUT should contain:
      """
         or: mw page category list <title>
      """
    # A group of subcommands is one entry.
    When I run "mw help page"
    Then STDOUT should contain:
      """
        category       Lists, adds and removes the categories of a page.
      """
    When I run "mw help site"
    Then STDOUT should contain:
      """
        read-only  Switches the read-only mode of the wiki, and shows it.
      """
    When I try "mw page category nope"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: 'nope' is not a registered subcommand of 'page category'. See 'mw help page category' for available subcommands.
      """
    When I try "mw page category-list Main_Page"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: 'category-list' is not a registered subcommand of 'page'. See 'mw help page' for available subcommands.
      """

  Scenario: Complete command lines
    # A trailing space ends a word: sed shows it as _.
    When I run "mw cli completions --line='MW_X=1 HOME=/tmp mw pa' | sed 's/ $/_/'"
    Then STDOUT should be:
      """
      page_
      parse_
      """
    When I run "mw cli completions --line='mw @prod --quiet cli package ' | sed 's/ $/_/'"
    Then STDOUT should be:
      """
      get_
      install_
      is-installed_
      list_
      path_
      uninstall_
      update_
      """
    When I run "mw cli completions --line='mw cli info --format=json --f'"
    Then STDOUT should be:
      """
      --fields=
      --field=
      """
    When I run "mw cli completions --line='mw cli info --quiet --xyz' --point=22 | sed 's/ $/_/'"
    Then STDOUT should be:
      """
      --format=
      --fields=
      --field=
      --path=
      --ssh=
      --user=
      --skip-packages_
      """
    When I run "mw cli completions --line='mw help cli pack' | sed 's/ $/_/'"
    Then STDOUT should be:
      """
      package_
      """
    When I run "mw cli completions --line='mw page get Ma'"
    Then STDOUT should be:
      """
      """
    When I run "mw cli completions --line='mw nope '"
    Then STDOUT should be:
      """
      """
    Given a file "/tmp/complete.sh" with:
      """
      . /mw-cli/bin/mw-completion.bash
      COMP_LINE='mw cli info --form --path=/'
      COMP_POINT=18
      _mw_complete mw --form info
      echo "[${COMPREPLY[*]}]"
      COMP_LINE='mw cli info --format='
      COMP_POINT=21
      _mw_complete mw '' =
      echo "[${COMPREPLY[*]}]"
      COMP_LINE='mw @lo'
      COMP_POINT=6
      _mw_complete mw lo @
      echo "[${COMPREPLY[*]}]"
      """
    And a file "/tmp/complete/mw.ini" with:
      """
      [@local]
      path = /var/www/html
      """
    When I run "cd /tmp/complete && bash /tmp/complete.sh"
    Then STDOUT should be:
      """
      [--format=]
      []
      [local ]
      """

  Scenario: Show the mw version and environment
    When I run "mw cli version"
    Then STDOUT should be:
      """
      MW-CLI 0.1.0-dev
      """
    When I run "mw cli info --field=mw_cli_dir"
    Then STDOUT should be:
      """
      /mw-cli
      """
    When I run "mw cli info --field=mw_cli_phar_path"
    Then STDOUT should be:
      """
      """
    When I run "mw cli info"
    Then STDOUT should contain:
      """
      mw_cli_version	0.1.0-dev
      """

  Scenario: Unknown commands and parameters fail
    When I try "mw nope"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: 'nope' is not a registered mw command. See 'mw help' for available commands.
      """
    When I try "mw pgae list"
    Then the return code should be 1
    And STDERR should contain:
      """
      See 'mw help' for available commands.
      Did you mean 'page'?
      """
    When I try "mw page lst"
    Then STDERR should contain:
      """
      Did you mean 'list'?
      """
    When I try "mw cli nope"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: 'nope' is not a registered subcommand of 'cli'. See 'mw help cli' for available subcommands.
      """
    When I try "mw cli version --nope"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: Unknown parameter: --nope.
      """

  Scenario: mw finds the wiki from a subdirectory or --path
    When I run "cd /var/www/html/maintenance && mw maint showSiteStats"
    Then STDOUT should contain:
      """
      Total pages       : 1
      """
    When I try "cd /tmp && mw maint showSiteStats"
    Then the return code should be 1
    And STDERR should contain:
      """
      This does not seem to be a MediaWiki installation.
      """
    When I run "cd /tmp && mw --path=/var/www/html maint showSiteStats"
    Then STDOUT should contain:
      """
      Total pages       : 1
      """

  Scenario: A failing maintenance script fails mw
    When I try "mw maint noSuchScript"
    Then the return code should be 1

  Scenario: Aliases from mw.ini
    Given a file "/tmp/project/mw.ini" with:
      """
      [@local]
      path = /var/www/html
      [@remote]
      ssh = nobody@host.invalid
      """
    When I run "cd /tmp/project && mw @local maint showSiteStats"
    Then STDOUT should contain:
      """
      Total pages       : 1
      """
    When I try "cd /tmp/project && mw @nope cli version"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: Alias '@nope' not found.
      """
    When I run "cd /tmp/project && mw cli completions --line='mw --quiet @' | sed 's/ $/_/'"
    Then STDOUT should be:
      """
      @local_
      @remote_
      """
    When I run "cd /tmp/project && mw cli completions --line='mw @local @'"
    Then STDOUT should be:
      """
      """
    # Completion stays local, even with an alias that runs mw over SSH.
    When I run "cd /tmp/project && mw @remote cli completions --line='mw cli ver' | sed 's/ $/_/'"
    Then STDOUT should be:
      """
      version_
      """

  @ssh
  Scenario: Run a command over SSH
    When I run "cd /tmp && mw --ssh=root@localhost/var/www/html maint showSiteStats"
    Then STDOUT should contain:
      """
      Total pages       : 1
      """

  @ssh
  Scenario: A RemoteCommand in the SSH config doesn't stop mw
    When I run "mw --ssh=root@remotecmd/var/www/html site info --field=name"
    Then STDOUT should be:
      """
      Test Wiki
      """

  @ssh
  Scenario: Run a command through an SSH alias
    Given a file "/tmp/project/mw.ini" with:
      """
      [@prod]
      ssh = root@localhost
      path = /var/www/html
      """
    When I run "cd /tmp/project && mw @prod maint showSiteStats"
    Then STDOUT should contain:
      """
      Total pages       : 1
      """

  Scenario: Maintenance scripts get their arguments and exit code
    When I run "mw maint getText 'Main Page'"
    Then STDOUT should contain:
      """
      MediaWiki has been installed.
      """
    When I try "mw maint getText -- --help"
    Then STDOUT should contain:
      """
      Outputs page text to stdout
      """
    When I try "mw maint doesNotExist"
    Then the return code should be 1

  Scenario: Build a phar archive and run commands from it
    When I try "mw cli update"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: mw cli update only works when running from a phar archive.
      """
    When I run "php -d phar.readonly=0 /mw-cli/tools/build-phar.php /tmp/mw.phar"
    And I run "php /tmp/mw.phar cli version"
    Then STDOUT should contain:
      """
      MW-CLI 0.1.0-dev
      """
    When I run "php /tmp/mw.phar cli info --field=mw_cli_phar_path"
    Then STDOUT should be:
      """
      /tmp/mw.phar
      """
    When I run "php /tmp/mw.phar cli info --field=mw_cli_dir"
    Then STDOUT should be:
      """
      phar:///tmp/mw.phar
      """
    When I run "rm -f /tmp/mw.phar"

  Scenario: Update a Phar over HTTPS and check the installed version twice
    When I run "sh /mw-cli/tests/docker/test-update success"
    Then STDOUT should contain:
      """
      Success: Updated MW-CLI to 1.0.1.
      MW-CLI 1.0.1
      Success: MW-CLI is at the latest version.
      """

  Scenario Outline: A Phar that doesn't run isn't installed
    When I try "sh /mw-cli/tests/docker/test-update <case>"
    Then the return code should be 1
    And STDERR should contain:
      """
      , so it wasn't installed. `mw cli version` ended with exit code <code> and this output:
      <output>
      """
    And STDOUT should contain:
      """
      MW-CLI 1.0.0
      1.0.1.phar
      mw.phar
      """

    Examples:
      | case   | code | output             |
      | broken | 3    | Needs a newer PHP. |
      | other  | 0    | MW-CLI 1.0.2       |

  Scenario Outline: Fail a Phar update with a clear error
    When I try "sh /mw-cli/tests/docker/test-update <case>"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: <message>
      """

    Examples:
      | case      | message                                               |
      | flags     | Pass only one of --patch, --minor or --major.         |
      | offline   | Can't download 'https://localhost:18443/releases'.    |
      | missing   | Can't download 'https://localhost:18443/releases'.    |
      | invalid   | Invalid release list from                             |
      | insecure  | 'http://localhost/' isn't a secure URL.               |
      | loop      | Too many redirects while downloading                  |
      | otherkey  | The download doesn't match the release's signature.   |
      | mismatch  | The download doesn't match the release's signature.   |
      | corrupt   | Downloaded file is not a valid phar archive.          |
      | rollback  | The download isn't version 1.0.1.                     |
      | write     | Can't write                                           |
      | rename    | Can't replace                                         |
