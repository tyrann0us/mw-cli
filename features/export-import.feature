Feature: Export and import MediaWiki XML dumps

  Scenario: Export pages to stdout and a file
    When I run "echo First | mw page create Alpha && echo Second | mw page update Alpha && echo Help text | mw page create Help:Guide"
    And I run "mw export Alpha"
    Then STDOUT should contain:
      """
      <title>Alpha</title>
      """
    And STDOUT should contain:
      """
      Second
      """
    And STDOUT should not contain:
      """
      First
      """
    When I run "mw export Alpha --full --file=/tmp/alpha.xml"
    Then STDOUT should be:
      """
      Success: Exported the pages to '/tmp/alpha.xml'.
      """
    When I run "cat /tmp/alpha.xml"
    Then STDOUT should contain:
      """
      First
      """
    And STDOUT should contain:
      """
      Second
      """
    When I run "mw export --namespace=Help --file=/tmp/help.xml"
    Then STDOUT should be:
      """
      Success: Exported the pages to '/tmp/help.xml'.
      """
    When I run "cat /tmp/help.xml"
    Then STDOUT should contain:
      """
      <title>Help:Guide</title>
      """
    And STDOUT should not contain:
      """
      <title>Alpha</title>
      """
    When I run "mw import /tmp/help.xml"
    Then STDOUT should be:
      """
      Success: Imported 0 pages from '/tmp/help.xml'.
      """
    When I try "mw export Alpha --namespace=Help"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: --namespace can't be used with titles.
      """
    When I try "mw export Nope"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: Page 'Nope' doesn't exist.
      """
    When I try "mw export '<bad>'"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: Invalid title '<bad>'.
      """
    When I try "mw export --file=/tmp"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: Can't write '/tmp'.
      """
    When I try "mw export --namespace=Nope"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: Unknown namespace 'Nope'.
      """
    When I try "mw export --file=/nonexistent/dir/dump.xml"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: Can't write '/nonexistent/dir/dump.xml'.
      """

  Scenario: Export pages whose stored title reads as another page or is no longer valid
    When I run "echo Music | mw page create Portal && echo Bracket | mw page create Bracket"
    # As if the titles were from before the namespace was added and the character was forbidden.
    Given a file "/tmp/titles.sql" with:
      """
      UPDATE page SET page_title = 'Help:Portal' WHERE page_namespace = 0 AND page_title = 'Portal';
      UPDATE page SET page_title = 'Bra[cket' WHERE page_namespace = 0 AND page_title = 'Bracket';
      """
    When I run "mw maint sql /tmp/titles.sql"
    And I run "mw export --namespace=0"
    Then STDOUT should contain:
      """
      <title>Help:Portal</title>
      """
    And STDOUT should contain:
      """
      <title>Bra[cket</title>
      """
    And STDOUT should contain:
      """
      </mediawiki>
      """

  Scenario: Import pages from a file and stdin
    When I run "echo Imported text | mw page create Alpha && mw export Alpha --file=/tmp/dump.xml"
    And I run "mw page delete Alpha --yes"
    And I run "mw import /tmp/dump.xml"
    Then STDOUT should be:
      """
      Success: Imported 1 page from '/tmp/dump.xml'.
      """
    When I run "mw page get Alpha"
    Then STDOUT should be:
      """
      Imported text
      """
    When I run "mw import /tmp/dump.xml"
    Then STDOUT should be:
      """
      Success: Imported 0 pages from '/tmp/dump.xml'.
      """
    When I run "mw import - --rootpage=Help:Archive --username-prefix=ext --local-users < /tmp/dump.xml"
    Then STDOUT should be:
      """
      Success: Imported 1 page from '-'.
      """
    When I run "mw page get Help:Archive/Alpha"
    Then STDOUT should be:
      """
      Imported text
      """
    When I run "mw user create Alice && echo Protected text | mw page create Protected && mw page protect Protected --edit=sysop && mw export Protected --file=/tmp/protected.xml"
    And I run "mw --user=Alice import /tmp/protected.xml"
    Then STDERR should contain:
      """
      Warning: Page "Protected" was not imported because you are not allowed to edit it.
      """
    When I try "mw import /tmp/dump.xml --rootpage=Archive"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: Namespace "(Main)" of the root page does not allow subpages.
      """
    When I try "mw import /tmp/missing.xml"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: Could not open import file
      """
    Given a file "/tmp/bad.xml" with:
      """
      <not-mediawiki>
      """
    When I try "mw import /tmp/bad.xml"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: XML error at line 1: Extra content at the end of the document.
      """

  Scenario: Imported revisions keep a prefix unless --local-users is given
    When I run "mw user create Alice && echo Text | mw --user=Alice page create Owned && mw export Owned --file=/tmp/owned.xml && mw page delete Owned --yes"
    And I run "mw import /tmp/owned.xml"
    And I run "mw page history Owned --field=user"
    Then STDOUT should be:
      """
      imported>Alice
      """
    When I run "mw page delete Owned --yes && mw import /tmp/owned.xml --local-users"
    And I run "mw page history Owned --field=user"
    Then STDOUT should be:
      """
      Alice
      """

  Scenario: Import refuses a terminal, a read-only wiki, and reports a partial import
    When I try "script -qec 'mw import -' /dev/null"
    Then the return code should be 1
    And STDOUT should contain:
      """
      Error: The dump is read from stdin. Pipe it in, or name a file.
      """
    When I try "echo | mw import -"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: XML error at line 1: Extra content at the end of the document.
      """
    When I try "MW_CLI_TEST_READ_ONLY=Maintenance mw import /tmp/missing.xml"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: The wiki is read-only: Maintenance.
      """
    Given a file "/tmp/partial.xml" with:
      """
      <mediawiki xmlns="http://www.mediawiki.org/xml/export-0.11/" version="0.11">
        <page>
          <title>Partial One</title>
          <ns>0</ns>
          <revision>
            <timestamp>2026-01-01T00:00:00Z</timestamp>
            <contributor><username>Someone</username></contributor>
            <model>wikitext</model>
            <format>text/x-wiki</format>
            <text xml:space="preserve">One</text>
          </revision>
        </page>
        <page>
          <title>Partial Two</title>
          <ns>0</ns>
          <revision>
            <timestamp>2026-01-01T00:00:00Z</timestamp>
            <contributor><username>Someone</username></contributor>
            <model>wikitext</model>
            <format>text/x-wiki</format>
          </revision>
        </page>
      </mediawiki>
      """
    When I try "mw import /tmp/partial.xml"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: Missing text field in import. Imported 1 revision before the error.
      """
    When I run "mw page get Partial_One"
    Then STDOUT should be:
      """
      One
      """
    # A pipe can't be checked before the import, so the cut-off dump fails partway.
    When I run "mw page delete Partial_One --yes"
    And I try "head -c 600 /tmp/partial.xml | mw import -"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: XML error at line 19:
      """
    And STDERR should contain:
      """
      Imported 1 revision before the error.
      """
    # Cut right after the first page: the importer's loop just ends.
    When I run "mw page delete Partial_One --yes"
    And I try "head -c 394 /tmp/partial.xml | mw import -"
    Then the return code should be 1
    And STDERR should contain:
      """
      Imported 1 revision before the error.
      """

  Scenario: Export pages as wikitext files and import them back
    When I run "echo First | mw page create Alpha && echo Help text | mw page create Help:Guide && echo Sub | mw page create Alpha/Sub && echo Sure | mw page create '100% sure' && echo 'body { color: red; }' | mw page create MediaWiki:Mw-cli-test.css && echo Net | mw page create .NET"
    And I run "mw export --format=wikitext --dir=/tmp/wikitext/pages Alpha Help:Guide Alpha/Sub '100% sure' MediaWiki:Mw-cli-test.css .NET"
    Then STDOUT should be:
      """
      Success: Exported 6 pages to '/tmp/wikitext/pages'.
      """
    When I run "ls /tmp/wikitext/pages"
    Then STDOUT should be:
      """
      %2ENET.wiki
      100%25_sure.wiki
      Alpha%2FSub.wiki
      Alpha.wiki
      Help:Guide.wiki
      MediaWiki:Mw-cli-test.css.wiki
      """
    When I run "mw export --format=wikitext --dir=/tmp/wikitext/help --namespace=Help"
    Then STDOUT should be:
      """
      Success: Exported 1 page to '/tmp/wikitext/help'.
      """
    # A newline at the end doesn't count as a change, as saving removes it.
    When I run "echo Changed > /tmp/wikitext/pages/Alpha.wiki && echo New > /tmp/wikitext/pages/Beta.wiki && echo >> /tmp/wikitext/pages/Alpha%2FSub.wiki"
    And I run "mw import --format=wikitext /tmp/wikitext/pages/Alpha.wiki /tmp/wikitext/pages/Alpha%2FSub.wiki /tmp/wikitext/pages/100%25_sure.wiki /tmp/wikitext/pages/%2ENET.wiki /tmp/wikitext/pages/Beta.wiki --summary='Sync' --minor"
    Then STDOUT should be like:
      """
      Updated page 'Alpha' (revision {id}).
      Created page 'Beta' (revision {id}).
      Success: Imported 2 of 5 pages.
      """
    # The error names the page at which the import stopped.
    When I run "echo Stopped > /tmp/wikitext/pages/Gamma.wiki"
    And I try "MW_CLI_TEST_REFUSE_EDIT=Gamma mw import --format=wikitext /tmp/wikitext/pages/Gamma.wiki"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: Can't save page 'Gamma':
      """
    When I run "mw page get Alpha"
    Then STDOUT should be:
      """
      Changed
      """
    When I run "mw page history Alpha --fields=minor,comment --format=csv --limit=1"
    Then STDOUT should contain:
      """
      true,Sync
      """
    # MediaWiki doesn't let a new page be minor.
    When I run "mw page history Beta --fields=minor,comment --format=csv --limit=1"
    Then STDOUT should contain:
      """
      false,Sync
      """
    When I run "mw export --format=wikitext --dir=/tmp/wikitext/all"
    Then STDOUT should contain:
      """
      Success: Exported
      """
    When I run "ls /tmp/wikitext/all"
    Then STDOUT should contain:
      """
      Beta.wiki
      """

  Scenario: Wikitext export and import check their input
    When I try "mw export --format=html --dir=/tmp/wikitext"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: Invalid format 'html'. Use one of: xml, wikitext.
      """
    When I try "mw import /tmp/x.xml --minor"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: --minor can't be used with --format=xml.
      """
    When I try "mw export --format=wikitext --file=/tmp/x.xml"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: --file can't be used with --format=wikitext.
      """
    When I try "mw export --dir=/tmp/wikitext"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: --dir can't be used with --format=xml.
      """
    When I try "mw export --format=wikitext Main_Page"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: --format=wikitext needs --dir.
      """
    When I try "mw export --format=wikitext --dir=/etc/passwd/x Main_Page"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: Can't create '/etc/passwd/x'.
      """
    When I try "mw export --format=wikitext --dir=/sys Main_Page"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: Can't write to '/sys'.
      """
    When I run "mkdir -p /tmp/wikitext/taken/Main_Page.wiki && echo Api | mw page create Api && echo API | mw page create API && ln -s /tmp/elsewhere /tmp/wikitext/taken/Api.wiki"
    And I try "mw export --format=wikitext --dir=/tmp/wikitext/taken Main_Page Api API"
    Then the return code should be 1
    And STDERR should contain:
      """
      Warning: Skipped page 'Main Page': can't write '/tmp/wikitext/taken/Main_Page.wiki'.
      Warning: Pages 'Api' and 'API' have file names that differ only in case.
      Error: Exported 2 pages to '/tmp/wikitext/taken', skipped 1 page.
      """
    # The link is replaced, not followed.
    When I run "test ! -e /tmp/elsewhere && test ! -L /tmp/wikitext/taken/Api.wiki && echo replaced"
    Then STDOUT should be:
      """
      replaced
      """
    # A page left in a namespace that is gone.
    Given a file "/tmp/orphan.sql" with:
      """
      UPDATE page SET page_namespace = 3000 WHERE page_title = 'API';
      """
    When I run "mw maint sql /tmp/orphan.sql"
    And I try "mw export --format=wikitext --dir=/tmp/wikitext/orphan"
    Then the return code should be 1
    And STDERR should contain:
      """
      its title isn't valid any more.
      """
    # Text that is lost.
    Given a file "/tmp/lose.sql" with:
      """
      UPDATE content SET content_address = 'tt:999999' WHERE content_id IN (SELECT slot_content_id FROM slots, page WHERE slot_revision_id = page_latest AND page_title = 'Main_Page');
      """
    When I run "mw maint sql /tmp/lose.sql"
    And I try "mw export --format=wikitext --dir=/tmp/wikitext/lost Main_Page"
    Then the return code should be 1
    And STDERR should contain:
      """
      Warning: Skipped page 'Main Page': its text can't be read.
      Error: Exported 0 pages to '/tmp/wikitext/lost', skipped 1 page.
      """
    # Line endings that saving changes, as from a Windows checkout, aren't a change either.
    When I run "printf 'One\nTwo' | mw page create Lines && mkdir -p /tmp/wikitext/crlf && printf 'One\r\nTwo\r\n' > /tmp/wikitext/crlf/Lines.wiki"
    And I run "mw import --format=wikitext /tmp/wikitext/crlf/Lines.wiki"
    Then STDOUT should be:
      """
      Success: Imported 0 of 1 pages.
      """
    # A content model that is no longer installed.
    When I run "echo 'a {}' | mw page create MediaWiki:Gone.css"
    Given a file "/tmp/gone.sql" with:
      """
      UPDATE content_models SET model_name = 'gone' WHERE model_name = 'css';
      """
    When I run "mw maint sql /tmp/gone.sql"
    And I try "mw export --format=wikitext --dir=/tmp/wikitext/gone MediaWiki:Gone.css"
    Then STDERR should contain:
      """
      Warning: Skipped page 'MediaWiki:Gone.css': its text can't be read.
      """
    When I run "echo 'b {}' > /tmp/wikitext/gone/MediaWiki:Gone.css.wiki"
    And I try "mw import --format=wikitext /tmp/wikitext/gone/MediaWiki:Gone.css.wiki"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: Page 'MediaWiki:Gone.css' has content model 'gone', which isn't installed.
      """
    When I try "mw import --format=wikitext '/tmp/wikitext/in/Notes#draft.wiki'"
    Then the return code should be 1
    And STDERR should contain:
      """
      isn't named after a page, as in Help:Contents.wiki.
      """
    When I try "mw import dump.xml other.xml"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: An XML import takes one file.
      """
    When I try "mw import --format=wikitext /tmp/x.wiki --rootpage=Archive"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: --rootpage can't be used with --format=wikitext.
      """
    When I try "mw import --format=wikitext -"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: Wikitext is read from files named after their pages.
      """
    When I try "mw import --format=wikitext /tmp/notes.txt"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: '/tmp/notes.txt' isn't named after a page, as in Help:Contents.wiki.
      """
    When I run "mkdir -p /tmp/wikitext/in && echo A > '/tmp/wikitext/in/Foo bar.wiki' && echo B > /tmp/wikitext/in/Foo_bar.wiki && echo '{' > /tmp/wikitext/in/MediaWiki:Mw-cli-test.json.wiki"
    And I try "mw import --format=wikitext '/tmp/wikitext/in/Foo bar.wiki' /tmp/wikitext/in/Foo_bar.wiki"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: '/tmp/wikitext/in/Foo bar.wiki' and '/tmp/wikitext/in/Foo_bar.wiki' are both page 'Foo bar'.
      """
    When I try "mw import --format=wikitext /tmp/wikitext/in/Foo_bar.wiki /tmp/wikitext/in/MediaWiki:Mw-cli-test.json.wiki"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: '/tmp/wikitext/in/MediaWiki:Mw-cli-test.json.wiki' isn't valid for page 'MediaWiki:Mw-cli-test.json':
      """
    When I try "printf '\374' > /tmp/wikitext/in/Latin.wiki; mw import --format=wikitext /tmp/wikitext/in/Foo_bar.wiki /tmp/wikitext/in/Latin.wiki"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: '/tmp/wikitext/in/Latin.wiki' isn't valid UTF-8.
      """
    When I try "mw page get Foo_bar"
    Then the return code should be 1
