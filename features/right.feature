Feature: List the rights of user groups

  Scenario: The rights of one group are listed
    When I run "mw right list '*' --format=json"
    Then STDOUT should contain:
      """
      "read"
      """
    When I run "mw right list bot --limit=2"
    Then STDOUT should be:
      """
      right
      abusefilter-bypass-blocked-external-domains
      apihighlimits
      """
    When I run "mw right list bot --format=count"
    Then STDOUT should be like:
      """
      {id}
      """
    When I try "mw right list nope"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: Unknown group 'nope'. Use one of: *, autoconfirmed,
      """
    # A group removed from the config is known while it has members.
    Given a file "/tmp/retired.sql" with:
      """
      INSERT INTO user_groups (ug_user, ug_group) SELECT user_id, 'retired' FROM user WHERE user_name = 'Admin';
      """
    When I run "mw maint sql /tmp/retired.sql"
    And I run "mw right list retired --format=count"
    Then STDOUT should be:
      """
      0
      """
