Feature: Show Semantic MediaWiki's data

  @smw
  Scenario: Property list shows the properties with type and usage count
    Given a file "/tmp/pages/Property:Floors" with:
      """
      [[Has type::Number]]
      """
    And a file "/tmp/pages/Town_Hall" with:
      """
      [[Street::Main Street]] [[Floors::3]]
      """
    And a file "/tmp/pages/Library" with:
      """
      [[Street::Side Street]]
      """
    When I run "mw maint importTextFiles /tmp/pages/Property:Floors /tmp/pages/Town_Hall /tmp/pages/Library"
    And I run "mw smw property list"
    Then STDOUT should contain:
      """
      Floors	Number	1
      """
    And STDOUT should contain:
      """
      Has type	__typ
      """
    And STDOUT should contain:
      """
      Street	Page	2
      """
    When I run "mw smw property list --fields=name,count --format=csv"
    Then STDOUT should contain:
      """
      name,count
      """
    And STDOUT should contain:
      """
      Floors,1
      """
    When I run "mw smw property list --limit=2 --format=count"
    Then STDOUT should be:
      """
      2
      """

  @smw
  Scenario: Rebuild stores the annotations of pages saved without Semantic MediaWiki
    Given a file "/tmp/pages/Town_Hall" with:
      """
      [[Floors::3]]
      """
    And a file "/tmp/pages/Library" with:
      """
      [[Floors::2]]
      """
    And a file "/tmp/pages/Museum" with:
      """
      [[Floors::1]]
      """
    # Saved with a copy of LocalSettings.php without SMW, so only the rebuild stores the annotations.
    When I run "sed '/SemanticMediaWiki/d' LocalSettings.php > /tmp/NoSmw.php && MW_CONFIG_FILE=/tmp/NoSmw.php mw maint importTextFiles /tmp/pages/Town_Hall /tmp/pages/Library /tmp/pages/Museum"
    And I run "mw ask '[[Floors::+]]' --format=count"
    Then STDOUT should be:
      """
      0
      """
    When I run "mw smw rebuild Town_Hall Library Town_Hall"
    Then STDOUT should contain:
      """
      Success: Rebuilt Semantic MediaWiki's data of pages 'Town Hall', 'Library'.
      """
    When I run "mw ask '[[Floors::+]]' --format=ids"
    Then STDOUT should be:
      """
      Library Town Hall
      """
    When I try "mw smw rebuild < /dev/null"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: No answer on stdin. Pass --yes to run without confirmation.
      """
    When I run "mw --quiet smw rebuild --yes"
    And I run "mw ask '[[Floors::+]]' --format=count"
    Then STDOUT should be:
      """
      3
      """

  @smw
  Scenario: Rebuild with a query updates the pages it finds
    Given a file "/tmp/pages/Town_Hall" with:
      """
      [[Floors::3]]
      """
    And a file "/tmp/changed/Town_Hall" with:
      """
      [[Floors::5]]
      """
    When I run "mw maint importTextFiles /tmp/pages/Town_Hall"
    And I run "sed '/SemanticMediaWiki/d' LocalSettings.php > /tmp/NoSmw.php && MW_CONFIG_FILE=/tmp/NoSmw.php mw maint importTextFiles --overwrite /tmp/changed/Town_Hall"
    And I run "mw ask '[[Floors::5]]' --format=count"
    Then STDOUT should be:
      """
      0
      """
    When I run "mw smw rebuild --query='[[Floors::3]]'"
    Then STDOUT should contain:
      """
      Success: Rebuilt Semantic MediaWiki's data of the pages that '[[Floors::3]]' finds.
      """
    When I run "mw ask '[[Floors::5]]' --format=ids"
    Then STDOUT should be:
      """
      Town Hall
      """

  @smw
  Scenario: Rebuild checks its selection before it starts
    When I try "mw smw rebuild '<x>' '[y]' '#Intro' Main_Page"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: Invalid titles '<x>', '[y]', '#Intro'.
      """
    When I try "mw smw rebuild Missing_one Special:Version"
    Then STDERR should contain:
      """
      Error: Pages 'Missing one', 'Special:Version' don't exist.
      """
    When I try "mw smw rebuild Main_Page --query='[[Floors::3]]'"
    Then STDERR should contain:
      """
      Error: Give either titles or --query, not both.
      """
    When I try "mw smw rebuild --query=' '"
    Then STDERR should contain:
      """
      Error: --query needs a value.
      """
    When I try "mw smw rebuild --query='[[Floors::'"
    Then the return code should be 1
    When I try "mw smw rebuild --query='[[Floors::3]]'"
    Then STDERR should contain:
      """
      Error: The query finds no pages.
      """
    When I try "MW_CLI_TEST_READ_ONLY=Maintenance mw smw rebuild --yes"
    Then STDERR should contain:
      """
      Error: The wiki is read-only: Maintenance.
      """

  # Runs in every job: the copy of LocalSettings.php without SMW covers this path in the SMW job too.
  Scenario: Property list fails when Semantic MediaWiki isn't loaded
    When I try "sed '/SemanticMediaWiki/d' LocalSettings.php > /tmp/NoSmw.php && MW_CONFIG_FILE=/tmp/NoSmw.php mw smw property list"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: mw smw property list needs Semantic MediaWiki 7 or later.
      """
