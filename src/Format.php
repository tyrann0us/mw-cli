<?php

declare(strict_types=1);

namespace MwCli;

/**
 * The output formats of --format.
 */
enum Format: string
{
    case Table = 'table';
    case Json = 'json';
    case Csv = 'csv';
    case Yaml = 'yaml';
    case Ids = 'ids';
    case Count = 'count';

    public const WITHOUT_IDS = [self::Table, self::Json, self::Csv, self::Yaml, self::Count];

    /**
     * The --format option, table if it's left out.
     *
     * @param array<string,string|bool> $assocArgs
     * @param self[]|null $allowed All formats if null.
     */
    public static function fromOption(array $assocArgs, ?array $allowed = null): self
    {
        $allowed ??= self::cases();
        $format = self::tryFrom((string) ($assocArgs['format'] ?? 'table'));
        if ($format === null || !in_array($format, $allowed, true)) {
            $names = implode(', ', array_column($allowed, 'value'));
            Runner::error("Invalid format. Use one of: $names.");
        }
        return $format;
    }
}
