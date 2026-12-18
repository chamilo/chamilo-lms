<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Security\Authorization\Voter;

use Chamilo\CoreBundle\Entity\AccessUrl;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Helpers\AccessUrlHelper;
use Chamilo\CoreBundle\Helpers\AccessUrlScopeHelper;
use Chamilo\CoreBundle\Helpers\StudentViewHelper;
use Chamilo\CoreBundle\Repository\Node\AccessUrlRepository;
use Chamilo\CoreBundle\Security\Authorization\Voter\GdprAdministrationVoter;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\VoterInterface;

final class GdprAdministrationVoterTest extends TestCase
{
    #[DataProvider('cases')]
    public function testAccess(string $attribute, array $roles, int $portals, bool $unrestricted, bool $targetMember, bool $sharedTarget, bool $targetAdmin, bool $disabled, bool $allowed): void
    {
        $actor = (new User())->setRoles($roles)->setActive(1);
        (new ReflectionProperty(User::class, 'id'))->setValue($actor, 123);
        $target = (new User())->setRoles($targetAdmin ? ['ROLE_ADMIN'] : ['ROLE_STUDENT'])->setActive(1);
        (new ReflectionProperty(User::class, 'id'))->setValue($target, 456);
        $url = (new AccessUrl())->setUrl('https://portal.example.test/')->setActive(1);
        (new ReflectionProperty(AccessUrl::class, 'id'))->setValue($url, 1);
        $urls = $this->createStub(AccessUrlRepository::class);
        $urls->method('count')->willReturn($portals);
        $urls->method('getFirstId')->willReturn(1);
        $urls->method('find')->willReturn($url);
        $urls->method('isUrlActiveForUser')->willReturnCallback(static fn (AccessUrl $url, User $user): bool => $user === $actor || $targetMember);
        $db = $this->createStub(Connection::class);
        $db->method('fetchOne')->willReturnCallback(static fn (string $sql): mixed => str_contains($sql, 'parent_id') ? ($unrestricted ? 1 : false) : ($sharedTarget ? 1 : false));
        $settings = $this->createStub(SettingsManager::class);
        $settings->method('getSetting')->willReturn($disabled ? 'true' : 'false');
        $view = $this->createStub(StudentViewHelper::class);
        $view->method('isActive')->willReturn(false);
        $token = $this->createStub(TokenInterface::class);
        $token->method('getUser')->willReturn($actor);
        $requests = new RequestStack();
        $requests->push(Request::create('https://portal.example.test/'));
        $voter = new GdprAdministrationVoter($urls, new AccessUrlHelper($urls, $requests), new AccessUrlScopeHelper($db), $view, $requests, $settings, $db);
        $subject = GdprAdministrationVoter::MANAGE_USER === $attribute ? $target : null;
        self::assertSame($allowed ? VoterInterface::ACCESS_GRANTED : VoterInterface::ACCESS_DENIED, $voter->vote($token, $subject, [$attribute]));
    }

    public static function cases(): iterable
    {
        $view = GdprAdministrationVoter::VIEW;
        $shared = GdprAdministrationVoter::SHARED;
        $manage = GdprAdministrationVoter::MANAGE_USER;

        yield 'single portal admin' => [$view, ['ROLE_ADMIN'], 1, false, true, false, false, false, true];

        yield 'student' => [$view, ['ROLE_STUDENT'], 1, false, true, false, false, false, false];

        yield 'GDPR disabled' => [$view, ['ROLE_ADMIN'], 1, false, true, false, false, true, false];

        yield 'portal-local user' => [$manage, ['ROLE_ADMIN'], 2, false, true, false, false, false, true];

        yield 'foreign user' => [$manage, ['ROLE_ADMIN'], 2, false, false, false, false, false, false];

        yield 'shared user' => [$manage, ['ROLE_ADMIN'], 2, false, true, true, false, false, false];

        yield 'protected administrator' => [$manage, ['ROLE_GLOBAL_ADMIN'], 2, true, true, true, true, false, false];

        yield 'unrestricted admin and shared user' => [$manage, ['ROLE_GLOBAL_ADMIN'], 2, true, true, true, false, false, true];

        yield 'portal admin cannot access shared exchange records' => [$shared, ['ROLE_ADMIN'], 2, false, true, false, false, false, false];

        yield 'unrestricted admin can access shared exchange records' => [$shared, ['ROLE_GLOBAL_ADMIN'], 2, true, true, false, false, false, true];
    }
}
