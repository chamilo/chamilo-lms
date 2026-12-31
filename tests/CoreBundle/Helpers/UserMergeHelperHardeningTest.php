<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Helpers;

use Chamilo\CoreBundle\Helpers\UserMergeHelper;
use Chamilo\CoreBundle\Helpers\UserMergeRefusedException;
use Chamilo\CoreBundle\Service\AdminStatistics\AdminStatisticsMaintenanceActionService;
use Chamilo\Tests\ChamiloTestTrait;
use Chamilo\Tests\CoreBundle\Service\GenericRowInsertTrait;
use Chamilo\Tests\CoreBundle\Service\RawReportingFixturesTrait;
use ReflectionClassConstant;
use ReflectionMethod;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

/**
 * Hardening of the account merge: who may merge whom (actor scope), the teacher-into-student refusal, and the
 * tables that follow the learner. Users are raw "rp_" rows; foreign keys are switched off for the table tests
 * (a session variable, not DDL). Every statement runs inside the DAMA transaction. Tag sv4_.
 */
final class UserMergeHelperHardeningTest extends KernelTestCase
{
    use ChamiloTestTrait;
    use GenericRowInsertTrait;
    use RawReportingFixturesTrait;

    private UserMergeHelper $helper;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->helper = self::getContainer()->get(UserMergeHelper::class);
    }

    private function roleUser(string $suffix, array $roles, ?int $urlId = 1): int
    {
        $id = $this->rawUser($suffix, 5, 1, $urlId);
        $this->conn()->executeStatement('UPDATE user SET roles = ? WHERE id = ?', [json_encode($roles), $id]);
        $this->fresh();

        return $id;
    }

    private function active(int $id): int
    {
        return (int) $this->conn()->fetchOne('SELECT active FROM user WHERE id = ?', [$id]);
    }

    private function rows(string $table, string $field, int|string $value): int
    {
        return (int) $this->conn()->fetchOne("SELECT COUNT(*) FROM `{$table}` WHERE `{$field}` = ?", [$value]);
    }

    // ------------------------------------------------------------------ teacher into student

    /**
     * @dataProvider teacherDirectionProvider
     */
    public function testATeacherIsNeverMergedIntoAStudent(array $sourceRoles, array $targetRoles, bool $allowed): void
    {
        $keep = $this->roleUser('keep', $targetRoles);
        $merge = $this->roleUser('merge', $sourceRoles);

        $this->assertSame($allowed, $this->helper->mergeUsers($keep, $merge));
        $this->assertSame($allowed ? -2 : 1, $this->active($merge));
    }

    public static function teacherDirectionProvider(): iterable
    {
        yield 'teacher into student: refused' => [['ROLE_TEACHER'], [], false];

        yield 'teacher into explicit student: refused' => [['ROLE_TEACHER'], ['ROLE_STUDENT'], false];

        yield 'HR manager (a teacher by hierarchy) into student: refused' => [['ROLE_HR'], [], false];

        yield 'teacher into session manager: refused' => [['ROLE_TEACHER'], ['ROLE_SESSION_MANAGER'], false];

        yield 'student into teacher: allowed' => [[], ['ROLE_TEACHER'], true];

        yield 'teacher into teacher: allowed' => [['ROLE_TEACHER'], ['ROLE_TEACHER'], true];

        yield 'student into student: allowed' => [[], [], true];

        yield 'teacher into admin: allowed' => [['ROLE_TEACHER'], ['ROLE_ADMIN'], true];

        yield 'teacher into HR: allowed' => [['ROLE_TEACHER'], ['ROLE_HR'], true];
    }

    public function testBatchRefusesATeacherIntoStudentWithAClearMessageAndMergesNothing(): void
    {
        $keep = $this->roleUser('keep', []);
        $student = $this->roleUser('stud', []);
        $teacher = $this->roleUser('teach', ['ROLE_TEACHER']);
        $this->conn()->executeStatement("INSERT INTO track_e_login (login_user_id, login_date, user_ip, logout_date) VALUES (?, '2020-01-01 00:00:00', '', '2020-01-01 00:00:00')", [$student]);

        try {
            $this->helper->mergeUsersBatch($keep, [$student, $teacher]);
            $this->fail('A teacher may not be merged into a student');
        } catch (UserMergeRefusedException $e) {
            $this->assertStringContainsString('teacher', $e->getMessage());
            $this->assertStringContainsString('#'.$teacher, $e->getMessage());
        }

        $this->assertSame(1, $this->active($student), 'The whole batch is rolled back');
        $this->assertSame(1, $this->active($teacher));
        $this->assertSame(0, $this->rows('track_e_login', 'login_user_id', $keep));
        $this->assertSame(1, $this->rows('track_e_login', 'login_user_id', $student));
    }

    // ------------------------------------------------------------------ who may merge whom

    public function testASessionAdministratorCannotMergeAnyone(): void
    {
        $actor = $this->roleUser('sess', ['ROLE_SESSION_MANAGER']);
        $keep = $this->roleUser('keep', []);
        $merge = $this->roleUser('merge', []);

        $this->assertFalse($this->helper->mergeUsers($keep, $merge, null, false, $this->entityUser($actor)));
        $this->assertSame(1, $this->active($merge));
    }

    public function testAnAdministratorOfOneUrlCannotMergeUsersOfAnotherUrl(): void
    {
        $other = $this->secondUrl(true);
        $actor = $this->roleUser('adm', ['ROLE_ADMIN'], $other);
        $inKeep = $this->roleUser('keep', [], $other);
        $inMerge = $this->roleUser('merge', [], $other);
        $foreignKeep = $this->roleUser('fkeep', [], 1);
        $foreignMerge = $this->roleUser('fmerge', [], 1);
        $a = $this->entityUser($actor);

        $this->assertFalse($this->helper->mergeUsers($foreignKeep, $foreignMerge, null, false, $a), 'both outside');
        $this->assertFalse($this->helper->mergeUsers($inKeep, $foreignMerge, null, false, $a), 'merged account outside');
        $this->assertFalse($this->helper->mergeUsers($foreignKeep, $inMerge, null, false, $a), 'surviving account outside');
        $this->assertSame(1, $this->active($foreignMerge));
        $this->assertSame(1, $this->active($inMerge));

        $this->assertTrue($this->helper->mergeUsers($inKeep, $inMerge, null, false, $a), 'inside the managed URL');
        $this->assertSame(-2, $this->active($inMerge));
    }

    public function testAGlobalAdministratorOfASubtreeIsConfinedToIt(): void
    {
        $child = $this->secondUrl(true);
        $actor = $this->roleUser('gadm', ['ROLE_GLOBAL_ADMIN'], $child);
        $keep = $this->roleUser('keep', [], $child);
        $merge = $this->roleUser('merge', [], $child);
        $rootUser = $this->roleUser('root', [], 1);
        $a = $this->entityUser($actor);

        $this->assertFalse($this->helper->mergeUsers($keep, $rootUser, null, false, $a));
        $this->assertTrue($this->helper->mergeUsers($keep, $merge, null, false, $a));
    }

    public function testAnUnrestrictedAdministratorMayMergeAnywhere(): void
    {
        $other = $this->secondUrl(true);
        $actor = $this->roleUser('root_adm', ['ROLE_GLOBAL_ADMIN'], 1);
        $keep = $this->roleUser('keep', [], $other);
        $merge = $this->roleUser('merge', [], 1);

        $this->assertTrue($this->helper->mergeUsers($keep, $merge, null, false, $this->entityUser($actor)));
    }

    public function testAnActorCannotMergeAwayTheirOwnAccount(): void
    {
        $actor = $this->roleUser('adm', ['ROLE_ADMIN']);
        $keep = $this->roleUser('keep', ['ROLE_ADMIN']);

        $this->assertFalse($this->helper->mergeUsers($keep, $actor, null, false, $this->entityUser($actor)));
        $this->assertSame(1, $this->active($actor));
    }

    public function testBatchRefusesAnOutOfScopeAccountAndRollsBack(): void
    {
        $other = $this->secondUrl(true);
        $actor = $this->roleUser('adm', ['ROLE_ADMIN'], $other);
        $keep = $this->roleUser('keep', [], $other);
        $inside = $this->roleUser('in', [], $other);
        $outside = $this->roleUser('out', [], 1);

        try {
            $this->helper->mergeUsersBatch($keep, [$inside, $outside], null, false, $this->entityUser($actor));
            $this->fail('Out-of-scope account must be refused');
        } catch (UserMergeRefusedException $e) {
            $this->assertStringContainsString('#'.$outside, $e->getMessage());
        }
        $this->assertSame(1, $this->active($inside), 'rolled back');
    }

    public function testTheMaintenanceActionRefusesWhenThereIsNoAuthenticatedAdministrator(): void
    {
        $a = $this->rawUser('dupa');
        $b = $this->rawUser('dupb');
        foreach ([$a, $b] as $id) {
            $this->conn()->executeStatement("UPDATE user SET firstname = 'Hard-sv4', lastname = 'Pair' WHERE id = ?", [$id]);
        }
        $this->fresh();
        $service = self::getContainer()->get(AdminStatisticsMaintenanceActionService::class);
        self::getContainer()->get('security.token_storage')->setToken(null);

        try {
            $service->runDuplicateAction('unify', 0, $a, 'name', 0);
            $this->fail('Unifying without an authenticated administrator must be refused');
        } catch (AccessDeniedHttpException) {
            $this->assertSame(1, $this->active($b));
        }
    }

    public function testTheMaintenanceActionDoesNotTouchAccountsOutsideTheActorScopeAndSurfacesTheRefusal(): void
    {
        $actor = $this->roleUser('adm', ['ROLE_ADMIN'], 1);
        $keep = $this->roleUser('keep', [], 1);
        $teacher = $this->roleUser('teach', ['ROLE_TEACHER'], 1);
        foreach ([$keep, $teacher] as $id) {
            $this->conn()->executeStatement("UPDATE user SET firstname = 'Hard2-sv4', lastname = 'Pair' WHERE id = ?", [$id]);
        }
        $this->fresh();
        $user = $this->entityUser($actor);
        self::getContainer()->get('security.token_storage')->setToken(new UsernamePasswordToken($user, 'main', $user->getRoles()));
        $service = self::getContainer()->get(AdminStatisticsMaintenanceActionService::class);

        try {
            $service->runDuplicateAction('unify', 0, $keep, 'name', 0);
            $this->fail('A teacher may not be unified into a student');
        } catch (HttpExceptionInterface $e) {
            $this->assertStringContainsString('teacher', strtolower($e->getMessage()));
        }
        $this->assertSame(1, $this->active($teacher));
    }

    // ------------------------------------------------------------------ the tables
}
