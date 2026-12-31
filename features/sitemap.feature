Feature: Generate sitemaps

  Background:
    Given a wiki

  Scenario: Generate a sitemap of the pages search engines may index
    Given I run "echo Hi | mw page create User:Alice"
    And I run "echo Hi | mw page create Help:Start"
    And I run "echo '#REDIRECT [[Main Page]]' | mw page create Old"
    When I run "mw sitemap generate"
    Then STDOUT should contain:
      """
      Success: Generated the sitemap. Its index is http://localhost/sitemap/sitemap-index-
      """
    # The file names hold the wiki ID, which depends on the database.
    When I run "cat /var/www/html/sitemap/sitemap-index-*.xml"
    Then STDOUT should contain:
      """
      <loc>http://localhost/sitemap/sitemap-
      """
    # The files are named by namespace before MediaWiki 1.47, by batch from then on.
    When I run "cat /var/www/html/sitemap/sitemap-*-[0-9N]*.xml"
    Then STDOUT should contain:
      """
      <loc>http://localhost/index.php/User:Alice</loc>
      """
    And STDOUT should contain:
      """
      <loc>http://localhost/index.php/Main_Page</loc>
      """
    And STDOUT should not contain:
      """
      Old
      """
    # The user namespace may not be indexed. A file of an earlier run is replaced, but not one
    # of another wiki whose ID starts with this wiki's.
    Given a file "/tmp/plant.sh" with:
      """
      id=$(basename /var/www/html/sitemap/sitemap-index-*.xml .xml | sed 's/^sitemap-index-//')
      mkdir -p /var/www/html/scenario/sitemap
      touch "/var/www/html/scenario/sitemap/sitemap-$id-NS_2-0.xml.gz" "/var/www/html/scenario/sitemap/sitemap-$id-de_-NS_2-0.xml"
      """
    And I run "sh /tmp/plant.sh"
    When I run "MW_CLI_TEST_NOINDEX=2 mw --quiet sitemap generate --dir=/var/www/html/scenario/sitemap --url-path=/maps --compress"
    Then STDOUT should be:
      """

      """
    When I run "cat /var/www/html/scenario/sitemap/sitemap-index-*.xml"
    Then STDOUT should contain:
      """
      <loc>http://localhost/maps/sitemap-
      """
    When I run "ls /var/www/html/scenario/sitemap"
    Then STDOUT should contain:
      """
      -de_-NS_2-0.xml
      """
    When I run "zcat /var/www/html/scenario/sitemap/sitemap-*.xml.gz"
    Then STDOUT should contain:
      """
      <loc>http://localhost/index.php/Help:Start</loc>
      """
    And STDOUT should not contain:
      """
      User:Alice
      """
    When I try "MW_CLI_TEST_NOINDEX=all mw sitemap generate"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: No namespace with pages may be indexed and read anonymously.
      """
    When I try "MW_CLI_TEST_PRIVATE=1 mw sitemap generate"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: No namespace with pages may be indexed and read anonymously.
      """
    When I try "mw sitemap generate --dir=/var/www/html/scenario/sitemap"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: --dir needs --url-path, the URL path of the directory.
      """
    When I try "mw sitemap generate --dir=/var/www/html/scenario/sitemap --url-path=maps"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: Invalid URL path 'maps'. Start it with /, e.g. /sitemap/.
      """
