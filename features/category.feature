Feature: List categories and the categories of a page

  Background:
    Given a file "/tmp/pages/Apple" with:
      """
      [[Category:Fruit]]
      """
    And a file "/tmp/pages/Banana" with:
      """
      [[Category:Fruit]] [[Category:Fruit/Yellow]]
      """
    And a file "/tmp/pages/Category:Citrus" with:
      """
      [[Category:Fruit]]
      """
    And a file "/tmp/pages/File:Pear" with:
      """
      [[Category:Fruit]]
      """
    And a file "/tmp/pages/Help:Peeling" with:
      """
      [[Category:Help:Guides]]
      """
    When I run "mw maint importTextFiles --quiet /tmp/pages/*"
    # Newer MediaWiki versions update category counts in a job.
    And I run "mw maint runJobs --quiet"

  Scenario: Categories with members are listed with their counts
    # Scoped with --prefix: Semantic MediaWiki adds categories of its own.
    When I run "mw category list --prefix=fruit"
    Then STDOUT should be:
      """
      title	pages	subcats	files
      Fruit	2	1	1
      Fruit/Yellow	1	0	0
      """
    When I run "mw category list --prefix=Fruit/ --format=csv --fields=title,members"
    Then STDOUT should be:
      """
      title,members
      Fruit/Yellow,1
      """
    When I run "mw category list --prefix=Fruit --limit=1 --field=title"
    Then STDOUT should be:
      """
      Fruit
      """
    When I run "mw category list --prefix=Help: --fields=title,members --format=json"
    Then STDOUT should be:
      """
      [{"title":"Help:Guides","members":1}]
      """
    When I run "mw category list --prefix=Nothing --format=count"
    Then STDOUT should be:
      """
      0
      """
    When I run "mw category list --limit=1 --format=count"
    Then STDOUT should be:
      """
      1
      """

  Scenario: An emptied category is not listed
    When I run "echo 'No more fruit' | mw page update Apple && echo 'No more fruit' | mw page update Banana"
    And I run "echo 'Gone' | mw page update Category:Citrus && echo 'Gone' | mw page update File:Pear"
    And I run "mw maint runJobs --quiet"
    And I run "mw category list --prefix=Fruit --format=count"
    Then STDOUT should be:
      """
      0
      """

  Scenario: Categories of a page, sorted by name
    When I run "mw page category list Banana"
    Then STDOUT should be:
      """
      title
      Fruit
      Fruit/Yellow
      """
    When I run "mw page category list banana --limit=1 --field=title"
    Then STDOUT should be:
      """
      Fruit
      """
    When I run "mw page category list Main_Page --field=title --format=json"
    Then STDOUT should be:
      """
      []
      """
    When I run "mw page category list Main_Page --format=count"
    Then STDOUT should be:
      """
      0
      """

  Scenario: Categories of a missing or invalid page fail
    When I try "mw page category list Nope"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: Page 'Nope' doesn't exist.
      """
    And STDOUT should be:
      """
      """
    When I try "mw page category list '<'"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: Invalid title '<'.
      """
    When I try "mw page category list"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: Missing argument: title.
      """

  Scenario: Add a page to categories and remove it from them
    Given a file "/tmp/fruit-box" with:
      """
      [[Category:Boxed]]
      """
    When I run "mw page create Template:Fruit_box /tmp/fruit-box"
    And I run "echo 'A pear. {{Fruit box}}' | mw page create Pear"
    And I run "mw page category add Pear Fruit Category:Green fruit Boxed --summary='Sort pears'"
    Then STDOUT should be like:
      """
      Success: Added page 'Pear' to category 'Fruit' (revision {id}).
      Success: Added page 'Pear' to category 'Green' (revision {id}).
      """
    And STDERR should contain:
      """
      Warning: Page 'Pear' is already in category 'Boxed'.
      """
    When I run "mw page get Pear"
    Then STDOUT should be:
      """
      A pear. {{Fruit box}}
      [[Category:Fruit]]
      [[Category:Green]]
      """
    When I run "mw page history Pear --fields=comment --limit=1"
    Then STDOUT should contain:
      """
      Sort pears
      """
    When I run "mw page category add Pear Fruit"
    Then STDOUT should be:
      """
      """
    And STDERR should contain:
      """
      Warning: Page 'Pear' is already in category 'Fruit'.
      """
    Given a file "/tmp/pear-text" with:
      """
      * Pears[[ category : green |G]]
      [[Category:Fruit]] Pears are green. <includeonly/>
      * See [[:Category:Fruit]] and [[ :Category:Fruit]]. {{Fruit box}} <nowiki/>
      [[Category:Red%20fruit]][[Category:Boxed]]
      <!-- [[Category:Fruit]] --><nowiki>[[Category:Fruit]]</nowiki>
      <includeonly>[[Category:Fruit]]</includeonly>
        [[Category:Fruit|Pear]] [[Category:Fruit]]
      [[Kategorie:Fruit]]
      """
    When I run "mw page update Pear /tmp/pear-text"
    And I run "mw page category remove Pear green Fruit 'Red fruit' Boxed Vegetables"
    Then STDOUT should be like:
      """
      Success: Removed page 'Pear' from category 'Green' (revision {id}).
      Success: Removed page 'Pear' from category 'Fruit' (revision {id}).
      Success: Removed page 'Pear' from category 'Red fruit' (revision {id}).
      Success: Removed page 'Pear' from category 'Boxed' (revision {id}).
      """
    And STDERR should contain:
      """
      Warning: Page 'Pear' stays in category 'Boxed', which a template or a link that wasn't removed adds.
      Warning: Page 'Pear' isn't in category 'Vegetables'.
      """
    When I run "mw page get Pear"
    Then STDOUT should be:
      """
      * Pears
      Pears are green. <includeonly/>
      * See [[:Category:Fruit]] and [[ :Category:Fruit]]. {{Fruit box}} <nowiki/>
      <!-- [[Category:Fruit]] --><nowiki>[[Category:Fruit]]</nowiki>
      <includeonly>[[Category:Fruit]]</includeonly>
      [[Kategorie:Fruit]]
      """

  Scenario: Adding and removing categories checks the page first
    When I try "mw page category add Nope Fruit"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: Page 'Nope' doesn't exist.
      """
    When I run "echo '{}' | mw page create MediaWiki:Fruit.json"
    And I try "mw page category remove MediaWiki:Fruit.json Fruit"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: Page 'MediaWiki:Fruit.json' isn't wikitext.
      """
    When I run "printf 'Text <!-- open' | mw page create Open"
    And I try "mw page category add Open Fruit"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: A link to category 'Fruit' at the end of page 'Open' would have no effect: the text ends in a comment or <includeonly> tag.
      """
    # A redirect's target is no category of the page.
    When I run "echo '#REDIRECT [[Category:Fruit]]' | mw page create Old"
    And I run "mw page category remove Old Fruit"
    Then STDERR should contain:
      """
      Warning: Page 'Old' isn't in category 'Fruit'.
      """
    # Text that is lost, and a content model that is no longer installed.
    Given a file "/tmp/lose.sql" with:
      """
      UPDATE content SET content_address = 'tt:999999' WHERE content_id IN (SELECT slot_content_id FROM slots, page WHERE slot_revision_id = page_latest AND page_title = 'Old');
      UPDATE content_models SET model_name = 'gone' WHERE model_name = 'json';
      """
    When I run "mw maint sql /tmp/lose.sql"
    And I try "mw page category add Old Fruit"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: The text of page 'Old' can't be read.
      """
    When I try "mw page category add MediaWiki:Fruit.json Fruit"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: Page 'MediaWiki:Fruit.json' isn't wikitext.
      """
    When I try "mw page category add Apple '<'"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: Invalid category '<'.
      """

  Scenario: A bad limit fails on every list command
    When I try "mw category list --limit=0"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: --limit must be a positive number.
      """
    When I try "mw page category list Banana --limit=two"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: --limit must be a positive number.
      """
    When I try "mw page list --limit=-1"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: --limit must be a positive number.
      """
    When I try "mw backlinks Apple --limit=1.5"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: --limit must be a positive number.
      """
    When I try "mw transclusions Apple --limit="
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: --limit must be a positive number.
      """
