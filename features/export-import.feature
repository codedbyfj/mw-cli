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
      Success: Imported 0 pages from '/tmp/help.xml'.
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
    And I try "mw --user=Alice import /tmp/protected.xml"
    Then STDERR should contain:
      """
      Warning: Page "Protected" was not imported because you are not allowed to edit it.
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
