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

  Scenario: The details of an entry are shown with --fields=params
    When I run "echo x | mw page create Foo && mw page move Foo Bar"
    And I run "mw user create Alice && mw user add-group Alice bot"
    And I run "mw log list --page=Foo --fields=action,params --format=csv"
    Then STDOUT should be:
      """
      action,params
      move,"{""target_ns"":0,""target_title"":""Bar"",""suppressredirect"":false}"
      create,
      """
    When I run "mw log list --page=Foo --fields=action,params --format=json"
    Then STDOUT should be:
      """
      [{"action":"move","params":{"target_ns":0,"target_title":"Bar","suppressredirect":false}},{"action":"create","params":null}]
      """
    When I run "mw log list --type=rights --field=params"
    Then STDOUT should contain:
      """
      "oldgroups":[],"newgroups":["bot"]
      """
    # Old entries have their details as lines of text, here the groups "user" and "bot\xFF".
    Given a file "/tmp/old.sql" with:
      """
      UPDATE logging SET log_params = x'757365720a626f74ff' WHERE log_type = 'rights';
      """
    When I run "mw maint sql /tmp/old.sql"
    And I run "mw log list --type=rights --format=json --field=params"
    Then STDOUT should contain:
      """
      [{"oldgroups":["user"],"newgroups":["bot�"]
      """
    Given a file "/tmp/hide.sql" with:
      """
      UPDATE logging SET log_deleted = 1 WHERE log_type = 'move';
      """
    When I run "mw maint sql /tmp/hide.sql"
    And I run "mw log list --type=move --fields=action,params,user --format=json"
    Then STDOUT should be:
      """
      [{"action":null,"params":null,"user":"Maintenance script"}]
      """
