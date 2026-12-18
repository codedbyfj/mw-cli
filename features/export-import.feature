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
      Success: Exported to '/tmp/alpha.xml'.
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
      Success: Exported to '/tmp/help.xml'.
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
      Success: Imported '/tmp/help.xml'.
      """
    When I try "mw export Alpha --namespace=Help"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: --namespace cannot be used with titles.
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

  Scenario: Import pages from a file and stdin
    When I run "echo Imported text | mw page create Alpha && mw export Alpha --file=/tmp/dump.xml"
    And I run "mw page delete Alpha --yes"
    And I run "mw import /tmp/dump.xml"
    Then STDOUT should be:
      """
      Success: Imported '/tmp/dump.xml'.
      """
    When I run "mw page get Alpha"
    Then STDOUT should be:
      """
      Imported text
      """
    When I run "mw import - --rootpage=Help:Archive --username-prefix=ext --local-users < /tmp/dump.xml"
    Then STDOUT should be:
      """
      Success: Imported '-'.
      """
    When I run "mw page get Help:Archive/Alpha"
    Then STDOUT should be:
      """
      Imported text
      """
    When I run "mw user create Alice && echo Protected text | mw page create Protected && mw page protect Protected --edit=sysop && mw export Protected --file=/tmp/protected.xml"
    And I try "mw --user=Alice import /tmp/protected.xml"
    Then STDERR should contain:
      """
      Warning:
      """
    When I try "mw import /tmp/dump.xml --rootpage=Archive"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error:
      """
    When I try "mw import /tmp/missing.xml"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error:
      """
    Given a file "/tmp/bad.xml" with:
      """
      <not-mediawiki>
      """
    When I try "mw import /tmp/bad.xml"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error:
      """
