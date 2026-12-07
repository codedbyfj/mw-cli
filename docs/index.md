---
title: Home
nav_order: 1
permalink: /
---

# MW-CLI

MW-CLI is a command-line tool for [MediaWiki](https://www.mediawiki.org/). Its command, `mw`, manages a wiki from the shell: pages, files, users, groups, categories, extensions, its configuration and its job queue, as well as text replacements across many pages and MediaWiki's maintenance scripts.

MW-CLI loads MediaWiki in the same process, so commands use MediaWiki's own PHP services, not the web API. It can also run a command on another host over SSH.

[Command reference](commands.html){: .btn .btn-primary }
[MW-CLI on GitHub](https://github.com/tyrann0us/mw-cli){: .btn }

## Requirements

- PHP 8.1 or later on the host that runs MediaWiki.
- MediaWiki 1.43 or later.
- Semantic MediaWiki 7 or later, only for `mw ask`.

## Installation

MW-CLI has no runtime dependencies. Clone the repository on the host that runs MediaWiki and put `bin/mw` on your `PATH`:

```sh
git clone https://github.com/tyrann0us/mw-cli.git ~/mw-cli
ln -s ~/mw-cli/bin/mw ~/bin/mw
mw cli version
```

To update, run `git pull` in the clone.

## Examples

Run `mw` inside the MediaWiki directory, or pass the path with `--path`:

```console
$ mw site info
$ mw --path=/var/www/w page list --namespace=Help --format=json
$ echo "Hello [[world]]" | mw page create Sandbox --summary="Test edit"
$ mw user add-group Alice sysop --reason="New admin"
$ mw site read-only activate --reason="Upgrading"
$ mw @prod search-replace '/colou?r/i' 'color' --dry-run
```

`mw help` lists all commands, and `mw help <command>` shows the options and examples of one. The [command reference](commands.html) has the same text for every command.

## Aliases and remote wikis

MW-CLI reads `~/.mw/config.ini` and the nearest `mw.ini` in the current directory or above. A section whose name starts with `@` is an alias:

```ini
[@prod]
ssh = deploy@wiki.example.org:2222
path = /var/www/w
user = Admin
```

With `ssh`, MW-CLI runs the command on that host through the `mw` installed there.
