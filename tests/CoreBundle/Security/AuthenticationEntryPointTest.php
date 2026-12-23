<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Security;

use Chamilo\CoreBundle\Exception\ActiveSessionException;
use Chamilo\CoreBundle\Helpers\ForcedLoginRedirectHelper;
use Chamilo\CoreBundle\Security\AuthenticationEntryPoint;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * A login rejected because of another active session is not an anonymous visit: the user has valid
 * credentials, so asking them to log in again explains nothing.
 */
final class AuthenticationEntryPointTest extends TestCase
{
    private const string MESSAGE = 'This user already has an active session.';

    public function testActiveSessionIsNeverSentBackToTheForcedProvider(): void
    {
        $request = $this->createRequest();

        $response = $this->createEntryPoint()->start($request, new ActiveSessionException());

        self::assertSame('/login?skipForcedRedirect=1', $response->headers->get('Location'));
        self::assertSame([self::MESSAGE], $request->getSession()->getFlashBag()->get('error'));
    }

    public function testActiveSessionIsExplainedToTheLoginForm(): void
    {
        $request = $this->createRequest();
        $request->headers->set('Accept', 'application/json');

        $response = $this->createEntryPoint()->start($request, new ActiveSessionException());

        self::assertSame(401, $response->getStatusCode());
        self::assertSame(['error' => self::MESSAGE], json_decode((string) $response->getContent(), true));
    }

    public function testAnonymousVisitorStillGoesToTheForcedProvider(): void
    {
        $response = $this->createEntryPoint()->start($this->createRequest(), new AuthenticationException());

        self::assertSame('/connect/keycloak', $response->headers->get('Location'));
    }

    private function createRequest(): Request
    {
        $request = Request::create('/courses');
        $request->setSession(new Session(new MockArraySessionStorage()));

        return $request;
    }

    private function createEntryPoint(): AuthenticationEntryPoint
    {
        $urlGenerator = $this->createStub(UrlGeneratorInterface::class);
        $urlGenerator->method('generate')->willReturnCallback(
            static fn (string $name, array $parameters = []): string => rtrim('/'.$name.'?'.http_build_query($parameters), '?')
        );
        $forcedRedirect = $this->createStub(ForcedLoginRedirectHelper::class);
        $forcedRedirect->method('resolveRedirectUrl')->willReturn('/connect/keycloak');
        $translator = $this->createStub(TranslatorInterface::class);
        $translator->method('trans')->willReturnArgument(0);

        return new AuthenticationEntryPoint($urlGenerator, $forcedRedirect, $translator);
    }
}
