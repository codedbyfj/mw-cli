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

Request flow for `mw [@alias] [global flags] <command> <subcommand> [args] [--assoc=args]`:

1. `bin/mw` registers a tiny autoloader for `MwCli\` and creates `Runner`, which splits global flags (`--path`, `--ssh`, `--user`, `--quiet`) from command options and loads config (`src/Config.php`): `mw.ini` (searched upward from cwd) is merged over `~/.mw/config.ini`. Alias sections are INI sections named `[@prod]`. Config is read before MediaWiki loads, which is why it's INI (`parse_ini_file`) rather than YAML.
2. Remote dispatch (`Runner::sshCommand()`): if `--ssh` is set, directly or through an alias, `bin/mw` runs `ssh -T -o RemoteCommand=none [-p port] -- [user@]host 'mw --path=<path> …'` with `passthru` and exits with the remote exit code. `RemoteCommand=none` keeps a `RemoteCommand` from the user's SSH config from blocking the command, so `mw` runs as the login user even where that config would switch users. When stdin and stdout are terminals it uses `-t -o LogLevel=ERROR` instead of `-T`: that hides ssh's "Connection to … closed.", other INFO-level warnings and pre-login banners, while errors such as a changed host key still show. The original argv is forwarded minus `--ssh` and the alias. An alias with `ssh` keeps its `path`/`user` for the remote side (`remote-path`/`remote-user`). Nothing below this step runs locally.
3. Bootstrap: `Runner::wikiPath()` finds the MediaWiki root (`--path`, otherwise walk up from cwd until `maintenance/run.php` exists) and rejects versions below 1.43. `src/bootstrap.php` then does what `maintenance/run.php` does, but runs `MwCli\MwMaintenance` through `MaintenanceRunner::initForClass()`. It must be required at file scope because `Setup.php` needs global scope. `MwMaintenance::execute()` calls back into `Runner::run()`, so commands get settings, services, extensions and the DB, and MediaWiki commits and runs deferred updates afterwards.
4. Dispatch: commands are classes in `src/Command/` extending `MwCli\Command`, found by file name (`SearchReplace.php` is `mw search-replace`; a trailing underscore stands in for a word PHP reserves, so `Namespace_.php` is `mw namespace`). Subcommands are public methods with the signature `(array $args, array $assocArgs)`; a class with `__invoke()` has no subcommands. A method name with several camelCase words is a subcommand of several words: `Page::categoryList()` is `mw page category list`. `Runner::resolve()` takes the longest run of positional args that names a method. Words that only start a subcommand name (`mw page category`) show help for that group. Help text is the method docblock (`## OPTIONS` with tokens like `<title>`, `[--format=<format>]` or `[--no-redirect]`, then `## EXAMPLES`), up to the first `@`-tag; the `@param string[] $args` / `@param array<string,string|bool> $assocArgs` lines after it are for PHPStan. `src/Synopsis.php` parses it: `mw help` prints it, and `Runner::validate()` rejects missing args and unknown options against it before MediaWiki loads. Commands that don't load MediaWiki set `NEEDS_WIKI = false`.
5. Output goes through `Formatter::items()` (lists) or `Formatter::item()` (one record): `--format=table|json|csv|yaml|ids|count`, `--fields=` and `--field=`. `Formatter::items()` takes an array or an iterator and streams piped output row by row, so list commands can pass a generator. Tables are tab-separated when stdout isn't a TTY, which is what tests see. Messages go through `Runner::line()`, `Runner::progress()` (per-item progress), `Runner::success()` and `Runner::warning()`; `--quiet` silences all but `line()`. MediaWiki's error messages come out in English through `Command::statusText()`, which formats them in an English `DerivativeContext`; the user and content language stay as configured. `Runner::error()` throws `ExitException`; the runner prints it to stderr and exits 1. Never call `exit` in a command: it would skip MediaWiki's commit. MediaWiki commits even when a command ends with `Runner::error()`, so check everything before the first write. Commands that pass arguments on unchanged (like `maint`) use `Runner::rawArgs()`. Every list command takes `--limit=<n>`, read with `Command::limit()`, which accepts only a positive integer. Apply it in the database query where there is one.

Constraints that follow from loading MediaWiki in the same process:

- No runtime Composer dependencies: our autoloader runs next to MediaWiki's `vendor/`. Any library we ship could conflict with the version MediaWiki or an extension already loaded. Use the PHP stdlib, or MediaWiki's own classes after bootstrap.
- Call MediaWiki only through `MediaWikiServices` (`getWikiPageFactory()`, `getPageUpdaterFactory()`, `getMovePageFactory()`, …). Avoid deprecated globals and static helpers, because they break between 1.43 and the next LTS.
- Writes go through `PageUpdater` with an explicit actor and edit summary, so they show up in page history and recent changes like normal edits.

Coverage must stay at 100%, so helpers are added together with their first caller.

`Command` holds small helpers that aren't tied to one topic, such as `namespace()`, `limit()`, `performer()` and `statusText()`. Larger logic that several commands share goes into a small final class in `src/` (outside `src/Command/`, so it isn't taken for a command), which the commands create with the services they need: `Groups` serves `user`, `group` and `right`. A closed set of option values that several commands share is a backed enum whose `fromOption()` checks the option and names the valid values, like `Format` for `--format`; an option of a single command keeps its values in a constant.

Write commands take the performer from `Command::performer()`: the global `--user` value as a name, or as an ID if no user has that name, otherwise `User::newSystemUser(User::MAINTENANCE_SCRIPT_USER, ['steal' => true])`. An SSH alias's `user` is forwarded to the remote side as `--user`. `Runner::success()` prints `Success: …` on stdout and `Runner::warning()` prints `Warning: …` on stderr; the global `--quiet` flag silences both. `Runner::confirm()` asks unless `--yes` is passed, fails when stdin has no answer, and on any answer but `y` ends the command with exit code 0 before anything changes.

MediaWiki-specific commands:

- `ask`: Semantic MediaWiki queries. It fails with a clear error if SMW isn't loaded; `Command::needsSmw()` checks that for every SMW command.
- `smw property list`: SMW's properties from `Store::getPropertiesSpecial()`, like Special:Properties. SMW 7.4 writes that list to its cache but never reads it back, because its settings don't resolve `$smwgCacheUsage['special.properties']`, so the list is always current.
- `smw rebuild`: runs SMW's `rebuildData.php` through `Command::maintenance()` (as `SemanticMediaWiki:rebuildData`), with the titles as `--page` or the query as `--query`, and asks before rebuilding every page. The script exits with 0 without doing anything while SMW's setup isn't valid, and rebuilds only part of the selection, or nothing, when a query has errors, so the command loads MediaWiki first and checks `SMW\Setup::isValid()`, the pages, and the query through `SmwQuery::fromConditions()`, which reads it as the script does. `SmwQuery` (`src/SmwQuery.php`) runs queries for `ask` and `smw` and fails with SMW's errors in English. The tests save pages with a copy of LocalSettings.php without SMW, so their annotations are only stored by the rebuild.
- `parse`: wikitext to HTML.
- `media import`: uploads local files, files from http(s) URLs (downloaded through MediaWiki's `HttpRequestFactory`, regardless of `$wgAllowCopyUploads`, which is about web uploads) and a file from stdin (`-`, which needs `--title`; over SSH, stdin comes from the local side) through `MwCli\FileUpload`, a small `UploadBase` subclass, so they get MediaWiki's upload checks, a file description page, the file history and the upload log. Every file is checked before the first upload: `verifyUpload()`, `checkWarnings()`, and names and content within the import. The `UploadVerifyUpload` hook only runs during the upload, as in MediaWiki; running it twice would let extensions such as AbuseFilter log every file twice, so a refusal there stops only that file. Right before each upload, the command checks again whether the wiki file appeared meanwhile, as `search-replace` does with edit conflicts. A file with the same content as its wiki file (`no-change`) is always skipped. Without `--desc`, the summary is the page text, as in MediaWiki's upload API. The checks run on a private temporary copy, because MediaWiki reads the file several times and the original could change in between. For stdin and URLs, which can't be read again, the upload uses that checked copy. For a local file, the upload gets a new copy, because `performUpload()` deletes its source; `FileUpload::useCopy()` takes it only if its SHA-1 matches the checked copy, so the checks and file properties stay valid without verifying the file twice. MediaWiki names an archived file version after the current second, so a new version uploaded in the same second as the old one fails; the tests wait a second. PHPStan's 1.47 run knows the global `UploadBase` and `File` aliases from `tests/phpstan/aliases-mw147.stub`. `tests/docker/setup.sh` lets a scenario refuse uploads with `MW_CLI_TEST_REFUSE_UPLOAD`, and, after each finished upload, change a local file with `MW_CLI_TEST_CHANGE_AFTER_UPLOAD=<path>` or upload a wiki file with `MW_CLI_TEST_UPLOAD_AFTER_UPLOAD=<name>=<path>`. `MW_CLI_TEST_MAX_UPLOAD=<bytes>` lowers `$wgMaxUploadSize`, and `MW_CLI_TEST_TMP_DIRECTORY=<path>` sets `$wgTmpDirectory`, e.g. to a missing directory. `reset-wiki` also removes uploaded files from `images/`. URL scenarios download from the test wiki's own web server (`http://localhost/images/…`); scripts it should run, such as redirects, go into `/var/www/html/scenario/`, which `reset-wiki` removes too.
- `db query|size|status|tables`: the wiki's database, through MediaWiki's maintenance connection to the primary. `query` runs SQL with `sourceStream()`, which ends a statement at a semicolon at the end of a line. Writes also return an empty result there, so the command tells reads from writes by the first word of the statement. `size` reads the table sizes with an SQL query per database type in `Db::SIZES` (`information_schema` on MySQL/MariaDB, `dbstat` on SQLite), so every type runs the same PHP and the SQLite run covers it. `status` reads type, name and prefix from the connection and the server from the load balancer, none of which connects (the connection's `getServer()` would), so it can still report them when the database is down; `MW_CLI_TEST_DB_DOWN` in `tests/docker/setup.sh` points the test wiki at a database that doesn't exist and leaves out Semantic MediaWiki, which would connect while MediaWiki loads.
- `cache flush`: makes caches out of date without deleting anything, because the database store also holds the main stash (edits in progress, chunked uploads) and often the sessions. It touches `MW_CONFIG_FILE`, which makes every parser and file cache entry out of date with `$wgInvalidateCacheOnLocalSettingsChange`, and calls `MessageCache::clear()`, whose check keys in the main cache make the message texts out of date. The web server's APCu is out of reach, so with an APCu main cache (`CACHE_ACCEL` or a store whose class is `APCUBagOStuff`) the message cache stays, with a warning. The test wiki's main cache is APCu; in `tests/docker/setup.sh`, `MW_CLI_TEST_MAIN_CACHE=<type>` sets another main cache (`1` for `CACHE_DB`, `-1` for `CACHE_ANYTHING`, `apcu`), and `MW_CLI_TEST_NO_CACHE_EPOCH` turns `$wgInvalidateCacheOnLocalSettingsChange` off. PHPStan knows `MW_CONFIG_FILE` from `tests/phpstan/constants.stub`.
- `job list|count|run`: the job queue, through `JobQueueGroup` and `JobRunner`. On SQLite, MediaWiki's installer keeps the queue in a database file of its own, so `mw maint sql` doesn't see it; the tests queue jobs with `mw maint eval`.
- `maint <script> [args]`: passthrough to `maintenance/run.php`, which covers rebuilds and imports.
- `core update-db`: runs `maintenance/update.php --quick` after asking. Like `maint`, it starts the script in a PHP process of its own through `Command::maintenance()`, so neither loads MediaWiki itself (`NEEDS_WIKI = false`).

Categories: `mw category list` lists the categories that have members, with counts from the `category` table. `mw page category list <title>` lists the categories of one page. `mw page list --category=<name>` lists a category's members; it gets their IDs from `Category::getMembers()`, which hides the `categorylinks` schema change after 1.43, and the page query then filters, sorts and limits them. Subcategories and files are pages in the Category and File namespaces, so `--namespace` picks them out.

Users: `mw user list|get|create|update|rename|delete|add-group|remove-group|set-group|list-rights`; `User::NAMES` gives the hyphenated ones their names. `delete` only removes accounts without edits, uploads or log entries other than their own creation, like `removeUnusedAccounts.php`, because MediaWiki can't delete accounts with history; with `--reassign=<user>` it merges any account into that user and deletes it through the UserMerge extension (`MergeUser`, as Special:UserMerge does), and fails if UserMerge isn't loaded. The test wiki always has UserMerge; `tests/docker/setup.sh` lets a scenario switch it, or its deletion, off with `MW_CLI_TEST_NO_USERMERGE` / `MW_CLI_TEST_NO_USERMERGE_DELETE`. Rights come only from groups, so there is no command to grant a single right. `create` goes through `AuthManager::autoCreateUser()` like `createAndPromote.php` and reads `--password` from stdin, so it never appears in argv. Group changes are written to the user rights log with the performer from `Command::performer()`. `rename` uses core's `RenameuserSQL` (`rename()` before 1.44, `renameUser()` after) and then moves the user pages itself, because 1.43 has no `RenameUserFactory`. PHPStan's 1.47 run knows the global `ManualLogEntry` alias from `tests/phpstan/aliases-mw147.stub`.

`mw search-replace <regex> <replacement>` is scoped with `--category=` or `--namespace=`, and searches the content namespaces without either. It reads and checks every page before the first save. A page edited in between is skipped with a warning (`PageUpdater::hasEditConflict()`). `--dry-run` prints a unified diff per page (MediaWiki's `Wikimedia\Diff\UnifiedDiffFormatter`) without saving.

## Tests

Tests come in two layers:

- `tests/unit/` (PHPUnit): logic that doesn't need MediaWiki, i.e. argv and global flag parsing, config/alias merging, building the SSH command line, and the formatter.
- `features/` (Behat): one `.feature` per command group, run against the dockerized test wiki. Steps read like `Given a wiki`, `When I run "mw page get Main_Page"`, `Then STDOUT should contain:`, `Then the return code should be 1`. The step definitions are in `features/bootstrap/FeatureContext.php`. Each scenario resets the wiki from a snapshot (`reset-wiki`), so scenarios are independent. SMW's install adds its own pages and revisions, so page, revision and change IDs differ between test wikis: `Then STDOUT should be like:` compares exactly but takes `{id}` for any ID, `{timestamp}` for any timestamp and `{seconds}` for any duration, and SQL checks select pages by title. Run new scenarios with `SMW=1` as well, since that job uploads the Behat coverage.
- Scenarios tagged `@smw` need Semantic MediaWiki. With it, the test wiki uses the legacy parser (`$wgUseParsoidParser = false`), because Semantic MediaWiki 7.4 stores no annotations from Parsoid, MediaWiki's default parser since 1.47. Scenarios tagged `@ssh` run `mw --ssh=root@localhost…` inside the container, which runs sshd and trusts its own key. Commands in steps run via `docker compose exec` in `/var/www/html` (override with `MW_CLI_EXEC`).

Behat notes:

- The test wiki sets `$wgDevelopmentWarnings`, so a deprecated MediaWiki call prints a PHP notice, and `When I run` and `When I try` fail on any `Deprecated:` or `Notice:` line in the output.
- Always run Behat with `--no-interaction` (`composer test` does). A step without a definition otherwise waits for an answer at a prompt and never finishes.
- Don't escape quotes inside a `When I run "…"` step; that breaks the step match. Write SQL to a file with `Given a file "/tmp/x.sql" with:` and run `mw maint sql /tmp/x.sql`.
- IDs differ between MediaWiki versions (from 1.44 on, user 1 is "MediaWiki default", not Admin), so don't depend on them.
- Test data must pass the spell check (typos). It splits words at digits, so a made-up password can fail on the part after a digit; check new test data with typos locally.
- Run new scenarios against MediaWiki 1.47 (`MW=1.47`) and with Semantic MediaWiki (`SMW=1`) as well as the default.
- To measure coverage, start the test wiki with `COVERAGE=1 SMW=1`, run Behat, run the unit tests with pcov (see Commands), then `php tests/coverage/clover.php`. Every line of `src/` must be covered by `build/unit-clover.xml` and `build/behat-clover.xml` together.

The container installs the wiki on first start (`tests/docker/setup.sh`) and snapshots the database; `reset-wiki` restores it before each scenario. With `COVERAGE=1`, `tests/coverage/prepend.php` is prepended to every PHP process in the container and writes raw pcov data to `build/coverage/`.

CI uses inpsyde/reusable-workflows where one exists. `quality-assurance-php.yml` runs lint, phpcs, PHPStan (against MediaWiki 1.43 and 1.47) and PHPUnit on PHP 8.1 to 8.4, with unit coverage going to Codecov. `functional-tests.yml` calls `behat.yml` for MediaWiki 1.43 and 1.47 on SQLite and MariaDB, 1.43 and 1.47 with SMW (the 1.43 job also uploads Behat coverage), and MediaWiki master in the daily cron only. `lint.yml` runs actionlint, gherkin-lint and typos. `docs.yml` builds the documentation site with `tools/docs.php` and publishes it to GitHub Pages on pushes to `main` that change `src/`, `docs/`, the script or the workflow; pull requests only build it. The site is the hand-written `docs/` (landing page, `_config.yml` with the Just the Docs theme as `remote_theme`, the footer, and the landing page's card styles in `_sass/custom/custom.scss`) plus the command reference, generated from the same help text `mw help` prints into `commands.md` and `commands/`. Until a Just the Docs release includes its pull request #1908, the theme comes from the `dark-mode` branch of a fork, because the site uses `color_scheme: auto` and the color scheme switch from that pull request. `.codecov.yml` requires 100% coverage, combining unit and Behat coverage. It carries a flag's coverage forward from the last upload, because the unit and Behat workflows each run only on changes to their own paths. `composer.lock` is committed and resolved for PHP 8.1 (`config.platform`).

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

- Use a strong model: Claude Opus 5.5 or stronger, or GPT-6 or stronger, or a comparable strong model. If your agent can start subagents with a stronger model, use it for the implementation and the reviews.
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
