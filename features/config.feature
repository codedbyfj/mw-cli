Feature: Show the configuration

  Scenario: One setting is shown with or without the wg prefix
    When I run "mw config get Sitename"
    Then STDOUT should be:
      """
      Test Wiki
      """
    When I run "mw config get wgSitename --format=json"
    Then STDOUT should be:
      """
      "Test Wiki"
      """
    When I run "mw config get wgNamespacesWithSubpages --format=json"
    Then STDOUT should contain:
      """
      "1": true
      """
    When I run "mw config get NamespacesWithSubpages"
    Then STDOUT should contain:
      """
      array (
        1 => true,
      """
    When I run "mw config get EnableUploads"
    Then STDOUT should be:
      """
      false
      """
    When I try "mw config get Nope"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: Unknown setting 'Nope'.
      """
    When I try "mw config get Sitename --format=yaml"
    Then STDERR should contain:
      """
      Error: Invalid format. Use one of: var_export, json.
      """

  Scenario: Settings are listed, filtered by name
    When I run "mw config list Sitename Server --strict"
    Then STDOUT should be:
      """
      key	value
      wgServer	http://localhost
      wgSitename	Test Wiki
      """
    When I run "mw config list wgsitename --strict --field=key"
    Then STDOUT should be:
      """
      """
    When I run "mw config list SITENAME --field=key"
    Then STDOUT should contain:
      """
      wgSitename
      """
    When I run "mw config list NamespacesWithSubpages --strict --format=csv"
    Then STDOUT should contain:
      """
      wgNamespacesWithSubpages,"{""1"":true,
      """
    When I run "mw config list NamespacesWithSubpages --strict --format=json"
    Then STDOUT should contain:
      """
      [{"key":"wgNamespacesWithSubpages","value":{"1":true,
      """
    When I try "mw config list --strict"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: --strict needs a filter.
      """
    When I run "mw config list --limit=2 --format=count"
    Then STDOUT should be:
      """
      2
      """
    # Objects such as $wgRequest and the hook handlers aren't settings.
    When I run "mw config list Request Hooks --strict --format=count"
    Then STDOUT should be:
      """
      0
      """

  @smw
  Scenario: Settings of extensions with a prefix of their own are listed
    When I run "mw config get smwgQEnabled"
    Then STDOUT should be:
      """
      true
      """
    When I run "mw config list smwgQEnabled --strict --field=key"
    Then STDOUT should be:
      """
      smwgQEnabled
      """

  Scenario: Settings can be updated and added in LocalSettings.php
    When I run "mw config set Sitename 'Updated Wiki'"
    Then STDOUT should be:
      """
      Success: Set 'wgSitename'.
      """
    When I run "mw config get Sitename"
    Then STDOUT should be:
      """
      Updated Wiki
      """
    When I run "mw config set EnableUploads true --json"
    Then STDOUT should be:
      """
      Success: Set 'wgEnableUploads'.
      """
    When I run "mw config get EnableUploads"
    Then STDOUT should be:
      """
      true
      """
    When I run "mw config set MaxUploadSize 1024*1024 --raw"
    Then STDOUT should be:
      """
      Success: Set 'wgMaxUploadSize'.
      """
    When I run "mw config get MaxUploadSize"
    Then STDOUT should be:
      """
      1048576
      """
    When I try "mw config set Nope foo"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: Unknown setting 'Nope'.
      """
    When I try "mw config set Sitename foo --json --raw"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: Pass --json or --raw, not both.
      """
