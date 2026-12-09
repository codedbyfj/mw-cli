Feature: List user groups

  Scenario: Groups are listed with their members and rights
    # Semantic MediaWiki adds groups of its own, so the list is checked in parts.
    When I run "mw group list"
    Then STDOUT should contain:
      """
      group	name	members	rights
      """
    When I run "mw group list --format=json --fields=group,members"
    Then STDOUT should contain:
      """
      [{"group":"*","members":null},
      """
    And STDOUT should contain:
      """
      {"group":"bot","members":0}
      """
    And STDOUT should contain:
      """
      {"group":"user","members":null}
      """
    When I run "mw group list --format=json --fields=group,name"
    Then STDOUT should contain:
      """
      {"group":"sysop","name":"Administrators"}
      """
    And STDOUT should contain:
      """
      {"group":"*","name":"(all)"}
      """
    When I run "mw group list --limit=2 --format=ids"
    Then STDOUT should be:
      """
      * autoconfirmed
      """
    When I run "mw group list --format=json --fields=group,rights --limit=1"
    Then STDOUT should contain:
      """
      [{"group":"*","rights":"
      """
    And STDOUT should contain:
      """
      , read,
      """

  Scenario: Only memberships that haven't expired are counted
    Given a file "/tmp/expiry.sql" with:
      """
      INSERT INTO user_groups (ug_user, ug_group, ug_expiry) SELECT user_id, 'bot', '20000101000000' FROM user WHERE user_name = 'Admin';
      INSERT INTO user_groups (ug_user, ug_group, ug_expiry) SELECT user_id, 'suppress', '29990101000000' FROM user WHERE user_name = 'Admin';
      """
    When I run "mw user create Alice && mw user add-group Alice bot"
    And I run "mw maint sql /tmp/expiry.sql"
    And I run "mw group list --format=csv --fields=group,members"
    Then STDOUT should contain:
      """
      bot,1
      """
    And STDOUT should contain:
      """
      suppress,1
      """

  Scenario: A group that is no longer configured is listed while it has members
    Given a file "/tmp/retired.sql" with:
      """
      INSERT INTO user_groups (ug_user, ug_group) SELECT user_id, 'retired' FROM user WHERE user_name = 'Admin';
      """
    When I run "mw maint sql /tmp/retired.sql"
    And I run "mw group list --format=json"
    Then STDOUT should contain:
      """
      {"group":"retired","name":"retired","members":1,"rights":""}
      """
