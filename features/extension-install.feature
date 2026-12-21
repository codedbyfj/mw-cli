Feature: Install extensions and skins

  Background:
    Given a wiki
    # A stand-in for mediawiki.org's ExtensionDistributor API, which MW_CLI_TEST_EXTDIST makes the
    # test wiki use. Every branch of a name has the same tarball.
    And a file "/var/www/html/scenario/api.php" with:
      """
      <?php
      $dist = 'https://extdist.wmflabs.org/dist/';
      $branches = static fn (string $url): array => [
          'REL1_43' => $url, 'REL1_47' => $url, 'master' => $url, 'source' => 'https://example.org/x.git',
      ];
      $extensions = [];
      foreach (['MwCliTestHello', 'MwCliTestOther', 'MwCliTestOld', 'MwCliTestBroken', 'MwCliTestCorrupt', 'MwCliTestMissing', 'MwCliTestNeedy', 'MwCliTestBadReq', 'MwCliTestDependent'] as $name) {
          $extensions[$name] = $branches("{$dist}extensions/$name.tar.gz");
      }
      $extensions['MwCliTestHello']['REL1_39'] = "{$dist}extensions/MwCliTestHelloOld.tar.gz";
      $extensions['MwCliTestPlain'] = $branches("http://localhost/scenario/dist/extensions/MwCliTestHello.tar.gz");
      header('Content-Type: application/json');
      echo json_encode(['query' => ['extdistbranches' => [
          'extensions' => $extensions,
          'skins' => ['MwCliTestSkin' => $branches("{$dist}skins/MwCliTestSkin.tar.gz")],
      ]]]);
      """
    And a file "/tmp/dist/MwCliTestHello/extension.json" with:
      """
      {"name": "MwCliTestHello", "version": "1.0.0", "manifest_version": 2, "requires": {"MediaWiki": ">= 1.43"}, "Hooks": {"LoadExtensionSchemaUpdates": "MwCliTestHello::onLoadExtensionSchemaUpdates"}}
      """
    And a file "/tmp/dist/MwCliTestOther/extension.json" with:
      """
      {"name": "MwCliTestOther", "manifest_version": 2}
      """
    And a file "/tmp/dist/MwCliTestOld/extension.json" with:
      """
      {"name": "MwCliTestOld", "manifest_version": 2, "requires": {"MediaWiki": ">= 99.0"}}
      """
    And a file "/tmp/dist/MwCliTestBroken/README" with:
      """
      No extension.json here.
      """
    And a file "/tmp/dist/MwCliTestSkin/skin.json" with:
      """
      {"name": "MwCliTestSkinName", "manifest_version": 2}
      """
    And a file "/tmp/dist/MwCliTestNeedy/extension.json" with:
      """
      {"name": "MwCliTestNeedy", "manifest_version": 2, "requires": {"extensions": {"MwCliTestAbsent": "*"}, "platform": {"ability-shell": true}}}
      """
    And a file "/tmp/dist/MwCliTestBadReq/extension.json" with:
      """
      {"name": "MwCliTestBadReq", "manifest_version": 2, "requires": {"platform": {"ext-json": ">= 1"}}}
      """
    And a file "/tmp/dist/old/MwCliTestHello/extension.json" with:
      """
      {"name": "MwCliTestHello", "version": "0.5.0", "manifest_version": 2}
      """
    And a file "/tmp/dist/MwCliTestDependent/extension.json" with:
      """
      {"name": "MwCliTestDependent", "manifest_version": 2, "requires": {"extensions": {"MwCliTestHello": ">= 1.0"}}}
      """
    And a file "/tmp/dist/pack.sh" with:
      """
      set -e
      mkdir -p /var/www/html/scenario/dist/extensions /var/www/html/scenario/dist/skins
      cd /tmp/dist
      for name in MwCliTestHello MwCliTestOther MwCliTestOld MwCliTestBroken MwCliTestNeedy MwCliTestBadReq MwCliTestDependent; do
          tar czf "/var/www/html/scenario/dist/extensions/$name.tar.gz" "$name"
      done
      tar czf /var/www/html/scenario/dist/skins/MwCliTestSkin.tar.gz MwCliTestSkin
      tar czf /var/www/html/scenario/dist/extensions/MwCliTestHelloOld.tar.gz -C /tmp/dist/old MwCliTestHello
      echo 'not a tarball' > /var/www/html/scenario/dist/extensions/MwCliTestCorrupt.tar.gz
      """
    And I run "sh /tmp/dist/pack.sh"

  Scenario: Install fails before it changes anything
    When I try "MW_CLI_TEST_EXTDIST=1 mw extension install ../evil"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: Invalid extension name '../evil'.
      """
    When I try "MW_CLI_TEST_EXTDIST=1 mw extension install MwCliTestNowhere"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: Unknown extension 'MwCliTestNowhere'.
      """
    When I try "MW_CLI_TEST_EXTDIST=1 mw extension install MwCliTestOther --branch=REL1_10"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: Extension 'MwCliTestOther' has no download for REL1_10. Use --branch with one of: REL1_43, REL1_47, master.
      """
    When I try "MW_CLI_TEST_EXTDIST=1 mw extension install MwCliTestPlain"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: 'http://localhost/scenario/dist/extensions/MwCliTestHello.tar.gz' isn't a secure URL.
      """
    When I try "MW_CLI_TEST_EXTDIST=1 mw extension install MwCliTestMissing"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: Can't download 'https://extdist.wmflabs.org/dist/extensions/MwCliTestMissing.tar.gz' (HTTP status
      """
    When I try "MW_CLI_TEST_EXTDIST=1 mw extension install MwCliTestCorrupt"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: Can't extract 'https://extdist.wmflabs.org/dist/extensions/MwCliTestCorrupt.tar.gz':
      """
    When I try "MW_CLI_TEST_EXTDIST=1 mw extension install MwCliTestBroken"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: The download of extension 'MwCliTestBroken' has no valid MwCliTestBroken/extension.json.
      """
    When I try "MW_CLI_TEST_EXTDIST=1 mw extension install MwCliTestOther MwCliTestOld"
    Then the return code should be 1
    And STDERR should contain:
      """
      MwCliTestOld is not compatible with the current MediaWiki core
      """
    When I try "MW_CLI_TEST_EXTDIST=1 mw extension install MwCliTestBadReq"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: MwCliTestBadReq has invalid requirements:
      """
    When I try "MW_CLI_TEST_EXTDIST=1 mw extension install MwCliTestNeedy --activate"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: MwCliTestNeedy requires MwCliTestAbsent to be installed.
      """
    When I run "mw extension list --field=name"
    Then STDOUT should not contain:
      """
      MwCliTest
      """
    When I run "ls -A /var/www/html/extensions"
    Then STDOUT should not contain:
      """
      .mw-install-
      """

  Scenario: Install extensions, replace and activate one
    When I run "MW_CLI_TEST_EXTDIST=1 mw extension install MwCliTestHello MwCliTestOther MwCliTestHello"
    Then STDOUT should contain:
      """
      Downloading 'MwCliTestHello'
      """
    And STDOUT should contain:
      """
      Success: Installed extension 'MwCliTestHello'
      """
    And STDOUT should contain:
      """
      Success: Installed extension 'MwCliTestOther'
      """
    When I run "mw extension list --status=inactive --field=name"
    Then STDOUT should contain:
      """
      MwCliTestHello
      """
    When I try "MW_CLI_TEST_EXTDIST=1 mw extension install MwCliTestHello"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: '/var/www/html/extensions/MwCliTestHello' already exists. Use --force to replace it.
      """
    When I run "MW_CLI_TEST_EXTDIST=1 mw extension install MwCliTestHello --force --activate --branch=master"
    Then STDOUT should contain:
      """
      Success: Installed extension 'MwCliTestHello' (master).
      Success: Activated extension 'MwCliTestHello'.
      """
    And STDERR should contain:
      """
      Warning: Extension 'MwCliTestHello' may need database changes: run 'mw core update-db'.
      """
    When I run "mw extension list --status=active --field=name"
    Then STDOUT should contain:
      """
      MwCliTestHello
      """
    When I run "MW_CLI_TEST_EXTDIST=1 mw extension install MwCliTestHello --force --activate"
    Then STDERR should contain:
      """
      Warning: Extension 'MwCliTestHello' is already active.
      """
    When I run "MW_CLI_TEST_EXTDIST=1 mw extension install MwCliTestDependent --activate"
    And I try "MW_CLI_TEST_EXTDIST=1 mw extension install MwCliTestHello --force --branch=REL1_39"
    Then the return code should be 1
    And STDERR should contain:
      """
      MwCliTestDependent is not compatible with the current installed version of MwCliTestHello
      """
    When I run "mw extension list --status=active --format=csv"
    Then STDOUT should contain:
      """
      MwCliTestHello,active,1.0.0
      """
    When I run "MW_CLI_TEST_EXTDIST=1 mw extension install MwCliTestHello --force"
    Then STDERR should contain:
      """
      Warning: Extension 'MwCliTestHello' may need database changes: run 'mw core update-db'.
      """

  Scenario: Install and activate a skin
    When I run "MW_CLI_TEST_EXTDIST=1 mw skin install MwCliTestSkin --activate"
    Then STDOUT should contain:
      """
      Success: Activated skin 'MwCliTestSkin'.
      """
    When I run "mw skin list --status=active --field=name"
    Then STDOUT should contain:
      """
      MwCliTestSkinName
      """
    When I run "MW_CLI_TEST_EXTDIST=1 mw skin install MwCliTestSkin --force --activate"
    Then STDERR should contain:
      """
      Warning: Skin 'MwCliTestSkin' is already active.
      """
