<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\EventListener;

use ApiPlatform\Metadata\Exception\OperationNotFoundException;
use ApiPlatform\Metadata\Resource\Factory\ResourceMetadataCollectionFactoryInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

use const PHP_URL_PATH;

/**
 * Central CSRF gate for every state-changing request the router resolves, plus
 * the legacy AJAX endpoints.
 *
 * API Platform ships no CSRF mechanism of its own, so protection used to be
 * opt-in, endpoint by endpoint. This listener adds one check for all of them:
 * the request must come from this site, according to Sec-Fetch-Site, or to
 * Origin and Referer when the browser does not send it. The per-endpoint tokens
 * that already exist stay in place.
 *
 * It is the origin check of Symfony's SameOriginCsrfTokenManager, which does not
 * exist in Symfony 6.4. Nothing is emitted server-side and nothing is expected
 * from the client: browsers attach those headers to every state-changing request
 * on their own.
 *
 * Behind a reverse proxy, TRUSTED_PROXIES must be right for the Origin and
 * Referer comparison to work.
 *
 * Scope is default-protected: any request whose route the router resolved is
 * guarded, regardless of prefix. This includes the POSTs to legacy scripts under
 * public/main/ and public/plugin/: their empty path info resolves to the "index"
 * route. Outside it are requests with no session cookie or with a credential
 * header (no CSRF surface), and the cross-site entry points listed in
 * EXCLUDED_ROUTES and EXCLUDED_LEGACY_SCRIPTS.
 *
 * Runs at kernel.request priority 9: after RouterListener (32) has resolved the
 * route and its API Platform attributes, and before the firewall (8), so a
 * forged request is rejected before the request pays for authentication and
 * course context resolution.
 *
 * Note that API Platform negotiates the format earlier still, in
 * AddFormatListener (priority 28): a write request with an unsupported content
 * type is answered with 415 and never reaches this check.
 */
final class CsrfProtectionListener
{
    private const LEGACY_AJAX_PATH_PREFIX = '/main/inc/ajax/';

    /**
     * Routes that legitimately receive a cross-site POST from a browser which
     * carries a Chamilo session, so origin verification would reject a valid
     * request. They are the only category that needs listing: everything else
     * a third party calls arrives either without a session cookie or with a
     * credential header, and is already skipped above.
     *
     * Keep this list as short as the protocol demands. Adding a route here
     * removes its only CSRF defense.
     */
    private const EXCLUDED_ROUTES = [
        // LTI Deep Linking: the external tool returns the user to Chamilo by
        // auto-submitting a form from the tool's own origin.
        'chamilo_lti_return_item',
    ];

    /**
     * Same as EXCLUDED_ROUTES for legacy scripts, matched on the end of the
     * script name. They are reached by a cross-site POST when the session cookie
     * is sent with it (LTI launches and samesite=None platforms).
     */
    private const EXCLUDED_LEGACY_SCRIPTS = [
        // Chamilo as LTI platform: the tool asks for authentication and returns
        // content, both signed by the tool.
        '/plugin/ImsLti/auth.php',
        '/plugin/ImsLti/item_return.php',
        '/plugin/ImsLti/item_return2.php',
        // Chamilo as LTI tool: the platform opens the launch.
        '/plugin/LtiProvider/tool/login.php',
        '/plugin/LtiProvider/tool/start.php',
        // Pages the payment gateway sends the buyer back to.
        '/plugin/BuyCourses/src/cecabank_cancel.php',
        '/plugin/BuyCourses/src/cecabank_success.php',
        '/plugin/BuyCourses/src/tpv_error.php',
        '/plugin/BuyCourses/src/tpv_success.php',
    ];

    /**
     * Headers whose presence means the client authenticates with credentials
     * it has to set deliberately, which a cross-site page cannot do: sending
     * any of them requires a CORS preflight the browser would have to pass.
     *
     * X-Chamilo-Api-Key belongs here even though WebserviceApiKeyAuthenticator
     * is not wired into a firewall right now, so that wiring it back in never
     * silently starts rejecting server-to-server integrations.
     */
    private const CREDENTIAL_HEADERS = ['Authorization', 'X-Chamilo-Api-Key'];

    public function __construct(
        private readonly ResourceMetadataCollectionFactoryInterface $resourceMetadataCollectionFactory,
        private readonly LoggerInterface $logger,
        private readonly bool $enforce,
    ) {}

    public function onKernelRequest(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $request = $event->getRequest();

        if ($request->isMethodSafe() || !$this->isProtected($request)) {
            return;
        }

        if (self::isSameOrigin($request)) {
            return;
        }

        if (!$this->enforce) {
            // The point of log-only mode is deciding whether enforcing is safe,
            // which means being able to tell *who* would have been rejected --
            // hence the user agent and client IP alongside the header flags.
            $this->logger->warning('CSRF validation would have rejected this request.', [
                'path' => $this->getRequestPath($request),
                'method' => $request->getMethod(),
                'client_ip' => $request->getClientIp(),
                'user_agent' => $request->headers->get('User-Agent'),
                'has_origin' => $request->headers->has('Origin'),
                'has_referer' => $request->headers->has('Referer'),
                'has_sec_fetch_site' => $request->headers->has('Sec-Fetch-Site'),
            ]);

            return;
        }

        throw new AccessDeniedHttpException('The security token is invalid.');
    }

    /**
     * False too when the request carries none of the headers that tell where it
     * comes from.
     */
    public static function isSameOrigin(Request $request): bool
    {
        $fetchSite = $request->headers->get('Sec-Fetch-Site');

        if (null !== $fetchSite) {
            return 'same-origin' === $fetchSite;
        }

        $target = $request->getSchemeAndHttpHost().'/';

        foreach (['Origin', 'Referer'] as $header) {
            if (str_starts_with($request->headers->get($header, '').'/', $target)) {
                return true;
            }
        }

        return false;
    }

    private function isProtected(Request $request): bool
    {
        // No ambient session cookie means no CSRF surface: a cross-site page
        // cannot replay credentials it has to set explicitly. This is what
        // keeps Bearer/JWT clients, mobile apps and integrations untouched.
        //
        if (!$request->hasPreviousSession()) {
            return false;
        }

        // Credential headers must be tested for content, not presence: Apache
        // + PHP-FPM setups forward Authorization as an empty string (see the
        // SetEnvIf note in the installation docs), so has() alone would report
        // every request as credential-bearing and silently disable the check.
        foreach (self::CREDENTIAL_HEADERS as $header) {
            if ('' !== trim((string) $request->headers->get($header, ''))) {
                return false;
            }
        }

        $path = $this->getRequestPath($request);

        if (str_starts_with($path, self::LEGACY_AJAX_PATH_PREFIX)) {
            return true;
        }

        $scriptName = (string) $request->server->get('SCRIPT_NAME', '');

        // The script name, not the path: what follows the script in the URL is chosen by the client.
        foreach (self::EXCLUDED_LEGACY_SCRIPTS as $script) {
            if (str_ends_with($scriptName, $script)) {
                return false;
            }
        }

        // Everything the router resolved is guarded, whatever its prefix. An
        // allowlist of protected prefixes was tried and rejected: it has to be
        // extended for every new route, and forgetting leaves the route
        // silently unguarded — the exact failure the per-endpoint token had.
        // Defaulting to protected inverts the failure mode: forgetting to
        // exclude a route that needs it surfaces as a 403 the first time the
        // feature is exercised.
        $route = $request->attributes->get('_route');

        if (!\is_string($route) || '' === $route) {
            return false;
        }

        // global.inc.php flags the requests of legacy scripts: a route name in
        // their path info must not take them out of the check.
        if (\in_array($route, self::EXCLUDED_ROUTES, true) && !$request->request->has('load_legacy')) {
            return false;
        }

        // API Platform operations may still opt out through their metadata;
        // plain controllers have none, so they are simply guarded.
        return $this->isProtectedApiOperation($request);
    }

    /**
     * Legacy pages are executed directly by the web server and only then boot
     * the kernel, so Request::createFromGlobals() folds the script name into
     * the base path and leaves an empty path info. Falling back to REQUEST_URI
     * is how LtiProviderRequestSubscriber::getLegacyRequestPath() deals with
     * the same problem.
     */
    private function getRequestPath(Request $request): string
    {
        $path = $request->getPathInfo();

        if ('' !== $path && '/' !== $path) {
            return $path;
        }

        $requestUri = (string) $request->server->get('REQUEST_URI', '');

        return (string) (parse_url($requestUri, PHP_URL_PATH) ?: '/');
    }

    /**
     * Reads _api_resource_class rather than _api_operation because the latter
     * is only set later on, by OperationRequestInitiatorTrait. Both
     * _api_resource_class and _api_operation_name are route defaults set by
     * ApiLoader, so they are available as soon as the router has run.
     */
    private function isProtectedApiOperation(Request $request): bool
    {
        $resourceClass = $request->attributes->get('_api_resource_class');

        // A plain Symfony controller under /api: no metadata, no opt-out, guarded.
        if (!\is_string($resourceClass) || '' === $resourceClass) {
            return true;
        }

        $operationName = $request->attributes->get('_api_operation_name');

        try {
            $operation = $this->resourceMetadataCollectionFactory
                ->create($resourceClass)
                ->getOperation(\is_string($operationName) ? $operationName : null)
            ;
        } catch (OperationNotFoundException) {
            // Unknown operation: guard it anyway and let API Platform report it.
            return true;
        }

        // Opt-out for operations called by non-browser clients, declared as
        // extraProperties: ['csrf' => false] on the operation.
        return false !== ($operation->getExtraProperties()['csrf'] ?? true);
    }
}
