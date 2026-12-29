<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\EventSubscriber;

use ApiPlatform\Metadata\Get;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\EventSubscriber\WebserviceAdminOnlyApiSubscriber;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\HttpKernelInterface;

final class WebserviceAdminOnlyApiSubscriberTest extends TestCase
{
    public function testAForeignKeyHeaderDoesNotChangeAnAuthenticatedRequest(): void
    {
        $request = $this->handle("is_granted('ROLE_ADMIN')", false);

        $this->assertNull($request->attributes->get('_chamilo_webservice_api_key'));
    }

    public function testTheOwnKeyMarksAnOperationOpenToEveryone(): void
    {
        $request = $this->handle("is_granted('ROLE_USER')", true);

        $this->assertTrue($request->attributes->get('_chamilo_webservice_api_key'));
    }

    public function testTheOwnKeyIsRefusedOnAnAdminOnlyOperationWhenTheSettingIsOff(): void
    {
        $this->expectException(AccessDeniedHttpException::class);

        $this->handle("is_granted('ROLE_ADMIN')", true);
    }

    private function handle(string $operationSecurity, bool $keyMatches): Request
    {
        $user = $this->createStub(User::class);
        $user->method('getId')->willReturn(7);
        $user->method('isActive')->willReturn(true);

        $security = $this->createStub(Security::class);
        $security->method('getUser')->willReturn($user);

        $repository = $this->createStub(EntityRepository::class);
        $repository->method('findOneBy')->willReturn($keyMatches ? $user : null);
        $entityManager = $this->createStub(EntityManagerInterface::class);
        $entityManager->method('getRepository')->willReturn($repository);

        $settings = $this->createStub(SettingsManager::class);
        $settings->method('getSetting')->willReturn('false');

        $request = Request::create('/api/users');
        $request->headers->set('X-Chamilo-Api-Key', 'some-key');
        $request->attributes->set('_api_operation', new Get(security: $operationSecurity));

        (new WebserviceAdminOnlyApiSubscriber($settings, $entityManager, $security))->onKernelController(
            new ControllerEvent(
                $this->createStub(HttpKernelInterface::class),
                static fn () => null,
                $request,
                HttpKernelInterface::MAIN_REQUEST
            )
        );

        return $request;
    }
}
