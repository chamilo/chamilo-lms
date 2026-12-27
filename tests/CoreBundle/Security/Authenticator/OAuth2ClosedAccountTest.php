<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Security\Authenticator;

use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Repository\Node\UserRepository;
use Chamilo\CoreBundle\Security\Authenticator\OAuth2\AbstractAuthenticator;
use Chamilo\CoreBundle\Security\Authenticator\OAuth2\KeycloakAuthenticator;
use Chamilo\Tests\ChamiloTestTrait;
use Doctrine\ORM\EntityManagerInterface;
use KnpU\OAuth2ClientBundle\Client\OAuth2ClientInterface;
use League\OAuth2\Client\Token\AccessToken;
use ReflectionProperty;
use Stevenmaguire\OAuth2\Client\Provider\KeycloakResourceOwner;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The provider vouches for the identity only: the platform decides whether the account is open.
 */
final class OAuth2ClosedAccountTest extends WebTestCase
{
    use ChamiloTestTrait;

    private const string USERNAME = 'oauth2_closed';

    public function testAClosedAccountIsRefused(): void
    {
        $client = self::createClient();
        // The firewall must keep the authenticator that holds the stubbed provider client.
        $client->disableReboot();
        $provider = $this->createStub(OAuth2ClientInterface::class);
        $provider->method('getAccessToken')->willReturn(new AccessToken(['access_token' => 'token']));
        $provider->method('fetchUserFromToken')->willReturn(new KeycloakResourceOwner([
            'sub' => 'subject-closed',
            'preferred_username' => self::USERNAME,
            'email' => self::USERNAME.'@example.com',
            'given_name' => 'Some',
            'family_name' => 'One',
        ]));
        (new ReflectionProperty(AbstractAuthenticator::class, 'client'))
            ->setValue(self::getContainer()->get(KeycloakAuthenticator::class), $provider)
        ;

        $client->request('GET', '/connect/keycloak/check');
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->clear();
        $user = self::getContainer()->get(UserRepository::class)->findOneBy(['username' => self::USERNAME]);
        self::assertInstanceOf(User::class, $user);
        $client->request('GET', '/api/users/'.$user->getId());
        self::assertResponseIsSuccessful();

        $user = $em->find(User::class, $user->getId());
        $user->setActive(User::INACTIVE);
        $em->flush();
        $client->getCookieJar()->clear();
        $client->request('GET', '/connect/keycloak/check');

        $client->request('GET', '/api/users/'.$user->getId());
        self::assertResponseStatusCodeSame(401);
    }
}
