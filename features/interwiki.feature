Feature: Manage interwiki prefixes

  Background:
    Given a wiki

  Scenario: Add, list, use and remove a prefix
    When I run "mw interwiki add Example 'https://wiki.example.org/wiki/$1' --api=https://wiki.example.org/w/api.php --wikiid=examplewiki --local --trans"
    Then STDOUT should be:
      """
      Success: Added interwiki prefix 'example'.
      """
    When I run "mw interwiki list --local --format=json --fields=prefix,url,api,wikiid,local,trans"
    Then STDOUT should be:
      """
      [{"prefix":"example","url":"https://wiki.example.org/wiki/$1","api":"https://wiki.example.org/w/api.php","wikiid":"examplewiki","local":true,"trans":true}]
      """
    When I run "echo '[[Example:Some page]]' | mw parse"
    Then STDOUT should contain:
      """
      https://wiki.example.org/wiki/Some_page
      """
    When I run "mw interwiki add other ' https://other.example.org/$1 ' --no-local --no-trans"
    And I run "mw interwiki list --field=prefix --limit=2"
    Then STDOUT should be:
      """
      acronym
      arxiv
      """
    When I run "mw interwiki list --no-local --format=csv"
    Then STDOUT should contain:
      """
      other,https://other.example.org/$1,false
      """
    And STDOUT should not contain:
      """
      wiki.example.org
      """
    When I run "mw interwiki remove example other EXAMPLE --yes"
    Then STDOUT should be:
      """
      Success: Removed interwiki prefix 'example'.
      Success: Removed interwiki prefix 'other'.
      """
    When I run "mw interwiki list --local --format=count"
    Then STDOUT should be:
      """
      0
      """
    When I run "echo '[[Example:Some page]]' | mw parse"
    Then STDOUT should not contain:
      """
      wiki.example.org
      """

  Scenario: Remove finds prefixes stored in another case
    Given a file "/tmp/iw.sql" with:
      """
      INSERT INTO interwiki (iw_prefix, iw_url, iw_api, iw_wikiid, iw_local, iw_trans) VALUES ('MixedCase', 'https://mixed.example.org/$1', '', '', 0, 0);
      """
    When I run "mw maint sql /tmp/iw.sql"
    And I run "mw interwiki remove MixedCase --yes"
    Then STDOUT should be:
      """
      Success: Removed interwiki prefix 'MixedCase'.
      """

  Scenario: Remove asks first
    When I run "mw interwiki add example 'https://wiki.example.org/wiki/$1'"
    And I run "echo n | mw interwiki remove example"
    Then STDERR should contain:
      """
      Remove interwiki prefix 'example'? [y/n]
      """
    When I run "echo n | mw interwiki remove example acronym"
    Then STDERR should contain:
      """
      Remove 2 interwiki prefixes? [y/n]
      """
    When I run "mw interwiki list --field=prefix"
    Then STDOUT should contain:
      """
      example
      """

  Scenario: Bad prefixes and URLs fail
    When I try "mw interwiki add acronym 'https://wiki.example.org/wiki/$1'"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: Interwiki prefix 'acronym' already exists.
      """
    When I try "mw interwiki add 'a:b' 'https://wiki.example.org/wiki/$1'"
    Then STDERR should contain:
      """
      Error: Invalid interwiki prefix 'a:b'.
      """
    When I try "mw interwiki add abcdefghijklmnopqrstuvwxyzabcdefg 'https://wiki.example.org/wiki/$1'"
    Then STDERR should contain:
      """
      Error: Invalid interwiki prefix 'abcdefghijklmnopqrstuvwxyzabcdefg'.
      """
    When I try "mw interwiki add Help 'https://wiki.example.org/wiki/$1'"
    Then STDERR should contain:
      """
      Error: Interwiki prefix 'help' is a namespace name.
      """
    When I try "mw interwiki add example ''"
    Then STDERR should contain:
      """
      Error: Invalid URL ''.
      """
    When I try "mw interwiki add example nope"
    Then STDERR should contain:
      """
      Error: Invalid URL 'nope'.
      """
    When I try "mw interwiki add example 'https://wiki.example.org/wiki/$1' --api=nope"
    Then STDERR should contain:
      """
      Error: Invalid --api URL 'nope'.
      """
    When I try "mw interwiki remove nothing"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: Interwiki prefix 'nothing' doesn't exist.
      """
    When I try "mw interwiki remove nothing nothing"
    Then STDERR should contain:
      """
      Error: Interwiki prefix 'nothing' doesn't exist.
      """
    When I try "mw interwiki remove acronym nothing nada --yes"
    Then STDERR should contain:
      """
      Error: Interwiki prefixes 'nothing', 'nada' don't exist.
      """
    When I run "mw interwiki list --field=prefix"
    Then STDOUT should contain:
      """
      acronym
      """

  Scenario: Prefixes from $wgInterwikiCache can be listed but not changed
    When I run "MW_CLI_TEST_INTERWIKI_CACHE=1 mw interwiki list"
    Then STDOUT should be:
      """
      prefix	url	local
      aa	https://aa.example.org/$1	true
      zz	https://zz.example.org/$1	false
      """
    When I try "MW_CLI_TEST_INTERWIKI_CACHE=1 mw interwiki remove zz --yes"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: The wiki reads its interwiki prefixes from $wgInterwikiCache, not the database.
      """
    When I try "MW_CLI_TEST_INTERWIKI_CACHE=1 mw interwiki add example 'https://wiki.example.org/wiki/$1'"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: The wiki reads its interwiki prefixes from $wgInterwikiCache, not the database.
      """
    When I try "MW_CLI_TEST_READ_ONLY=Maintenance mw interwiki add example 'https://wiki.example.org/wiki/$1'"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: The wiki is read-only: Maintenance.
      """
