<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Security\Authorization\Voter;

use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Helpers\AccessUrlScopeHelper;
use Chamilo\CoreBundle\Helpers\StudentViewHelper;
use Chamilo\CoreBundle\Repository\Node\AccessUrlRepository;
use Chamilo\CoreBundle\Security\Authorization\Voter\SkillLevelAdministrationVoter;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\VoterInterface;

final class SkillLevelAdministrationVoterTest extends TestCase
{
    #[DataProvider('permissions')]
    public function testSharedLevelDefinitions(int $portals, bool $admin, bool $global, bool $unrestricted, bool $active, bool $studentView, bool $allowed): void
    {
        $urls = $this->createStub(AccessUrlRepository::class);
        $urls->method('count')->willReturn($portals);
        $connection = $this->createStub(Connection::class);
        $connection->method('fetchOne')->willReturn($unrestricted ? 1 : false);
        $student = $this->createStub(StudentViewHelper::class);
        $student->method('isActive')->willReturn($studentView);
        $user = $this->createStub(User::class);
        $user->method('isActive')->willReturn($active);
        $user->method('isAdmin')->willReturn($admin);
        $user->method('isSuperAdmin')->willReturn($global);
        $user->method('getId')->willReturn(12);
        $token = $this->createStub(TokenInterface::class);
        $token->method('getUser')->willReturn($user);
        $voter = new SkillLevelAdministrationVoter($urls, new AccessUrlScopeHelper($connection), $student);

        self::assertSame(
            $allowed ? VoterInterface::ACCESS_GRANTED : VoterInterface::ACCESS_DENIED,
            $voter->vote($token, null, [SkillLevelAdministrationVoter::MANAGE])
        );
    }

    public static function permissions(): iterable
    {
        yield 'single portal administrator' => [1, true, false, false, true, false, true];

        yield 'unrestricted global administrator' => [2, false, true, true, true, false, true];

        yield 'scoped global administrator' => [2, false, true, false, true, false, false];

        yield 'portal administrator' => [2, true, false, false, true, false, false];

        yield 'non administrator' => [1, false, false, false, true, false, false];

        yield 'inactive administrator' => [1, true, false, false, false, false, false];

        yield 'student view' => [1, true, false, false, true, true, false];
    }
}
