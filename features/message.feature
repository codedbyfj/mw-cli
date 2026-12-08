Feature: Read, change and list interface messages

  Background:
    Given a wiki

  Scenario: Get, update and list a message
    When I run "mw message get mainpage-description"
    Then STDOUT should be:
      """
      Main page
      """
    When I run "echo 'Start here' | mw message update Mainpage-description --summary='New wording'"
    Then STDOUT should be like:
      """
      Success: Updated message 'mainpage-description' (revision {id}).
      """
    When I run "mw message get mainpage-description"
    Then STDOUT should be:
      """
      Start here
      """
    When I run "mw page get MediaWiki:Mainpage-description"
    Then STDOUT should be:
      """
      Start here
      """
    When I run "echo 'Start here' | mw message update mainpage-description"
    Then STDERR should contain:
      """
      Warning: No change: message 'mainpage-description' already has this text.
      """
    When I run "mw message list --customized --search='main*'"
    Then STDOUT should be:
      """
      key	customized
      mainpage-description	true
      """
    When I run "mw message list --search=mainpage-description --fields='key, value' --format=csv"
    Then STDOUT should be:
      """
      key,value
      mainpage-description,"Start here"
      """
    When I run "mw message list --search=mainpage-description --field=value"
    Then STDOUT should be:
      """
      Start here
      """
    When I run "mw message list --search='mainpage*' --format=json --fields=key,customized,value"
    Then STDOUT should contain:
      """
      {"key":"mainpage-description","customized":true,"value":"Start here"}
      """
    When I run "mw message list --search='MAINPAGE*' --limit=1 --field=key"
    Then STDOUT should be:
      """
      mainpage
      """
    When I run "mw page delete MediaWiki:Mainpage-description --yes"
    And I run "mw message get mainpage-description"
    Then STDOUT should be:
      """
      Main page
      """

  Scenario: Language versions
    When I run "mw message get mainpage-description/de"
    Then STDOUT should be:
      """
      Hauptseite
      """
    When I run "echo 'Startseite' | mw message update mainpage-description/de"
    And I run "mw message get mainpage-description/de"
    Then STDOUT should be:
      """
      Startseite
      """
    When I run "echo 'Ignored' | mw page create MediaWiki:Mainpage-description/en"
    And I run "echo 'Ignored' | mw page create MediaWiki:Mainpage-description/no"
    And I run "echo 'Custom' | mw page create MediaWiki:Main_custom/part"
    And I run "echo 'Not found' | mw page create MediaWiki:404"
    And I run "mw message list --customized --search='main*' --field=key"
    Then STDOUT should be:
      """
      main_custom/part
      mainpage-description/de
      """
    When I run "echo 'Custom' | mw page create MediaWiki:Main_custom"
    And I run "echo 'Benutzerdefiniert' | mw message update main_custom/de"
    And I run "mw message get main_custom/de"
    Then STDOUT should be:
      """
      Benutzerdefiniert
      """
    When I run "mw message list --customized --search=404 --format=json"
    Then STDOUT should be:
      """
      [{"key":"404","customized":true}]
      """
    When I run "echo 'Front' | mw message update mainpage-description/en"
    And I run "mw message get mainpage-description"
    Then STDOUT should be:
      """
      Front
      """
    When I run "mw page get MediaWiki:Mainpage-description"
    Then STDOUT should be:
      """
      Front
      """

  Scenario: Update reads a file
    Given a file "/tmp/notice.wiki" with:
      """
      Maintenance on Friday
      """
    When I run "mw message update sitenotice /tmp/notice.wiki"
    And I run "mw message get sitenotice"
    Then STDOUT should be:
      """
      Maintenance on Friday
      """
    When I run "mw page move MediaWiki:Sitenotice MediaWiki:Old_sitenotice"
    And I run "mw message list --customized --search='*sitenotice'"
    Then STDOUT should be:
      """
      key	customized
      old_sitenotice	true
      """

  Scenario: Unknown or invalid keys fail
    When I try "mw message get no-such-message"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: Message 'no-such-message' doesn't exist.
      """
    When I try "echo x | mw message update no-such-message"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: Message 'no-such-message' doesn't exist.
      """
    When I try "echo x | mw message update '[[x'"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: Invalid message key '[[x'.
      """
    When I try "echo x | mw message update 'sitenotice#x'"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: Invalid message key 'sitenotice#x'.
      """
    When I try "echo x | mw message update sitenotice/deu"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: Message 'sitenotice/deu' doesn't exist.
      """
    When I try "echo x | mw message update sitenotice/de/fr"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: Message 'sitenotice/de/fr' doesn't exist.
      """
    When I try "echo x | mw message update sitenotice/no"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: Use the language code 'nb' instead of 'no'.
      """
    When I try "echo x | mw message update sitenotice_"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: Invalid message key 'sitenotice_'.
      """
    When I try "mw message get ' '"
    Then STDERR should contain:
      """
      Error: Invalid message key ' '.
      """
    When I try "echo x | MW_CLI_TEST_READ_ONLY=Maintenance mw message update sitenotice"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: The wiki is read-only: Maintenance.
      """
