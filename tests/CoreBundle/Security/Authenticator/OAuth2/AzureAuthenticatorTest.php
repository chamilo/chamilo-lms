<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Security\Authenticator\OAuth2;

use Chamilo\CoreBundle\Helpers\AzureAuthenticatorHelper;
use Chamilo\CoreBundle\Security\Authenticator\OAuth2\AbstractAuthenticator;
use Chamilo\CoreBundle\Security\Authenticator\OAuth2\AzureAuthenticator;
use KnpU\OAuth2ClientBundle\Client\OAuth2ClientInterface;
use League\OAuth2\Client\Token\AccessToken;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use ReflectionClass;
use ReflectionMethod;
use ReflectionProperty;
use Symfony\Component\Security\Core\Exception\AuthenticationException;

/**
 * A multi-tenant Azure app accepts tokens from any directory, whose mail claim is not
 * verified (nOAuth). The login must stop before it reads any claim.
 */
final class AzureAuthenticatorTest extends TestCase
{
    #[DataProvider('multiTenantProvider')]
    public function testMultiTenantConfigurationIsRejected(?string $tenant): void
    {
        $helper = (new ReflectionClass(AzureAuthenticatorHelper::class))->newInstanceWithoutConstructor();
        (new ReflectionProperty($helper, 'providerParams'))->setValue($helper, ['tenant' => $tenant]);

        $client = $this->createMock(OAuth2ClientInterface::class);
        $client->expects(self::never())->method('getOAuth2Provider');

        $authenticator = (new ReflectionClass(AzureAuthenticator::class))->newInstanceWithoutConstructor();
        (new ReflectionProperty(AzureAuthenticator::class, 'azureHelper'))->setValue($authenticator, $helper);
        (new ReflectionProperty(AbstractAuthenticator::class, 'logger'))->setValue($authenticator, new NullLogger());
        (new ReflectionProperty(AbstractAuthenticator::class, 'client'))->setValue($authenticator, $client);

        $this->expectException(AuthenticationException::class);

        (new ReflectionMethod($authenticator, 'userLoader'))
            ->invoke($authenticator, new AccessToken(['access_token' => 'token']))
        ;
    }

    /**
     * @return iterable<string, array{?string}>
     */
    public static function multiTenantProvider(): iterable
    {
        yield 'common' => ['common'];

        yield 'organizations' => ['organizations'];

        yield 'consumers' => ['consumers'];

        yield 'empty' => [''];

        yield 'null' => [null];
    }
}
