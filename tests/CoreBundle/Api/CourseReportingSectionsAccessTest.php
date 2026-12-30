<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Api;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\Tests\ChamiloTestTrait;
use DateTime;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The course reports that replace the pages of main/tracking.
 */
final class CourseReportingSectionsAccessTest extends WebTestCase
{
    use ChamiloTestTrait;

    private KernelBrowser $client;
    private Course $course;
    private Session $session;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->course = $this->createCourse('Reports');
        $this->session = $this->createSession('Reports session');
        $this->session->addCourse($this->course);
        $this->session->setDisplayStartDate(new DateTime('-1 day'))->setAccessStartDate(new DateTime('-1 day'))->setCoachAccessStartDate(new DateTime('-1 day'));
        $this->getEntityManager()->flush();
    }

    #[DataProvider('sections')]
    public function testWhoFollowsTheCourseReadsTheReport(string $section): void
    {
        $teacher = $this->createUser('reports_teacher', role: 'ROLE_TEACHER');
        $this->course->addUserAsTeacher($teacher);
        $coach = $this->createUser('reports_coach', role: 'ROLE_TEACHER');
        $this->session->addGeneralCoach($coach);
        $other = $this->createUser('reports_other', role: 'ROLE_TEACHER');
        $student = $this->createUser('reports_student');
        $this->course->addUserAsStudent($student);
        $this->getEntityManager()->flush();

        $seen = [
            'teacher' => $this->statusFor($teacher, $section, 0),
            'coach' => $this->statusFor($coach, $section, (int) $this->session->getId()),
            'other teacher' => $this->statusFor($other, $section, 0),
            'student' => $this->statusFor($student, $section, 0),
        ];

        self::assertSame(['teacher' => 200, 'coach' => 200, 'other teacher' => 403, 'student' => 403], $seen);
    }

    public static function sections(): iterable
    {
        foreach (['configuration', 'learners', 'activity', 'groups', 'resources', 'tools', 'exams', 'audit', 'learning-paths', 'learning-paths?mode=questions', 'total-time'] as $section) {
            yield $section => [$section];
        }
    }

    private function statusFor(User $user, string $section, int $sessionId): int
    {
        $this->client->loginUser($this->getEntityManager()->find(User::class, $user->getId()));
        $this->client->request(
            'GET',
            '/api/course-reporting/'.$section.(str_contains($section, '?') ? '&' : '?').'cid='.$this->course->getId().'&sid='.$sessionId.'&gid=0',
            [],
            [],
            ['HTTP_ACCEPT' => 'application/json']
        );

        return $this->client->getResponse()->getStatusCode();
    }
}
