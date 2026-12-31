Feature: Search and replace text in many pages

  Scenario: A dry run prints a diff and saves nothing
    Given a wiki
    And a file "/tmp/foo.wiki" with:
      """
      Hello world
      second line
      third line
      fourth line
      """
    When I run "mw page create Foo /tmp/foo.wiki && echo 'No match' | mw page create Bar"
    And I run "mw search-replace '(w)orld|FOURTH' '$1ORLD' --regex --regex-flags=i --dry-run"
    Then STDOUT should be:
      """
      --- Foo
      +++ Foo
      @@ -1,4 +1,4 @@
      -Hello world
      +Hello wORLD
       second line
       third line
      -fourth line
      +ORLD line
      Success: 2 replacements in 1 page to be made.
      """
    When I run "mw page get Foo"
    Then STDOUT should contain:
      """
      Hello world
      """

  Scenario: Replace in all content pages after confirmation
    When I run "echo 'Hello world' | mw page create Foo && echo 'world' | mw page create Help:Foo"
    And I try "mw search-replace world there"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: No answer on stdin. Pass --yes to run without confirmation.
      """
    When I run "echo n | mw search-replace world there"
    Then STDERR should contain:
      """
      Make 1 replacement in 1 page? [y/n]
      """
    When I run "echo y | mw search-replace world there --summary="
    Then STDOUT should be like:
      """
      Updated page 'Foo' (revision {id}, 1 replacement).
      Success: Made 1 replacement in 1 page.
      """
    Given a file "/tmp/q.sql" with:
      """
      SELECT actor_name, comment_text, rev_minor_edit FROM revision
      JOIN actor ON rev_actor = actor_id JOIN comment ON rev_comment_id = comment_id JOIN page ON rev_page = page_id
      WHERE page_namespace = 0 AND page_title = 'Foo' ORDER BY rev_id DESC LIMIT 1;
      """
    When I run "mw maint sql /tmp/q.sql"
    Then STDOUT should contain:
      """
          [actor_name] => Maintenance script
          [comment_text] => Replace "world" with "there" (mw search-replace)
          [rev_minor_edit] => 0
      """
    When I run "mw page get Help:Foo"
    Then STDOUT should be:
      """
      world
      """
    When I run "mw search-replace world there"
    Then STDOUT should be:
      """
      Success: Made 0 replacements.
      """
    When I run "mw search-replace world there --dry-run"
    Then STDOUT should be:
      """
      Success: 0 replacements to be made.
      """

  Scenario: The search text and the replacement are literal without --regex
    Given a file "/tmp/foo.wiki" with:
      """
      {{Old}} [[Old]] a/b #1 a.c abc
      """
    When I run "mw page create Foo /tmp/foo.wiki"
    And I run "mw search-replace '{{Old}}' '{{New}}' --yes"
    And I run "mw search-replace '[[Old]]' '[[New]]' --yes"
    And I run "mw search-replace 'a.c' '$0 \0 \\$1' --yes"
    And I run "mw page get Foo"
    Then STDOUT should be:
      """
      {{New}} [[New]] a/b #1 $0 \0 \\$1 abc
      """
    # Characters that often delimit a pattern need no escaping.
    When I run "mw search-replace '(a)/b #(\d)' '$2~$1' --regex --yes"
    And I run "mw page get Foo"
    Then STDOUT should be:
      """
      {{New}} [[New]] 1~a $0 \0 \\$1 abc
      """

  Scenario: Scope by category and namespace
    When I run "echo 'a [[Category:Fruit]]' | mw page create Apple && echo 'a [[Category:Fruit]]' | mw page create Help:Apple"
    And I run "echo 'a' | mw page create Help:Banana"
    And I run "mw --user=Admin search-replace 'a ' 'b ' --category=Category:Fruit --namespace=Help --summary=Fruit --minor --yes"
    Then STDOUT should be like:
      """
      Updated page 'Help:Apple' (revision {id}, 1 replacement).
      Success: Made 1 replacement in 1 page.
      """
    Given a file "/tmp/q.sql" with:
      """
      SELECT actor_name, comment_text, rev_minor_edit FROM revision
      JOIN actor ON rev_actor = actor_id JOIN comment ON rev_comment_id = comment_id JOIN page ON rev_page = page_id
      WHERE page_namespace = 12 AND page_title = 'Apple' ORDER BY rev_id DESC LIMIT 1;
      """
    When I run "mw maint sql /tmp/q.sql"
    Then STDOUT should contain:
      """
          [actor_name] => Admin
          [comment_text] => Fruit
          [rev_minor_edit] => 1
      """
    When I run "mw search-replace '^a' c --regex --category=Fruit --dry-run"
    Then STDOUT should contain:
      """
      +++ Apple
      """
    And STDOUT should contain:
      """
      Success: 1 replacement in 1 page to be made.
      """
    When I run "mw search-replace '^a' c --regex --namespace=Help --dry-run"
    Then STDOUT should contain:
      """
      +++ Help:Banana
      """
    And STDOUT should contain:
      """
      Success: 1 replacement in 1 page to be made.
      """

  Scenario: Everything is checked before the first save
    When I run "echo 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaa!b' | mw page create Foo"
    And I run "echo '[1]' | mw page create MediaWiki:Foo.json"
    And I try "mw search-replace '' x"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: The search text is empty.
      """
    When I try "mw search-replace a x --regex-flags=i"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: --regex-flags needs --regex.
      """
    When I try "mw search-replace '(a' x --regex"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: Invalid regex '(a': Compilation failed: missing closing parenthesis at offset 2.
      """
    When I try "mw search-replace 'a\' x --regex"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: Invalid regex 'a\': \ at end of pattern.
      """
    When I try "mw search-replace a x --regex --regex-flags=iq"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: Invalid regex 'a': Unknown modifier 'q'.
      """
    When I try "mw search-replace a x --namespace=Nope"
    Then STDERR should contain:
      """
      Error: Unknown namespace 'Nope'.
      """
    When I try "mw search-replace a x --namespace="
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: Unknown namespace ''.
      """
    When I try "mw search-replace a x --category='<'"
    Then STDERR should contain:
      """
      Error: Invalid category '<'.
      """
    When I try "mw --user=Nobody search-replace a x"
    Then STDERR should contain:
      """
      Error: User 'Nobody' doesn't exist.
      """
    When I try "mw search-replace '(*LIMIT_MATCH=1000)(a+)+b' x --regex --yes"
    Then STDERR should contain:
      """
      Error: Regex failed on 'Foo': Backtrack limit exhausted.
      """
    When I try "mw search-replace ']' '' --namespace=MediaWiki --yes"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: The replacement would make 'MediaWiki:Foo.json' invalid json content.
      """
    Given a file "/tmp/q.sql" with:
      """
      SELECT COUNT(*) AS n FROM revision WHERE rev_id >= (
        SELECT MIN(rev_id) FROM revision JOIN page ON rev_page = page_id
        WHERE page_namespace = 8 AND page_title = 'Foo.json'
      );
      """
    When I run "mw maint sql /tmp/q.sql"
    Then STDOUT should be:
      """
      stdClass Object
      (
          [n] => 1
      )
      """

  Scenario: Pages edited after they were read are skipped
    When I run "echo a | mw page create Foo && echo a | mw page create Bar"
    And I try "rm -f /tmp/err; (until grep -q 'y/n' /tmp/err 2>/dev/null; do sleep 0.2; done; echo b | mw page update Bar >/dev/null; echo y) | mw search-replace '^a$' c --regex 2>/tmp/err; rc=$?; cat /tmp/err >&2; rm /tmp/err; exit $rc"
    Then the return code should be 1
    And STDOUT should be like:
      """
      Updated page 'Foo' (revision {id}, 1 replacement).
      """
    And STDERR should contain:
      """
      Warning: Skipped page 'Bar': Edit conflict.
      """
    And STDERR should contain:
      """
      Error: Made 1 replacement in 1 page, skipped 1 page.
      """
    When I run "mw page get Bar"
    Then STDOUT should be:
      """
      b
      """

  Scenario: Pages whose text can't be read are skipped
    When I run "echo a | mw page create Foo && echo a | mw page create Lost && echo 'a {}' | mw page create MediaWiki:Gone.css"
    Given a file "/tmp/lose.sql" with:
      """
      UPDATE content SET content_address = 'tt:999999' WHERE content_id IN (SELECT slot_content_id FROM slots, page WHERE slot_revision_id = page_latest AND page_title = 'Lost');
      UPDATE content_models SET model_name = 'gone' WHERE model_name = 'css';
      """
    When I run "mw maint sql /tmp/lose.sql"
    And I try "mw search-replace '^a$' b --regex --dry-run"
    Then the return code should be 1
    And STDERR should contain:
      """
      Warning: Skipped page 'Lost': its text can't be read.
      Error: 1 replacement in 1 page to be made, skipped 1 page.
      """
    When I try "mw search-replace '^a$' b --regex --yes"
    Then the return code should be 1
    And STDOUT should be like:
      """
      Updated page 'Foo' (revision {id}, 1 replacement).
      """
    And STDERR should contain:
      """
      Warning: Skipped page 'Lost': its text can't be read.
      Error: Made 1 replacement in 1 page, skipped 1 page.
      """
    When I try "mw search-replace no-such-text b --namespace=MediaWiki --yes"
    Then the return code should be 1
    And STDERR should contain:
      """
      Warning: Skipped page 'MediaWiki:Gone.css': its text can't be read.
      Error: Made 0 replacements, skipped 1 page.
      """

  Scenario: Characters stay whole and the text stays UTF-8
    When I run "echo 'ü a' | mw page create Foo && echo a | mw page create Broken"
    And I run "mw search-replace '[äö]' x --regex --yes"
    Then STDOUT should be:
      """
      Success: Made 0 replacements.
      """
    # PCRE's JIT compiler refuses \C.
    When I try "php -d pcre.jit=0 $(which mw) search-replace '^\C' x --regex --yes"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: The replacement would make 'Foo' invalid wikitext content.
      """
    When I try "mw search-replace a $(printf '\374') --yes"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: The search text and the replacement must be valid UTF-8.
      """
    # Latin-1 text, as another program may have written it to the database.
    Given a file "/tmp/break.sql" with:
      """
      INSERT INTO text (old_id, old_text, old_flags) VALUES (999999, X'61FC', 'utf-8');
      UPDATE content SET content_address = 'tt:999999' WHERE content_id IN (SELECT slot_content_id FROM slots, page WHERE slot_revision_id = page_latest AND page_title = 'Broken');
      """
    When I run "mw maint sql /tmp/break.sql"
    And I try "mw search-replace a b --regex --regex-flags=i --yes"
    Then the return code should be 1
    And STDOUT should contain:
      """
      Updated page 'Foo'
      """
    And STDERR should contain:
      """
      Warning: Skipped page 'Broken': its text isn't valid UTF-8.
      """
    And STDERR should contain:
      """
      , skipped 1 page.
      """

  Scenario: A change that the pre-save transform undoes saves nothing
    When I run "echo a | mw page create Foo"
    And I run "mw search-replace 'a$' 'a ' --regex --namespace=0 --yes"
    Then STDERR should contain:
      """
      Warning: No change: page 'Foo' would be saved with the same text.
      """
    And STDOUT should be:
      """
      Success: Made 0 replacements in 0 pages.
      """
