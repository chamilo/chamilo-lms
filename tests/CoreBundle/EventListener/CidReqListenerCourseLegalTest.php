<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\EventListener;

use Chamilo\CoreBundle\Entity\AccessUrlRelPlugin;
use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\Plugin;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Repository\Node\CourseRepository;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;
use Chamilo\Tests\CoreBundle\Legacy\PluginTestDatabase;

/**
 * The agreement of the CourseLegal plugin is required by the server, not only by the course home page.
 */
final class CidReqListenerCourseLegalTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    /**
     * @var string[] the plugin tables this class created, and drops again
     */
    private static array $createdTables = [];

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        $pdo = PluginTestDatabase::pdo();
        $tables = [
            'session_rel_course_legal' => 'content TEXT, filename VARCHAR(255)',
            'session_rel_course_rel_user_legal' => 'user_id INT, web_agreement VARCHAR(255), web_agreement_date DATETIME, '
                .'mail_agreement VARCHAR(255), mail_agreement_date DATETIME, mail_agreement_link VARCHAR(255)',
        ];
        foreach ($tables as $table => $columns) {
            if (false === $pdo->query("SHOW TABLES LIKE '".$table."'")->fetch()) {
                $pdo->exec('CREATE TABLE '.$table.' (id INT AUTO_INCREMENT PRIMARY KEY, c_id INT, session_id INT, '.$columns.')');
                self::$createdTables[] = $table;
            }
        }
    }

    public static function tearDownAfterClass(): void
    {
        $pdo = PluginTestDatabase::pdo();
        foreach (self::$createdTables as $table) {
            $pdo->exec('DROP TABLE '.$table);
        }
        self::$createdTables = [];
        parent::tearDownAfterClass();
    }

    public function testLearnerIsBlockedUntilTheAgreementIsAccepted(): void
    {
        [$course, $student] = $this->bootstrap();

        $this->requestDocuments($student, $course);
        $this->assertResponseStatusCodeSame(403);

        $check = $this->checkLegal($student, $course);
        self::assertTrue($check['redirect']);
        self::assertStringContainsString('/main/course_info/legal.php', $check['url']);

        $this->getEntityManager()->getConnection()->insert('session_rel_course_rel_user_legal', [
            'c_id' => $course->getId(),
            'session_id' => 0,
            'user_id' => $student->getId(),
            'web_agreement' => '1',
        ]);

        $this->requestDocuments($student, $course);
        $this->assertResponseStatusCodeSame(200);
        self::assertFalse($this->checkLegal($student, $course)['redirect']);
    }

    public function testRoutesWithTheCourseIdInThePathNeedTheAgreementToo(): void
    {
        [$course, $student] = $this->bootstrap();
        $routes = ['home.json?sid=0', 'getAutoLaunchExerciseId', 'getAutoLaunchLPId', 'next-course', 'welcome'];

        foreach ($routes as $route) {
            $this->requestCourseRoute($student, $course, $route);
            $this->assertResponseStatusCodeSame('welcome' === $route ? 302 : 403, $route);
        }

        $this->getEntityManager()->getConnection()->insert('session_rel_course_rel_user_legal', [
            'c_id' => $course->getId(),
            'session_id' => 0,
            'user_id' => $student->getId(),
            'web_agreement' => '1',
        ]);

        foreach ($routes as $route) {
            $this->requestCourseRoute($student, $course, $route);
            $this->assertResponseStatusCodeSame(200, $route);
        }
    }

    public function testCourseTeacherIsNotAskedToAccept(): void
    {
        [$course, , $teacher] = $this->bootstrap();

        $this->requestDocuments($teacher, $course);
        $this->assertResponseStatusCodeSame(200);
    }

    /**
     * @return array{0: Course, 1: User, 2: User}
     */
    private function bootstrap(): array
    {
        $suffix = uniqid();
        $em = $this->getEntityManager();

        $plugin = $em->getRepository(Plugin::class)->findOneBy(['title' => 'CourseLegal'])
            ?? (new Plugin())->setTitle('CourseLegal')->setSource(Plugin::SOURCE_OFFICIAL);
        $plugin->setInstalled(true)->setInstalledVersion('1.0');
        $em->persist($plugin);
        $relation = (new AccessUrlRelPlugin())->setUrl($this->getAccessUrl())->setActive(true);
        $plugin->addConfigurationsInUrl($relation);
        $em->persist($relation);

        $student = $this->createUser('courselegal_student_'.$suffix, role: 'ROLE_STUDENT');
        $teacher = $this->createUser('courselegal_teacher_'.$suffix, role: 'ROLE_TEACHER');

        $course = $this->createCourse('Course legal '.$suffix);
        $course->setVisibility(Course::REGISTERED);
        $course->setActivateLegal(1);
        $course->addUserAsTeacher($teacher);
        $course->addUserAsStudent($student);
        self::getContainer()->get(CourseRepository::class)->update($course);

        $em->getConnection()->insert('session_rel_course_legal', [
            'c_id' => $course->getId(),
            'session_id' => 0,
            'content' => '<p>Agreement</p>',
        ]);

        return [$course, $student, $teacher];
    }

    private function requestCourseRoute(User $user, Course $course, string $route): void
    {
        $this->createClientWithCredentials($this->getUserTokenFromUser($user))
            ->request('GET', '/course/'.$course->getId().'/'.$route)
        ;
    }

    private function requestDocuments(User $user, Course $course): void
    {
        $this->createClientWithCredentials($this->getUserTokenFromUser($user))->request(
            'GET',
            '/api/documents?cid='.$course->getId().'&sid=0&resourceNode.parent='.$course->getResourceNode()?->getId()
        );
    }

    /**
     * @return array{redirect: bool, url: string}
     */
    private function checkLegal(User $user, Course $course): array
    {
        return $this->createClientWithCredentials($this->getUserTokenFromUser($user))
            ->request('GET', '/course/'.$course->getId().'/checkLegal.json?sid=0')
            ->toArray()
        ;
    }
}
