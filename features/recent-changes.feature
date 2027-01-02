Feature: List recent changes

  Background:
    Given a wiki
    And I run "mw maint sql --query='DELETE FROM recentchanges'"
    When I run "echo 'Hello' | mw maint edit --summary=Create Sandbox"
    And I run "echo 'Hello again' | mw maint edit -- --user=Admin --summary=Update Sandbox"
    And I run "echo 'Help' | mw maint edit -- --user=Admin Help:Intro"
    And I run "mw maint protect --reason=Vandalism Sandbox"

  Scenario: Recent changes are listed newest first
    When I run "mw recent-changes list --fields=type,action,comment,title,user"
    Then STDOUT should be:
      """
      type	action	comment	title	user
      log	protect/protect	Vandalism	Sandbox	Maintenance script
      new			Help:Intro	Admin
      edit		Update	Sandbox	Admin
      new		Create	Sandbox	Maintenance script
      """
    When I run "mw recent-changes list --limit=2 --format=ids"
    Then STDOUT should be like:
      """
      {id} {id}
      """
    When I run "mw recent-changes list --limit=2 --format=csv --fields=id,title,namespace"
    Then STDOUT should be like:
      """
      id,title,namespace
      {id},Sandbox,0
      {id},Help:Intro,12
      """
    When I run "mw recent-changes list --limit=1 --format=yaml --fields=timestamp"
    Then STDOUT should contain:
      """
      timestamp: "20
      """
    And STDOUT should contain:
      """
      :
      """

  Scenario: Recent changes can be filtered
    When I run "mw recent-changes list --by=admin --field=title"
    Then STDOUT should be:
      """
      Help:Intro
      Sandbox
      """
    When I run "mw recent-changes list --type=edit --format=json --fields=title,type,revision"
    Then STDOUT should be like:
      """
      [{"title":"Sandbox","type":"edit","revision":{id}}]
      """
    When I run "mw recent-changes list --type=new --namespace=Help --field=title"
    Then STDOUT should be:
      """
      Help:Intro
      """

  Scenario: Only changes from a time on are listed with --since
    Given a file "/tmp/old.sql" with:
      """
      UPDATE recentchanges SET rc_timestamp = '20200102120000' WHERE rc_source = 'mw.edit';
      UPDATE recentchanges SET rc_timestamp = '20200101120000' WHERE rc_source = 'mw.new';
      """
    When I run "mw maint sql /tmp/old.sql"
    And I run "mw recent-changes list --since=yesterday --field=type"
    Then STDOUT should be:
      """
      log
      """
    When I run "mw recent-changes list --since='2020-01-02 12:00 UTC' --field=type"
    Then STDOUT should be:
      """
      log
      edit
      """
    When I run "mw recent-changes list --since='2020-01-02 12:00:01 UTC' --format=count"
    Then STDOUT should be:
      """
      1
      """
    When I run "mw recent-changes list --since='2020-01-02 12:00 UTC' --limit=1 --format=count"
    Then STDOUT should be:
      """
      1
      """

  Scenario: Hidden user names, edit summaries and log actions stay hidden
    Given a file "/tmp/hide.sql" with:
      """
      UPDATE recentchanges SET rc_deleted = 6 WHERE rc_namespace = 0 AND rc_title = 'Sandbox' AND rc_last_oldid > 0 AND rc_log_type IS NULL;
      UPDATE recentchanges SET rc_deleted = 1 WHERE rc_log_type IS NOT NULL;
      """
    When I run "mw maint sql /tmp/hide.sql"
    And I run "mw recent-changes list --limit=3 --format=json --fields=type,title,namespace,action,revision,user,comment"
    Then STDOUT should be like:
      """
      [{"type":"log","title":null,"namespace":null,"action":null,"revision":null,"user":"Maintenance script","comment":"Vandalism"},{"type":"new","title":"Help:Intro","namespace":12,"action":null,"revision":{id},"user":"Admin","comment":""},{"type":"edit","title":"Sandbox","namespace":0,"action":null,"revision":{id},"user":null,"comment":null}]
      """
    When I run "mw recent-changes list --by=Admin --field=title"
    Then STDOUT should be:
      """
      Help:Intro
      """
    When I run "mw recent-changes list --namespace=0 --field=type"
    Then STDOUT should be:
      """
      edit
      new
      """

  Scenario: Bad filters fail
    When I try "mw recent-changes list --type=delete"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: Invalid type 'delete'. Use one of: edit, new, log.
      """
    When I try "mw recent-changes list --limit=0"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: --limit must be a positive number.
      """
    When I try "mw recent-changes list --since=sometime"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: Invalid time 'sometime'. Use a past time like 'yesterday' or '-2 days'.
      """
    When I try "mw recent-changes list --by="
    Then STDERR should contain:
      """
      Error: --by needs a value.
      """

  Scenario: Edits by a user with the bot right are marked as bot edits
    When I run "mw user create Robot robot@example.org && mw user add-group Robot bot"
    And I run "mw maint sql --query='DELETE FROM recentchanges'"
    And I run "echo 'Hello' | mw --user=Robot page create Foo"
    And I run "mw --user=Robot search-replace Hello Bye --yes"
    # MediaWiki marks log entries by itself.
    And I run "mw --user=Robot page move Foo Bar"
    And I run "echo 'Hello' | mw --user=Admin page update Bar"
    And I run "echo 'Bye' | mw page update Bar"
    And I run "mw maint sql --query='SELECT rc_title, rc_source, rc_bot FROM recentchanges ORDER BY rc_id'"
    Then STDOUT should be:
      """
      stdClass Object
      (
          [rc_title] => Foo
          [rc_source] => mw.new
          [rc_bot] => 1
      )
      stdClass Object
      (
          [rc_title] => Foo
          [rc_source] => mw.edit
          [rc_bot] => 1
      )
      stdClass Object
      (
          [rc_title] => Sandbox
          [rc_source] => mw.edit
          [rc_bot] => 1
      )
      stdClass Object
      (
          [rc_title] => Foo
          [rc_source] => mw.log
          [rc_bot] => 1
      )
      stdClass Object
      (
          [rc_title] => Bar
          [rc_source] => mw.edit
          [rc_bot] => 0
      )
      stdClass Object
      (
          [rc_title] => Bar
          [rc_source] => mw.edit
          [rc_bot] => 0
      )
      """
