Feature: Flush the caches

  Scenario: Cache flush makes the parser cache and the message cache out of date
    Given a wiki
    And a file "/tmp/check-key.php" with:
      """
      $wan = MediaWiki\MediaWikiServices::getInstance()->getMainWANObjectCache();
      echo sprintf( '%.6f', $wan->getCheckKeyTime( $wan->makeKey( 'messages', 'en' ) ) );
      """
    And a file "/tmp/newer.sh" with:
      """
      awk -v a="$(cat /tmp/after)" -v b="$(cat /tmp/before)" 'BEGIN { if (b != "" && a > b) print "newer" }'
      """
    When I run "MW_CLI_TEST_MAIN_CACHE=1 mw maint eval < /tmp/check-key.php | tr -d '[:space:]' > /tmp/before"
    And I run "touch -d 2001-01-01 LocalSettings.php"
    And I run "sleep 1 && MW_CLI_TEST_MAIN_CACHE=1 mw cache flush 2>&1"
    Then STDOUT should be:
      """
      Success: The cache was flushed.
      """
    When I run "MW_CLI_TEST_MAIN_CACHE=1 mw maint eval < /tmp/check-key.php | tr -d '[:space:]' > /tmp/after"
    And I run "sh /tmp/newer.sh"
    Then STDOUT should be:
      """
      newer
      """
    When I run "mw config get CacheEpoch"
    Then STDOUT should not contain:
      """
      20030516000000
      """

  Scenario: Cache flush can't reach APCu
    Given a wiki
    When I run "mw cache flush"
    Then STDOUT should be:
      """
      Success: The cache was flushed.
      """
    And STDERR should contain:
      """
      Warning: The main cache is APCu, so the message cache stays.
      """
    When I run "MW_CLI_TEST_MAIN_CACHE=apcu mw cache flush"
    Then STDERR should contain:
      """
      Warning: The main cache is APCu, so the message cache stays.
      """

  Scenario: Cache flush picks the main cache for CACHE_ANYTHING as the web server does
    Given a wiki
    When I run "MW_CLI_TEST_MAIN_CACHE=-1 mw cache flush 2>&1"
    Then STDOUT should be:
      """
      Success: The cache was flushed.
      """

  Scenario: Cache flush leaves the parser cache if the settings file's time doesn't count
    Given a wiki
    When I run "touch -d 2001-01-01 LocalSettings.php"
    And I run "MW_CLI_TEST_NO_CACHE_EPOCH=1 MW_CLI_TEST_MAIN_CACHE=1 mw cache flush"
    Then STDOUT should be:
      """
      Success: The cache was flushed.
      """
    And STDERR should contain:
      """
      Warning: $wgInvalidateCacheOnLocalSettingsChange is off, so the parser cache stays.
      """
    When I run "date -r LocalSettings.php +%Y"
    Then STDOUT should be:
      """
      2001
      """

  Scenario: Cache flush fails if it can't make anything out of date
    Given a wiki
    When I try "MW_CLI_TEST_NO_CACHE_EPOCH=1 mw cache flush"
    Then the return code should be 1
    And STDERR should contain:
      """
      Warning: $wgInvalidateCacheOnLocalSettingsChange is off, so the parser cache stays.
      Warning: The main cache is APCu, so the message cache stays.
      Error: The cache could not be flushed.
      """
