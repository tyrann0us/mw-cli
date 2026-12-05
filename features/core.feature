Feature: Maintain MediaWiki core

  Scenario: update-db asks before updating the database
    When I run "echo n | mw core update-db"
    Then STDERR should contain:
      """
      Run database updates? [y/n]
      """
    When I run "echo y | mw core update-db"
    Then STDOUT should contain:
      """
      Success: Database updates completed.
      """
