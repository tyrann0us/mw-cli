<?php

declare(strict_types=1);

namespace MwCli;

/**
 * Runs MediaWiki maintenance scripts in a separate PHP process.
 */
final class MaintenanceRunner
{
    /**
     * @param string[] $arguments Script name and arguments for maintenance/run.php.
     */
    public static function run(Runner $cli, array $arguments): void
    {
        $cmd = array_map('escapeshellarg', [
            PHP_BINARY, $cli->wikiPath() . '/maintenance/run.php', ...$arguments,
        ]);
        passthru(implode(' ', $cmd), $code);
        if ($code !== 0) {
            throw new ExitException('', $code);
        }
    }
}
