<?php

declare(strict_types=1);

namespace MwCli\Command;

use ImportStreamSource;
use MediaWiki\Content\Content;
use MediaWiki\Content\ValidationParams;
use MediaWiki\Permissions\Authority;
use MediaWiki\Permissions\UltimateAuthority;
use MediaWiki\Title\Title;
use MwCli\Command;
use MwCli\PageFormat;
use MwCli\Runner;
use StatusValue;
use Throwable;

/**
 * Imports pages from a MediaWiki XML dump, or from wikitext files.
 */
class Import extends Command
{
    /**
     * Imports pages from a MediaWiki XML dump, or from wikitext files.
     *
     * Reads from `<file>`, or from stdin when `-` is passed.
     *
     * Without --user, an XML import imports pages whatever the user's rights, interface pages
     * such as MediaWiki:Common.js included. With --user, pages the user can't edit are skipped;
     * the import right isn't checked. If the import fails partway, the revisions before the error
     * stay imported. Revisions that already exist are skipped. Imported pages don't show up in
     * recent changes, and the page counts aren't updated; `mw maint rebuildrecentchanges` and
     * `mw maint initSiteStats --update` do that.
     *
     * With --format=wikitext, each file holds the text of one page and is named after its
     * title, as `mw export --format=wikitext` names it. The text is saved as an edit by the
     * --user user with --summary, and the page is created if it doesn't exist. As with
     * `mw page update`, the user's rights aren't checked. Files whose text the page already has
     * are skipped. All files are read and checked before the first edit. If a hook such as a
     * spam filter refuses an edit, the import stops there and the earlier edits stay.
     *
     * ## OPTIONS
     *
     * <file>...
     * : XML dump file to import, or `-` to read from stdin. With --format=wikitext, the .wiki
     * files to import.
     *
     * [--format=<format>]
     * : xml or wikitext. Default: xml.
     *
     * [--summary=<summary>]
     * : Edit summary for wikitext imports. Without it, MediaWiki writes one only for blanked or
     * replaced pages.
     *
     * [--minor]
     * : Mark the edits of wikitext imports as minor, except those that create a page.
     *
     * [--username-prefix=<prefix>]
     * : Prefix for imported usernames. Default: imported.
     *
     * [--local-users]
     * : Match imported usernames to local accounts instead of prefixing them.
     *
     * [--rootpage=<title>]
     * : Import pages as subpages of this page.
     *
     * ## EXAMPLES
     *
     *     mw import dump.xml
     *     mw import - < dump.xml
     *     mw import dump.xml --rootpage=Archive --username-prefix=old
     *     mw import --format=wikitext pages/*.wiki --summary='Sync from git'
     *
     * @param string[] $args
     * @param array<string,string|bool> $assocArgs
     */
    public function __invoke(array $args, array $assocArgs): void
    {
        $xmlOnly = ['username-prefix', 'local-users', 'rootpage'];
        $format = PageFormat::fromOption($assocArgs, $xmlOnly, ['summary', 'minor']);
        if ($format === PageFormat::Wikitext) {
            $this->importWikitext($args, $assocArgs);
            return;
        }
        count($args) === 1 || Runner::error('An XML import takes one file.');
        $this->importXml($args[0], $assocArgs);
    }

    /**
     * @param array<string,string|bool> $assocArgs
     */
    private function importXml(string $file, array $assocArgs): void
    {
        $this->checkInput($file);
        $path = $file === '-' ? 'php://stdin' : $file;
        $source = ImportStreamSource::newFromFile($path);
        if (!$source->isOK()) {
            Runner::error($this->statusText($source));
        }
        $importer = $this->services()->getWikiImporterFactory()
            ->getWikiImporter($source->value, $this->authority());
        $prefix = (string) ($assocArgs['username-prefix'] ?? 'imported');
        $importer->setUsernamePrefix($prefix, !empty($assocArgs['local-users']));
        if (isset($assocArgs['rootpage'])) {
            $status = $importer->setTargetRootPage((string) $assocArgs['rootpage']);
            if (!$status->isOK()) {
                Runner::error($this->statusText($status));
            }
        }
        // Pages skipped for missing rights or a bad title only come out as notices.
        $importer->setNoticeCallback(
            /** @param list<float|int|string|\Wikimedia\Message\MessageParam
             *     |\Wikimedia\Message\MessageSpecifier> $params */
            function (string $message, array $params): void {
                Runner::warning($this->statusText(StatusValue::newFatal($message, ...$params)));
            }
        );
        // Both callbacks wrap the importer's own, which do the actual work: writing a revision,
        // and the updates after a page (statistics, links). A revision that already exists isn't
        // written, so a page counts only if at least one of its revisions was (4th argument).
        $pages = 0;
        $revisions = 0;
        $importRevision = null;
        $importRevision = $importer->setRevisionCallback(
            static function (mixed ...$revision) use (&$importRevision, &$revisions): bool {
                $imported = is_callable($importRevision) && $importRevision(...$revision);
                $revisions += $imported ? 1 : 0;
                return $imported;
            }
        );
        $finishPage = null;
        $finishPage = $importer->setPageOutCallback(
            static function (mixed ...$page) use (&$finishPage, &$pages): void {
                $pages += $page[3] > 0 ? 1 : 0;
                is_callable($finishPage) && $finishPage(...$page);
            }
        );
        // XML errors are collected instead of printed as PHP warnings. A dump that is cut off
        // between two elements just ends the importer's loop, so the error is checked after it.
        libxml_use_internal_errors(true);
        libxml_clear_errors();
        try {
            $importer->doImport();
            $failure = self::xmlError();
        } catch (Throwable $exception) {
            $failure = self::xmlError() ?? $exception->getMessage();
        }
        $failure === null || Runner::error(self::failure($failure, $revisions));
        Runner::success('Imported ' . self::plural($pages, 'page') . " from '$file'.");
    }

    /**
     * Saves the text of each file to the page it is named after. All files are read, and their
     * titles and contents checked, before the first edit.
     *
     * @param string[] $files
     * @param array<string,string|bool> $assocArgs
     */
    private function importWikitext(array $files, array $assocArgs): void
    {
        $this->failIfReadOnly();
        $titles = $this->services()->getTitleFactory();
        $pages = $this->services()->getWikiPageFactory();
        $edits = [];
        foreach ($files as $file) {
            $file === '-' && Runner::error('Wikitext is read from files named after their pages.');
            $title = PageFormat::title($titles, $file)
                ?? Runner::error("'$file' isn't named after a page, as in Help:Contents.wiki.");
            $name = $title->getPrefixedText();
            $other = $edits[$name][2] ?? null;
            $other === null || Runner::error("'$other' and '$file' are both page '$name'.");
            $edits[$name] = [$pages->newFromTitle($title), $this->newText($title, $file), $file];
        }
        // After all checks: the performer can be a system user that gets created.
        $performer = $this->performer();
        $summary = (string) ($assocArgs['summary'] ?? '');
        $count = 0;
        foreach ($edits as $name => [$page, $content]) {
            if ($content === null) {
                continue;
            }
            $exists = $page->exists();
            $flags = $exists ? EDIT_UPDATE | self::minorFlag($assocArgs) : EDIT_NEW;
            $revision = $this->saveContent($page, $content, $performer, $summary, $flags);
            if ($revision === null) {
                continue;
            }
            $count++;
            $done = $exists ? 'Updated' : 'Created';
            Runner::progress("$done page '$name' (revision {$revision->getId()}).");
        }
        Runner::success("Imported $count of " . count($edits) . ' pages.');
    }

    /**
     * The file's text as content of the page, checked as saving checks it, or null if the page
     * already has it.
     */
    private function newText(Title $title, string $file): ?Content
    {
        $page = $this->services()->getWikiPageFactory()->newFromTitle($title);
        $name = $title->getPrefixedText();
        $model = $page->getContentModel();
        $handlers = $this->services()->getContentHandlerFactory();
        $handlers->isDefinedModel($model)
            || Runner::error("Page '$name' has content model '$model', which isn't installed.");
        $handler = $handlers->getContentHandler($model);
        $content = $handler->unserializeContent(self::readText($file, 'Wikitext'));
        // Not checked if unchanged, as the page's text may be older than a check that came later.
        // Trailing whitespace doesn't count, as saving removes it.
        $text = $this->pageText($title);
        if ($text !== null && rtrim($text) === rtrim($content->serialize())) {
            return null;
        }
        // The check that saving makes, which a handler such as Scribunto's makes stricter.
        $flags = $page->exists() ? EDIT_UPDATE : EDIT_NEW;
        $status = $handler->validateSave($content, new ValidationParams($page, $flags));
        $status->isOK() || Runner::error(
            "'$file' isn't valid for page '$name': " . $this->statusText($status)
        );
        return $content;
    }

    private function checkInput(string $file): void
    {
        $this->failIfReadOnly();
        // Reading a terminal would wait for typed input that is never a dump.
        if ($file === '-' && stream_isatty(STDIN)) {
            Runner::error('The dump is read from stdin. Pipe it in, or name a file.');
        }
    }

    /**
     * Without --user, the import skips the rights checks, as importDump.php does.
     */
    private function authority(): Authority
    {
        $performer = $this->performer();
        return $this->cli->flag('user') === null ? new UltimateAuthority($performer) : $performer;
    }

    /**
     * The fatal XML error of the dump's own reader, which says more than the exception it leads
     * to ("Data must be loaded before reading"). Recoverable errors don't stop the reader, and
     * hooks may parse other XML in the meantime, so only the reader's fatal error counts.
     */
    private static function xmlError(): ?string
    {
        foreach (libxml_get_errors() as $error) {
            if (
                $error->level === LIBXML_ERR_FATAL
                && str_starts_with((string) $error->file, 'uploadsource://')
            ) {
                return "XML error at line $error->line: $error->message";
            }
        }
        return null;
    }

    /**
     * The error, with how many revisions were already imported. MediaWiki checks only that the
     * XML is well-formed before it writes (and not even that for a pipe), so a bad revision can
     * stop the import after earlier ones.
     */
    private static function failure(string $message, int $revisions): string
    {
        $message = rtrim($message);
        preg_match('/[.!?]$/', $message) || $message .= '.';
        return $revisions > 0
            ? "$message Imported " . self::plural($revisions, 'revision') . ' before the error.'
            : $message;
    }
}
