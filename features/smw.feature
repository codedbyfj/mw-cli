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

  # Runs in every job: the copy of LocalSettings.php without SMW covers this path in the SMW job too.
  Scenario: Property list fails when Semantic MediaWiki isn't loaded
    When I try "sed '/SemanticMediaWiki/d' LocalSettings.php > /tmp/NoSmw.php && MW_CONFIG_FILE=/tmp/NoSmw.php mw smw property list"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: mw smw property list needs Semantic MediaWiki 7 or later.
      """
