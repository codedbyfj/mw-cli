Feature: List extensions

  Background:
    # Extensions of our own, so the test doesn't depend on what MediaWiki bundles.
    Given a file "/var/www/html/extensions/TestAlpha/extension.json" with:
      """
      {"name": "TestAlpha", "version": "1.2.3", "manifest_version": 2}
      """
    And a file "/var/www/html/extensions/TestBeta/extension.json" with:
      """
      {"manifest_version": 2}
      """

  Scenario: Loaded extensions are active, the others in the extensions directory inactive
    # The test wiki loads AbuseFilter and UserMerge, and Semantic MediaWiki with SMW=1.
    When I run "mw extension list --format=csv"
    Then STDOUT should contain:
      """
      name,status,version
      """
    And STDOUT should contain:
      """
      "Abuse Filter",active,
      """
    And STDOUT should contain:
      """
      UserMerge,active,
      """
    And STDOUT should contain:
      """
      TestAlpha,inactive,1.2.3
      """
    And STDOUT should contain:
      """
      TestBeta,inactive,
      """
    # Skins are loaded too, but they aren't extensions.
    And STDOUT should not contain:
      """
      Vector
      """
    When I run "mw extension list --status=active --fields=name,path --format=json"
    Then STDOUT should contain:
      """
      {"name":"UserMerge","path":"/var/www/html/extensions/UserMerge"}
      """
    When I run "mw extension list --status=inactive --field=name"
    Then STDOUT should not contain:
      """
      UserMerge
      """
    When I run "MW_CLI_TEST_NO_USERMERGE=1 mw extension list --status=inactive --field=name"
    Then STDOUT should contain:
      """
      UserMerge
      """
    When I run "mw extension list --limit=2 --format=count"
    Then STDOUT should be:
      """
      2
      """
    When I try "mw extension list --status=loaded"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: Invalid status 'loaded'. Use one of: active, inactive.
      """
    When I run "rm -r /var/www/html/extensions/TestAlpha /var/www/html/extensions/TestBeta"

  Scenario: A broken extension.json is skipped with a warning
    Given a file "/var/www/html/extensions/TestBroken/extension.json" with:
      """
      {
      """
    When I run "mw extension list --field=name"
    Then STDERR should contain:
      """
      Warning: Invalid '/var/www/html/extensions/TestBroken/extension.json'.
      """
    And STDOUT should not contain:
      """
      TestBroken
      """
    When I run "mw extension list --status=active --field=name 2>&1"
    Then STDOUT should not contain:
      """
      Warning
      """
    When I run "rm -r /var/www/html/extensions/TestAlpha /var/www/html/extensions/TestBeta /var/www/html/extensions/TestBroken"
