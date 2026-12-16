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

  Scenario: Recreate validates state and runs cargoRecreateData
    Given a file "/tmp/cargo/extension.json" with:
      """
      {
        "name": "Cargo",
        "manifest_version": 2
      }
      """
    And a file "/tmp/cargo/maintenance/cargoRecreateData.php" with:
      """
      <?php

      use MediaWiki\Maintenance\Maintenance;

      require_once getenv('MW_INSTALL_PATH') . '/maintenance/Maintenance.php';

      class CargoRecreateData extends Maintenance
      {
          public function __construct()
          {
              parent::__construct();
              $this->addOption('table', 'Table name', false, true);
              $this->addOption('replacement', 'Use replacement table');
          }

          public function execute(): void
          {
              $this->output(
                  'cargoRecreateData:'
                  . ' table=' . $this->getOption('table', 'none')
                  . ' replacement=' . ($this->hasOption('replacement') ? '1' : '0') . "\n"
              );
          }
      }

      return CargoRecreateData::class;
      """
    And a file "/tmp/load-cargo.sh" with:
      """
      ln -sfn /tmp/cargo extensions/Cargo
      echo "wfLoadExtension( 'Cargo' );" >> LocalSettings.php
      """
    When I run "sh /tmp/load-cargo.sh"
    And I try "MW_CLI_TEST_READ_ONLY=Maintenance mw cargo recreate Books"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: The wiki is read-only: Maintenance.
      """
    When I try "mw cargo recreate ''"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: Table name cannot be empty.
      """
    When I run "mw cargo recreate Books"
    Then STDOUT should contain:
      """
      cargoRecreateData: table=Books replacement=0
      """
    And STDOUT should contain:
      """
      Success: Recreated Cargo table 'Books'.
      """
    When I run "mw cargo recreate Books --replacement"
    Then STDOUT should contain:
      """
      cargoRecreateData: table=Books replacement=1
      """
    And STDOUT should contain:
      """
      Success: Recreated Cargo table 'Books'.
      """
    When I run "rm -f extensions/Cargo"
