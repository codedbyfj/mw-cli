Feature: Run PHP code and an interactive shell with MediaWiki loaded

  Scenario: Evaluate one-off PHP code and stdin
    When I run "mw eval 'echo 1 + 2;'"
    Then STDOUT should be:
      """
      3
      """
    Given a file "/tmp/sitename.php" with:
      """
      echo MediaWiki\MediaWikiServices::getInstance()->getMainConfig()->get('Sitename');
      """
    When I run "mw eval - < /tmp/sitename.php"
    Then STDOUT should be:
      """
      Test Wiki
      """
    When I run "echo 'echo 4 * 5;' | mw eval -"
    Then STDOUT should be:
      """
      20
      """
    Given a file "/tmp/boom.php" with:
      """
      throw new RuntimeException('boom');
      """
    When I try "mw eval - < /tmp/boom.php"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: boom
      """

  Scenario: Open the MediaWiki PHP shell
    When I run "echo 'echo 6 + 7;' | mw shell"
    Then STDOUT should contain:
      """
      13
      """
