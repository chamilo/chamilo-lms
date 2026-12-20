<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Security\Authorization\Voter;

use Chamilo\CoreBundle\Entity\AccessUrl;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Helpers\AccessUrlHelper;
use Chamilo\CoreBundle\Helpers\AccessUrlScopeHelper;
use Chamilo\CoreBundle\Helpers\StudentViewHelper;
use Chamilo\CoreBundle\Repository\Node\AccessUrlRepository;
use Chamilo\CoreBundle\Security\Authorization\Voter\SecurityReportVoter;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\VoterInterface;

final class SecurityReportVoterTest extends TestCase
{
    #[DataProvider('accessCases')]
    public function testReportAccess(array $roles, int $portals, bool $unrestricted, bool $member, bool $active, bool $studentView, bool $matchingHost, bool $allowed): void
    {
        $actor = (new User())->setRoles($roles)->setActive($active ? 1 : 0);
        (new ReflectionProperty(User::class, 'id'))->setValue($actor, 123);
        $url = (new AccessUrl())->setUrl('https://portal.example.test/')->setActive(1);
        (new ReflectionProperty(AccessUrl::class, 'id'))->setValue($url, 1);
        $urls = $this->createStub(AccessUrlRepository::class);
        $urls->method('count')->willReturn($portals);
        $urls->method('getFirstId')->willReturn(1);
        $urls->method('find')->willReturn($url);
        $urls->method('isUrlActiveForUser')->willReturn($member);
        $db = $this->createStub(Connection::class);
        $db->method('fetchOne')->willReturn($unrestricted ? 1 : false);
        $view = $this->createStub(StudentViewHelper::class);
        $view->method('isActive')->willReturn($studentView);
        $token = $this->createStub(TokenInterface::class);
        $token->method('getUser')->willReturn($actor);
        $requests = new RequestStack();
        $requests->push(Request::create($matchingHost ? 'https://portal.example.test/' : 'https://other.example.test/'));
        $voter = new SecurityReportVoter($urls, new AccessUrlScopeHelper($db), $view, new AccessUrlHelper($urls, $requests), $requests);
        self::assertSame($allowed ? VoterInterface::ACCESS_GRANTED : VoterInterface::ACCESS_DENIED, $voter->vote($token, null, [SecurityReportVoter::VIEW]));
    }

    public static function accessCases(): iterable
    {
        yield 'single portal admin' => [['ROLE_ADMIN'], 1, false, true, true, false, true, true];

        yield 'single portal non-member' => [['ROLE_ADMIN'], 1, false, false, true, false, true, false];

        yield 'multiportal admin' => [['ROLE_ADMIN'], 2, true, true, true, false, true, false];

        yield 'unrestricted global admin' => [['ROLE_GLOBAL_ADMIN'], 2, true, true, true, false, true, true];

        yield 'scoped global admin' => [['ROLE_GLOBAL_ADMIN'], 2, false, true, true, false, true, false];

        yield 'student' => [['ROLE_STUDENT'], 1, true, true, true, false, true, false];

        yield 'inactive admin' => [['ROLE_GLOBAL_ADMIN'], 2, true, true, false, false, true, false];

        yield 'student view' => [['ROLE_GLOBAL_ADMIN'], 2, true, true, true, true, true, false];

        yield 'unknown host' => [['ROLE_GLOBAL_ADMIN'], 2, true, true, true, false, false, false];
    }
}
