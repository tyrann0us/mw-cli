<?php

declare(strict_types=1);

namespace MwCli\Command;

use MediaWiki\Api\ApiMain;
use MediaWiki\Context\DerivativeContext;
use MediaWiki\Context\RequestContext;
use MediaWiki\MainConfigNames;
use MediaWiki\Request\FauxRequest;
use MwCli\Command;
use MwCli\ExitException;
use MwCli\Runner;
use Throwable;

/**
 * Runs a module of MediaWiki's Action API.
 */
class Api extends Command
{
    /**
     * Runs an Action API module and prints the API's response.
     *
     * The options are the module's parameters, named as in a web request to api.php. The
     * response is the API's JSON unless --format says otherwise, with formatversion=2 for the
     * json and php formats unless --formatversion is given. An
     * option without a value is a boolean parameter that is set. The module runs as --user, or
     * as an anonymous user without it (so a wiki that only logged-in users can read needs
     * --user), and without a login or tokens. Modules that write, such as edit, are refused,
     * and modules that need a POST request fail. If the API returns an error, the command
     * prints it and exits with 1. MW-CLI's own flags (--path, --ssh, --user, --quiet, --help)
     * don't reach the module, so a parameter with one of these names can't be passed.
     *
     * ## OPTIONS
     *
     * <module>
     * : The module, i.e. the action parameter, e.g. query or parse.
     *
     * [--<param>=<value>]
     * : Parameters for the module, e.g. --list=allpages.
     *
     * ## EXAMPLES
     *
     *     mw api query --list=usercontribs --ucuser=Alice --uclimit=5
     *     mw api parse --page=Sandbox --prop=sections
     *     mw api query --meta=siteinfo --siprop=general --format=xml
     *
     * @param string[] $args
     * @param array<string,string|bool> $assocArgs
     */
    public function __invoke(array $args, array $assocArgs): void
    {
        // --x sets a boolean parameter (the API checks for presence); --no-x leaves it out.
        $params = array_map(
            static fn (string|bool $value): string => $value === true ? '' : (string) $value,
            array_filter($assocArgs, static fn (string|bool $value): bool => $value !== false)
        );
        // The API keeps one value per parameter; it takes several values joined with |.
        $options = preg_grep('/^--./', $this->cli->rawArgs()) ?: [];
        // As in Runner::parseArgv(), only --no-x without a value is x.
        $names = preg_replace('/^--(?:no-(?=[^=]*$))?([^=]+).*/s', '$1', $options) ?? [];
        $repeated = array_unique(array_diff_assoc($names, array_unique($names)));
        $repeated && Runner::error(
            'Give --' . implode(', --', $repeated) . ' once; join values with |.'
        );
        // These are for browsers: the API answers them as an anonymous user, or not at all.
        array_intersect_key($params, ['origin' => 1, 'crossorigin' => 1, 'callback' => 1])
            && Runner::error("'mw api' runs without a browser, so it takes no --origin, "
                . '--crossorigin or --callback.');
        isset($params['action'])
            && Runner::error('Give the module as the first argument, not as --action.');
        $params = ['action' => $args[0]] + $params + ['format' => 'json'];
        // Only json and php take formatversion; xml warns about it.
        preg_match('/^(json|php)/', $params['format']) && $params += ['formatversion' => '2'];
        $context = new DerivativeContext(RequestContext::getMain());
        // With the canonical protocol, so a wiki that wants HTTPS doesn't warn about HTTP.
        $config = $this->services()->getMainConfig();
        $server = (string) $config->get(MainConfigNames::CanonicalServer);
        $protocol = parse_url($server, PHP_URL_SCHEME) ?: 'http';
        $request = new FauxRequest($params, false, null, $protocol);
        // The HTML formats, such as jsonfm, link to the request's URL.
        $request->setRequestURL(wfScript('api'));
        $context->setRequest($request);
        // Without --user, anonymous as in a web request; performer() would create its system user.
        $this->cli->flag('user') === null || $context->setUser($this->performer());
        // Not internal, so the API prints its response and errors as it does for a web request.
        $api = new ApiMain($context, false, false);
        try {
            $writes = $api->getModuleManager()->getModule($args[0], 'action')?->isWriteMode();
        } catch (Throwable) {
            // E.g. the query module reads its parameters to find its submodules; execute()
            // reports invalid ones as the API's error.
            $writes = false;
        }
        $writes && Runner::error(
            "The '$args[0]' module writes to the wiki. 'mw api' only runs modules that read."
        );
        ob_start();
        try {
            $api->execute();
        } finally {
            // Unchanged in a pipe, so raw output such as an XML export stays byte for byte.
            echo ob_get_clean(), stream_isatty(STDOUT) ? "\n" : '';
        }
        $result = $api->getResult()->getResultData();
        // 'error' in the default error format, 'errors' in the others.
        if (isset($result['error']) || isset($result['errors'])) {
            throw new ExitException('', 1);
        }
    }
}
