Feature: Command packages and extension commands

  Scenario: Install, list, run and uninstall a command package
    Given a file "/tmp/hello-pkg/composer.json" with:
      """
      {
        "name": "acme/mw-cli-hello",
        "autoload": {
          "psr-4": {
            "Acme\\MwCli\\": "src/"
          }
        },
        "extra": {
          "mw-cli": {
            "commands": {
              "hello": "Acme\\MwCli\\Hello"
            }
          }
        }
      }
      """
    And a file "/tmp/hello-pkg/src/Hello.php" with:
      """
      <?php

      declare(strict_types=1);

      namespace Acme\MwCli;

      use MwCli\Command;
      use MwCli\Runner;

      class Hello extends Command
      {
          public const NEEDS_WIKI = false;

          /**
           * Prints a greeting.
           *
           * @param string[] $args
           * @param array<string,string|bool> $assocArgs
           */
          public function __invoke(array $args, array $assocArgs): void
          {
              Runner::line('Hello from package!');
          }
      }
      """
    When I run "rm -rf /tmp/pkg-home && HOME=/tmp/pkg-home mw package install /tmp/hello-pkg"
    Then STDOUT should contain:
      """
      Success: Installed package 'acme/mw-cli-hello' (commands: hello).
      """
    When I run "HOME=/tmp/pkg-home mw package list --fields=name,commands"
    Then STDOUT should be:
      """
      name	commands
      acme/mw-cli-hello	hello
      """
    When I run "HOME=/tmp/pkg-home mw package list --limit=1 --format=count"
    Then STDOUT should be:
      """
      1
      """
    When I run "HOME=/tmp/pkg-home mw hello"
    Then STDOUT should be:
      """
      Hello from package!
      """
    When I run "HOME=/tmp/pkg-home mw package uninstall acme/mw-cli-hello"
    Then STDOUT should be:
      """
      Success: Uninstalled package 'acme/mw-cli-hello'.
      """
    When I run "HOME=/tmp/pkg-home mw package list --format=count"
    Then STDOUT should be:
      """
      0
      """
    When I try "HOME=/tmp/pkg-home mw hello"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: 'hello' is not a registered mw command.
      """
    When I try "HOME=/tmp/pkg-home mw package uninstall acme/mw-cli-hello"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: Package 'acme/mw-cli-hello' is not installed.
      """
    When I try "HOME=/tmp/pkg-home mw package install invalid-pkg-name"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error:
      """
    Given a file "/tmp/empty-cmd-pkg/composer.json" with:
      """
      {
        "name": "acme/mw-cli-empty"
      }
      """
    When I run "HOME=/tmp/pkg-home mw package install /tmp/empty-cmd-pkg"
    Then STDOUT should contain:
      """
      Success: Installed package 'acme/mw-cli-empty'.
      """
    Given a file "/tmp/broken-pkg/composer.json" with:
      """
      {
        "name": "acme/mw-cli-broken",
        "require": {
          "acme/does-not-exist": "^99.0"
        }
      }
      """
    When I try "HOME=/tmp/pkg-home mw package install /tmp/broken-pkg"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: composer exited with code
      """
    When I run "HOME=/tmp/pkg-home mw package install /tmp/hello-pkg"
    Then STDOUT should contain:
      """
      Success: Installed package 'acme/mw-cli-hello' (commands: hello).
      """
    Given a file "/tmp/hello-pkg-v2/composer.json" with:
      """
      {
        "name": "acme/mw-cli-hello",
        "autoload": {
          "psr-4": {
            "Acme\\MwCli\\": "src/"
          }
        },
        "extra": {
          "mw-cli": {
            "commands": {
              "hello": "Acme\\MwCli\\Hello"
            }
          }
        }
      }
      """
    And a file "/tmp/hello-pkg-v2/src/Hello.php" with:
      """
      <?php

      declare(strict_types=1);

      namespace Acme\MwCli;

      use MwCli\Command;
      use MwCli\Runner;

      class Hello extends Command
      {
          public const NEEDS_WIKI = false;

          /**
           * Prints a v2 greeting.
           *
           * @param string[] $args
           * @param array<string,string|bool> $assocArgs
           */
          public function __invoke(array $args, array $assocArgs): void
          {
              Runner::line('Hello v2!');
          }
      }
      """
    When I run "HOME=/tmp/pkg-home mw package install /tmp/hello-pkg-v2"
    And I run "HOME=/tmp/pkg-home mw hello"
    Then STDOUT should be:
      """
      Hello v2!
      """

  Scenario: MediaWiki extensions can register commands
    Given a file "/tmp/test-ext/extension.json" with:
      """
      {
        "name": "TestCmd",
        "AutoloadNamespaces": {
          "TestCmd\\": "includes/"
        },
        "Hooks": {
          "MwCliCommands": "TestCmd\\PingCommand::onMwCliCommands"
        },
        "manifest_version": 2
      }
      """
    And a file "/tmp/test-ext/includes/PingCommand.php" with:
      """
      <?php

      declare(strict_types=1);

      namespace TestCmd;

      use MwCli\Command;
      use MwCli\Runner;

      class PingCommand extends Command
      {
          /**
           * @param array<string,class-string<Command>> $commands
           */
          public static function onMwCliCommands(array &$commands): void
          {
              $commands['ext-ping'] = self::class;
          }

          /**
           * Prints pong.
           *
           * @param string[] $args
           * @param array<string,string|bool> $assocArgs
           */
          public function __invoke(array $args, array $assocArgs): void
          {
              Runner::line('pong');
          }
      }
      """
    And a file "/tmp/load-ext.sh" with:
      """
      echo "wfLoadExtension( 'TestCmd', '/tmp/test-ext/extension.json' );" >> LocalSettings.php
      """
    When I run "sh /tmp/load-ext.sh"
    And I run "mw ext-ping"
    Then STDOUT should be:
      """
      pong
      """
    When I run "mw help ext-ping"
    Then STDOUT should contain:
      """
      Prints pong.
      """
    When I try "mw still-unknown"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: 'still-unknown' is not a registered mw command.
      """
