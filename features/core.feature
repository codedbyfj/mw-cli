Feature: Maintain the MediaWiki installation

  Scenario: update-db asks before it updates the database
    Given a wiki
    When I run "echo n | mw core update-db"
    Then STDERR should contain:
      """
      Update the database? [y/n]
      """
    # update.php didn't run.
    And STDOUT should be:
      """
      """
    When I run "echo y | mw core update-db"
    Then STDOUT should contain:
      """
      Success: Updated the database.
      """

  Scenario: update-db passes --quiet on to update.php
    Given a wiki
    When I run "mw --quiet core update-db --yes"
    Then STDOUT should be:
      """
      """

  Scenario: update-db fails outside a wiki before it asks
    When I try "cd /tmp && echo y | mw core update-db 2>&1"
    Then the return code should be 1
    And STDOUT should be:
      """
      Error: This does not seem to be a MediaWiki installation. Pass --path=<path> or run mw inside one.
      """
