Feature: List AbuseFilter filters

  Scenario: List filters when none exist
    Given I run "MW_CLI_TEST_ABUSEFILTER=1 mw maint update --quick"
    When I run "MW_CLI_TEST_ABUSEFILTER=1 mw abusefilter list"
    Then STDOUT should be:
      """
      id	description	status	hits
      """
    When I run "MW_CLI_TEST_ABUSEFILTER=1 mw abusefilter list --format=count"
    Then STDOUT should be:
      """
      0
      """

  Scenario: List filters with status, fields, limit and formats
    Given I run "MW_CLI_TEST_ABUSEFILTER=1 mw maint update --quick"
    And a file "/tmp/filters.sql" with:
      """
      INSERT INTO abuse_filter (af_id, af_pattern, af_actor, af_timestamp, af_public_comments, af_enabled, af_deleted, af_hit_count, af_actions, af_group, af_hidden)
      VALUES
        (1, '1 == 1', 1, '20260101000000', 'Block spam', 1, 0, 42, 'warn,disallow', 'default', 0),
        (2, '2 == 2', 1, '20260101000000', 'Test rule', 0, 0, 7, 'tag', 'flow', 1),
        (3, '3 == 3', 1, '20260101000000', 'Old rule', 0, 1, 100, '', 'default', 0);
      """
    When I run "mw maint sql /tmp/filters.sql"
    And I run "MW_CLI_TEST_ABUSEFILTER=1 mw abusefilter list"
    Then STDOUT should be:
      """
      id	description	status	hits
      1	Block spam	enabled	42
      2	Test rule	disabled	7
      3	Old rule	deleted	100
      """
    When I run "MW_CLI_TEST_ABUSEFILTER=1 mw abusefilter list --status=enabled --field=description"
    Then STDOUT should be:
      """
      Block spam
      """
    When I run "MW_CLI_TEST_ABUSEFILTER=1 mw abusefilter list --status=disabled --field=description"
    Then STDOUT should be:
      """
      Test rule
      """
    When I run "MW_CLI_TEST_ABUSEFILTER=1 mw abusefilter list --status=deleted --field=description"
    Then STDOUT should be:
      """
      Old rule
      """
    When I run "MW_CLI_TEST_ABUSEFILTER=1 mw abusefilter list --limit=2 --format=count"
    Then STDOUT should be:
      """
      2
      """
    When I run "MW_CLI_TEST_ABUSEFILTER=1 mw abusefilter list --fields=id,actions,group,hidden --format=json"
    Then STDOUT should be:
      """
      [{"id":1,"actions":"warn,disallow","group":"default","hidden":false},{"id":2,"actions":"tag","group":"flow","hidden":true},{"id":3,"actions":"","group":"default","hidden":false}]
      """

  Scenario: Invalid status and missing AbuseFilter extension fail
    When I try "MW_CLI_TEST_ABUSEFILTER=1 mw abusefilter list --status=bogus"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: Unknown status 'bogus'. Use one of: enabled, disabled, deleted.
      """
    When I try "mw abusefilter list"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: mw abusefilter needs the AbuseFilter extension.
      """
