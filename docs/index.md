---
title: Home
nav_order: 1
permalink: /
---

# MW-CLI
{: .fs-9 }

The command line for [MediaWiki](https://www.mediawiki.org/). No browser required.
{: .fs-6 .fw-300 }

[Install MW-CLI](#installation){: .btn .btn-primary .fs-5 .mb-4 .mb-md-0 .mr-2 }
[Browse commands](commands.html){: .btn .fs-5 .mb-4 .mb-md-0 }

## Scriptable by design

Pages, users, uploads, text replacements and the job queue work from the shell, so they fit into scripts, cron jobs and deploy steps. MW-CLI loads MediaWiki in the same process and uses its PHP services, not the web API. It can also run a command on another host over SSH.

<div class="mw-cards">
  <a class="mw-card" href="commands/page.html"><code>mw page</code>
    <span>Read, edit, move and delete pages</span></a>
  <a class="mw-card" href="commands/user.html"><code>mw user</code>
    <span>Create users and manage their groups</span></a>
  <a class="mw-card" href="commands/media.html"><code>mw media</code>
    <span>Import files</span></a>
  <a class="mw-card" href="commands/search-replace.html"><code>mw search-replace</code>
    <span>Replace text across many pages</span></a>
  <a class="mw-card" href="commands/recent-changes.html"><code>mw recent-changes</code>
    <span>List recent changes</span></a>
  <a class="mw-card" href="commands/site.html"><code>mw site</code>
    <span>Info, statistics and read-only mode</span></a>
  <a class="mw-card" href="commands/job.html"><code>mw job</code>
    <span>List and run jobs</span></a>
  <a class="mw-card" href="commands/maint.html"><code>mw maint</code>
    <span>Run maintenance scripts</span></a>
</div>

## Examples

Run `mw` inside the MediaWiki directory, or pass the path with `--path`:

```console
$ mw site info
$ mw --path=/var/www/w page list --namespace=Help --format=json
$ echo "Hello [[world]]" | mw page create Sandbox --summary="Test edit"
$ mw user add-group Alice sysop --reason="New admin"
$ mw site read-only activate --reason="Upgrading"
$ mw @prod search-replace '[[Old page]]' '[[New page]]' --dry-run
```

`mw help` lists all commands, and `mw help <command>` shows the options and examples of one. The [command reference](commands.html) has the same text for every command.

### Wiki farms

MW-CLI doesn't support wiki farms, where several wikis share one code base. A command works on the wiki that `LocalSettings.php` picks on the command line when no wiki is named, usually the farm's default. `mw site info` shows which one that is. `--wiki` fails with an error, but `mw maint` passes it to MediaWiki's own scripts after `--`:

```console
$ mw maint showJobs -- --wiki=wiki2
```

## Aliases and remote wikis

MW-CLI reads `~/.mw/config.ini` and the nearest `mw.ini` in the current directory or above. A section whose name starts with `@` is an alias:

```ini
[@prod]
ssh = deploy@wiki.example.org:2222
path = /var/www/w
user = Admin
```

With `ssh`, MW-CLI runs the command on that host through the `mw` installed there.

The remote `mw` must be on the `PATH` of a non-interactive shell, which can differ from the one you get after logging in. Test it with:

```console
$ ssh -p 2222 deploy@wiki.example.org mw cli version
```

If the shell doesn't find `mw`, link it into a directory that is on that `PATH`, often `/usr/local/bin`.

Outside a section, `keep` sets how many release tarballs `~/.mw/cache/` keeps and how many backups stay in `~/.mw/backups/` for each wiki: of `mw core update`, and of each extension and skin that `mw extension update` or `mw skin update` updated. The default is 3; `0` keeps everything:

```ini
keep = 5
```

## Installation

- PHP 8.1 or later on the host that runs MediaWiki.
- MediaWiki 1.43 or later.
- Composer on the host, only for `mw cli package`, and git for packages from git repositories.
- gpgv on the host, only for checking the signature of the release in `mw core download`, `mw core verify-checksums` and `mw core update`.
- mysqldump and mysql on the host, only for `mw db export`, `mw db import` and the database backup of `mw core update` on MySQL or MariaDB.
- The AbuseFilter extension, only for `mw abusefilter`.
- The Cargo extension, only for `mw cargo`.
- The CirrusSearch extension, only for `mw cirrussearch index`.
- The OATHAuth extension, only for `mw user 2fa`.
- Semantic MediaWiki 7 or later, only for `mw smw`.
- The Translate extension, only for `mw translate`.
- The UserMerge extension, only for `mw user delete --reassign`.

### Install the Phar

On the host that runs MediaWiki, make sure `~/bin` is on your `PATH`.

Download `mw.phar` and `mw.phar.sig` from the [latest release](https://github.com/tyrann0us/mw-cli/releases/latest) and the public key [`keys/release.pem`](https://github.com/tyrann0us/mw-cli/blob/main/keys/release.pem) into an empty directory. Run these commands there to check the signature and install MW-CLI.

```sh
openssl dgst -sha384 -verify release.pem -signature mw.phar.sig mw.phar && install -Dm755 mw.phar ~/bin/mw
mw cli version
```

Run `mw cli update` to install the latest stable release. MW-CLI asks for confirmation and checks the release's signature against the public key in the installed Phar before replacing it. Only the private key that stays with the project can make a valid signature, so a broken or replaced download fails the check. MW-CLI also runs the new version once and keeps the installed one if that fails, for example because the release needs a newer PHP. Use `--yes` to skip the prompt.

To limit the update, choose one of these options.

- `--patch` keeps the current major and minor versions.
- `--minor` selects a newer minor version within the current major version.
- `--major` selects a newer major version.

### Install from Git

Clone the repository on the host that runs MediaWiki and put `bin/mw` on your `PATH`.

```sh
git clone https://github.com/tyrann0us/mw-cli.git ~/mw-cli
ln -s ~/mw-cli/bin/mw ~/bin/mw
mw cli version
```

To update, run `git pull` in the clone.

### Tab completion

`bin/mw-completion.bash` completes commands, subcommands and options in bash and zsh. For a Git install, load it from the clone in `~/.bashrc`:

```sh
source ~/mw-cli/bin/mw-completion.bash
```

With the Phar, download [`bin/mw-completion.bash`](https://github.com/tyrann0us/mw-cli/blob/main/bin/mw-completion.bash) into `~/.mw/` and load it from there. In zsh, load it in `~/.zshrc` after `autoload -U compinit && compinit`.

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

`mw cli package install vendor/name` installs a package from Packagist into `~/.mw/packages/`, or into the directory that `MW_CLI_PACKAGES_DIR` names. When Packagist doesn't have the name, MW-CLI looks for the repository on GitHub and then on GitLab. The argument can also be a git URL, a .zip file or its URL, or a local directory, whose path must start with `/`, `./` or `../`. Composer plugins that a package depends on don't run. `mw cli package list` and `mw cli package get` show the installed packages and whether updates are available. `mw cli package update` installs the updates, and `mw cli package uninstall vendor/name` removes a package. Scripts can use `mw cli package path` and `mw cli package is-installed`.

Package command classes load before MediaWiki, so they can use MediaWiki only inside their methods. A command whose class implements a MediaWiki interface is skipped with a warning. So is a command whose name is taken, by a built-in command for example. `--skip-packages` leaves all packages out, for example when one of them breaks `mw help`.

A MediaWiki extension adds commands with the `MwCliCommands` hook in its `extension.json`:

```json
"Hooks": {
  "MwCliCommands": "MediaWiki\\Extension\\MyExt\\MyCommand::onMwCliCommands"
}
```

The handler gets `array &$commands` and adds its commands, for example `$commands['my-cmd'] = self::class;`. MW-CLI knows these commands only after MediaWiki has loaded, so `mw help` doesn't list them. `mw help my-cmd` shows the help of one.

### Stable API

From version 1.0 on, MW-CLI follows [semantic versioning](https://semver.org/) for what packages and extensions build on:

- `extra.mw-cli.commands` in `composer.json` and the `MwCliCommands` hook.
- How a subclass of `MwCli\Command` works: its public methods are the subcommands, or `__invoke()` is the command itself. They get `(array $args, array $assocArgs)`, and their docblocks are the help text and the input validation.
- In `MwCli\Command`: the constants `NEEDS_WIKI`, `GROUPS` and `NAMES`, the methods `services()`, `performer()`, `limit()`, `namespace()` and `statusText()`, and `$this->cli->flag()` for the global flags `path` and `user`.
- In `MwCli\Runner`: `line()`, `progress()`, `success()`, `warning()`, `error()` and `confirm()`.
- In `MwCli\Formatter`: `items()` and `item()`, including the names of their parameters, such as `ids:` for the field that `--format=ids` prints.

Everything else can change in any release, including the built-in command classes and all code marked `@internal`.

MW-CLI may add methods to `Command` in a minor release. If your class has a method of the same name, PHP can stop with a fatal error. Put helpers into a class of their own, or give their names a prefix. Commands can't have options named like a global flag or `--wiki`, which is reserved.

## Open source

MW-CLI is released under the [MIT License](https://github.com/tyrann0us/mw-cli/blob/main/LICENSE). Planned commands are tracked in the roadmap, and contributions are welcome, especially for issues labelled `help wanted` or `good first issue`.

[See the roadmap](https://github.com/users/tyrann0us/projects/1){: .btn .mr-2 }
[Contribute on GitHub](https://github.com/tyrann0us/mw-cli){: .btn }
