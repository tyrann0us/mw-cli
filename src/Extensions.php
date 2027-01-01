<?php

declare(strict_types=1);

namespace MwCli;

use MediaWiki\Registration\ExtensionRegistry;

/**
 * The installed extensions or skins and their manifests, for `mw extension` and `mw skin`. Skins
 * are extensions too, as in MediaWiki's ExtensionRegistry.
 *
 * @internal
 */
final class Extensions
{
    /**
     * @param bool $skins Skins (skin.json) rather than extensions (extension.json).
     * @param string $directory Where the inactive ones are looked for.
     */
    private function __construct(
        private readonly ExtensionRegistry $registry,
        private readonly bool $skins,
        private readonly string $directory
    ) {
    }

    public static function extensions(ExtensionRegistry $registry, string $directory): self
    {
        return new self($registry, false, $directory);
    }

    public static function skins(ExtensionRegistry $registry, string $directory): self
    {
        return new self($registry, true, $directory);
    }

    /**
     * The name of the manifest: skin.json or extension.json.
     */
    public function file(): string
    {
        return $this->skins ? 'skin.json' : 'extension.json';
    }

    /**
     * The manifest at this path, or null if it can't be read or isn't valid JSON.
     *
     * @return array<string,mixed>|null
     */
    public static function manifest(string $path): ?array
    {
        // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- The callers report it.
        $manifest = json_decode((string) @file_get_contents($path), true);
        return is_array($manifest) ? $manifest : null;
    }

    /**
     * The manifests in the subdirectories of the directory, by path. A broken one is skipped with
     * a warning.
     *
     * @return array<string,array<string,mixed>>
     */
    public function manifests(): array
    {
        $manifests = [];
        foreach (glob(rtrim($this->directory, '/') . "/*/{$this->file()}") ?: [] as $path) {
            $manifest = self::manifest($path);
            if ($manifest === null) {
                $problem = is_readable($path) ? "it isn't valid JSON" : "it can't be read";
                Runner::warning("Skipped '$path': $problem.");
                continue;
            }
            $manifests[$path] = $manifest;
        }
        return $manifests;
    }

    /**
     * Rows with name, status, version and path (the directory), sorted by name. Loaded ones are
     * active, wherever their manifest is. The others with a manifest in a subdirectory of the
     * directory are inactive.
     *
     * @return array<string,array<string,string|null>>
     */
    public function rows(?ExtensionStatus $status): array
    {
        $active = $this->active();
        $rows = match ($status) {
            ExtensionStatus::Active => $active,
            ExtensionStatus::Inactive => array_diff_key($this->inactive(), $active),
            null => $active + $this->inactive(),
        };
        uksort($rows, 'strcasecmp');
        return $rows;
    }

    /**
     * @return array<string,array<string,string|null>>
     */
    private function active(): array
    {
        $rows = [];
        foreach ($this->registry->getAllThings() as $name => $credits) {
            // Skins are loaded from a skin.json; type is only a category such as specialpage.
            $file = basename((string) ($credits['path'] ?? ''));
            if (($file === 'skin.json') === $this->skins) {
                // A numeric name is an int key.
                $rows[(string) $name] = self::row((string) $name, ExtensionStatus::Active, $credits);
            }
        }
        return $rows;
    }

    /**
     * @return array<string,array<string,string|null>>
     */
    private function inactive(): array
    {
        $rows = [];
        foreach ($this->manifests() as $path => $manifest) {
            $name = $manifest['name'] ?? null;
            $name = is_string($name) && $name !== '' ? $name : basename(dirname($path));
            $credits = ['path' => $path] + $manifest;
            $rows[$name] = self::row($name, ExtensionStatus::Inactive, $credits);
        }
        return $rows;
    }

    /**
     * @param array<string,mixed> $credits From the manifest or the extension registry.
     * @return array<string,string|null>
     */
    private static function row(string $name, ExtensionStatus $status, array $credits): array
    {
        $version = $credits['version'] ?? null;
        return [
            'name' => $name,
            'status' => $status->value,
            'version' => is_scalar($version) ? (string) $version : null,
            'path' => dirname((string) ($credits['path'] ?? '')),
        ];
    }
}
