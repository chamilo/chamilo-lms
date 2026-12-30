<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Api;

use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Entity\UserRelUser;
use Chamilo\Tests\ChamiloTestTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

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
}
