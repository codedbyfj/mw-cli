Feature: Manage user accounts

  Background:
    Given a wiki

  Scenario: List and show users
    When I run "mw user list --fields=name,groups"
    Then STDOUT should contain:
      """
      Admin	bureaucrat, interface-admin, sysop
      """
    When I run "mw user list --group=sysop --field=name"
    Then STDOUT should be:
      """
      Admin
      """
    When I run "mw user create 'Bot one'"
    And I run "mw user list --prefix=bot_ --field=name"
    Then STDOUT should be:
      """
      Bot one
      """
    When I run "mw user list --prefix=adm --format=count"
    Then STDOUT should be:
      """
      1
      """
    When I run "mw user list --prefix=Nobody --format=json"
    Then STDOUT should be:
      """
      []
      """
    When I run "mw user get Admin --fields=name,groups --format=json"
    Then STDOUT should be:
      """
      {"name":"Admin","groups":"bureaucrat, interface-admin, sysop"}
      """
    # The ID of Admin differs between MediaWiki versions, so the lookup by ID checks the ID.
    When I run "mw user get 1 --field=id"
    Then STDOUT should be:
      """
      1
      """

  Scenario: Unknown users and groups fail
    When I try "mw user get Nobody"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: User 'Nobody' doesn't exist.
      """
    When I try "mw user list --group=nope"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: Unknown group 'nope'. Use one of: bot, bureaucrat,
      """

  Scenario: Create users
    When I run "mw user create Alice alice@example.org"
    Then STDOUT should be like:
      """
      Success: Created user 'Alice' (ID {id}).
      """
    When I run "mw user get Alice --field=email"
    Then STDOUT should be:
      """
      alice@example.org
      """
    When I run "printf 'Secr3t-Passw0rd' | mw user create Bob --password --porcelain"
    Then STDOUT should be like:
      """
      {id}
      """
    When I run "mw user get Bob --field=name"
    Then STDOUT should be:
      """
      Bob
      """

  Scenario: Creating a user checks everything first
    When I try "mw user create Admin"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: User 'Admin' already exists.
      """
    When I try "mw user create 'Bad|Name'"
    Then STDERR should contain:
      """
      Error: Invalid user name 'Bad|Name'.
      """
    When I try "mw user create Carl nope"
    Then STDERR should contain:
      """
      Error: Invalid email address 'nope'.
      """
    When I try "printf '' | mw user create Carl --password"
    Then STDERR should contain:
      """
      Error: Invalid password: empty.
      """
    When I try "printf 'x' | mw user create Carl --password"
    Then STDERR should contain:
      """
      Error: Invalid password: Passwords must be at least 8 characters.
      """
    When I try "script -qec 'mw user create Carl --password' /dev/null"
    Then STDOUT should contain:
      """
      --password reads the password from stdin. Pipe it in.
      """
    When I try "mw user get Carl"
    Then the return code should be 1

  Scenario: Add users to groups and remove them
    When I run "mw user create Alice"
    And I run "mw user add-group Alice sysop bot --reason=Trusted"
    Then STDOUT should be:
      """
      Success: Added user 'Alice' to groups 'sysop', 'bot'.
      """
    When I try "MW_CLI_TEST_REFUSE_GROUP=interface-admin mw user add-group Alice interface-admin"
    Then the return code should be 1
    And STDERR should contain:
      """
      Warning: A hook stopped the change of group 'interface-admin' for user 'Alice'.
      Error: No group of user 'Alice' was changed.
      """
    When I run "mw user add-group Alice sysop"
    Then STDERR should contain:
      """
      Warning: User 'Alice' is already in group 'sysop'.
      """
    When I run "mw user remove-group Alice bot"
    Then STDOUT should be:
      """
      Success: Removed user 'Alice' from group 'bot'.
      """
    When I run "mw user remove-group Alice bot"
    Then STDERR should contain:
      """
      Warning: User 'Alice' isn't in group 'bot'.
      """
    When I run "mw user get Alice --field=groups"
    Then STDOUT should be:
      """
      sysop
      """
    When I run "mw recent-changes --type=log --fields=title,action,comment --limit=2"
    Then STDOUT should contain:
      """
      User:Alice	rights/rights	Trusted
      """
    When I try "mw --user=Nobody user add-group Alice bot"
    Then the return code should be 1
    When I run "mw user get Alice --field=groups"
    Then STDOUT should be:
      """
      sysop
      """
    When I try "mw user add-group Alice nope sysop other"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: Unknown groups 'nope', 'other'. Use one of:
      """
    When I try "mw user add-group Nobody sysop"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: User 'Nobody' doesn't exist.
      """

  Scenario: Update a user
    When I run "mw user create Alice"
    And I run "mw user update Alice --email=alice@example.org --real-name='Alice Example'"
    Then STDOUT should be:
      """
      Success: Updated user 'Alice'.
      """
    When I run "mw user get Alice --fields=email,realname --format=json"
    Then STDOUT should be:
      """
      {"email":"alice@example.org","realname":"Alice Example"}
      """
    When I run "printf 'N3w-Passw0rd-2' | mw user update Alice --password --email="
    And I run "mw user get Alice --field=email"
    Then STDOUT should be:
      """

      """
    When I try "printf 'N3w-Passw0rd-2' | mw user update 'Maintenance script' --password"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: User 'Maintenance script' is a system user and can't have an email address or password.
      """
    When I try "mw user update Alice --no-password"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: Pass --email, --real-name or --password.
      """
    When I try "mw user update Alice --email=nope"
    Then STDERR should contain:
      """
      Error: Invalid email address 'nope'.
      """

  Scenario: Set a user's groups and list their rights
    When I run "mw user create Alice"
    And I run "mw user set-group Alice sysop bot"
    Then STDOUT should be:
      """
      Success: Set the groups of user 'Alice' to 'bot', 'sysop'.
      """
    When I run "mw user set-group Alice sysop bot"
    Then STDERR should contain:
      """
      Warning: User 'Alice' already has exactly these groups.
      """
    When I run "mw user list-rights Alice --format=json"
    Then STDOUT should contain:
      """
      {"right":"delete"}
      """
    When I run "mw user list-rights Alice --limit=2 --format=count"
    Then STDOUT should be:
      """
      2
      """
    When I run "mw user list --group=bot --fields='name, groups'"
    Then STDOUT should contain:
      """
      Alice	bot, sysop
      """
    When I try "mw user set-group Alice"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: No answer on stdin. Pass --yes to run without confirmation.
      """
    When I run "mw user set-group Alice --yes"
    Then STDOUT should be:
      """
      Success: Set the groups of user 'Alice' to none.
      """
    When I run "mw user get Alice --field=groups"
    Then STDOUT should be:
      """

      """
    # A group that is no longer configured still lists its members.
    Given a file "/tmp/retired.sql" with:
      """
      INSERT INTO user_groups (ug_user, ug_group) SELECT user_id, 'retired' FROM user WHERE user_name = 'Alice';
      """
    When I run "mw maint sql /tmp/retired.sql"
    And I run "mw user list --group=retired --field=name"
    Then STDOUT should be:
      """
      Alice
      """

  Scenario: Delete unused accounts only
    When I run "mw user create Alice"
    And I run "mw user create Bob"
    And I run "echo Hi | mw --user=Bob page create Sandbox"
    When I try "mw user delete Alice"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: No answer on stdin. Pass --yes to run without confirmation.
      """
    When I try "mw user delete Alice Bob --yes"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: User 'Bob' has edits, uploads or log entries, so it can't be deleted. Block it instead.
      """
    When I run "mw user create Carl"
    And I run "echo Carl | mw maint blockUsers --reason=Spam"
    And I try "mw user delete Carl --yes"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: User 'Carl' is blocked, so it can't be deleted.
      """
    # An account that registered itself has its own creation entry, which goes with it.
    Given a file "/tmp/self.sql" with:
      """
      UPDATE logging SET log_actor = (SELECT actor_id FROM actor WHERE actor_name = 'Alice') WHERE log_type = 'newusers' AND log_title = 'Alice';
      """
    Given a file "/tmp/stash.sql" with:
      """
      INSERT INTO uploadstash (us_user, us_key, us_orig_path, us_path, us_source_type, us_timestamp, us_status, us_chunk_inx, us_props, us_size, us_sha1, us_mime, us_media_type, us_image_width, us_image_height, us_image_bits) VALUES ((SELECT user_id FROM user WHERE user_name = 'Gina'), 'mwclitest', 'a', 'b', 'file', '20260101000000', 'finished', NULL, '', 0, '', 'text/plain', 'TEXT', 0, 0, 0);
      """
    When I run "mw user create Gina"
    And I run "mw maint sql /tmp/stash.sql"
    And I try "mw user delete Gina --yes"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: User 'Gina' has edits, uploads or log entries, so it can't be deleted.
      """
    When I try "mw user delete 'MediaWiki default' --yes"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: User 'MediaWiki default' is a system user and can't be deleted.
      """
    When I run "mw maint sql /tmp/self.sql"
    And I run "mw user delete Alice --yes"
    Then STDOUT should be:
      """
      Success: Deleted user 'Alice'.
      """
    Given a file "/tmp/left.sql" with:
      """
      SELECT COUNT(*) AS n FROM logging WHERE log_type = 'newusers' AND log_title = 'Alice';
      """
    When I run "mw maint sql /tmp/left.sql"
    Then STDOUT should contain:
      """
      [n] => 0
      """
    Given a file "/tmp/fred.sql" with:
      """
      SELECT COUNT(*) AS n FROM logging WHERE log_type = 'newusers' AND log_title = 'Fred';
      """
    When I run "mw user create Fred"
    And I run "mw user delete Fred --yes"
    And I run "mw maint sql /tmp/fred.sql"
    Then STDOUT should contain:
      """
      [n] => 0
      """
    When I run "mw user create Dora"
    And I run "mw --user=Dora user create Eve"
    And I try "mw user delete Dora --yes"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: User 'Dora' has edits, uploads or log entries, so it can't be deleted.
      """
    When I try "mw user get Alice"
    Then the return code should be 1
    When I run "mw user get Bob --field=name"
    Then STDOUT should be:
      """
      Bob
      """

  Scenario: Delete accounts with history by merging them into another user
    When I run "mw user create Alice"
    And I run "mw user create Bob"
    And I run "echo Hi | mw --user=Alice page create Sandbox"
    And I run "mw user delete Alice --reassign=Bob --yes"
    Then STDOUT should be:
      """
      Success: Merged user 'Alice' into 'Bob' and deleted it.
      """
    When I try "mw user get Alice"
    Then the return code should be 1
    Given a file "/tmp/author.sql" with:
      """
      SELECT actor_name FROM revision JOIN actor ON rev_actor = actor_id JOIN page ON rev_page = page_id WHERE page_title = 'Sandbox';
      """
    When I run "mw maint sql /tmp/author.sql"
    Then STDOUT should contain:
      """
      [actor_name] => Bob
      """
    When I try "mw user delete Bob"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: User 'Bob' has edits, uploads or log entries, so it can't be deleted. Block it instead.
      """
    When I try "mw user delete Bob --reassign=Bob --yes"
    Then STDERR should contain:
      """
      Error: User 'Bob' can't be merged into itself.
      """
    When I try "mw user delete Bob --reassign='MediaWiki default' --yes"
    Then STDERR should contain:
      """
      Error: User 'MediaWiki default' is a system user and can't take over accounts.
      """
    When I try "mw --user=Bob user delete Bob --reassign=Admin --yes"
    Then STDERR should contain:
      """
      Error: User 'Bob' runs the merge (--user), so it can't be merged.
      """
    When I try "mw user delete Admin --reassign=Bob --yes"
    Then STDERR should contain:
      """
      Error: User 'Admin' is in a group UserMerge protects ($wgUserMergeProtectedGroups).
      """
    When I try "mw user delete 'MediaWiki default' --reassign=Bob --yes"
    Then STDERR should contain:
      """
      Error: User 'MediaWiki default' is a system user and can't be deleted.
      """
    When I try "mw user delete Bob --reassign=Nobody --yes"
    Then STDERR should contain:
      """
      Error: User 'Nobody' doesn't exist.
      """
    When I try "MW_CLI_TEST_NO_USERMERGE_DELETE=1 mw user delete Bob --reassign=Admin --yes"
    Then STDERR should contain:
      """
      Error: UserMerge has deleting accounts turned off ($wgUserMergeEnableDelete).
      """
    When I try "MW_CLI_TEST_NO_USERMERGE=1 mw user delete Bob --reassign=Admin --yes"
    Then STDERR should contain:
      """
      Error: --reassign needs the UserMerge extension.
      """
    When I try "mw user delete Bob --reassign=Admin"
    Then STDERR should contain:
      """
      Delete user 'Bob' after merging into 'Admin'? [y/n]
      """

  Scenario: Rename a user
    When I run "mw user create Alice"
    And I run "echo Hello | mw --user=Alice page create User:Alice"
    And I run "echo Notes | mw page create User:Alice/Notes"
    And I run "echo Draft | mw page create User:Alice/Draft"
    And I run "echo Talk | mw page create 'User talk:Alice'"
    And I run "echo Archive | mw page create 'User talk:Alice/Archive'"
    And I run "echo Taken | mw page create User:Alicia/Draft"
    And I run "echo Taken | mw page create 'User talk:Alicia'"
    And I try "mw user rename Alice alice"
    Then STDERR should contain:
      """
      Error: User 'Alice' already has that name.
      """
    When I try "mw --user=Alice user rename Alice Alicia"
    Then STDERR should contain:
      """
      Error: User 'Alice' runs the rename (--user), so it can't be renamed.
      """
    When I run "mw --user=Admin user rename alice alicia --reason='Asked for it'"
    Then STDOUT should be:
      """
      Success: Renamed user 'Alice' to 'Alicia'.
      """
    And STDERR should contain:
      """
      Warning: Page 'User:Alice/Draft' wasn't moved: A page already exists at [[:User:Alicia/Draft]]
      """
    And STDERR should contain:
      """
      Warning: Page 'User talk:Alice' and its subpages weren't moved:
      """
    When I run "mw page get 'User talk:Alice/Archive'"
    Then STDOUT should be:
      """
      Archive
      """
    When I run "mw user get Alicia --fields=name,edits --format=csv"
    Then STDOUT should be:
      """
      Field,Value
      name,Alicia
      edits,1
      """
    When I run "mw page get User:Alicia"
    Then STDOUT should be:
      """
      Hello
      """
    When I run "mw page get User:Alice"
    Then STDOUT should be:
      """
      #REDIRECT [[User:Alicia]]
      """
    When I run "mw page get User:Alicia/Notes"
    Then STDOUT should be:
      """
      Notes
      """
    When I run "mw page get User:Alicia/Draft"
    Then STDOUT should be:
      """
      Taken
      """
    When I run "mw log list --type=renameuser --fields=title,user,comment --format=csv"
    Then STDOUT should be:
      """
      title,user,comment
      User:Alice,Admin,"Asked for it"
      """
    When I try "mw user rename Alice Bob"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: User 'Alice' doesn't exist.
      """
    When I try "mw user rename Alicia Admin"
    Then STDERR should contain:
      """
      Error: User 'Admin' already exists.
      """
    When I try "mw user rename Alicia 'a|b'"
    Then STDERR should contain:
      """
      Error: Invalid user name 'a|b'.
      """
    When I try "mw user rename 'Maintenance script' Robot"
    Then STDERR should contain:
      """
      Error: User 'Maintenance script' is a system user and can't be renamed.
      """
    When I try "MW_CLI_TEST_READ_ONLY=Maintenance mw user rename Alicia Bob"
    Then STDERR should contain:
      """
      Error: The wiki is read-only: Maintenance.
      """

  Scenario: Disable two-factor authentication for a user
    Given I run "mw user create Alice alice@example.com"
    And I run "MW_CLI_TEST_OATHAUTH=1 mw maint update --quick"
    When I try "mw user 2fa disable Alice"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: mw user 2fa disable needs the OATHAuth extension.
      """
    When I try "MW_CLI_TEST_OATHAUTH=1 MW_CLI_TEST_READ_ONLY=Maintenance mw user 2fa disable Alice"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: The wiki is read-only: Maintenance.
      """
    When I try "MW_CLI_TEST_OATHAUTH=1 mw user 2fa disable Nobody"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: User 'Nobody' doesn't exist.
      """
    When I try "MW_CLI_TEST_OATHAUTH=1 mw user 2fa disable Alice"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: User 'Alice' doesn't have two-factor authentication enabled.
      """
    Given a file "/tmp/enable-2fa.php" with:
      """
      $services = MediaWiki\MediaWikiServices::getInstance();
      $user = $services->getUserFactory()->newFromName( 'Alice' );
      $oath = MediaWiki\Extension\OATHAuth\OATHAuthServices::getInstance( $services );
      $repo = $oath->getUserRepository();
      $module = $oath->getModuleRegistry()->getModuleByKey( 'totp' );
      $repo->createKey( $repo->findByUser( $user ), $module, MediaWiki\Extension\OATHAuth\Key\TOTPKey::newFromRandom()->jsonSerialize(), 'test' );
      """
    When I run "MW_CLI_TEST_OATHAUTH=1 mw maint eval < /tmp/enable-2fa.php"
    And I run "MW_CLI_TEST_OATHAUTH=1 mw --user=Admin user 2fa disable Alice --reason='Lost device'"
    Then STDOUT should be:
      """
      Success: Disabled two-factor authentication for 'Alice'.
      """
    When I run "MW_CLI_TEST_OATHAUTH=1 mw log list --type=oath --fields=action,title,user,comment --format=csv"
    Then STDOUT should be:
      """
      action,title,user,comment
      disable-other,User:Alice,Admin,"Lost device"
      """
    When I try "MW_CLI_TEST_OATHAUTH=1 mw user 2fa disable Alice"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: User 'Alice' doesn't have two-factor authentication enabled.
      """
    When I run "mw help user 2fa"
    Then STDOUT should contain:
      """
      disable  Disables two-factor authentication for a user through OATHAuth.
      """
