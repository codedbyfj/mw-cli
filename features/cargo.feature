Feature: Manage Cargo tables

  Background:
    Given a wiki

  Scenario: Recreate fails when Cargo is not loaded
    When I try "mw cargo recreate Books"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: mw cargo recreate needs the Cargo extension.
      """

  Scenario: Recreate a Cargo table from the pages that store data in it
    Given a file "/tmp/book-template.wiki" with:
      """
      <noinclude>{{#cargo_declare:_table=Books|Author=String}}</noinclude><includeonly>{{#cargo_store:_table=Books|Author={{{author|}}}}}</includeonly>
      """
    And a file "/tmp/books.sql" with:
      """
      SELECT Author FROM cargo__Books ORDER BY Author;
      """
    When I run "MW_CLI_TEST_CARGO=1 mw maint update --quick"
    And I run "MW_CLI_TEST_CARGO=1 mw page create Template:Book < /tmp/book-template.wiki"
    And I run "echo '{{Book|author=Ursula}}' | MW_CLI_TEST_CARGO=1 mw page create Dispossessed"
    And I run "echo '{{Book|author=Octavia}}' | MW_CLI_TEST_CARGO=1 mw page create Kindred"
    And I try "MW_CLI_TEST_CARGO=1 mw cargo recreate Movies"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: No template declares the Cargo table 'Movies'.
      """
    When I try "MW_CLI_TEST_CARGO=1 MW_CLI_TEST_READ_ONLY=Maintenance mw cargo recreate Books"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: The wiki is read-only: Maintenance.
      """
    When I run "MW_CLI_TEST_CARGO=1 mw cargo recreate Books"
    Then STDOUT should contain:
      """
      Recreating data for Cargo table Books
      """
    And STDOUT should contain:
      """
      Success: Recreated the Cargo table 'Books'.
      """
    When I run "MW_CLI_TEST_CARGO=1 mw maint sql --json /tmp/books.sql"
    Then STDOUT should contain:
      """
      "Octavia"
      """
    And STDOUT should contain:
      """
      "Ursula"
      """
    When I run "echo n | MW_CLI_TEST_CARGO=1 mw cargo recreate"
    Then STDERR should contain:
      """
      Recreate every Cargo table? [y/n]
      """
    And STDOUT should not contain:
      """
      Success:
      """
    When I run "MW_CLI_TEST_CARGO=1 mw --quiet cargo recreate --yes"
    Then STDOUT should not contain:
      """
      Recreating data
      """
    And STDOUT should not contain:
      """
      Success:
      """
    When I run "MW_CLI_TEST_CARGO=1 mw maint sql --json /tmp/books.sql"
    Then STDOUT should contain:
      """
      "Ursula"
      """
    When I run "MW_CLI_TEST_CARGO=1 mw --quiet maint Cargo:cargoRecreateData --table=Books --replacement"
    And I try "MW_CLI_TEST_CARGO=1 mw cargo recreate Books"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: The Cargo table 'Books' has a replacement table that wasn't switched in. Switch it in or delete it first.
      """
    When I try "MW_CLI_TEST_CARGO=1 mw cargo recreate --yes"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: The Cargo table 'Books' has a replacement table that wasn't switched in.
      """
