# AGENTS.md

Instructions for coding agents working in this repository.

## What this is

MW-CLI is a command-line tool for MediaWiki; its command is `mw`. It runs on the host where MediaWiki is installed and loads MediaWiki in-process, so commands use MediaWiki's PHP services, not the web API. It can also run a command on a remote host over SSH (`--ssh=` or an `@alias`). In that case it calls the `mw` installed on the remote host.

Targets MediaWiki 1.43+ (LTS) and PHP 8.1+ (MediaWiki 1.43's minimum).

## Commands

```sh
composer install                      # dev deps only (PHPUnit, Behat); runtime has none
composer test                         # unit + functional
vendor/bin/phpunit                    # unit tests
vendor/bin/phpunit --filter ConfigTest::testUnknownAliasFails   # single unit test
composer lint                         # php -l + phpcs (syde/phpcs, phpcs.xml.dist); warnings fail too
composer phpcs:fix                    # phpcbf. phpcs skips bin/mw (no .php extension): only lint checks it, via stdin; fix it by hand
composer phpstan                      # level 8 on src/ and bin/mw, once against MediaWiki 1.43 and once against 1.47

docker compose up -d --build --wait  # test wiki: MediaWiki 1.43 + SQLite + sshd
# Variants (docker compose down first): MW=1.47, MW=1.47 MW_BRANCH=master, SMW=1,
# DB=mariadb COMPOSE_PROFILES=mariadb, COVERAGE=1 (then php tests/coverage/clover.php)

# Unit coverage with the container's pcov (the host may have no coverage driver):
docker compose exec -T -w /mw-cli wiki php -d pcov.enabled=1 -d pcov.directory=/mw-cli/src \
  -d auto_prepend_file= vendor/bin/phpunit --coverage-clover build/unit-clover.xml
vendor/bin/behat                      # functional tests against the test wiki
vendor/bin/behat features/cli.feature:12    # single scenario by line
vendor/bin/behat --tags='~@smw'       # skip scenarios that need Semantic MediaWiki

bin/mw --path=/var/www/w cli info     # run from a checkout
php tools/docs.php                    # documentation site (docs/ + command reference) in build/docs
```

## Architecture

Request flow for `mw [@alias] [global flags] <command> <subcommand> [args] [--assoc=args]`. The files named here explain the details in their comments.

1. `bin/mw` loads `MwCli\` with an autoloader of its own and creates `Runner` (`src/Runner.php`), which splits the global flags (`--path`, `--ssh`, `--user`, `--quiet`) from the command's options and reads the config files and aliases (`src/Config.php`).
2. With `--ssh`, given directly or through an alias, `Runner::sshCommand()` builds an ssh command line that runs the remote host's `mw`, and `bin/mw` runs it. Nothing else runs locally.
3. `Runner::wikiPath()` finds the wiki. `src/bootstrap.php` loads MediaWiki as `maintenance/run.php` does, with `MwCli\MwMaintenance` as the script, whose `execute()` calls back into `Runner::run()`. MediaWiki commits and runs deferred updates after the command.
4. `Runner::resolve()` maps the command words to a class in `src/Command/` and one of its public methods (see the `Command` class docblock). The method's docblock is its help text: `src/Synopsis.php` reads it, and `Runner::validate()` checks the arguments against it before MediaWiki loads. Commands with `NEEDS_WIKI = false` don't load MediaWiki.
5. Output goes through `Formatter::items()` (lists) and `Formatter::item()` (one record), and messages through `Runner`'s `line()`, `progress()`, `success()`, `warning()`, `error()` and `confirm()`. Never call `exit` in a command; end it with `Runner::error()`.

Constraints that follow from loading MediaWiki in the same process:

- No runtime Composer dependencies: our autoloader runs next to MediaWiki's `vendor/`. Any library we ship could conflict with the version MediaWiki or an extension already loaded. Use the PHP stdlib, or MediaWiki's own classes after bootstrap.
- Call MediaWiki only through `MediaWikiServices` (`getWikiPageFactory()`, `getPageUpdaterFactory()`, `getMovePageFactory()`, …). Avoid deprecated globals and static helpers, because they break between 1.43 and the next LTS.
- Writes go through `PageUpdater` with an explicit actor and edit summary, so they show up in page history and recent changes like normal edits.

Coverage must stay at 100%, so helpers are added together with their first caller.

`Command` holds small helpers that aren't tied to one topic, such as `namespace()`, `limit()`, `performer()` and `statusText()`. Larger logic that several commands share goes into a small final class in `src/` (outside `src/Command/`, so it isn't taken for a command), which the commands create with the services they need: `Groups` serves `user`, `group` and `right`. A closed set of option values that several commands share is a backed enum whose `fromOption()` checks the option and names the valid values, like `Format` for `--format`; an option of a single command keeps its values in a constant.

Write commands take their actor from `Command::performer()`. List commands read `--limit` with `Command::limit()` and apply it in the database query where there is one. Commands that pass their arguments on unchanged use `Runner::rawArgs()`.

Each command explains its non-obvious rules, and the reasons for them, in comments next to the code: in its class, in its method bodies and private helpers, and in the shared classes in `src/` it uses (such as `SmwQuery`, `FileUpload` and `Groups`). Read them before changing a command, and keep them current. Every Semantic MediaWiki command calls `Command::needsSmw()` first. Commands that run a maintenance script (`maint`, `core update-db`, `smw rebuild`) start it in a PHP process of its own through `Command::maintenance()`.

## Tests

Tests come in two layers:

- `tests/unit/` (PHPUnit): logic that doesn't need MediaWiki, i.e. argv and global flag parsing, config/alias merging, building the SSH command line, and the formatter.
- `features/` (Behat): one `.feature` per command group, run against the dockerized test wiki (`tests/docker/`), which `reset-wiki` restores before each scenario. Steps read like `Given a wiki`, `When I run "mw page get Main_Page"`, `Then STDOUT should contain:`, `Then the return code should be 1`; `features/bootstrap/FeatureContext.php` defines them. Scenarios tagged `@smw` need Semantic MediaWiki; those tagged `@ssh` run `mw --ssh=root@localhost…` inside the container.

Behat notes:

- The test wiki sets `$wgDevelopmentWarnings`, so a deprecated MediaWiki call prints a PHP notice, and `When I run` and `When I try` fail on any `Deprecated:` or `Notice:` line in the output.
- Always run Behat with `--no-interaction` (`composer test` does). A step without a definition otherwise waits for an answer at a prompt and never finishes.
- Don't escape quotes inside a `When I run "…"` step; that breaks the step match. Write SQL to a file with `Given a file "/tmp/x.sql" with:` and run `mw maint sql /tmp/x.sql`.
- IDs differ between MediaWiki versions (from 1.44 on, user 1 is "MediaWiki default", not Admin) and with SMW, whose install adds pages and revisions, so don't depend on them. `Then STDOUT should be like:` takes `{id}` for any ID, `{timestamp}` for any timestamp and `{seconds}` for any duration; SQL checks select pages by title.
- Test data must pass the spell check (typos). It splits words at digits, so a made-up password can fail on the part after a digit; check new test data with typos locally.
- Run new scenarios against MediaWiki 1.47 (`MW=1.47`) and with Semantic MediaWiki (`SMW=1`) as well as the default. The SMW job uploads the Behat coverage.
- A scenario changes the test wiki through `MW_CLI_TEST_*` environment variables, which `tests/docker/setup.sh` reads in `LocalSettings.php` (e.g. refuse uploads, another main cache, a database that is down). Each one is explained there.
- Scenarios that download from a URL use the test wiki's own web server (`http://localhost/images/…`). Scripts it should run, such as redirects, go into `/var/www/html/scenario/`; `reset-wiki` removes them and uploaded files.
- To measure coverage, start the test wiki with `COVERAGE=1 SMW=1`, run Behat, run the unit tests with pcov (see Commands), then `php tests/coverage/clover.php`. Every line of `src/` must be covered by `build/unit-clover.xml` and `build/behat-clover.xml` together.

CI is in `.github/workflows/` and uses inpsyde/reusable-workflows where one exists; the workflow files, `.codecov.yml`, `tools/docs.php` and `docs/_config.yml` explain their choices in comments. `composer.lock` is committed and resolved for PHP 8.1 (`config.platform`).

## Roadmap

Planned and finished work is tracked in the GitHub project https://github.com/users/tyrann0us/projects/1: one issue per planned command or feature, and the merged pull requests. Its Area field groups items by topic. Contributions are welcome for open issues, especially those labelled `help wanted` or `good first issue`. A PR that implements one closes its issue with `Closes #<number>`. Set the issue's Start date when work begins and its Target date when the PR is merged. Add a PR to the project only if it has no issue. Don't build anything else unless asked.

## Output conventions

Commands look and behave alike, so a new command follows the existing ones:

- Help comes from the method docblock in the existing layout (`## OPTIONS`, `## EXAMPLES`). Subcommands are sorted by name.
- Success messages name the object and say what happened: `Created page 'X' (revision N).`, `Deleted user 'X'.`, `Added user 'X' to group 'sysop'.` Warnings and errors are full sentences that end with a period, and quote names in single quotes.
- Lists go through `Formatter::items()` with `--format`, `--fields`, `--field` and `--limit`; one record goes through `Formatter::item()`.
- MediaWiki's own error messages go through `Command::statusText()`, so they come out in English.
- Check everything before the first write. MediaWiki commits even when a command ends with `Runner::error()`, so a command that stops halfway must not leave anything half done.
- Optional writes ask for confirmation with `Runner::confirm()` unless `--yes` is given. Secrets such as passwords are read from stdin, never from argv.

## Workflow

- Use a strong model: Claude Opus 5.5, GPT-6.2 Sol or Gemini 4 Neon, a stronger model from the same provider, or a comparable model from another one. Faster models such as Claude Sonnet or Gemini 4 Hydrogen miss the edge cases the reviews below look for. Name the model in the PR description. If your agent can start subagents with a stronger model, use it for the implementation and the reviews.
- Keep the project generic. Don't name a specific wiki, organization, host, domain, server path or account anywhere: code, tests, fixtures, docs, commit messages, PR descriptions or comments. That also holds after testing against a real site. Use placeholders such as `wiki.example.org` or `/var/www/w` instead.
- Commit messages follow Conventional Commits (`feat(page): add move subcommand`). Keep the body empty. The explanation goes in the PR description.
- The tool is called MW-CLI; `mw` is only its command.
- If WP-CLI has an equivalent command, match its synopsis and output as closely as MediaWiki allows: subcommand and option names, default fields, formats, and the wording of messages. Name WP-CLI only here: code, tests, help text, docs, commits and PR descriptions describe MW-CLI's behaviour on its own terms.
- Work on a feature branch, one pull request per feature.
- PR descriptions follow the template at https://github.com/tyrann0us/.github/blob/main/.github/PULL_REQUEST_TEMPLATE.md. Keep them short: what changes, what was left out and why. Run them through the humanizer skill (see below).
- Before opening a PR, review the diff and fix what the reviews find:
  - Unneeded complexity: the ponytail review skill. It isn't installed by default; install it from https://github.com/dietrichgebert/ponytail as its README describes for your agent (in Claude Code it then runs as `/ponytail:ponytail-review`).
  - Correctness and security: Claude Code has `/code-review` and `/security-review` built in. Other agents use the review skills or commands they have; if they have none, they do the same reviews for correctness bugs and for security vulnerabilities in the diff.
  - Run the reviews in rounds: fix the valid findings, then review again, until a round brings nothing new worth fixing. A finding that repeats a decision already made, or that undoes an earlier fix, is not new.
  - List findings you didn't fix, with the reason, in the PR description.
- While the branch is unpushed, fold review fixes into the commit they belong to (`git commit --amend` or a fixup). After pushing, add new commits instead of rewriting history.
- Run prose (README, `--help` text, PR descriptions, issues) through the humanizer skill. It isn't installed by default; install it from https://github.com/blader/humanizer as its README describes for your agent (in Claude Code it then runs as `/humanizer:humanizer`).
- Before pushing, run `composer lint`, `composer phpstan`, the unit tests and the whole Behat suite, and measure coverage (see Tests). CI fails below 100%.
