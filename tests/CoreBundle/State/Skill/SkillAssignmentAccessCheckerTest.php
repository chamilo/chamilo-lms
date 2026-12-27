<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\State\Skill;

use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Repository\Node\UserRepository;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\CoreBundle\State\Skill\SkillAssignmentAccessChecker;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * legacy-tools-06: public/main/skills/assign.php and issued.php used to gate skill assignment with
 * SkillModel::isAllowed(), a READ check that also returns true for the target user themselves -- a
 * student could open assign.php for their own id and award themselves any acquirable skill. Both pages
 * now call this checker instead, which never has a self-assignment branch.
 */
final class SkillAssignmentAccessCheckerTest extends TestCase
{
    private function user(int $id): User
    {
        $user = $this->createStub(User::class);
        $user->method('getId')->willReturn($id);

        return $user;
    }

    /**
     * @param array<string, bool> $grants attribute => granted, for any attribute/subject combination
     */
    private function security(User $currentUser, array $grants): Security
    {
        $security = $this->createStub(Security::class);
        $security->method('getUser')->willReturn($currentUser);
        $security->method('isGranted')->willReturnCallback(
            static fn (string $attribute, mixed $subject = null): bool => $grants[$attribute] ?? false
        );

        return $security;
    }

    private function checker(Security $security, ?UserRepository $userRepository = null, ?SettingsManager $settingsManager = null): SkillAssignmentAccessChecker
    {
        return new SkillAssignmentAccessChecker(
            $security,
            $userRepository ?? $this->createStub(UserRepository::class),
            $settingsManager ?? $this->createStub(SettingsManager::class)
        );
    }

    public function testAnAdminWithEditGrantedMayManageAnyUser(): void
    {
        $currentUser = $this->user(1);
        $targetUser = $this->user(2);
        $security = $this->security($currentUser, ['ROLE_ADMIN' => true, 'EDIT' => true]);

        $this->assertSame($currentUser, $this->checker($security)->assertCanManage($targetUser));
    }

    public function testAnAdminWithoutEditGrantedOnTheTargetMayNotManageThem(): void
    {
        // ROLE_ADMIN alone is not enough: the checker also requires is_granted('EDIT', $targetUser),
        // e.g. the AccessUrl-subtree scoping an admin can be limited to.
        $currentUser = $this->user(1);
        $targetUser = $this->user(2);
        $security = $this->security($currentUser, ['ROLE_ADMIN' => true, 'EDIT' => false]);

        $this->expectException(AccessDeniedHttpException::class);
        $this->checker($security)->assertCanManage($targetUser);
    }

    public function testAUserWithNoSpecialRoleMayNotAssignThemselvesASkill(): void
    {
        // The exact bug this closes: SkillModel::isAllowed() let $currentUserId === $targetUserId
        // through. assertCanManage() has no such branch, self included.
        $self = $this->user(5);
        $security = $this->security($self, []);

        $this->expectException(AccessDeniedHttpException::class);
        $this->checker($security)->assertCanManage($self);
    }

    public function testAPlainUserMayNotManageAnotherUsersSkill(): void
    {
        $currentUser = $this->user(1);
        $targetUser = $this->user(2);
        $security = $this->security($currentUser, []);

        $this->expectException(AccessDeniedHttpException::class);
        $this->checker($security)->assertCanManage($targetUser);
    }

    public function testAStudentBossMayManageTheirOwnFollowedStudent(): void
    {
        $boss = $this->user(10);
        $student = $this->user(20);
        $security = $this->security($boss, ['ROLE_STUDENT_BOSS' => true]);

        $userRepository = $this->createMock(UserRepository::class);
        $userRepository->expects($this->once())->method('isUserBossOfStudent')->with(20, 10)->willReturn(true);

        $this->assertSame($boss, $this->checker($security, $userRepository)->assertCanManage($student));
    }

    public function testAStudentBossMayNotManageAStudentTheyDoNotFollow(): void
    {
        $boss = $this->user(10);
        $student = $this->user(20);
        $security = $this->security($boss, ['ROLE_STUDENT_BOSS' => true]);

        $userRepository = $this->createMock(UserRepository::class);
        $userRepository->expects($this->once())->method('isUserBossOfStudent')->with(20, 10)->willReturn(false);

        $this->expectException(AccessDeniedHttpException::class);
        $this->checker($security, $userRepository)->assertCanManage($student);
    }

    public function testAnHrManagerMayManageAFollowedUserOnlyWhenTheSettingAllowsIt(): void
    {
        $hrm = $this->user(30);
        $followed = $this->user(40);
        $security = $this->security($hrm, ['ROLE_HR' => true]);

        $userRepository = $this->createMock(UserRepository::class);
        $userRepository->expects($this->once())->method('isUserFollowedByDrh')->with(40, 30)->willReturn(true);

        $settingsManager = $this->createMock(SettingsManager::class);
        $settingsManager->expects($this->exactly(2))->method('getSetting')->willReturnMap([
            ['skill.allow_hr_skills_management', true, 'true'],
            ['skill.allow_private_skills', true, 'false'],
        ]);

        $this->assertSame(
            $hrm,
            $this->checker($security, $userRepository, $settingsManager)->assertCanManage($followed)
        );
    }

    public function testAnHrManagerMayNotManageAUserWhenBothSkillManagementSettingsAreOff(): void
    {
        $hrm = $this->user(30);
        $followed = $this->user(40);
        $security = $this->security($hrm, ['ROLE_HR' => true]);

        // Both settings off short-circuits the condition before isUserFollowedByDrh is even consulted.
        $userRepository = $this->createMock(UserRepository::class);
        $userRepository->expects($this->never())->method('isUserFollowedByDrh');

        $settingsManager = $this->createMock(SettingsManager::class);
        $settingsManager->expects($this->exactly(2))->method('getSetting')->willReturnMap([
            ['skill.allow_hr_skills_management', true, 'false'],
            ['skill.allow_private_skills', true, 'false'],
        ]);

        $this->expectException(AccessDeniedHttpException::class);
        $this->checker($security, $userRepository, $settingsManager)->assertCanManage($followed);
    }

    public function testAnHrManagerMayNotManageAUserTheyDoNotFollow(): void
    {
        $hrm = $this->user(30);
        $stranger = $this->user(50);
        $security = $this->security($hrm, ['ROLE_HR' => true]);

        $userRepository = $this->createMock(UserRepository::class);
        $userRepository->expects($this->once())->method('isUserFollowedByDrh')->with(50, 30)->willReturn(false);

        $settingsManager = $this->createMock(SettingsManager::class);
        $settingsManager->expects($this->exactly(2))->method('getSetting')->willReturnMap([
            ['skill.allow_hr_skills_management', true, 'true'],
            ['skill.allow_private_skills', true, 'false'],
        ]);

        $this->expectException(AccessDeniedHttpException::class);
        $this->checker($security, $userRepository, $settingsManager)->assertCanManage($stranger);
    }
}
