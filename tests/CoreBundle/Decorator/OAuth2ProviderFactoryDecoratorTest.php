<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Decorator;

use Chamilo\CoreBundle\Decorator\OAuth2ProviderFactoryDecorator;
use Chamilo\CoreBundle\Helpers\AccessUrlHelper;
use Chamilo\CoreBundle\Helpers\AuthenticationConfigHelper;
use Generator;
use KnpU\OAuth2ClientBundle\DependencyInjection\ProviderFactory;
use League\OAuth2\Client\Provider\Facebook;
use League\OAuth2\Client\Provider\GenericProvider;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Stevenmaguire\OAuth2\Client\Provider\Keycloak;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use TheNetworg\OAuth2\Client\Provider\Azure;

/**
 * The firewall creates the client of every provider on each request. A provider missing from
 * authentication.yaml must not break the platform, the login page included.
 */
final class OAuth2ProviderFactoryDecoratorTest extends TestCase
{
    private const array PROVIDERS = [
        'generic' => GenericProvider::class,
        'facebook' => Facebook::class,
        'keycloak' => Keycloak::class,
        'azure' => Azure::class,
    ];

    #[DataProvider('declaredProvider')]
    public function testEveryProviderIsCreatedWhenOnlyOneIsDeclared(string $declared): void
    {
        $factory = $this->createFactory([$declared => ['enabled' => true]]);

        foreach (self::PROVIDERS as $class) {
            // knpu_oauth2_client.yaml always gives this default to Facebook.
            $options = Facebook::class === $class ? ['graphApiVersion' => 'v27.0'] : [];

            self::assertInstanceOf($class, $factory->createProvider($class, $options, 'chamilo_check'));
        }
    }

    /**
     * @psalm-return Generator<string, list{string}, mixed, void>
     */
    public static function declaredProvider(): Generator
    {
        foreach (array_keys(self::PROVIDERS) as $name) {
            yield $name => [$name];
        }
    }

    private function createFactory(array $oauth2): OAuth2ProviderFactoryDecorator
    {
        $urlGenerator = $this->createStub(UrlGeneratorInterface::class);
        $urlGenerator->method('generate')->willReturn('https://chamilo.example/check');

        return new OAuth2ProviderFactoryDecorator(
            new ProviderFactory($urlGenerator),
            new AuthenticationConfigHelper(
                new ParameterBag(['authentication' => ['default' => ['oauth2' => $oauth2]]]),
                $this->createStub(AccessUrlHelper::class)
            )
        );
    }
}
