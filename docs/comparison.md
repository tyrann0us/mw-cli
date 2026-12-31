---
title: Comparison
nav_order: 3
---

# Comparison with other tools

Other command-line tools for MediaWiki talk to a wiki through its web API, deploy whole wikis, or come with MediaWiki as maintenance scripts. The table shows what each of them can do next to MW-CLI. The MW-CLI column links to the commands.

✓ means the tool has the feature, – that it hasn't. The maintenance scripts column names the scripts that cover a feature; `mw maint` runs them.

| Feature | MW-CLI | [Wikimedia CLI](https://gitlab.wikimedia.org/repos/releng/cli) | [mwcli](https://gitlab.wikimedia.org/toolforge-repos/mwcli) | [mediawiki-cli](https://github.com/MooncellWiki/mediawiki-cli) | [Pywikibot](https://www.mediawiki.org/wiki/Manual:Pywikibot/Scripts) | [Canasta](https://canasta.wiki/wiki/Help:CLI_overview) | [Meza](https://www.mediawiki.org/wiki/Meza/Commands) | [Maintenance scripts](https://www.mediawiki.org/wiki/Manual:Maintenance_scripts/List_of_scripts) |
|---|---|---|---|---|---|---|---|---|
| Runs on the wiki's host, MediaWiki loaded | ✓ | – | – | – | – | ✓ (container) | ✓ | ✓ |
| Remote wikis (SSH or web API) | ✓ ([SSH](commands.html#global-parameters)) | ✓ (API) | ✓ (API) | ✓ (API) | ✓ (API) | – | – | – |
| Several wikis, named profiles | ✓ ([aliases](index.html#aliases-and-remote-wikis)) | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | – |
| Raw Action API call | ✓ ([`api`](commands/api.html)) | ✓ | – | ✓ | ✓ | – | – | – |
| Read, create, update a page | ✓ ([`page get`](commands/page/get.html), [`page create`](commands/page/create.html), [`page update`](commands/page/update.html)) | ✓ | – | ✓ | ✓ | – | – | edit, getText |
| Page history, revisions, diff | ✓ ([`page history`](commands/page/history.html), [`page revision get`](commands/page/revision/get.html), [`page revision diff`](commands/page/revision/diff.html)) | ✓ | – | ✓ | – | – | – | – |
| Move, delete, undelete, protect | ✓ ([`page move`](commands/page/move.html), [`page delete`](commands/page/delete.html), [`page undelete`](commands/page/undelete.html), [`page protect`](commands/page/protect.html)) | ✓ (move, delete) | – | – | ✓ | – | – | moveBatch, deleteBatch, protect |
| List pages with filters | ✓ ([`page list`](commands/page/list.html)) | ✓ | – | – | ✓ | – | – | – |
| Full-text search | ✓ ([`page list`](commands/page/list.html)) | – | – | ✓ | ✓ | – | – | – |
| Links, transclusions, backlinks | ✓ ([`page links`](commands/page/links.html), [`page transclusions`](commands/page/transclusions.html), [`page backlinks`](commands/page/backlinks.html)) | – | – | ✓ (transclusions) | – | – | – | – |
| Purge, parse | ✓ ([`page purge`](commands/page/purge.html), [`parse`](commands/parse.html)) | – | – | ✓ | ✓ (touch) | – | – | purgeList |
| Search and replace across pages | ✓ ([`search-replace`](commands/search-replace.html)) | – | – | ✓ (one page) | ✓ | – | – | – |
| Export or import pages as wikitext files | ✓ ([`export`](commands/export.html), [`import`](commands/import.html)) | ✓ (bulk JSONL) | ✓ | – | ✓ | – | – | importTextFiles |
| XML dump export and import | ✓ ([`export`](commands/export.html), [`import`](commands/import.html)) | – | – | – | – | – | – | dumpBackup, importDump |
| Add, remove, move categories on pages | ✓ ([`page category add`](commands/page/category/add.html), [`page category remove`](commands/page/category/remove.html), [`category move`](commands/category/move.html)) | – | – | – | ✓ | – | – | – |
| Fix double and broken redirects | ✓ ([`redirect list`](commands/redirect/list.html), [`redirect fix`](commands/redirect/fix.html)) | – | – | – | ✓ | – | – | fixDoubleRedirects |
| Spam cleanup (links, a user's pages) | ✓ ([`spam cleanup`](commands/spam/cleanup.html)) | – | – | – | ✓ | – | – | cleanupSpam, nukePage |
| Upload files | ✓ ([`media import`](commands/media/import.html)) | ✓ | ✓ | – | ✓ | – | – | importImages |
| List, download, delete files, file usage | ✓ ([`media list`](commands/media/list.html), [`media get`](commands/media/get.html), [`page delete`](commands/page/delete.html), [`media usage`](commands/media/usage.html)) | ✓ | – | – | ✓ | – | – | – |
| Regenerate thumbnails and file metadata | ✓ ([`media regenerate`](commands/media/regenerate.html)) | – | – | – | – | – | – | refreshImageMetadata |
| Users: create, update, groups, rename, delete | ✓ ([`user`](commands/user.html)) | – | – | – | – | – | – | createAndPromote, changePassword |
| Log out a user everywhere | ✓ ([`user session destroy`](commands/user/session/destroy.html)) | – | – | – | – | – | – | invalidateUserSessions |
| Bot passwords | ✓ ([`user bot-password`](commands/user/bot-password.html)) | – | – | – | – | – | – | createBotPassword |
| Blocks, logs, recent changes | ✓ ([`block`](commands/block.html), [`log`](commands/log.html), [`recent-changes`](commands/recent-changes.html)) | – | – | ✓ (recent changes) | – | – | – | blockUsers |
| Install MediaWiki | ✓ ([`core download`](commands/core/download.html), [`core install`](commands/core/install.html)) | ✓ (dev environment) | – | – | – | ✓ | ✓ | install |
| Update MediaWiki, update the database | ✓ ([`core update`](commands/core/update.html), [`core update-db`](commands/core/update-db.html)) | – | – | – | – | ✓ | ✓ | update |
| Install extensions and skins | ✓ ([`extension install`](commands/extension/install.html), [`skin install`](commands/skin/install.html)) | ✓ (dev code only) | ✓ | – | – | ✓ | ✓ | – |
| Turn extensions on and off after install | ✓ ([`extension activate`](commands/extension/activate.html), [`extension deactivate`](commands/extension/deactivate.html)) | – | – | – | – | ✓ | ✓ | – |
| Extensions with newer versions, update them | ✓ ([`extension list`](commands/extension/list.html), [`extension update`](commands/extension/update.html)) | – | ✓ | – | – | ✓ | – | – |
| Read and change configuration | ✓ ([`config`](commands/config.html)) | – | – | – | – | ✓ | ✓ | – |
| Database: query, size, status | ✓ ([`db query`](commands/db/query.html), [`db size`](commands/db/size.html), [`db status`](commands/db/status.html)) | ✓ (dev) | – | – | – | – | – | sql |
| Database dump and restore | ✓ ([`db export`](commands/db/export.html), [`db import`](commands/db/import.html)) | ✓ (dev) | – | – | – | ✓ | – | – |
| Backups, scheduled tasks | – | – | – | – | – | ✓ | – | – |
| Caches, job queue, site stats, read-only, checks | ✓ ([`cache`](commands/cache.html), [`job`](commands/job.html), [`site`](commands/site.html)) | – | – | – | – | – | ✓ (jobs) | runJobs, showJobs |
| Sitemap | ✓ ([`sitemap generate`](commands/sitemap/generate.html)) | – | – | – | – | ✓ | – | generateSitemap |
| Interface messages, interwiki, namespaces | ✓ ([`message`](commands/message.html), [`interwiki`](commands/interwiki.html), [`namespace`](commands/namespace.html)) | – | – | – | ✓ (interwiki) | – | – | – |
| Semantic MediaWiki, CirrusSearch, Translate, AbuseFilter | ✓ ([`smw`](commands/smw.html), [`cirrussearch`](commands/cirrussearch.html), [`translate`](commands/translate.html), [`abusefilter`](commands/abusefilter.html)) | – | – | – | – | – | – | per extension |
| Cargo: recreate tables | ✓ ([`cargo recreate`](commands/cargo/recreate.html)) | – | – | – | – | – | – | per extension |
| Cargo: list tables and fields, query | ✓ ([`cargo tables`](commands/cargo/tables.html), [`cargo fields`](commands/cargo/fields.html), [`cargo query`](commands/cargo/query.html)) | – | – | ✓ | – | – | – | – |
| Shell completion | ✓ ([`cli completions`](commands/cli/completions.html)) | ✓ | – | – | – | – | – | – |
| Self-update | ✓ ([`cli update`](commands/cli/update.html)) | ✓ | – | – | – | ✓ | – | – |
| Wikimedia services (Gerrit, GitLab, Toolforge, analytics, event streams) | – | ✓ | – | – | – | – | – | – |
