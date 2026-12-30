<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Helpers;

use Chamilo\CoreBundle\Helpers\AccessUrlHelper;
use Chamilo\CoreBundle\Helpers\AuthenticationConfigHelper;
use Chamilo\CoreBundle\Repository\Node\AccessUrlRepository;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * The "route" option of authentication.yaml: a method that declares one is offered on that page of the platform
 * only. The server serves the page only for a declared route, and the standard login page must never force or
 * redirect to a method it does not offer, otherwise the standard page would lead to the routed method anyway.
 */
final class AuthenticationLoginRouteTest extends TestCase
{
    public function testADeclaredRouteLeadsToItsMethod(): void
    {
        $helper = $this->createHelper([
            'oauth2' => [
                'azure' => ['enabled' => true, 'route' => 'gestionnaire'],
                'keycloak' => ['enabled' => true],
            ],
        ]);

        $this->assertSame(['gestionnaire' => 'azure'], $helper->getLoginRoutes());
        $this->assertTrue($helper->hasLoginRoute('azure'));
        $this->assertFalse($helper->hasLoginRoute('keycloak'));
    }

    public function testSurroundingSlashesAreDropped(): void
    {
        $helper = $this->createHelper([
            'oauth2' => ['azure' => ['enabled' => true, 'route' => ' /gestionnaire/ ']],
        ]);

        $this->assertSame(['gestionnaire' => 'azure'], $helper->getLoginRoutes());
    }

    /**
     * A route of several segments could shadow a deeper page of the platform, and anything else cannot be a path.
     */
    public function testARouteThatIsNotOneSegmentIsIgnored(): void
    {
        $helper = $this->createHelper([
            'oauth2' => [
                'azure' => ['enabled' => true, 'route' => 'admin/staff'],
                'keycloak' => ['enabled' => true, 'route' => 'staff login'],
                'facebook' => ['enabled' => true, 'route' => ''],
            ],
        ]);

        $this->assertSame([], $helper->getLoginRoutes());
    }

    public function testADisabledMethodHasNoRoute(): void
    {
        $helper = $this->createHelper([
            'oauth2' => ['azure' => ['enabled' => false, 'route' => 'gestionnaire']],
            'ldap' => ['enabled' => false, 'route' => 'annuaire'],
        ]);

        $this->assertSame([], $helper->getLoginRoutes());
    }

    public function testLdapCanHaveItsOwnRoute(): void
    {
        $helper = $this->createHelper([
            'ldap' => ['enabled' => true, 'route' => 'annuaire'],
        ]);

        $this->assertSame(['annuaire' => 'ldap'], $helper->getLoginRoutes());
    }

    /**
     * The client case: the home page offers Azure only, and the local accounts sign in on their own page.
     */
    public function testTheLocalLoginFormCanHaveItsOwnRoute(): void
    {
        $helper = $this->createHelper([
            'platform' => ['route' => 'interimaire'],
            'oauth2' => ['azure' => ['enabled' => true]],
        ]);

        $this->assertSame(['interimaire' => 'platform'], $helper->getLoginRoutes());
        $this->assertTrue($helper->hasLoginRoute('platform'));
        $this->assertFalse($helper->hasLoginRoute('azure'));
    }

    /**
     * The local form is always available, so it keeps its route over any other method declaring the same one.
     */
    public function testTheLocalLoginFormKeepsARouteThatAnotherMethodAlsoDeclares(): void
    {
        $helper = $this->createHelper([
            'platform' => ['route' => 'interimaire'],
            'oauth2' => ['azure' => ['enabled' => true, 'route' => 'interimaire']],
        ]);

        $this->assertSame(['interimaire' => 'platform'], $helper->getLoginRoutes());
    }

    public function testAnEmptyRouteLeavesTheLocalLoginFormOnTheStandardPage(): void
    {
        $helper = $this->createHelper([
            'platform' => ['route' => ''],
            'oauth2' => ['azure' => ['enabled' => true]],
        ]);

        $this->assertSame([], $helper->getLoginRoutes());
        $this->assertFalse($helper->hasLoginRoute('platform'));
    }

    public function testTheFirstMethodKeepsARouteDeclaredTwice(): void
    {
        $helper = $this->createHelper([
            'oauth2' => [
                'azure' => ['enabled' => true, 'route' => 'gestionnaire'],
                'keycloak' => ['enabled' => true, 'route' => 'gestionnaire'],
            ],
        ]);

        $this->assertSame(['gestionnaire' => 'azure'], $helper->getLoginRoutes());
    }

    public function testAMethodWithARouteIsNeverForcedOnTheStandardLoginPage(): void
    {
        $helper = $this->createHelper([
            'oauth2' => [
                'azure' => ['enabled' => true, 'force_as_login_method' => true, 'route' => 'gestionnaire'],
                'keycloak' => ['enabled' => true, 'force_as_login_method' => true],
            ],
        ]);

        $this->assertSame('keycloak', $helper->getForcedLoginMethod());
    }

    public function testLdapWithARouteIsNeverForcedOnTheStandardLoginPage(): void
    {
        $helper = $this->createHelper([
            'ldap' => ['enabled' => true, 'force_as_login_method' => true, 'route' => 'annuaire'],
        ]);

        $this->assertNull($helper->getForcedLoginMethod());
    }

    public function testAMethodWithARouteNeverTakesOverTheOtherPages(): void
    {
        $helper = $this->createHelper([
            'oauth2' => [
                'azure' => ['enabled' => true, 'force_redirect' => true, 'route' => 'gestionnaire'],
            ],
        ]);

        $this->assertNull($helper->getForcedRedirectProvider());
    }

    public function testWithoutARouteTheForcedOptionsKeepWorking(): void
    {
        $helper = $this->createHelper([
            'oauth2' => [
                'azure' => ['enabled' => true, 'force_as_login_method' => true, 'force_redirect' => true],
            ],
        ]);

        $this->assertSame('azure', $helper->getForcedLoginMethod());
        $this->assertSame(['name' => 'azure', 'skip' => []], $helper->getForcedRedirectProvider());
    }

    private function createHelper(array $authSources): AuthenticationConfigHelper
    {
        return new AuthenticationConfigHelper(
            new ParameterBag(['authentication' => ['default' => $authSources]]),
            new AccessUrlHelper($this->createStub(AccessUrlRepository::class), new RequestStack())
        );
    }
}
