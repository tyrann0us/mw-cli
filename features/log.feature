Feature: List log entries

  Scenario: Log entries are listed newest first and filtered
    When I run "echo x | mw page create Foo && mw page delete Foo --yes --reason=Spam"
    And I run "mw user create Alice && echo y | mw --user=Alice page create Bar"
    And I run "mw log list --type=delete --fields=type,action,title,user,comment --format=csv"
    Then STDOUT should be:
      """
      type,action,title,user,comment
      delete,delete,Foo,"Maintenance script",Spam
      """
    When I run "mw log list --by=Alice --fields=type,action,title --format=csv"
    Then STDOUT should be:
      """
      type,action,title
      create,create,Bar
      """
    When I run "mw log list --page=Foo --fields=action --format=csv"
    Then STDOUT should be:
      """
      action
      delete
      create
      """
    When I run "mw log list --limit=1 --field=title"
    Then STDOUT should be:
      """
      Bar
      """
    When I try "mw log list --type=nope"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: Invalid log type 'nope'. Use one of:
      """
    And STDERR should contain:
      """
      , delete,
      """
    When I try "mw log list --page=Special:"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: Invalid title 'Special:'.
      """
    When I try "mw log list --page=#Top"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: Invalid title '#Top'.
      """
    When I try "mw log list --by="
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: --by needs a value.
      """

  Scenario: Hidden parts of an entry are left out and not matched
    When I run "mw user create Alice && echo y | mw --user=Alice page create Bar"
    Given a file "/tmp/hide.sql" with:
      """
      UPDATE logging SET log_deleted = 7 WHERE log_title = 'Bar';
      """
    When I run "mw maint sql /tmp/hide.sql"
    And I run "mw log list --limit=1 --format=json --fields=type,action,title,user,comment"
    Then STDOUT should be:
      """
      [{"type":"create","action":null,"title":null,"user":null,"comment":null}]
      """
    When I run "mw log list --by=Alice --format=count"
    Then STDOUT should be:
      """
      0
      """
    When I run "mw log list --page=Bar --format=count"
    Then STDOUT should be:
      """
      0
      """
