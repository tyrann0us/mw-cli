<?php

declare(strict_types=1);

namespace MwCli\Command;

use MediaWiki\CommentStore\CommentStoreComment;
use MediaWiki\Extension\Translate\FileFormatSupport\GettextFormat;
use MediaWiki\Extension\Translate\MessageGroupProcessing\MessageGroups;
use MediaWiki\Extension\Translate\MessageLoading\MessageHandle;
use MediaWiki\Extension\Translate\Utilities\Utilities;
use MediaWiki\Revision\SlotRecord;
use MediaWiki\Title\Title;
use MediaWiki\User\User;
use MwCli\Command;
use MwCli\Runner;
use StatusValue;
use Throwable;

/**
 * Exports and imports Translate translations as Gettext PO files.
 *
 * The files are for translating offline, like those of Special:ExportTranslations and
 * Special:ImportTranslations. Each holds one message group in one language, which its
 * X-Message-Group and X-Language-Code headers name, and uses the message keys as msgctxt.
 */
class Translate extends Command
{
    /**
     * Exports the translations of a message group in one language as a Gettext PO file.
     *
     * Prints the file to stdout, or writes it to --file. Outdated translations are marked
     * `#, fuzzy`. `mw translate import` reads the file back.
     *
     * ## OPTIONS
     *
     * <group>
     * : The message group's ID, as Special:ExportTranslations shows it.
     *
     * <language>
     * : The language code, such as de.
     *
     * [--file=<path>]
     * : Write the file here instead of stdout.
     *
     * ## EXAMPLES
     *
     *     mw translate export page-Help de > help-de.po
     *     mw translate export page-Help de --file=help-de.po
     *
     * @param string[] $args
     * @param array<string,string|bool> $assocArgs
     */
    public function export(array $args, array $assocArgs): void
    {
        $this->needsTranslate('mw translate export');
        $group = self::group($args[0]);
        $language = self::language($args[1]);
        $file = isset($assocArgs['file']) ? (string) $assocArgs['file'] : null;
        $file === null || !is_dir($file) && is_writable(is_file($file) ? $file : dirname($file))
            || Runner::error("Can't write '$file'.");
        $collection = $group->initCollection($language);
        // As Special:ExportTranslations: messages the group ignores are left out, except in the
        // source language and the message documentation.
        $documentation = $this->services()->getMainConfig()->get('TranslateDocumentationLanguageCode');
        if ($language !== $documentation && $language !== $group->getSourceLanguage()) {
            // true leaves out the matching messages. Newer Translate versions have no default for it.
            $collection->filter('ignored', true);
        }
        $collection->loadTranslations();
        /** @var class-string<\FileBasedMessageGroup> $fileClass */
        $fileClass = self::translateClass('FileBasedMessageGroup');
        $fileGroup = $group instanceof $fileClass ? $group : $fileClass::newFromMessageGroup($group);
        $format = new GettextFormat($fileGroup);
        // Offline mode uses the message keys as msgctxt, which the import needs.
        $format->setOfflineMode(true);
        $text = $format->writeIntoVariable($collection);
        if ($file === null) {
            echo $text;
            return;
        }
        file_put_contents($file, $text) !== false || Runner::error("Can't write '$file'.");
        Runner::success("Exported message group '{$args[0]}' in '$language' to '$file'.");
    }

    /**
     * Imports translations from a Gettext PO file of `mw translate export`.
     *
     * Special:ExportTranslations makes the same files. Saves each translation that differs from
     * the wiki's as an edit, by --user or by the maintenance script user. Fuzzy entries are saved
     * as outdated translations. Empty entries and keys that the message group doesn't have are
     * skipped.
     *
     * The file's language must not be the group's source language, whose changes have to mark
     * the translations as outdated, and the group and $wgTranslateDisabledTargetLanguages must
     * allow it. The priority languages of a translatable page aren't checked. A page that someone
     * saved after the import read it is skipped, as is a page that fails to save; the others are
     * still saved, and the command ends with an error.
     *
     * ## OPTIONS
     *
     * <file>
     * : The PO file, or `-` to read it from stdin.
     *
     * [--summary=<summary>]
     * : Edit summary. Default: Imported translation from a Gettext file.
     *
     * [--minor]
     * : Mark the edits as minor, except those that create a page.
     *
     * [--dry-run]
     * : List the translation pages that would change, but save nothing.
     *
     * ## EXAMPLES
     *
     *     mw translate import help-de.po --dry-run
     *     mw --user=Admin translate import help-de.po --summary='Reviewed offline'
     *     mw translate import - < help-de.po
     *
     * @param string[] $args
     * @param array<string,string|bool> $assocArgs
     */
    public function import(array $args, array $assocArgs): void
    {
        $this->needsTranslate('mw translate import');
        $file = $args[0];
        [$groupId, $language, $messages] = self::parse($file, self::readText($file, 'The PO file'));
        $group = self::group($groupId);
        self::language($language);
        // Changes to the source messages must mark their translations as outdated, which only
        // Translate's own editing does.
        $language === $group->getSourceLanguage() && Runner::error(
            "'$file' is in the source language of message group '$groupId'. "
            . 'Edit the source messages in the wiki instead.'
        );
        $this->failIfDisabled($group, $language);
        $changes = $this->changes($group, $language, $messages);
        $dryRun = !empty($assocArgs['dry-run']);
        foreach ($dryRun ? $changes : [] as [$title]) {
            Runner::line("Would update page '{$title->getPrefixedText()}'.");
        }
        $count = self::plural(count($changes), 'translation');
        if ($dryRun || !$changes) {
            Runner::success($dryRun ? "$count to be imported." : 'Imported 0 translations.');
            return;
        }
        $this->failIfReadOnly();
        $performer = $this->performer();
        $summary = CommentStoreComment::newUnsavedComment(
            (string) ($assocArgs['summary'] ?? '') ?: 'Imported translation from a Gettext file.'
        );
        $results = ['saved' => 0, 'skipped' => 0, 'unchanged' => 0];
        foreach ($changes as [$title, $text, $revisionId]) {
            $flags = $revisionId ? self::minorFlag($assocArgs) : 0;
            $results[$this->save($title, $text, $revisionId, $performer, $summary, $flags)]++;
        }
        $saved = self::plural($results['saved'], 'translation');
        $skipped = self::plural($results['skipped'], 'page');
        $results['skipped'] === 0 || Runner::error("Imported $saved, skipped $skipped.");
        Runner::success("Imported $saved into message group '$groupId' in '$language'.");
    }

    /**
     * Fails for a language that Translate's editing refuses for the group, a check PageUpdater
     * skips: one outside the group's languages (null: no list of its own), or one that
     * $wgTranslateDisabledTargetLanguages turns off for the group's ID, the ID's part before the
     * first '-', or every group ('*').
     *
     * @param \MessageGroup $group
     */
    private function failIfDisabled(object $group, string $language): void
    {
        $id = $group->getId();
        $languages = $group->getTranslatableLanguages();
        $languages === null || isset($languages[$language])
            || Runner::error("Message group '$id' isn't translated into '$language'.");
        $disabled = $this->services()->getMainConfig()->get('TranslateDisabledTargetLanguages');
        foreach ([$id, strtok($id, '-'), '*'] as $key) {
            $reason = $disabled[$key][$language] ?? null;
            $reason === null || Runner::error(
                "Translations into '$language' are turned off for message group '$id': $reason"
            );
        }
    }

    private function needsTranslate(string $command): void
    {
        $this->services()->getExtensionRegistry()->isLoaded('Translate')
            || Runner::error("`$command` needs the Translate extension.");
    }

    /**
     * A group with messages of its own. Dynamic groups, such as the recent translations, and
     * aggregate groups collect those of other groups.
     *
     * @return \MessageGroup
     */
    private static function group(string $id): object
    {
        $group = MessageGroups::getGroup($id) ?? Runner::error("Unknown message group '$id'.");
        // An aggregate group's messages come from groups whose own language settings, which
        // the import checks, may differ.
        $aggregate = self::translateClass('AggregateMessageGroup');
        (MessageGroups::isDynamic($group) || $group instanceof $aggregate) && Runner::error(
            "Message group '$id' collects the messages of other groups, so it can't be exported "
            . 'or imported. Use the groups it collects from instead.'
        );
        return $group;
    }

    private static function language(string $code): string
    {
        isset(Utilities::getLanguageNames('en')[$code])
            || Runner::error("Unknown language code '$code'.");
        return $code;
    }

    /**
     * Translate's class: namespaced in newer versions, which keep the global name only as a
     * deprecated alias.
     */
    private static function translateClass(string $name): string
    {
        $namespaced = "MediaWiki\\Extension\\Translate\\MessageGroups\\$name";
        return class_exists($namespaced) ? $namespaced : $name;
    }

    /**
     * The group, the language and the translations by message key, read as
     * Special:ImportTranslations reads them: through a stand-in group, as the file names its
     * group only in a header.
     *
     * @return array{string,string,array<string,string>}
     */
    private static function parse(string $file, string $text): array
    {
        /** @var class-string<\MessageGroupBase> $baseClass */
        $baseClass = self::translateClass('MessageGroupBase');
        $fileClass = self::translateClass('FileBasedMessageGroup');
        /** @var \FileBasedMessageGroup $parser The class that the configuration names. */
        $parser = $baseClass::factory([
            'FILES' => ['format' => 'Gettext', 'CtxtAsKey' => true],
            'BASIC' => ['class' => $fileClass, 'namespace' => -1],
        ]);
        // Older Translate versions throw other exceptions than GettextParseException for a
        // broken entry or Plural-Forms header.
        try {
            $data = (new GettextFormat($parser))->readFromVariable($text);
        } catch (Throwable) {
            $data = [];
        }
        $metadata = $data['EXTRA']['METADATA'] ?? [];
        isset($metadata['group'], $metadata['code'])
            || Runner::error("'$file' isn't a PO file of a message group.");
        return [(string) $metadata['group'], (string) $metadata['code'], $data['MESSAGES'] ?? []];
    }

    /**
     * The translation pages that would change, with their new text. Fails before any change if
     * a page title is invalid.
     *
     * @param \MessageGroup $group
     * @param array<string,string> $messages
     * @return list<array{Title,string,int}> The page, its new text and its revision now.
     */
    private function changes(object $group, string $language, array $messages): array
    {
        $collection = $group->initCollection($language);
        $collection->loadTranslations();
        $changes = [];
        $unknown = 0;
        foreach ($messages as $key => $text) {
            if (!isset($collection[$key])) {
                $unknown++;
                continue;
            }
            // A translation that Translate marked outdated has no !!FUZZY!! in its text, but its
            // export has '#, fuzzy', which reads back as !!FUZZY!!: the same translation. The
            // same text without '#, fuzzy' is the same too: saving it changes no revision, so
            // Translate would keep the mark. It is confirmed in the wiki.
            $message = $collection[$key];
            $old = (string) $message->translation();
            $same = $message->hasTag('fuzzy') ? MessageHandle::makeFuzzyString($old) : $old;
            // The parser marks a fuzzy entry as fuzzy even if its msgstr is empty.
            $empty = str_replace(TRANSLATE_FUZZY, '', $text) === '';
            if ($empty || $text === $old || $text === $same) {
                continue;
            }
            // The collection knows each translation page. In an aggregate group, the subgroups'
            // namespaces differ.
            $page = $collection->keys()[$key];
            $title = $this->services()->getTitleFactory()
                ->makeTitle($page->getNamespace(), $page->getDBkey());
            // The revision the compared text came from; 0 for a page that doesn't exist yet.
            $changes[] = [$title, $text, (int) ($message->getProperty('revision') ?? 0)];
        }
        $unknown === 0 || Runner::warning(
            'Skipped ' . self::plural($unknown, 'message') . " that message group "
            . "'{$group->getId()}' doesn't have."
        );
        return $changes;
    }

    /**
     * Saves one change from changes().
     *
     * @return 'saved'|'skipped'|'unchanged'
     */
    private function save(
        Title $title,
        string $text,
        int $revisionId,
        User $performer,
        CommentStoreComment $summary,
        int $flags
    ): string {

        $updater = $this->pageUpdater($title, $performer);
        $content = $this->services()->getContentHandlerFactory()
            ->getContentHandler($title->getContentModel())
            ->unserializeContent($text);
        $updater->setContent(SlotRecord::MAIN, $content);
        // Someone may have saved the page since changes() read it.
        $conflict = $updater->hasEditConflict($revisionId);
        $revision = $conflict ? null : $updater->saveRevision($summary, EDIT_AUTOSUMMARY | $flags);
        $status = $conflict ? StatusValue::newFatal('edit-conflict') : $updater->getStatus();
        $name = $title->getPrefixedText();
        if (!$status->isOK()) {
            Runner::warning("Skipped page '$name': " . $this->statusText($status));
            return 'skipped';
        }
        if ($revision === null) {
            // Pre-save transform, e.g. trimming trailing spaces, can undo the change.
            Runner::warning("No change: page '$name' would be saved with the same text.");
            return 'unchanged';
        }
        Runner::progress("Updated page '$name' (revision {$revision->getId()}).");
        return 'saved';
    }
}
