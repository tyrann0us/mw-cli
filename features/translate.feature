Feature: Export and import translations of the Translate extension

  Background:
    Given a wiki

  Scenario: Translations need the Translate extension
    When I try "mw translate export mwcli de"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: `mw translate export` needs the Translate extension.
      """
    When I try "mw translate import /tmp/de.po"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: `mw translate import` needs the Translate extension.
      """

  Scenario: Translations are exported to a PO file and imported back
    Given a file "/tmp/outdated.sql" with:
      """
      INSERT INTO revtag (rt_type, rt_page, rt_revision) SELECT 'fuzzy', page_id, page_latest FROM page WHERE page_namespace = 8 AND page_title = 'Mainpage/de';
      """
    And a file "/tmp/de.po" with:
      """
      msgid ""
      msgstr ""
      "Content-Type: text/plain; charset=UTF-8\n"
      "X-Language-Code: de\n"
      "X-Message-Group: mwcli\n"

      msgctxt "mainpage"
      msgid "Main Page"
      msgstr "Hauptseite"

      #, fuzzy
      msgctxt "search"
      msgid "Search"
      msgstr "Finden"

      #, fuzzy
      msgctxt "tagline"
      msgid "From {{SITENAME}}"
      msgstr ""

      msgctxt "unknown"
      msgid "Unknown"
      msgstr "Unbekannt"
      """
    When I run "MW_CLI_TEST_TRANSLATE=1 mw maint update --quick"
    And I run "printf 'mainpage search tagline' | MW_CLI_TEST_TRANSLATE=1 mw page create MediaWiki:Mwcli-messages"
    And I run "MW_CLI_TEST_TRANSLATE=1 mw translate export mwcli de"
    Then STDOUT should contain:
      """
      "X-Language-Code: de\n"
      "X-Message-Group: mwcli\n"
      """
    And STDOUT should contain:
      """
      msgctxt "mainpage"
      msgid "Main Page"
      msgstr ""
      """
    When I run "MW_CLI_TEST_TRANSLATE=1 mw translate import /tmp/de.po --dry-run"
    Then STDOUT should be:
      """
      Would update page 'MediaWiki:Mainpage/de'.
      Would update page 'MediaWiki:Search/de'.
      Success: 2 translations to be imported.
      """
    And STDERR should contain:
      """
      Warning: Skipped 1 message that message group 'mwcli' doesn't have.
      """
    When I try "MW_CLI_TEST_TRANSLATE=1 MW_CLI_TEST_READ_ONLY=Maintenance mw translate import /tmp/de.po"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: The wiki is read-only: Maintenance.
      """
    When I run "mw user add-group Admin bot"
    And I try "MW_CLI_TEST_TRANSLATE=1 MW_CLI_TEST_REFUSE_EDIT=Search/de mw --user=Admin translate import /tmp/de.po --summary=Offline --minor"
    Then the return code should be 1
    And STDOUT should be like:
      """
      Updated page 'MediaWiki:Mainpage/de' (revision {id}).
      """
    And STDERR should contain:
      """
      Warning: Skipped page 'MediaWiki:Search/de':
      """
    And STDERR should contain:
      """
      Error: Imported 1 translation, skipped 1 page.
      """
    When I run "mw maint sql --query='SELECT rc_title FROM recentchanges WHERE rc_bot = 1'"
    Then STDOUT should contain:
      """
      [rc_title] => Mainpage/de
      """
    When I run "MW_CLI_TEST_TRANSLATE=1 mw translate import - < /tmp/de.po"
    Then STDOUT should be like:
      """
      Updated page 'MediaWiki:Search/de' (revision {id}).
      Success: Imported 1 translation into message group 'mwcli' in 'de'.
      """
    When I run "MW_CLI_TEST_TRANSLATE=1 mw translate import /tmp/de.po"
    Then STDOUT should be:
      """
      Success: Imported 0 translations.
      """
    # Saving replaces the subst, which leaves the text as it was.
    When I run "sed 's/Hauptseite/{{subst:ucfirst:hauptseite}}/' /tmp/de.po > /tmp/subst.po"
    And I run "MW_CLI_TEST_TRANSLATE=1 mw translate import /tmp/subst.po"
    Then STDERR should contain:
      """
      Warning: No change: page 'MediaWiki:Mainpage/de' would be saved with the same text.
      """
    And STDOUT should be:
      """
      Success: Imported 0 translations into message group 'mwcli' in 'de'.
      """
    # Translate marks a translation outdated through a tag, without !!FUZZY!! in its text. Its
    # export reads back as the same translation.
    When I run "mw maint sql /tmp/outdated.sql"
    And I run "MW_CLI_TEST_TRANSLATE=1 mw translate export mwcli de --file=/tmp/outdated.po"
    And I run "MW_CLI_TEST_TRANSLATE=1 mw translate import /tmp/outdated.po"
    Then STDOUT should be:
      """
      Success: Imported 0 translations.
      """
    When I run "mw page get MediaWiki:Search/de"
    Then STDOUT should be:
      """
      !!FUZZY!!Finden
      """
    When I run "mw log list --fields=title,user,comment --format=csv --limit=3"
    Then STDOUT should contain:
      """
      MediaWiki:Mainpage/de,Admin,Offline
      """
    When I run "MW_CLI_TEST_TRANSLATE=1 mw translate export mwcli de --file=/tmp/export.po"
    Then STDOUT should be:
      """
      Success: Exported message group 'mwcli' in 'de' to '/tmp/export.po'.
      """
    When I run "cat /tmp/export.po"
    Then STDOUT should contain:
      """
      msgctxt "mainpage"
      msgid "Main Page"
      msgstr "Hauptseite"

      #, fuzzy
      msgctxt "search"
      msgid "Search"
      msgstr "Finden"
      """
    # The first import created the page, and MediaWiki doesn't let a new page be minor.
    When I run "sed 's/Hauptseite/Startseite/' /tmp/de.po > /tmp/minor.po"
    And I run "MW_CLI_TEST_TRANSLATE=1 mw translate import /tmp/minor.po --minor"
    And I run "mw page history MediaWiki:Mainpage/de --fields=minor,comment --format=csv"
    Then STDOUT should be:
      """
      minor,comment
      true,"Imported translation from a Gettext file."
      false,Offline
      """

  Scenario: Wrong groups, languages and files are refused
    Given a file "/tmp/other.po" with:
      """
      msgid ""
      msgstr ""
      "X-Language-Code: de\n"
      "X-Message-Group: nonsense\n"
      """
    And a file "/tmp/broken.po" with:
      """
      msgid ""
      msgstr ""
      "X-Language-Code: de\n"
      "X-Message-Group: mwcli\n"

      msgctxt "mainpage"
      msgstr "Hauptseite"
      """
    And a file "/tmp/en.po" with:
      """
      msgid ""
      msgstr ""
      "X-Language-Code: en\n"
      "X-Message-Group: mwcli\n"
      """
    And a file "/tmp/fr.po" with:
      """
      msgid ""
      msgstr ""
      "X-Language-Code: fr\n"
      "X-Message-Group: mwcli\n"
      """
    When I run "MW_CLI_TEST_TRANSLATE=1 mw maint update --quick"
    And I try "MW_CLI_TEST_TRANSLATE=1 mw translate import /tmp/fr.po"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: Translations into 'fr' are turned off for message group 'mwcli': French is translated elsewhere.
      """
    When I try "MW_CLI_TEST_TRANSLATE=1 mw translate import /tmp/en.po"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: '/tmp/en.po' is in the source language of message group 'mwcli'. Edit the source messages in the wiki instead.
      """
    When I try "MW_CLI_TEST_TRANSLATE=1 mw translate import /tmp/broken.po"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: '/tmp/broken.po' isn't a PO file of a message group.
      """
    When I try "MW_CLI_TEST_TRANSLATE=1 mw translate export nonsense de"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: Unknown message group 'nonsense'.
      """
    When I try "MW_CLI_TEST_TRANSLATE=1 mw translate export '!recent' de"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: Message group '!recent' collects the messages of other groups, so it can't be exported or imported. Use the groups it collects from instead.
      """
    When I try "MW_CLI_TEST_TRANSLATE=1 mw translate export mwcli-all de"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: Message group 'mwcli-all' collects the messages of other groups
      """
    When I try "MW_CLI_TEST_TRANSLATE=1 mw translate export mwcli xx-nonsense"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: Unknown language code 'xx-nonsense'.
      """
    When I try "MW_CLI_TEST_TRANSLATE=1 mw translate export mwcli de --file=/nonexistent/de.po"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: Can't write '/nonexistent/de.po'.
      """
    When I try "MW_CLI_TEST_TRANSLATE=1 mw translate import /tmp/other.po"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: Unknown message group 'nonsense'.
      """
    When I try "MW_CLI_TEST_TRANSLATE=1 mw translate import /etc/hostname"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: '/etc/hostname' isn't a PO file of a message group.
      """
    When I try "MW_CLI_TEST_TRANSLATE=1 mw translate import /nonexistent.po"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: Can't read '/nonexistent.po'.
      """
    When I try "printf '\374' | MW_CLI_TEST_TRANSLATE=1 mw translate import -"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: The PO file from stdin isn't valid UTF-8.
      """
    When I try "MW_CLI_TEST_TRANSLATE=1 script -qec 'mw translate import -' /dev/null"
    Then the return code should be 1
    And STDOUT should contain:
      """
      Error: The PO file is read from stdin. Pipe it in, or name a file.
      """
