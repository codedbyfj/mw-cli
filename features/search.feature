Feature: Manage the CirrusSearch index

  Background:
    Given a wiki

  Scenario: Index fails when CirrusSearch is not loaded
    When I try "mw search index"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: mw search index needs the CirrusSearch extension.
      """

  Scenario: Index validates options, confirms full reindex and runs ForceSearchIndex
    # A stand-in for CirrusSearch, whose script only prints the options it gets: the real one needs
    # an Elasticsearch or OpenSearch server, which the test wiki doesn't have.
    Given a file "/tmp/cirrus/extension.json" with:
      """
      {
        "name": "CirrusSearch",
        "manifest_version": 2
      }
      """
    And a file "/tmp/cirrus/maintenance/ForceSearchIndex.php" with:
      """
      <?php

      use MediaWiki\Maintenance\Maintenance;

      require_once getenv('MW_INSTALL_PATH') . '/maintenance/Maintenance.php';

      class ForceSearchIndex extends Maintenance
      {
          public function __construct()
          {
              parent::__construct();
              $this->addOption('fromId', 'Start ID', false, true);
              $this->addOption('toId', 'End ID', false, true);
              $this->addOption('queue', 'Queue jobs');
          }

          public function execute(): void
          {
              $this->output(
                  'ForceSearchIndex:'
                  . ' fromId=' . $this->getOption('fromId', 'none')
                  . ' toId=' . $this->getOption('toId', 'none')
                  . ' queue=' . ($this->hasOption('queue') ? '1' : '0') . "\n"
              );
          }
      }

      return ForceSearchIndex::class;
      """
    And a file "/tmp/load-cirrus.sh" with:
      """
      ln -sfn /tmp/cirrus extensions/CirrusSearch
      echo "wfLoadExtension( 'CirrusSearch' );" >> LocalSettings.php
      """
    When I run "sh /tmp/load-cirrus.sh"
    And I try "mw search index --from-id=0"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: --from-id must be a positive number.
      """
    When I try "mw search index --from-id=10 --to-id=5"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: --from-id cannot be greater than --to-id.
      """
    When I run "echo n | mw search index"
    Then STDOUT should not contain:
      """
      ForceSearchIndex:
      """
    When I run "echo n | mw search index --from-id=2"
    Then STDERR should contain:
      """
      Reindex every page from ID 2 on? [y/n]
      """
    And STDOUT should not contain:
      """
      ForceSearchIndex:
      """
    When I run "echo n | mw search index --to-id=5"
    Then STDERR should contain:
      """
      Reindex every page up to ID 5? [y/n]
      """
    When I try "MW_CLI_TEST_READ_ONLY=Maintenance mw search index --queue --yes"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: The wiki is read-only: Maintenance.
      """
    When I run "mw search index --yes"
    Then STDOUT should contain:
      """
      ForceSearchIndex: fromId=none toId=none queue=0
      """
    And STDOUT should contain:
      """
      Success: Reindexed the pages.
      """
    When I run "mw search index --from-id=2 --to-id=10 --queue"
    Then STDOUT should contain:
      """
      ForceSearchIndex: fromId=2 toId=10 queue=1
      """
    And STDOUT should contain:
      """
      Success: Queued jobs that reindex the pages.
      """
    When I run "rm -f extensions/CirrusSearch"
