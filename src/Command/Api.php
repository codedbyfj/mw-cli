<?php

declare(strict_types=1);

namespace MwCli\Command;

use MediaWiki\Api\ApiBase;
use MediaWiki\Api\ApiMain;
use MediaWiki\Api\ApiQueryTokens;
use MediaWiki\Context\DerivativeContext;
use MediaWiki\Context\IContextSource;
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
    // Modules that take a password, which doesn't belong on the command line.
    private const PASSWORD_MODULES = [
        'changeauthenticationdata',
        'clientlogin',
        'createaccount',
        'login',
        'validatepassword',
    ];

    /**
     * Runs an Action API module and prints the API's response.
     *
     * The options are the module's parameters, named as in a web request to api.php. The
     * response is the API's JSON unless --format says otherwise, with formatversion=2 for the
     * json and php formats unless --formatversion is given. An option without a value is a
     * boolean parameter that is set. The module runs as --user, or as an anonymous user without
     * it (so a wiki that only logged-in users can read needs --user). Modules that write, such
     * as edit, need --user. The command adds the token they need and ignores one passed.
     * The API checks the user's rights as it does for a web request. Modules that take a
     * password, such as login, are refused, as is logout, and modules that read but take only
     * POST requests fail. If the API returns an error, or the module's result is Failure (as for
     * an edit stopped by a captcha), the command prints it and exits with 1. MW-CLI's own flags
     * (--path, --ssh, --user, --quiet, --help) don't reach the module, so a parameter with one
     * of these names can't be passed.
     *
     * For common tasks, the dedicated commands are shorter.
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
        $params = $this->params($args[0], $assocArgs);
        $context = new DerivativeContext(RequestContext::getMain());
        // With the canonical protocol, so a wiki that wants HTTPS doesn't warn about HTTP.
        $config = $this->services()->getMainConfig();
        $server = (string) $config->get(MainConfigNames::CanonicalServer);
        $protocol = parse_url($server, PHP_URL_SCHEME) ?: 'http';
        $main = static function (bool $posted) use ($context, $params, $protocol): ApiMain {
            $request = new FauxRequest($params, $posted, null, $protocol);
            // The HTML formats, such as jsonfm, link to the request's URL.
            $request->setRequestURL(wfScript('api'));
            // As from a form; the API warns about a POST request without it.
            $request->setHeader('Content-Type', 'application/x-www-form-urlencoded');
            $context->setRequest($request);
            // Not internal, so the API catches its errors and prints them and its response as for
            // a web request. Writes are enabled only for a POST, so the API refuses a write from a
            // module whose isWriteMode() check below missed it.
            return new ApiMain($context, $posted, false);
        };
        // Without --user, anonymous as in a web request; performer() would create its system user.
        // The other write commands don't check the user's rights; here the API does.
        $user = $this->cli->flag('user');
        $user === null || $context->setUser($this->performer());
        $api = $main(false);
        [$module, $writes, $type] = [null, false, false];
        try {
            $module = $api->getModuleManager()->getModule($args[0], 'action');
            $writes = (bool) $module?->isWriteMode();
            $type = $writes ? $module?->needsToken() : false;
        } catch (Throwable) {
            // E.g. the query module reads its parameters to find its submodules. execute()
            // reports the error, as it does for any other failure here.
        }
        if ($module && $writes) {
            $user === null && Runner::error(
                "The '$args[0]' module writes to the wiki, so it needs --user."
            );
            // Modules that write take only POST requests, with a token from the session.
            $api = $main(true);
            // From the API's context: it runs as an anonymous user where a hook says so.
            is_string($type) && $this->setToken($module, $type, $api);
        }
        ob_start();
        try {
            $api->execute();
        } finally {
            // Unchanged in a pipe, so raw output such as an XML export stays byte for byte.
            echo ob_get_clean(), stream_isatty(STDOUT) ? "\n" : '';
        }
        $result = $api->getResult()->getResultData();
        // 'error' in the default error format, 'errors' in the others. Some modules that write,
        // such as edit stopped by a captcha, report a failure in their result instead.
        $failed = ($result[$args[0]]['result'] ?? null) === 'Failure';
        if ($failed || isset($result['error']) || isset($result['errors'])) {
            throw new ExitException('', 1);
        }
    }

    /**
     * Sets the token the module needs, as ApiBase::validateToken() checks it. A type that
     * isn't registered is left to the API's error.
     */
    private function setToken(ApiBase $module, string $type, IContextSource $context): void
    {
        $salts = ApiQueryTokens::getTokenTypeSalts();
        $request = $context->getRequest();
        // Under the module's prefix, if it has one, e.g. linktoken.
        isset($salts[$type]) && $request->setVal(
            $module->getModulePrefix() . 'token',
            ApiQueryTokens::getToken($context->getUser(), $request->getSession(), $salts[$type])
                ->toString()
        );
    }

    /**
     * The request's parameters, from the module and the options.
     *
     * @param array<string,string|bool> $assocArgs
     * @return array<string,string>
     */
    private function params(string $module, array $assocArgs): array
    {
        // --x sets a boolean parameter (the API checks for presence); --no-x leaves it out.
        $params = array_map(
            static fn (string|bool $value): string => $value === true ? '' : (string) $value,
            array_filter($assocArgs, static fn (string|bool $value): bool => $value !== false)
        );
        // The API keeps one value per parameter; it takes several values joined with |.
        // $assocArgs keeps only the last value of an option given twice, so repeats are found
        // in the raw arguments.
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
        in_array($module, self::PASSWORD_MODULES, true) && Runner::error(
            "The '$module' module takes a password, so 'mw api' doesn't run it."
        );
        // It would log nobody out, but extensions would still see a logout of --user.
        $module === 'logout' && Runner::error("'mw api' has no session to log out of.");
        $params = ['action' => $module] + $params + ['format' => 'json'];
        // Only json and php take formatversion; xml warns about it.
        preg_match('/^(json|php)/', $params['format']) && $params += ['formatversion' => '2'];
        return $params;
    }
}
