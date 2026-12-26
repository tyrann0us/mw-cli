<?php

declare(strict_types=1);

namespace MwCli\Command;

use DumpFileOutput;
use DumpOutput;
use Generator;
use MediaWiki\Title\Title;
use MwCli\Command;
use MwCli\PageFormat;
use MwCli\Runner;
use stdClass;
use WikiExporter;

/**
 * Exports pages as a MediaWiki XML dump, or as wikitext files.
 */
class Export extends Command
{
    private const BATCH = 1000;

    /**
     * Exports pages as a MediaWiki XML dump, or as wikitext files.
     *
     * Prints XML to stdout by default, or writes it to `--file`.
     *
     * With --format=wikitext, writes the current text of each page to its own file in `--dir`.
     * The file is named after the title with underscores, plus .wiki, as in Help:Contents.wiki.
     * In the name, /, \ and % become %2F, %5C and %25, and a leading dot becomes %2E. An existing
     * file of the same name is replaced. Pages in another content model, such as CSS or JSON,
     * are written in that model's format. `mw import --format=wikitext` reads the files back.
     *
     * ## OPTIONS
     *
     * [<title>...]
     * : Pages to export. Without titles, exports all pages.
     *
     * [--format=<format>]
     * : xml or wikitext. Default: xml.
     *
     * [--file=<path>]
     * : Write the XML dump to this file instead of stdout.
     *
     * [--dir=<dir>]
     * : Directory for the wikitext files, created if it's missing. Needed with --format=wikitext.
     *
     * [--full]
     * : Export all revisions of each page. Default: latest revision only. XML only.
     *
     * [--namespace=<namespace>]
     * : Export only pages in this namespace.
     *
     * ## EXAMPLES
     *
     *     mw export Main_Page > dump.xml
     *     mw export --full --file=backup.xml
     *     mw export --namespace=Help --file=help.xml
     *     mw export --format=wikitext --dir=pages --namespace=Template
     *
     * @param string[] $args
     * @param array<string,string|bool> $assocArgs
     */
    public function __invoke(array $args, array $assocArgs): void
    {
        $format = PageFormat::fromOption($assocArgs, ['file', 'full'], ['dir']);
        $titles = $this->titles($args, $assocArgs);
        if ($format === PageFormat::Wikitext) {
            $dir = $assocArgs['dir'] ?? Runner::error('--format=wikitext needs --dir.');
            $this->exportWikitext($titles ?? $this->pageTitles(null), (string) $dir);
            return;
        }
        $file = isset($assocArgs['file']) ? (string) $assocArgs['file'] : null;
        $this->checkFile($file);
        $history = !empty($assocArgs['full']) ? WikiExporter::FULL : WikiExporter::CURRENT;
        $db = $this->services()->getConnectionProvider()->getReplicaDatabase();
        $exporter = $this->services()->getWikiExporterFactory()
            ->getWikiExporter($db, $history, WikiExporter::TEXT);
        $sink = $file !== null ? new DumpFileOutput($file) : new DumpOutput();
        $exporter->setOutputSink($sink);
        $exporter->openStream();
        $names = [];
        foreach ($titles ?? [] as $title) {
            $names[] = $title->getPrefixedText();
        }
        $titles === null ? $exporter->allPages() : $exporter->pagesByName($names);
        $exporter->closeStream();
        if ($file !== null) {
            Runner::success("Exported to '$file'.");
        }
    }

    /**
     * @param string[] $args
     * @param array<string,string|bool> $assocArgs
     * @return iterable<Title>|null
     */
    private function titles(array $args, array $assocArgs): ?iterable
    {
        if ($args && isset($assocArgs['namespace'])) {
            Runner::error('--namespace cannot be used with titles.');
        }
        if ($args) {
            return $this->existingTitles($args);
        }
        return isset($assocArgs['namespace'])
            ? $this->pageTitles($this->namespace((string) $assocArgs['namespace']))
            : null;
    }

    /**
     * Writes the text of each page to its file in $dir. A page whose file can't be written, such
     * as one whose name is too long for the file system, is skipped with a warning, and so is
     * a page whose title is no longer valid, such as one in a namespace that is gone.
     *
     * @param iterable<Title> $titles
     */
    private function exportWikitext(iterable $titles, string $dir): void
    {
        is_dir($dir) || @mkdir($dir, 0777, true) || Runner::error("Can't create '$dir'.");
        is_writable($dir) || Runner::error("Can't write to '$dir'.");
        $titleFactory = $this->services()->getTitleFactory();
        $count = 0;
        $names = [];
        foreach ($titles as $title) {
            $name = $title->getPrefixedText();
            // A title from before a namespace or interwiki prefix of that name was added, say,
            // would be read back as another page, so it is skipped like one that can't exist.
            $again = $titleFactory->newFromText($name);
            if (!$title->canExist() || $again === null || !$again->equals($title)) {
                Runner::warning("Skipped page '$name': its title isn't valid any more.");
                continue;
            }
            $fileName = PageFormat::fileName($title);
            // macOS and Windows don't tell such names apart, nor does git on them.
            $same = $names[mb_strtolower($fileName)] ?? null;
            $same === null || Runner::warning(
                "Pages '$same' and '$name' have file names that differ only in case."
            );
            $names[mb_strtolower($fileName)] = $name;
            // In the format of the page's content model, which `mw import` reads it in again.
            $text = $this->pageText($title);
            if ($text === null) {
                Runner::warning("Skipped page '$name': its text can't be read.");
                continue;
            }
            $file = "$dir/$fileName";
            $written = self::write($file, $text);
            $written || Runner::warning("Skipped page '$name': can't write '$file'.");
            $count += $written ? 1 : 0;
        }
        Runner::success('Exported ' . self::plural($count, 'page') . " to '$dir'.");
    }

    /**
     * Writes the file through a temporary one that replaces it, so that a link of that name,
     * which could point anywhere, is replaced and not followed.
     */
    private static function write(string $file, string $text): bool
    {
        $temp = dirname($file) . '/.mw-cli-' . bin2hex(random_bytes(8));
        // phpcs:disable WordPress.PHP.NoSilencedErrors.Discouraged -- The caller warns.
        $written = @file_put_contents($temp, $text, LOCK_EX) !== false && @rename($temp, $file);
        // phpcs:enable
        $written || !is_file($temp) || unlink($temp);
        return $written;
    }

    private function checkFile(?string $file): void
    {
        if ($file === null) {
            return;
        }
        $directory = is_file($file) ? $file : dirname($file);
        if (is_dir($file) || !is_writable($directory)) {
            Runner::error("Can't write '$file'.");
        }
    }

    /**
     * The titles of the pages in the namespace, or in all of them for null, in batches, as a
     * wiki can have more pages than fit into memory at once.
     *
     * @return Generator<Title>
     */
    private function pageTitles(?int $namespace): Generator
    {
        $db = $this->services()->getConnectionProvider()->getReplicaDatabase();
        $factory = $this->services()->getTitleFactory();
        $after = 0;
        do {
            $rows = $db->newSelectQueryBuilder()
                ->select(['page_id', 'page_namespace', 'page_title'])
                ->from('page')
                ->where($namespace === null ? [] : ['page_namespace' => $namespace])
                // A string, as PHPStan misreads the operators expr() accepts.
                ->andWhere("page_id > $after")
                ->orderBy('page_id')
                ->limit(self::BATCH)
                ->caller(__METHOD__)
                ->fetchResultSet();
            foreach ($rows as $row) {
                /** @var stdClass $row */
                $after = (int) $row->page_id;
                yield $factory->makeTitle((int) $row->page_namespace, $row->page_title);
            }
        } while ($rows->numRows() === self::BATCH);
    }

    /**
     * @param string[] $names
     * @return list<Title>
     */
    private function existingTitles(array $names): array
    {
        $titles = [];
        foreach ($names as $name) {
            $title = $this->services()->getTitleFactory()->newFromText($name);
            if ($title === null || !$title->canExist()) {
                Runner::error("Invalid title '$name'.");
            }
            $prefixed = $title->getPrefixedText();
            if (!$title->exists()) {
                Runner::error("Page '$prefixed' doesn't exist.");
            }
            $titles[$prefixed] = $title;
        }
        return array_values($titles);
    }
}
