<?php

declare(strict_types=1);

namespace MwCli\Command;

use MwCli\Command;
use MwCli\MaintenanceRunner;
use MwCli\Runner;

/**
 * Maintains the MediaWiki core installation.
 */
class Core extends Command
{
    public const NEEDS_WIKI = false;

    public const NAMES = ['updateDb' => 'update-db'];

    /**
     * Runs MediaWiki's database update script after confirmation.
     *
     * ## OPTIONS
     *
     * [--yes]
     * : Run without asking for confirmation.
     *
     * ## EXAMPLES
     *
     *     mw core update-db
     *     mw core update-db --yes
     *
     * @param string[] $args
     * @param array<string,string|bool> $assocArgs
     */
    public function updateDb(array $args, array $assocArgs): void
    {
        Runner::confirm('Run database updates?', $assocArgs);
        MaintenanceRunner::run($this->cli, ['update']);
        Runner::success('Database updates completed.');
    }
}
