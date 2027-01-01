<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\EventListener;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Post;
use ApiPlatform\Metadata\Resource\Factory\ResourceMetadataCollectionFactoryInterface;
use ApiPlatform\Metadata\Resource\ResourceMetadataCollection;
use Chamilo\CoreBundle\EventListener\CsrfProtectionListener;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/**
 * Guards the central CSRF gate that replaced the per-endpoint manual checks.
 *
 * The point of each case is *why* a request is or is not validated: requests
 * without a session cookie cannot be forged cross-site, so validating them
 * would only break non-browser clients; requests that do carry one must never
 * slip through, whichever route they target.
 */
final class CsrfProtectionListenerTest extends TestCase
{
    private const RESOURCE_CLASS = 'App\Entity\Dummy';
    private const OPERATION_NAME = 'dummy_post';

    public function testSafeMethodIsNeverValidated(): void
    {
        // A GET cannot be a CSRF write, and validating it would reject
        // legitimate top-level navigations that carry no Origin.
        $this->assertPasses($this->apiRequest('GET'));
    }

    public function testSubRequestIsIgnored(): void
    {
        $this->assertPasses($this->apiRequest('POST'), HttpKernelInterface::SUB_REQUEST);
    }

    public function testRequestWithoutSessionCookieIsNotValidated(): void
    {
        // No ambient credentials means no CSRF surface. Validating here would
        // break mobile apps, integrations and the Bearer-based test client.
        $this->assertPasses($this->apiRequest('POST', false));
    }

    public function testBearerAuthenticatedRequestIsNotValidated(): void
    {
        $request = $this->apiRequest('POST');
        $request->headers->set('Authorization', 'Bearer some.jwt.token');

        $this->assertPasses($request);
    }

    public function testWebserviceApiKeyIsTreatedAsExplicitCredentials(): void
    {
        // Server-to-server integrations authenticating with X-Chamilo-Api-Key
        // set a header a cross-site page cannot forge.
        $request = $this->apiRequest('POST');
        $request->headers->set('X-Chamilo-Api-Key', 'an-integration-key');

        $this->assertPasses($request);
    }

    public function testEmptyAuthorizationHeaderStillGetsValidated(): void
    {
        // Apache + PHP-FPM forwards Authorization as an empty string.
        $request = $this->apiRequest('POST');
        $request->headers->set('Authorization', '');

        $this->assertRejected($request);
    }

    public function testRequestWithNoResolvedRouteIsNotValidated(): void
    {
        $this->assertPasses($this->sessionRequest('POST', '/main/admin/user_list.php', null));
    }

    public function testLegacyScriptResolvedToTheIndexRouteIsValidated(): void
    {
        $this->assertRejected($this->legacyRequest('/main/admin/user_list.php', '', 'index'));
    }

    public function testRoutedControllerOutsideApiIsValidated(): void
    {
        $this->assertRejected($this->sessionRequest('POST', '/resources/lp/1/advanced-access/user'));
    }

    public function testExcludedRouteIsNotValidated(): void
    {
        // LTI Deep Linking returns the user through a cross-site form post.
        $this->assertPasses($this->sessionRequest('POST', '/courses/1/lti/item_return', 'chamilo_lti_return_item'));
    }

    public function testExcludedRouteNameInThePathOfALegacyScriptIsValidated(): void
    {
        $request = $this->legacyRequest(
            '/main/admin/user_list.php',
            '/courses/1/lti/item_return',
            'chamilo_lti_return_item'
        );
        $request->request->set('load_legacy', true);

        $this->assertRejected($request);
    }

    public function testExcludedLegacyScriptIsNotValidated(): void
    {
        $this->assertPasses($this->legacyRequest('/plugin/ImsLti/auth.php', '', 'index'));
        $this->assertPasses($this->legacyRequest('/lms/plugin/LtiProvider/tool/start.php', '', 'index'));
    }

    public function testExcludedScriptNameInThePathInfoIsValidated(): void
    {
        $this->assertRejected(
            $this->legacyRequest('/main/admin/user_list.php', '/plugin/ImsLti/auth.php', 'index')
        );
    }

    public function testPlainControllerUnderApiIsValidated(): void
    {
        $this->assertRejected($this->sessionRequest('POST', '/api/ticket/admin/projects'));
    }

    public function testPlainControllerUnderApiCannotOptOut(): void
    {
        // Only API Platform operations can opt out, since only they have
        // metadata to declare it on.
        $this->assertRejected(
            $this->sessionRequest('POST', '/api/ticket/admin/projects'),
            ['csrf' => false]
        );
    }

    public function testOperationOptedOutIsNotValidated(): void
    {
        $this->assertPasses($this->apiRequest('POST'), HttpKernelInterface::MAIN_REQUEST, ['csrf' => false]);
    }

    public function testLegacyAjaxEndpointIsValidated(): void
    {
        $this->assertRejected($this->sessionRequest('POST', '/main/inc/ajax/course.ajax.php', null));
    }

    /**
     * @dataProvider originHeaders
     *
     * @param array<string, string> $headers
     */
    public function testOrigin(array $headers, bool $accepted): void
    {
        $request = $this->apiRequest('POST');
        $request->headers->add($headers);

        if ($accepted) {
            $this->assertPasses($request);

            return;
        }

        $this->assertRejected($request);
    }

    /**
     * @return iterable<string, array{array<string, string>, bool}>
     */
    public static function originHeaders(): iterable
    {
        yield 'fetch metadata, this site' => [['Sec-Fetch-Site' => 'same-origin'], true];

        yield 'fetch metadata, same domain' => [['Sec-Fetch-Site' => 'same-site'], false];

        yield 'fetch metadata wins over origin' => [
            ['Sec-Fetch-Site' => 'cross-site', 'Origin' => 'http://localhost'],
            false,
        ];

        yield 'origin of this site' => [['Origin' => 'http://localhost'], true];

        yield 'referer of this site' => [['Referer' => 'http://localhost/courses'], true];

        yield 'other origin' => [['Origin' => 'https://evil.example'], false];

        yield 'host that starts alike' => [['Origin' => 'http://localhost.evil.example'], false];

        yield 'opaque origin' => [['Origin' => 'null'], false];

        yield 'no header' => [[], false];
    }

    public function testRejectionIsOnlyLoggedWhenNotEnforcing(): void
    {
        // The log-only mode is what lets a deployment discover legitimate
        // clients that would be rejected, before anyone starts getting 403s.
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('warning');

        $this->listen($this->apiRequest('POST'), HttpKernelInterface::MAIN_REQUEST, [], false, $logger);
    }

    /**
     * @param array<string, mixed> $extraProperties
     */
    private function assertPasses(
        Request $request,
        int $requestType = HttpKernelInterface::MAIN_REQUEST,
        array $extraProperties = [],
    ): void {
        $this->listen($request, $requestType, $extraProperties);

        $this->addToAssertionCount(1);
    }

    /**
     * @param array<string, mixed> $extraProperties
     */
    private function assertRejected(Request $request, array $extraProperties = []): void
    {
        try {
            $this->listen($request, HttpKernelInterface::MAIN_REQUEST, $extraProperties);
        } catch (AccessDeniedHttpException) {
            $this->addToAssertionCount(1);

            return;
        }

        self::fail('The request was not rejected.');
    }

    /**
     * @param array<string, mixed> $extraProperties
     */
    private function listen(
        Request $request,
        int $requestType,
        array $extraProperties,
        bool $enforce = true,
        ?LoggerInterface $logger = null,
    ): void {
        $listener = new CsrfProtectionListener(
            $this->metadataFactory($extraProperties),
            $logger ?? new NullLogger(),
            $enforce
        );

        $listener->onKernelRequest(new RequestEvent(
            $this->createStub(HttpKernelInterface::class),
            $request,
            $requestType
        ));
    }

    /**
     * A script the web server runs itself, as global.inc.php sees it.
     */
    private function legacyRequest(string $script, string $pathInfo, string $route): Request
    {
        $request = $this->sessionRequest('POST', $script.$pathInfo, $route);
        $request->server->set('SCRIPT_NAME', $script);

        return $request;
    }

    private function metadataFactory(array $extraProperties): ResourceMetadataCollectionFactoryInterface
    {
        $collection = new ResourceMetadataCollection(self::RESOURCE_CLASS, [
            new ApiResource(operations: [
                self::OPERATION_NAME => new Post(extraProperties: $extraProperties),
            ]),
        ]);

        $factory = $this->createStub(ResourceMetadataCollectionFactoryInterface::class);
        $factory->method('create')->willReturn($collection);

        return $factory;
    }

    private function apiRequest(string $method, bool $withSession = true): Request
    {
        $request = $withSession
            ? $this->sessionRequest($method, '/api/dummies')
            : Request::create('/api/dummies', $method);

        $request->attributes->set('_api_resource_class', self::RESOURCE_CLASS);
        $request->attributes->set('_api_operation_name', self::OPERATION_NAME);

        return $request;
    }

    /**
     * Builds a request carrying a session cookie, which is what makes it a
     * CSRF candidate in the first place.
     *
     * The _route attribute stands for what RouterListener sets at priority 32,
     * before this listener runs: its presence is what separates a routed
     * request from a legacy page the web server executed on its own. Pass null
     * to simulate the latter.
     */
    private function sessionRequest(string $method, string $uri, ?string $route = 'a_resolved_route'): Request
    {
        $request = Request::create($uri, $method);
        $session = new Session(new MockArraySessionStorage());

        $request->setSession($session);
        $request->cookies->set($session->getName(), 'a-session-id');

        if (null !== $route) {
            $request->attributes->set('_route', $route);
        }

        return $request;
    }
}
