<?php

declare(strict_types=1);

namespace MwCli;

/**
 * The output formats of --format.
 *
 * @internal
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
        $value = (string) ($assocArgs['format'] ?? 'table');
        $formats = array_column($allowed ?? self::cases(), 'value');
        return self::from(Command::known([$value], $formats, 'format')[0]);
    }
}
