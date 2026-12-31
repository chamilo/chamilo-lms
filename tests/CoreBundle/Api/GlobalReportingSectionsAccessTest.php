<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Api;

use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\SettingsCurrent;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Entity\UserRelUser;
use Chamilo\Tests\ChamiloTestTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use UserManager;

/**
 * The reports that replace the pages of main/my_space are open to who could open those pages.
 */
final class GlobalReportingSectionsAccessTest extends WebTestCase
{
    use ChamiloTestTrait;

    private const array EVERYONE = ['ROLE_ADMIN', 'ROLE_HR', 'ROLE_SESSION_MANAGER', 'ROLE_TEACHER'];

    #[DataProvider('sections')]
    public function testTheReportIsOpenToTheRolesOfTheFormerPage(string $section, array $roles): void
    {
        $client = self::createClient();
        $seen = [];
        foreach ([...$roles, 'ROLE_STUDENT'] as $role) {
            $user = $this->createUser('global_reports_'.strtolower($role), role: $role);
            $client->loginUser($this->getEntityManager()->find(User::class, $user->getId()));
            $client->request('GET', '/api/global-reporting/report', ['section' => $section], [], ['HTTP_ACCEPT' => 'application/json']);
            $seen[$role] = $client->getResponse()->getStatusCode();
        }

        self::assertSame([...array_fill_keys($roles, 200), 'ROLE_STUDENT' => 403], $seen);
    }

    public static function sections(): iterable
    {
        yield 'student.php' => ['learners', [...self::EVERYONE, 'ROLE_STUDENT_BOSS']];

        yield 'teachers.php' => ['teachers', self::EVERYONE];

        yield 'course.php' => ['courses', self::EVERYONE];

        yield 'company_reports.php' => ['company', ['ROLE_ADMIN', 'ROLE_HR', 'ROLE_STUDENT_BOSS']];

        yield 'company_reports_resumed.php' => ['company-summary', ['ROLE_ADMIN', 'ROLE_HR', 'ROLE_STUDENT_BOSS']];

        yield 'admin.php' => ['administrators', ['ROLE_ADMIN']];

        yield 'exercise_category_report.php' => ['exercise-categories', ['ROLE_ADMIN']];
    }

    public function testAHumanResourcesManagerOpensTheDetailsOfAFollowedTeacher(): void
    {
        $client = self::createClient();
        $em = $this->getEntityManager();
        $manager = $this->createUser('global_reports_hr', role: 'ROLE_HR');
        $teacher = $this->createUser('global_reports_followed', role: 'ROLE_TEACHER');
        $em->persist(
            (new UserRelUser())->setUser($teacher)->setFriend($manager)->setRelationType(UserRelUser::USER_RELATION_TYPE_HRM)
        );
        $em->flush();
        $client->loginUser($manager);

        $client->request('GET', '/api/global-reporting/report', ['section' => 'teachers'], [], ['HTTP_ACCEPT' => 'application/json']);
        $report = json_decode((string) $client->getResponse()->getContent(), true);
        self::assertSame([$teacher->getId()], array_column($report['items'], 'id'));
        self::assertContains('learner-detail', array_column($report['columns'], 'type'));

        $client->request('GET', '/api/global-reporting/report', ['section' => 'learner-detail', 'userId' => $teacher->getId()], [], ['HTTP_ACCEPT' => 'application/json']);
        self::assertResponseIsSuccessful();
    }

    public function testTheLearnersFollowedByAHumanResourcesManagerCanBeEditedAndShowTheirFirstLogin(): void
    {
        $client = self::createClient();
        $em = $this->getEntityManager();
        $manager = $this->createUser('global_reports_hr', role: 'ROLE_HR');
        $followed = $this->createUser('global_reports_followed');
        $taught = $this->createUser('global_reports_taught');
        $followed->setStatus(5);
        $taught->setStatus(5);
        $course = $this->createCourse('Course of the manager');
        $course->addUserAsTeacher($manager)->addUserAsStudent($taught);
        $em->persist(
            (new UserRelUser())->setUser($followed)->setFriend($manager)->setRelationType(UserRelUser::USER_RELATION_TYPE_HRM)
        );
        $session = $this->createSession('Session of the manager');
        $sessionCourse = $this->createCourse('Course of the session');
        $session->addCourse($sessionCourse)->addUserInSession(Session::DRH, $manager)->addUserInSession(Session::STUDENT, $taught);
        $session->addUserInCourse(Session::STUDENT, $taught, $sessionCourse);
        $sessionManager = $this->createUser('global_reports_session_hr', role: 'ROLE_HR');
        $session->addUserInSession(Session::DRH, $sessionManager);
        $administrator = $this->createUser('global_reports_admin', role: 'ROLE_ADMIN');
        $em->persist((new UserRelUser())->setUser($taught)->setFriend($administrator)->setRelationType(UserRelUser::USER_RELATION_TYPE_HRM));
        $em->flush();
        foreach (['2026-01-05 10:00:00', '2026-01-02 10:00:00'] as $date) {
            $em->getConnection()->insert('track_e_login', [
                'login_user_id' => $followed->getId(),
                'login_date' => $date,
                'logout_date' => $date,
                'user_ip' => '',
            ]);
        }

        $this->setSetting('hrm_can_access_all_session_content', 'false');
        $rows = array_column($this->getReport($client, $manager, ['section' => 'learners'])['items'], null, 'id');
        self::assertSame('/main/my_space/user_edit.php?user_id='.$followed->getId(), $rows[$followed->getId()]['editUrl']);
        self::assertSame('2026-01-02 10:00:00', $rows[$followed->getId()]['firstLogin']);
        self::assertArrayHasKey($taught->getId(), $rows);
        self::assertNull($rows[$taught->getId()]['editUrl'], 'the manager does not follow this learner');

        $this->setSetting('hrm_can_access_all_session_content', 'true');
        $rows = array_column($this->getReport($client, $sessionManager, ['section' => 'learners'])['items'], null, 'id');
        self::assertNotNull($rows[$taught->getId()]['editUrl'], 'a learner of the sessions of the manager');
        $rows = array_column($this->getReport($client, $manager, ['section' => 'learners'])['items'], null, 'id');
        self::assertNotNull($rows[$followed->getId()]['editUrl']);
        self::assertNull($rows[$taught->getId()]['editUrl'], 'a manager who follows users only manages those');

        $rows = array_column($this->getReport($client, $administrator, ['section' => 'learners'])['items'], null, 'id');
        self::assertSame('/admin/user-edit/'.$taught->getId(), $rows[$taught->getId()]['editUrl']);

        // The page has the same rule. A global administrator is only for another one.
        $editor = $this->getEntityManager()->find(User::class, $administrator->getId());
        $ids = [(int) $followed->getId(), (int) $taught->getId(), (int) $this->getUser('admin')->getId()];
        self::assertEqualsCanonicalizing(
            [$followed->getId(), $taught->getId()],
            UserManager::getUserIdsEditableFromReporting($editor, $ids)
        );
        $learner = $this->getEntityManager()->find(User::class, $taught->getId());
        self::assertSame([], UserManager::getUserIdsEditableFromReporting($learner, $ids));
        self::assertStringContainsString(
            'UserManager::getUserIdsEditableFromReporting(api_get_user_entity(), [$userId])',
            (string) file_get_contents(__DIR__.'/../../../public/main/my_space/user_edit.php')
        );
    }

    public function testTheGeneralCoachImportsUsersIntoTheSessionWhenTheSettingAllowsIt(): void
    {
        $client = self::createClient();
        $em = $this->getEntityManager();
        $coach = $this->createUser('global_reports_coach', role: 'ROLE_TEACHER');
        $other = $this->createUser('global_reports_other', role: 'ROLE_TEACHER');
        $session = $this->createSession('Coached session');
        $session->addGeneralCoach($coach);
        $em->flush();
        $sessionId = $session->getId();
        $query = ['section' => 'courses', 'sessionId' => $sessionId];

        $this->setSetting('add_users_by_coach', 'false');
        self::assertNull($this->getReport($client, $coach, $query)['meta']['importUsersUrl']);

        $this->setSetting('add_users_by_coach', 'true');
        self::assertSame(
            '/main/my_space/user_import.php?id_session='.$sessionId.'&action=export&type=xml',
            $this->getReport($client, $coach, $query)['meta']['importUsersUrl']
        );
        self::assertNull($this->getReport($client, $other, $query)['meta']['importUsersUrl']);
        self::assertNull($this->getReport($client, $coach, ['section' => 'courses'])['meta']['importUsersUrl']);
    }

    public function testTheListOfLearnersFollowsItsPageSizeSetting(): void
    {
        $client = self::createClient();
        $manager = $this->createUser('global_reports_hr', role: 'ROLE_HR');
        $this->setSetting('my_space_users_items_per_page', '30');

        self::assertSame(30, $this->getReport($client, $manager, ['section' => 'learners'])['itemsPerPage']);
        self::assertSame(50, $this->getReport($client, $manager, ['section' => 'learners', 'itemsPerPage' => 50])['itemsPerPage']);
        self::assertSame(20, $this->getReport($client, $manager, ['section' => 'teachers'])['itemsPerPage']);
    }

    public function testTheAdministratorsAreListedWithTheirEmail(): void
    {
        $client = self::createClient();
        $administrator = $this->createUser('global_reports_admin', role: 'ROLE_ADMIN');
        $teacher = $this->createUser('global_reports_teacher', role: 'ROLE_TEACHER');

        $report = $this->getReport($client, $administrator, ['section' => 'administrators', 'itemsPerPage' => 100]);

        $rows = array_column($report['items'], null, 'id');
        self::assertSame('mailto:global_reports_admin@example.com', $rows[$administrator->getId()]['emailUrl']);
        self::assertArrayNotHasKey($teacher->getId(), $rows);
        self::assertSame(['firstname', 'lastname', 'email'], array_column($report['columns'], 'key'));

        $client->request('GET', '/api/global-reporting/export/administrators.csv');
        self::assertResponseIsSuccessful();
    }

    private function getReport(KernelBrowser $client, User $user, array $query): array
    {
        $client->loginUser($this->getEntityManager()->find(User::class, $user->getId()));
        $client->request('GET', '/api/global-reporting/report', $query, [], ['HTTP_ACCEPT' => 'application/json']);
        self::assertResponseIsSuccessful();

        return json_decode((string) $client->getResponse()->getContent(), true);
    }

    private function setSetting(string $variable, string $value): void
    {
        // With the entity, which the first request reads from the same entity manager.
        $em = $this->getEntityManager();
        $em->getRepository(SettingsCurrent::class)->findOneBy(['variable' => $variable])->setSelectedValue($value);
        $em->flush();
    }
}
