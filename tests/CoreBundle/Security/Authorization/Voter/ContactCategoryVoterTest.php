<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Security\Authorization\Voter;

use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Helpers\AccessUrlScopeHelper;
use Chamilo\CoreBundle\Helpers\StudentViewHelper;
use Chamilo\CoreBundle\Repository\Node\AccessUrlRepository;
use Chamilo\CoreBundle\Security\Authorization\Voter\ContactCategoryVoter;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\VoterInterface;

final class ContactCategoryVoterTest extends TestCase
{
    #[DataProvider('accessCases')]
    public function testSharedCategoryAccess(array $roles, int $portals, bool $unrestricted, bool $active, bool $studentView, bool $allowed): void
    {
        $actor = (new User())->setRoles($roles)->setActive($active ? 1 : 0);
        (new ReflectionProperty(User::class, 'id'))->setValue($actor, 123);
        $token = $this->createStub(TokenInterface::class);
        $token->method('getUser')->willReturn($actor);
        $urls = $this->createStub(AccessUrlRepository::class);
        $urls->method('count')->willReturn($portals);
        $db = $this->createStub(Connection::class);
        $db->method('fetchOne')->willReturn($unrestricted ? 1 : false);
        $view = $this->createStub(StudentViewHelper::class);
        $view->method('isActive')->willReturn($studentView);
        $voter = new ContactCategoryVoter($urls, new AccessUrlScopeHelper($db), $view);

        self::assertSame(
            $allowed ? VoterInterface::ACCESS_GRANTED : VoterInterface::ACCESS_DENIED,
            $voter->vote($token, null, [ContactCategoryVoter::MANAGE])
        );
        self::assertSame(VoterInterface::ACCESS_ABSTAIN, $voter->vote($token, null, ['UNRELATED_ATTRIBUTE']));
    }

    public static function accessCases(): iterable
    {
        yield 'single portal administrator' => [['ROLE_ADMIN'], 1, false, true, false, true];

        yield 'multiportal administrator' => [['ROLE_ADMIN'], 2, true, true, false, false];

        yield 'unrestricted global administrator' => [['ROLE_GLOBAL_ADMIN'], 2, true, true, false, true];

        yield 'scoped global administrator' => [['ROLE_GLOBAL_ADMIN'], 2, false, true, false, false];

        yield 'session manager' => [['ROLE_SESSION_MANAGER'], 1, true, true, false, false];

        yield 'student' => [['ROLE_STUDENT'], 1, true, true, false, false];

        yield 'inactive administrator' => [['ROLE_GLOBAL_ADMIN'], 2, true, false, false, false];

        yield 'student view' => [['ROLE_GLOBAL_ADMIN'], 2, true, true, true, false];
    }
}
