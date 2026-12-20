Feature: Query the wiki's database and show its tables, size and status

  Background:
    Given a wiki

  Scenario: Run SQL
    When I run "mw db query 'SELECT page_namespace, page_title FROM page ORDER BY page_id LIMIT 1'"
    Then STDOUT should be:
      """
      page_namespace	page_title
      0	Main_Page
      """
    Given a file "/tmp/statements.sql" with:
      """
      SELECT COUNT(*) AS pages FROM page WHERE page_title = 'Main_Page';
      UPDATE page SET page_touched = page_touched WHERE page_title = 'Main_Page';
      SELECT page_title FROM page WHERE page_title = 'No_such_page';
      """
    When I run "mw db query --format=json < /tmp/statements.sql"
    Then STDOUT should be:
      """
      [{"pages":"1"}]
      Success: 1 row affected.
      []
      """
    # MariaDB also prints the header of the empty result; SQLite has no columns for it.
    When I run "mw db query < /tmp/statements.sql"
    Then STDOUT should contain:
      """
      pages
      1
      Success: 1 row affected.
      """
    Given a file "/tmp/schema.sql" with:
      """
      CREATE TABLE mwcli_scratch (id INT);
      DROP TABLE mwcli_scratch;
      """
    When I run "mw db query < /tmp/schema.sql"
    Then STDOUT should be:
      """
      Success: The statement ran.
      Success: The statement ran.
      """
    When I run "mw db query 'SELECT 1 AS one' --format=csv"
    Then STDOUT should be:
      """
      one
      1
      """
    When I run "mw db query 'SELECT 0, 1' --format=json"
    Then STDOUT should be:
      """
      [{"0":"0","1":"1"}]
      """
    When I run "printf 'UPDATE page SET page_touched = page_touched WHERE page_id = 0\n\n' | mw db query"
    Then STDOUT should be:
      """
      Success: 0 rows affected.
      """
    When I try "echo | mw db query"
    Then STDERR should contain:
      """
      Error: There is no SQL to run.
      """
    When I try "mw db query 'SELECT 1 FROM'"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: The query failed:
      """
    When I try "mw db query 'SELECT 1' --format=ids"
    Then STDERR should contain:
      """
      Error: Invalid format. Use one of: table, json, csv, yaml, count.
      """
    When I try "script -qec 'mw db query' /dev/null"
    Then STDOUT should contain:
      """
      Error: Pass the SQL as an argument or on stdin.
      """
    When I try "MW_CLI_TEST_READ_ONLY=Maintenance mw db query 'DELETE FROM page WHERE 1 = 0'"
    Then STDERR should contain:
      """
      Error: The query failed: Database is read-only: Maintenance.
      """

  Scenario: Show tables and size
    When I run "mw db tables 'page_p*' revision"
    Then STDOUT should be:
      """
      name
      page_props
      revision
      """
    When I run "mw db tables 'page*' --limit=1"
    Then STDOUT should be:
      """
      name
      page
      """
    When I run "mw db tables 'no_such*' --format=count"
    Then STDOUT should be:
      """
      0
      """
    When I run "mw db size --format=count"
    Then STDOUT should be:
      """
      1
      """
    When I run "mw db size"
    Then STDOUT should contain:
      """
      name	size
      """
    And STDOUT should contain:
      """
      B
      """
    When I run "mw db size --size-format=b"
    Then STDOUT should be like:
      """
      {id}
      """
    When I run "mw db size --tables --fields=name --format=csv"
    Then STDOUT should contain:
      """
      name
      abuse_filter
      """
    And STDOUT should contain:
      """
      actor
      """
    When I run "mw db size --tables --size-format=kb --format=json --fields=name,data,index,size"
    Then STDOUT should contain:
      """
      {"name":"page","data":
      """
    When I try "mw db size --size-format=xb"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: Invalid size format 'xb'. Use one of: b, kb, mb, gb, tb.
      """

  Scenario: Show the status
    When I run "mw db status --fields=prefix,connected --format=json"
    Then STDOUT should be:
      """
      {"prefix":"","connected":true}
      """
    When I run "mw db status --field=size"
    Then STDOUT should contain:
      """
      B
      """
    When I try "MW_CLI_TEST_DB_DOWN=1 mw db status --fields=version,size,connected --format=json"
    Then the return code should be 1
    And STDOUT should be:
      """
      {"version":"","size":"","connected":false}
      """
    And STDERR should contain:
      """
      Error: Cannot access the database:
      """
