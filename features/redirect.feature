Feature: List and fix double and broken redirects

  Background:
    Given a file "/tmp/redirects/Alias" with:
      """
      #REDIRECT [[Banana]]
      """
    And a file "/tmp/redirects/Banana" with:
      """
      #REDIRECT [[Apple]]
      """
    And a file "/tmp/redirects/Apple" with:
      """
      A fruit.
      """
    And a file "/tmp/redirects/Peel" with:
      """
      #REDIRECT [[Banana#Peel]]
      """
    And a file "/tmp/redirects/Gone" with:
      """
      #REDIRECT [[Nowhere]]
      """
    And a file "/tmp/redirects/Far" with:
      """
      #REDIRECT [[Gone]]
      """
    And a file "/tmp/redirects/Loop" with:
      """
      #REDIRECT [[Loop back]]
      """
    And a file "/tmp/redirects/Loop back" with:
      """
      #REDIRECT [[Loop]]
      """
    And a file "/tmp/redirects/Static" with:
      """
      #REDIRECT [[Banana]] __STATICREDIRECT__
      """
    And a file "/tmp/redirects/Random" with:
      """
      #REDIRECT [[Special:Random]]
      """
    And a file "/tmp/redirects/Lucky" with:
      """
      #REDIRECT [[Random]]
      """
    # MediaWiki:Mainpage has a default text, so it counts as existing.
    And a file "/tmp/redirects/Home" with:
      """
      #REDIRECT [[MediaWiki:Mainpage]]
      """
    And a file "/tmp/redirects/Outside" with:
      """
      #REDIRECT [[mw:Apple]]
      """
    And a file "/tmp/redirects/Via" with:
      """
      #REDIRECT [[Outside]]
      """
    And a file "/tmp/redirects/Stale" with:
      """
      #REDIRECT [[Apple]]
      """
    # A redirect table that still lists an old target, as if it hadn't caught up with an edit.
    And a file "/tmp/stale.sql" with:
      """
      UPDATE redirect SET rd_title = 'Banana' WHERE rd_from = (SELECT page_id FROM page WHERE page_namespace = 0 AND page_title = 'Stale');
      """
    When I run "mw maint importTextFiles --quiet /tmp/redirects/*"
    And I run "mw maint sql /tmp/stale.sql"

  Scenario: List double and broken redirects
    When I run "mw redirect list --fields=title,type,final,target"
    Then STDOUT should be:
      """
      title	type	final	target
      Alias	double	Apple	Banana
      Far	double	Nowhere	Gone
      Gone	broken		Nowhere
      Loop	double		Loop back
      Loop back	double		Loop
      Lucky	double	Special:Random	Random
      Peel	double	Apple	Banana
      Stale	double	Apple	Banana
      Static	double	Apple	Banana
      Via	double	mw:Apple	Outside
      """
    When I run "mw redirect list --type=broken --field=title"
    Then STDOUT should be:
      """
      Gone
      """
    When I run "mw redirect list --type=double --limit=2 --format=count"
    Then STDOUT should be:
      """
      2
      """
    When I run "mw redirect list --type=broken --format=ids"
    Then STDOUT should be like:
      """
      {id}
      """
    When I run "mw redirect list --type=broken --fields=title --format=ids"
    Then STDOUT should be like:
      """
      {id}
      """
    When I try "mw redirect list --type=triple"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: Invalid type 'triple'. Use one of: double, broken.
      """

  Scenario: Fix double and broken redirects
    When I run "mw redirect fix --dry-run"
    Then STDOUT should be:
      """
      Would point redirect 'Alias' at 'Apple'
      Would point redirect 'Lucky' at 'Special:Random'
      Would point redirect 'Peel' at 'Apple#Peel'
      Would point redirect 'Via' at 'mw:Apple'
      Would delete redirect 'Gone' to missing page 'Nowhere'
      Success: 5 redirects to be fixed.
      """
    And STDERR should contain:
      """
      Warning: Skipped redirect 'Far': its chain ends at missing page 'Nowhere'.
      Warning: Skipped redirect 'Loop': it is part of a loop.
      Warning: Skipped redirect 'Loop back': it is part of a loop.
      Warning: Skipped redirect 'Stale': it changed.
      Warning: Skipped redirect 'Static': it is marked __STATICREDIRECT__.
      """
    When I run "mw redirect fix --yes"
    Then STDOUT should be like:
      """
      Pointed redirect 'Alias' at 'Apple' (revision {id}).
      Pointed redirect 'Lucky' at 'Special:Random' (revision {id}).
      Pointed redirect 'Peel' at 'Apple#Peel' (revision {id}).
      Pointed redirect 'Via' at 'mw:Apple' (revision {id}).
      Deleted redirect 'Gone' to missing page 'Nowhere'.
      Success: Fixed 5 redirects.
      """
    When I run "mw page get Peel"
    Then STDOUT should be:
      """
      #REDIRECT [[Apple#Peel]]
      """
    When I run "mw page get Via"
    Then STDOUT should be:
      """
      #REDIRECT [[mw:Apple]]
      """
    When I run "mw page history Alias --fields=comment --limit=1"
    Then STDOUT should contain:
      """
      Fix double redirect to 'Apple'
      """
    When I run "mw redirect list --field=title"
    Then STDOUT should be:
      """
      Far
      Loop
      Loop back
      Stale
      Static
      """
    # The chain that ended at the deleted redirect is broken now, for the next run. It is deleted
    # at once, although it has more revisions than MediaWiki deletes at a time.
    When I run "echo '#REDIRECT [[Gone]] ' | mw page update Far --summary=Edit && echo '#REDIRECT [[Gone]] again' | mw page update Far"
    And I run "MW_CLI_TEST_DELETE_BATCH=1 mw redirect fix --type=broken --yes"
    Then STDOUT should be:
      """
      Deleted redirect 'Far' to missing page 'Gone'.
      Success: Fixed 1 redirect.
      """
    When I try "mw page get Far"
    Then the return code should be 1
    When I run "mw redirect fix --type=broken --yes"
    Then STDOUT should be:
      """
      Success: Fixed 0 redirects.
      """

  Scenario: Redirects whose text can't be read
    Given a file "/tmp/lose.sql" with:
      """
      UPDATE content SET content_address = 'tt:999999' WHERE content_id IN (SELECT slot_content_id FROM slots, page WHERE slot_revision_id = page_latest AND page_title IN ('Banana', 'Far'));
      """
    When I run "mw maint sql /tmp/lose.sql"
    And I run "mw redirect list --fields=title,final"
    Then STDOUT should contain:
      """
      Alias	Banana
      """
    When I run "mw redirect fix --dry-run"
    Then STDERR should contain:
      """
      Warning: Skipped redirect 'Alias': its target can't be changed.
      """
    # MediaWiki would write the dollar sign and the digits as a back reference.
    When I run "echo Cheap | mw page create 'Cost $10' && echo '#REDIRECT [[Cost $10]]' | mw page create Cost"
    And I run "echo '#REDIRECT [[Cost]]' | mw page create Price"
    And I run "mw redirect fix --dry-run"
    Then STDERR should contain:
      """
      Warning: Skipped redirect 'Price': its target can't be changed.
      """
    And STDERR should contain:
      """
      Warning: Skipped redirect 'Far': its text can't be read.
      """
