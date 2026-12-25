<?php

declare(strict_types=1);

namespace MwCli;

use Closure;
use MediaWiki\Maintenance\Maintenance;
use MediaWiki\Settings\SettingsBuilder;

/**
 * The maintenance "script" MediaWiki runs after setup. It hands control back to the runner,
 * so commands execute with services, extensions and a database connection in place.
 */
class MwMaintenance extends Maintenance
{
    private static Runner $cli;
    private static int $code = 0;
    private static ?Closure $after = null;

    /**
     * Sets the runner that execute() hands control to. bootstrap.php calls it before setup.
     */
    public static function useRunner(Runner $cli): void
    {
        self::$cli = $cli;
    }

    /**
     * Runs $step once MediaWiki has shut down, that is committed and run its deferred updates.
     * For a step that replaces MediaWiki's files: the shutdown loads classes, which must come
     * from the files MediaWiki started with.
     */
    public static function afterShutdown(Closure $step): void
    {
        self::$after = $step;
    }

    /**
     * Runs the step of afterShutdown(), if any, and returns the exit code. bootstrap.php calls
     * it after MediaWiki shut down.
     */
    public static function finish(bool $success): int
    {
        try {
            self::$after === null || (self::$after)();
        } catch (ExitException $exception) {
            return Runner::report($exception);
        }
        return $success ? 0 : max(1, self::$code);
    }

    /**
     * MW_FINAL_SETUP_CALLBACK: lets MediaWiki's MaintenanceRunner finish the settings, as
     * maintenance/run.php does. The runner is the global $runner, same name as in run.php.
     */
    public static function setupCallback(SettingsBuilder $settingsBuilder): void
    {
        $GLOBALS['runner']->setup($settingsBuilder);
    }

    /**
     * As in maintenance/runJobs.php, so MediaWiki and extensions know that jobs run.
     */
    public function finalSetup(SettingsBuilder $settingsBuilder): void
    {
        if (self::$cli->isJobRun()) {
            define('MEDIAWIKI_JOB_RUNNER', true);
        }
        parent::finalSetup($settingsBuilder);
    }

    public function execute(): bool
    {
        // Returning false (instead of exiting) lets MediaWiki commit and run deferred updates.
        self::$cli->registerExtensionCommands();
        self::$code = self::$cli->run();
        return self::$code === 0;
    }
}
