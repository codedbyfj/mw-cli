# MW-CLI

[![PHP QA](https://github.com/tyrann0us/mw-cli/actions/workflows/quality-assurance-php.yml/badge.svg)](https://github.com/tyrann0us/mw-cli/actions/workflows/quality-assurance-php.yml)
[![Functional Tests](https://github.com/tyrann0us/mw-cli/actions/workflows/functional-tests.yml/badge.svg)](https://github.com/tyrann0us/mw-cli/actions/workflows/functional-tests.yml)
[![Lint](https://github.com/tyrann0us/mw-cli/actions/workflows/lint.yml/badge.svg)](https://github.com/tyrann0us/mw-cli/actions/workflows/lint.yml)
[![codecov](https://codecov.io/gh/tyrann0us/mw-cli/graph/badge.svg)](https://codecov.io/gh/tyrann0us/mw-cli)

MW-CLI is the command line for [MediaWiki](https://www.mediawiki.org/). No browser required.

MW-CLI loads MediaWiki in the same process, so commands use MediaWiki's own PHP services, not the web API. It can also run a command on another host over SSH.

The [command reference](https://tyrann0us.github.io/mw-cli/commands.html) lists every command with its options and examples.

## Requirements

* PHP 8.1 or later on the host that runs MediaWiki.
* MediaWiki 1.43 or later.
* Composer on the host, only for `mw package`, and git for packages from git repositories.
* The AbuseFilter extension, only for `mw abusefilter`.
* The Cargo extension, only for `mw cargo`.
* The CirrusSearch extension, only for `mw search index`.
* The OATHAuth extension, only for `mw user 2fa`.
* Semantic MediaWiki 7 or later, only for `mw ask` and `mw smw`.
* The UserMerge extension, only for `mw user delete --reassign`.

## Installation

### Install the Phar

On the host that runs MediaWiki, make sure `~/bin` is on your `PATH`.

Download `mw.phar` and `mw.phar.sha256` from the [latest release](https://github.com/tyrann0us/mw-cli/releases/latest) into an empty directory. Run these commands there to check the download and install MW-CLI.

```sh
sha256sum -c mw.phar.sha256 && install -Dm755 mw.phar ~/bin/mw
mw cli version
```

Run `mw cli update` to install the latest stable release. MW-CLI asks for confirmation and checks the SHA-256 checksum before replacing the Phar. Use `--yes` to skip the prompt.

To limit the update, choose one of these options.

* `--patch` keeps the current major and minor versions.
* `--minor` selects a newer minor version within the current major version.
* `--major` selects a newer major version.

### Install from Git

Clone the repository on the host that runs MediaWiki and put `bin/mw` on your `PATH`.

```sh
git clone https://github.com/tyrann0us/mw-cli.git ~/mw-cli
ln -s ~/mw-cli/bin/mw ~/bin/mw
mw cli version
```

To update, run `git pull` in the clone.

## Usage

Run `mw` inside the MediaWiki directory, or pass the path with `--path`:

```console
$ cd /var/www/w
$ mw site info
$ mw --path=/var/www/w page get Main_Page
```

Some examples:

```console
$ mw page list --namespace=Help --format=json
$ echo "Hello [[world]]" | mw page create Sandbox --summary="Test edit"
$ mw page move Old_Title New_Title --reason="Rename"
$ mw category list --prefix=Fruit
$ mw search-replace '/colou?r/i' 'color' --namespace=0 --dry-run
$ mw recent-changes --limit=10
$ mw user add-group Alice sysop --reason="New admin"
$ mw media import logo.png --title=Wiki_logo.png --overwrite
$ cat banner.png | mw @prod media import - --title=Banner.png
$ mw job run --limit=100
$ mw maint rebuildrecentchanges
```

`mw help` lists all commands, and `mw help <command>` shows the options and examples of one. Lists take `--format=table|json|csv|yaml|ids|count`, `--fields=` and `--field=`, and most take `--limit=`.

Edits are saved as the user given with `--user`, or as MediaWiki's "Maintenance script" user, so they show up in page history and recent changes like any other edit. `--quiet` hides success messages and warnings.

## Aliases and remote wikis

MW-CLI reads `~/.mw/config.ini` and the nearest `mw.ini` in the current directory or above. A section whose name starts with `@` is an alias:

```ini
[@local]
path = /var/www/w

[@prod]
ssh = deploy@wiki.example.org:2222
path = /var/www/w
user = Admin
```

```console
$ mw @local page list --limit=5
$ mw @prod site info
```

With `ssh`, MW-CLI runs the command on that host through the `mw` installed there. `--ssh=[<user>@]<host>[:<port>][<path>]` does the same without an alias.

## Extending MW-CLI

A Composer package adds commands with `extra.mw-cli.commands` in its `composer.json`, which maps each command name to a subclass of `MwCli\Command`:

```json
{
  "name": "vendor/mw-cli-hello",
  "autoload": { "psr-4": { "Vendor\\MwCli\\": "src/" } },
  "extra": {
    "mw-cli": {
      "commands": { "hello": "Vendor\\MwCli\\Hello" }
    }
  }
}
```

`mw package install vendor/name` installs a package from Packagist into `~/.mw/packages/`, or into the directory that `MW_CLI_PACKAGES_DIR` names. When Packagist doesn't have the name, MW-CLI looks for the repository on GitHub and then on GitLab. The argument can also be a git URL, a .zip file or its URL, or a local directory, whose path must start with `/`, `./` or `../`. Composer plugins that a package depends on don't run. `mw package list` and `mw package get` show the installed packages and whether updates are available. `mw package update` installs the updates, and `mw package uninstall vendor/name` removes a package. Scripts can use `mw package path` and `mw package is-installed`.

Package command classes load before MediaWiki, so they can use MediaWiki only inside their methods. A command whose class implements a MediaWiki interface is skipped with a warning. So is a command whose name is taken, by a built-in command for example. `--skip-packages` leaves all packages out, for example when one of them breaks `mw help`.

A MediaWiki extension adds commands with the `MwCliCommands` hook in its `extension.json`:

```json
"Hooks": {
  "MwCliCommands": "MediaWiki\\Extension\\MyExt\\MyCommand::onMwCliCommands"
}
```

The handler gets `array &$commands` and adds its commands, for example `$commands['my-cmd'] = self::class;`. MW-CLI knows these commands only after MediaWiki has loaded, so `mw help` doesn't list them. `mw help my-cmd` shows the help of one.

## Roadmap

Planned commands and features are tracked in the [MW-CLI roadmap](https://github.com/users/tyrann0us/projects/1) project.

## Contributing

Bug reports and pull requests are welcome. The tests run against a MediaWiki in Docker:

```sh
composer install
docker compose up -d --build --wait
composer test   # PHPUnit and Behat
composer lint   # php -l and phpcs
composer phpstan
```

Commands are PHP classes in `src/Command/`. Their docblocks are both the help text and the input validation.

## Copyright and license

Copyright (c) 2026 Philipp Bammes and contributors. Released under the [MIT License](LICENSE).
