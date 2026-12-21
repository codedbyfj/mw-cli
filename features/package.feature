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
    Given a file "/tmp/hello-pkg-v3/composer.json" with:
      """
      {
        "name": "acme/mw-cli-hello",
        "require": {
          "acme/does-not-exist": "^99.0"
        }
      }
      """
    When I try "HOME=/tmp/pkg-home mw package install /tmp/hello-pkg-v3"
    Then the return code should be 1
    When I run "HOME=/tmp/pkg-home mw hello"
    Then STDOUT should be:
      """
      Hello v2!
      """
    When I run "rm -rf /tmp/hello-pkg-gone && mv /tmp/hello-pkg-v2 /tmp/hello-pkg-gone"
    And I try "HOME=/tmp/pkg-home mw package install /tmp/hello-pkg-v3"
    Then the return code should be 1
    And STDERR should contain:
      """
      Warning: Couldn't restore the installed packages.
      """

  Scenario: Package commands show up in the help, unless they are skipped
    Given a file "/tmp/clash-pkg/composer.json" with:
      """
      {
        "name": "acme/mw-cli-clash",
        "autoload": {
          "psr-4": {
            "Acme\\Clash\\": "src/"
          }
        },
        "extra": {
          "mw-cli": {
            "commands": {
              "greet": "Acme\\Clash\\Greet",
              "hooked": "Acme\\Clash\\Hooked",
              "page": "Acme\\Clash\\Greet"
            }
          }
        }
      }
      """
    And a file "/tmp/clash-pkg/src/Greet.php" with:
      """
      <?php

      declare(strict_types=1);

      namespace Acme\Clash;

      use MwCli\Command;
      use MwCli\Runner;

      /**
       * Greets the user.
       */
      class Greet extends Command
      {
          public const NEEDS_WIKI = false;

          /**
           * @param string[] $args
           * @param array<string,string|bool> $assocArgs
           */
          public function __invoke(array $args, array $assocArgs): void
          {
              Runner::line('Hi!');
          }
      }
      """
    And a file "/tmp/clash-pkg/src/Hooked.php" with:
      """
      <?php

      declare(strict_types=1);

      namespace Acme\Clash;

      use MediaWiki\Hook\BeforePageDisplayHook;
      use MwCli\Command;

      class Hooked extends Command implements BeforePageDisplayHook
      {
          public function onBeforePageDisplay($out, $skin): void
          {
          }
      }
      """
    When I run "rm -rf /tmp/clash-home && HOME=/tmp/clash-home mw package install /tmp/clash-pkg"
    And I run "HOME=/tmp/clash-home mw help"
    Then STDOUT should contain:
      """
      Greets the user.
      """
    And STDERR should contain:
      """
      Warning: Package command 'hooked' is skipped: Interface "MediaWiki\Hook\BeforePageDisplayHook" not found.
      Warning: Package command 'page' (Acme\Clash\Greet) is ignored: the name is taken.
      """
    When I run "HOME=/tmp/clash-home mw help --skip-packages"
    Then STDOUT should not contain:
      """
      Greets the user.
      """
    When I try "HOME=/tmp/clash-home mw greet --skip-packages"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: 'greet' is not a registered mw command.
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

  Scenario: Show, find and update command packages
    Given a file "/tmp/info-pkg/composer.json" with:
      """
      {
        "name": "Acme/MW-CLI-Info",
        "version": "1.2.0",
        "description": "Says hello.",
        "authors": [
          {
            "name": "Jane Doe"
          },
          {
            "name": "John Roe"
          }
        ]
      }
      """
    When I run "rm -rf /tmp/info-home && HOME=/tmp/info-home mw package install /tmp/info-pkg"
    And I run "HOME=/tmp/info-home mw package list"
    Then STDOUT should contain:
      """
      name	authors	version	update	update_version
      Acme/MW-CLI-Info	Jane Doe, John Roe	1.2.0	none
      """
    When I run "HOME=/tmp/info-home mw package get acme/mw-cli-info --skip-update-check --field=description"
    Then STDOUT should be:
      """
      Says hello.
      """
    When I run "HOME=/tmp/info-home mw package get Acme/MW-CLI-Info --field=update"
    Then STDOUT should be:
      """
      none
      """
    When I try "HOME=/tmp/info-home mw package get acme/missing"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: Package 'acme/missing' is not installed.
      """
    When I run "HOME=/tmp/info-home mw package is-installed acme/mw-cli-info"
    Then the return code should be 0
    When I try "HOME=/tmp/info-home mw package is-installed acme/missing"
    Then the return code should be 1
    When I run "HOME=/tmp/info-home mw package path"
    Then STDOUT should be:
      """
      /tmp/info-home/.mw/packages
      """
    When I run "HOME=/tmp/info-home mw package path acme/mw-cli-info"
    Then STDOUT should be:
      """
      /tmp/info-home/.mw/packages/vendor/Acme/MW-CLI-Info
      """
    When I run "HOME=/tmp/info-home mw package update acme/mw-cli-info"
    Then STDOUT should contain:
      """
      Success: Updated package 'acme/mw-cli-info'.
      """
    When I run "HOME=/tmp/info-home mw package update"
    Then STDOUT should contain:
      """
      Success: Updated all packages.
      """
    When I try "HOME=/tmp/info-home mw package update acme/missing"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: Package 'acme/missing' is not installed.
      """
    When I run "MW_CLI_PACKAGES_DIR=/tmp/env-packages/ mw package path"
    Then STDOUT should be:
      """
      /tmp/env-packages
      """
    When I run "cd /tmp && MW_CLI_PACKAGES_DIR=env-packages mw package path"
    Then STDOUT should be:
      """
      /tmp/env-packages
      """
    When I try "MW_CLI_PACKAGES_DIR=/tmp/env-packages mw package update"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: No packages are installed.
      """
    Given a file "/tmp/failing-bin/composer" with:
      """
      #!/bin/sh
      exit 1
      """
    When I run "chmod +x /tmp/failing-bin/composer"
    And I run "PATH=/tmp/failing-bin:$PATH HOME=/tmp/info-home mw package list --fields=name,update"
    Then STDERR should contain:
      """
      Warning: Couldn't check for updates.
      """
    When I try "PATH=/tmp/failing-bin:$PATH HOME=/tmp/info-home mw package install acme/mw-cli-other"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: composer exited with code 1.
      """

  Scenario: Install command packages from git repositories
    Given a file "/tmp/git-src/composer.json" with:
      """
      {
        "name": "acme/mw-cli-git",
        "autoload": {
          "psr-4": {
            "Acme\\Git\\": "src/"
          }
        },
        "extra": {
          "mw-cli": {
            "commands": {
              "git-version": "Acme\\Git\\Version"
            }
          }
        }
      }
      """
    And a file "/tmp/git-src/src/Version.php" with:
      """
      <?php

      declare(strict_types=1);

      namespace Acme\Git;

      use MwCli\Command;
      use MwCli\Runner;

      class Version extends Command
      {
          public const NEEDS_WIKI = false;

          /**
           * Prints the version.
           *
           * @param string[] $args
           * @param array<string,string|bool> $assocArgs
           */
          public function __invoke(array $args, array $assocArgs): void
          {
              Runner::line(trim((string) file_get_contents(__DIR__ . '/../VERSION')));
          }
      }
      """
    And a file "/tmp/git-src/VERSION" with:
      """
      one
      """
    And a file "/tmp/git-commit.sh" with:
      """
      cd "$1" && git init -q -b main && git add -A && git -c user.name=Test -c user.email=test@example.org commit -q -m update
      """
    And a file "/tmp/git-mirrors.sh" with:
      """
      export GIT_CONFIG_COUNT=2
      export GIT_CONFIG_KEY_0=url.file:///tmp/git-mirror/github/.insteadOf
      export GIT_CONFIG_VALUE_0=https://github.com/
      export GIT_CONFIG_KEY_1=url.file:///tmp/git-mirror/gitlab/.insteadOf
      export GIT_CONFIG_VALUE_1=https://gitlab.com/
      """
    When I run "rm -rf /tmp/git-home /tmp/git-mirror /tmp/git-src/.git /tmp/git-nameless/.git && sh /tmp/git-commit.sh /tmp/git-src && HOME=/tmp/git-home mw package install file:///tmp/git-src"
    Then STDOUT should contain:
      """
      Success: Installed package 'acme/mw-cli-git' (commands: git-version).
      """
    When I run "HOME=/tmp/git-home mw git-version"
    Then STDOUT should be:
      """
      one
      """
    Given a file "/tmp/git-src/VERSION" with:
      """
      two
      """
    When I run "sh /tmp/git-commit.sh /tmp/git-src"
    And I run "HOME=/tmp/git-home mw package list --fields=name,update"
    Then STDOUT should be:
      """
      name	update
      acme/mw-cli-git	available
      """
    When I run "HOME=/tmp/git-home mw package get acme/mw-cli-git --field=update"
    Then STDOUT should be:
      """
      available
      """
    When I run "HOME=/tmp/git-home mw package update"
    And I run "HOME=/tmp/git-home mw git-version"
    Then STDOUT should be:
      """
      two
      """
    When I run "HOME=/tmp/git-home mw package install acme/mw-cli-git"
    Then STDOUT should contain:
      """
      Success: Installed package 'acme/mw-cli-git' (commands: git-version).
      """
    Given a file "/tmp/escape-pkg/composer.json" with:
      """
      {
        "name": "acme/../../escape"
      }
      """
    When I try "HOME=/tmp/git-home mw package install /tmp/escape-pkg"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: No valid package name in '/tmp/escape-pkg/composer.json'.
      """
    When I try "HOME=/tmp/git-home mw package install acme/mw-cli-git:^2.0"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: Package 'acme/mw-cli-git' comes from 'file:///tmp/git-src'. Uninstall it to install another version.
      """
    When I try "HOME=/tmp/git-home mw package install file:///tmp/no-such-repo"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: Can't clone 'file:///tmp/no-such-repo'.
      """
    Given a file "/tmp/git-nameless/composer.json" with:
      """
      {}
      """
    When I run "sh /tmp/git-commit.sh /tmp/git-nameless"
    And I try "HOME=/tmp/git-home mw package install file:///tmp/git-nameless"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: No valid package name in 'file:///tmp/git-nameless'.
      """
    When I run "HOME=/tmp/git-home mw package uninstall acme/mw-cli-git"
    And I run "mkdir -p /tmp/git-mirror/github /tmp/git-mirror/gitlab/acme && git clone -q --bare /tmp/git-src /tmp/git-mirror/gitlab/acme/mw-cli-git.git"
    And I run ". /tmp/git-mirrors.sh && HOME=/tmp/git-home mw package install acme/mw-cli-git"
    Then STDOUT should contain:
      """
      Success: Installed package 'acme/mw-cli-git' (commands: git-version).
      """
    And STDERR should contain:
      """
      Warning: Package 'acme/mw-cli-git' isn't in any Composer repository. Installing it from 'https://gitlab.com/acme/mw-cli-git.git'.
      """
    When I try ". /tmp/git-mirrors.sh && HOME=/tmp/git-home mw package install acme/mw-cli-nowhere"
    Then the return code should be 1

  Scenario: Install command packages from .zip files
    Given a file "/tmp/zip-src/mw-cli-zip-main/composer.json" with:
      """
      {
        "name": "acme/mw-cli-zip",
        "autoload": {
          "psr-4": {
            "Acme\\Zip\\": "src/"
          }
        },
        "extra": {
          "mw-cli": {
            "commands": {
              "zipped": "Acme\\Zip\\Zipped"
            }
          }
        }
      }
      """
    And a file "/tmp/zip-src/mw-cli-zip-main/src/Zipped.php" with:
      """
      <?php

      declare(strict_types=1);

      namespace Acme\Zip;

      use MwCli\Command;
      use MwCli\Runner;

      class Zipped extends Command
      {
          public const NEEDS_WIKI = false;

          /**
           * Prints where it comes from.
           *
           * @param string[] $args
           * @param array<string,string|bool> $assocArgs
           */
          public function __invoke(array $args, array $assocArgs): void
          {
              Runner::line('From a zip file.');
          }
      }
      """
    And a file "/tmp/zip-nameless/composer.json" with:
      """
      {}
      """
    And a file "/tmp/mkzip.php" with:
      """
      <?php

      // Zips the directory named first into the file named second.
      (new PharData($argv[2], 0, null, Phar::ZIP))->buildFromDirectory($argv[1]);
      """
    And a file "/tmp/broken.zip" with:
      """
      This isn't a zip file.
      """
    And a file "/tmp/zip-bad/composer.json" with:
      """
      {
        "name": "acme/mw-cli-bad",
        "require": {
          "acme/no-such-dependency": "1.0"
        }
      }
      """
    And a file "/tmp/zip-update/composer.json" with:
      """
      {
        "name": "acme/mw-cli-zip",
        "require": {
          "acme/no-such-dependency": "1.0"
        }
      }
      """
    And a file "/tmp/zip-packages.json" with:
      """
      {
        "repositories": {
          "packagist.org": false
        }
      }
      """
    When I run "rm -rf /tmp/zip-home /tmp/mw-cli-zip.zip /tmp/nameless.zip /tmp/bad.zip /tmp/zip-update.zip && mkdir -p /tmp/zip-home/.mw/packages && cp /tmp/zip-packages.json /tmp/zip-home/.mw/packages/composer.json && php /tmp/mkzip.php /tmp/zip-src /tmp/mw-cli-zip.zip && HOME=/tmp/zip-home mw package install /tmp/mw-cli-zip.zip"
    Then STDOUT should contain:
      """
      Success: Installed package 'acme/mw-cli-zip' (commands: zipped).
      """
    When I run "HOME=/tmp/zip-home mw zipped"
    Then STDOUT should be:
      """
      From a zip file.
      """
    When I run "HOME=/tmp/zip-home mw package install file:///tmp/mw-cli-zip.zip"
    Then STDOUT should contain:
      """
      Success: Installed package 'acme/mw-cli-zip' (commands: zipped).
      """
    When I try "HOME=/tmp/zip-home mw package install file:///tmp/missing.zip"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: Can't download 'file:///tmp/missing.zip'.
      """
    When I try "HOME=/tmp/zip-home mw package install ftp://localhost/mw-cli-zip.zip"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: 'ftp://localhost/mw-cli-zip.zip' isn't a secure URL. Use https:// instead.
      """
    When I try "HOME=/tmp/zip-home mw package install /tmp/broken.zip"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: Can't extract '/tmp/broken.zip':
      """
    When I run "php /tmp/mkzip.php /tmp/zip-nameless /tmp/nameless.zip"
    And I try "HOME=/tmp/zip-home mw package install /tmp/nameless.zip"
    Then the return code should be 1
    And STDERR should contain:
      """
      Error: No valid package name in '/tmp/nameless.zip'.
      """
    When I run "php /tmp/mkzip.php /tmp/zip-bad /tmp/bad.zip"
    And I try "HOME=/tmp/zip-home mw package install /tmp/bad.zip"
    Then the return code should be 1
    When I try "ls /tmp/zip-home/.mw/packages/local/acme | grep -q mw-cli-bad"
    Then the return code should be 1
    When I run "grep -q packagist.org /tmp/zip-home/.mw/packages/composer.json"
    When I try "HOME=/tmp/zip-home mw package install .."
    Then the return code should be 1
    When I run "test -f /tmp/zip-home/.mw/packages/composer.json"
    When I run "php /tmp/mkzip.php /tmp/zip-update /tmp/zip-update.zip"
    And I try "HOME=/tmp/zip-home mw package install /tmp/zip-update.zip"
    Then the return code should be 1
    When I run "HOME=/tmp/zip-home mw zipped"
    Then STDOUT should be:
      """
      From a zip file.
      """
    When I run "ls /tmp/zip-home/.mw/packages/local/acme | grep -c mw-cli-zip"
    Then STDOUT should be:
      """
      1
      """
    When I run "HOME=/tmp/zip-home mw package uninstall acme/mw-cli-zip"
    And I try "ls /tmp/zip-home/.mw/packages/local/acme | grep -q mw-cli-zip"
    Then the return code should be 1
