Feature: Run PHP code and an interactive shell with MediaWiki loaded

  Scenario: Evaluate one-off PHP code and stdin
    When I run "mw eval 'echo 1 + 2;'"
    Then STDOUT should be:
      """
      3
      """
    Given a file "/tmp/sitename.php" with:
      """
      #!/usr/bin/env php
      <?php
      global $wgSitename;
      echo $wgSitename;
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
    When I run "echo n | mw eval 'MwCli\Runner::confirm(chr(65), []);'"
    Then STDERR should contain:
      """
      A [y/n]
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
    When I try "mw eval 'throw new Exception();'"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: Exception
      """

  Scenario: Open the MediaWiki PHP shell
    When I run "echo 'echo 6 + 7;' | mw shell"
    Then STDOUT should contain:
      """
      13
      """
    When I run "echo 'echo 8 + 9;' | mw shell --basic"
    Then STDOUT should contain:
      """
      17
      """

  Scenario: The shell gets the terminal
    Given a file "/tmp/tty.sh" with:
      """
      echo 'var_dump(posix_isatty(STDOUT));' | mw shell
      """
    When I run "script -qec 'sh /tmp/tty.sh' /dev/null"
    Then STDOUT should contain:
      """
      bool(true)
      """

  Scenario: The shell uses PsySH when the wiki has it
    Given a file "/var/www/html/vendor/psy/psysh/composer.json" with:
      """
      {}
      """
    When I try "mw shell"
    Then the return code should be 1
    And STDERR should contain:
      """
      PsySH not found.
      """
