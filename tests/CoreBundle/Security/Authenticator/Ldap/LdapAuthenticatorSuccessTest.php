<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Security\Authenticator\Ldap;

use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Security\Authenticator\Ldap\LdapAuthenticator;
use Chamilo\Tests\ChamiloTestTrait;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

use const JSON_THROW_ON_ERROR;

/**
 * An LDAP login ends in the same controller as a password login: it must open the session, and the codes of the
 * second factor must have the same limit of attempts.
 */
final class LdapAuthenticatorSuccessTest extends KernelTestCase
{
    use ChamiloTestTrait;

    public function testAnLdapUserIsLoggedIn(): void
    {
        $user = $this->createUser('ldap_success');
        self::assertInstanceOf(User::class, $user);

        self::assertSame(Response::HTTP_OK, $this->succeed($user, [])->getStatusCode());
        self::assertNotNull(self::getContainer()->get('security.token_storage')->getToken());
    }

    public function testTheSecondFactorOfAnLdapUserHasALimitOfAttempts(): void
    {
        $user = $this->createUser('ldap_limited');
        self::assertInstanceOf(User::class, $user);
        $user->setMfaEnabled(true);
        $this->getEntityManager()->flush();

        $limiter = self::getContainer()->get('limiter.two_factor_challenge')->create((string) $user->getId());
        $limiter->reset();

        try {
            $limiter->consume(5);
            $response = $this->succeed($user, ['totp' => '000000']);
        } finally {
            $limiter->reset();
        }

        self::assertSame(Response::HTTP_TOO_MANY_REQUESTS, $response->getStatusCode());
        self::assertNull(self::getContainer()->get('security.token_storage')->getToken());
    }

    /**
     * @param array<string, string> $body
     */
    private function succeed(User $user, array $body): Response
    {
        $container = self::getContainer();
        $request = Request::create('/login/ldap/check', 'POST', content: json_encode($body, JSON_THROW_ON_ERROR));
        $request->setSession(new Session(new MockArraySessionStorage()));
        $container->get('request_stack')->push($request);

        $token = new UsernamePasswordToken($user, 'main', $user->getRoles());
        $container->get('security.token_storage')->setToken($token);

        $response = $container->get(LdapAuthenticator::class)->onAuthenticationSuccess($request, $token, 'main');
        self::assertInstanceOf(Response::class, $response);

        return $response;
    }
}
