Feature: Remove spam links

  Scenario: Clean up pages that link to spam domains
    Given a file "/tmp/model.sql" with:
      """
      INSERT INTO content_models (model_name) SELECT 'text' FROM content_models WHERE NOT EXISTS (SELECT 1 FROM content_models WHERE model_name = 'text') LIMIT 1;
      UPDATE content SET content_model = (SELECT model_id FROM content_models WHERE model_name = 'text') WHERE content_id IN (SELECT slot_content_id FROM slots WHERE slot_revision_id = (SELECT MIN(rev_id) FROM revision, page WHERE rev_page = page_id AND page_title = 'Model'));
      """
    When I run "echo 'Good text.' | mw page create Clean"
    And I run "echo 'Good text. [http://spam.example.com/buy Buy]' | mw page update Clean"
    And I run "echo 'Buy at https://spam.example.com today.' | mw page create Spammed"
    And I run "echo 'See http://www.example.net/x' | mw page create Wild"
    And I run "echo '[http://spam.example.com Ad]' | mw page create Template:Ad"
    And I run "echo '{{Ad}}' | mw page create Uses"
    And I run "echo '[http://www.spam.example.com Buy]' | mw page create Sub"
    And I run "echo '[//spam.example.com Buy]' | mw page create Rel"
    # A longer domain that starts the same way isn't the spam domain.
    And I run "echo 'Partner: http://spam.example.community' | mw page create Mixed"
    And I run "echo 'Partner: http://spam.example.community http://spam.example.com/x' | mw page update Mixed"
    # Text that isn't a link to the domain doesn't count; a link ended by a no-break space does.
    And I run "echo 'See ftp://spam.example.com/f and <nowiki>http://spam.example.com</nowiki>' | mw page create Old"
    And I run "echo 'Buy [http://spam.example.com now]' | mw page update Old"
    # A revision of another content model can't come back; the page is blanked.
    And I run "echo 'Plain text' | mw page create Model"
    And I run "echo 'Buy http://spam.example.com' | mw page update Model"
    And I run "mw maint sql /tmp/model.sql"
    # A link passed to a template is in the page's text.
    And I run "echo '[{{{url}}} Source]' | mw page create Template:Cite"
    And I run "echo '{{Cite|url=//spam.example.com/x}}' | mw page create Param"
    And I run "echo '{{Box|x{y} http://spam.example.com}}' | mw page create Brace"
    And I run "echo '{{Box|x{y} http://spam.example.com}} http://spam.example.com/z' | mw page update Brace"
    And I run "mw spam cleanup spam.example.com '*.example.net' --dry-run"
    Then STDOUT should be like:
      """
      Would blank page 'Brace'
      Would revert page 'Clean' to revision {id}
      Would revert page 'Mixed' to revision {id}
      Would blank page 'Model'
      Would revert page 'Old' to revision {id}
      Would blank page 'Param'
      Would blank page 'Rel'
      Would blank page 'Spammed'
      Would blank page 'Sub'
      Would blank page 'Wild'
      Would blank page 'Template:Ad'
      Success: 11 pages to be cleaned up.
      """
    And STDERR should contain:
      """
      Warning: Skipped page 'Uses': its link comes from a template, not its text.
      """
    When I run "mw spam cleanup spam.example.com '*.example.net' --minor --yes"
    Then STDOUT should be like:
      """
      Blanked page 'Brace' (revision {id}).
      Reverted page 'Clean' to revision {id} (revision {id}).
      Reverted page 'Mixed' to revision {id} (revision {id}).
      Blanked page 'Model' (revision {id}).
      Reverted page 'Old' to revision {id} (revision {id}).
      Blanked page 'Param' (revision {id}).
      Blanked page 'Rel' (revision {id}).
      Blanked page 'Spammed' (revision {id}).
      Blanked page 'Sub' (revision {id}).
      Blanked page 'Wild' (revision {id}).
      Blanked page 'Template:Ad' (revision {id}).
      Success: Cleaned up 11 pages.
      """
    When I run "mw page get Clean"
    Then STDOUT should be:
      """
      Good text.
      """
    When I run "mw page get Old"
    Then STDOUT should contain:
      """
      ftp://spam.example.com/f
      """
    When I run "mw page history Spammed --fields=minor,comment --format=csv --limit=1"
    Then STDOUT should contain:
      """
      true,"Blank page, removing links to spam.example.com, *.example.net"
      """
    When I run "mw spam cleanup spam.example.com --yes"
    Then STDOUT should be:
      """
      Success: Cleaned up 0 pages.
      """
    When I run "echo 'Call [http://spam.example.com:8080/x now]' | mw page create Port"
    And I run "mw spam cleanup spam.example.com:8080 --dry-run"
    Then STDOUT should be:
      """
      Would blank page 'Port'
      Success: 1 page to be cleaned up.
      """

  Scenario: Cleaning up checks first
    When I try "mw spam cleanup ex*ample.com"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: Invalid domain 'ex*ample.com'. Give a host name, e.g. example.com.
      """
    When I try "mw spam cleanup mailto:me@spam.example.com"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: Invalid domain 'mailto:me@spam.example.com'. Give a host name, e.g. example.com.
      """
    When I try "mw spam cleanup https://spam.example.com"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: Invalid domain 'https://spam.example.com'. Give a host name, e.g. example.com.
      """
    When I run "echo 'Buy at https://spam.example.com today.' | mw page create Spammed"
    And I run "echo 'Good text.' | mw page create Lost"
    And I run "echo 'Buy at https://spam.example.com today.' | mw page update Lost"
    And I try "mw spam cleanup spam.example.com"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: No answer on stdin. Use --yes to run without confirmation.
      """
    Given a file "/tmp/lose.sql" with:
      """
      UPDATE content SET content_address = 'tt:999999' WHERE content_id IN (SELECT slot_content_id FROM slots, page WHERE slot_revision_id = page_latest AND page_title = 'Spammed');
      UPDATE content SET content_address = 'tt:999999' WHERE content_id IN (SELECT slot_content_id FROM slots WHERE slot_revision_id = (SELECT MIN(rev_id) FROM revision, page WHERE rev_page = page_id AND page_title = 'Lost'));
      """
    When I run "mw maint sql /tmp/lose.sql"
    And I run "mw spam cleanup spam.example.com --yes"
    Then STDOUT should be like:
      """
      Blanked page 'Lost' (revision {id}).
      Success: Cleaned up 1 page.
      """
    And STDERR should contain:
      """
      Warning: Skipped page 'Spammed': its text can't be read.
      """
