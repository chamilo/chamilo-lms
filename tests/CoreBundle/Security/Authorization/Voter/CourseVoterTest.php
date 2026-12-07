<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Security\Authorization\Voter;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\CourseRelUser;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Helpers\CourseFromRequestHelper;
use Chamilo\CoreBundle\Security\Authorization\Voter\CourseVoter;
use Chamilo\CoreBundle\Security\CourseStudentAccessChecker;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\Tests\ChamiloTestTrait;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Exception\ORMException;
use Doctrine\ORM\OptimisticLockException;
use Generator;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Security\Core\Authorization\AccessDecisionManagerInterface;
use Symfony\Component\Security\Core\Authorization\Voter\VoterInterface;

class CourseVoterTest extends WebTestCase
{
    use ChamiloTestTrait;

    // @dataProvider provideVoteTests not working

    /**
     * @throws OptimisticLockException
     * @throws ORMException
     */
    public function testVote(): void
    {
        $client = static::createClient();
        $tests = $this->provideVoteTests();
        $voter = $this->createVoter($this->getMockedRequestStack([
            'query' => ['sid' => 1],
        ]));
        foreach ($tests as $message => $test) {
            [$expected, $user, $course] = $test;
            $client->loginUser($user);
            $token = $this->getContainer()->get('security.untracked_token_storage')->getToken();
            $this->assertSame($expected, $voter->vote($token, $course, ['VIEW']), $message);
        }
    }

    /**
     * A learner enrolled in a course only through a session must reach it whether the request carries
     * the session in its query string or in its route: the SCORM content URL of a learning path is
     * /learning-path/scorm/{cid}/{sid}/..., and reading only the query string refused every such
     * learner the content of the SCORM packages of a course reserved to registered users. Without a
     * session, the course stays closed to them, since they are not enrolled in the base course.
     */
    public function testSessionLearnerReachesTheCourseWithTheSessionInTheRoute(): void
    {
        $client = static::createClient();
        $em = $this->getEntityManager();
        $learner = $this->createUser('session_only_learner');

        $course = $this->createCourse('registered course of a session');
        $course->setVisibility(Course::REGISTERED);
        $em->persist($course);

        $session = $this->createSession('session of a registered course');
        $session->addCourse($course);
        $session->addUserInCourse(Session::STUDENT, $learner, $course);
        $em->persist($session);
        $em->flush();

        $client->loginUser($learner);
        $token = $this->getContainer()->get('security.untracked_token_storage')->getToken();

        $cases = [
            'session in the route' => [
                VoterInterface::ACCESS_GRANTED,
                ['attributes' => ['cid' => $course->getId(), 'sid' => $session->getId()]],
            ],
            'session in the query string' => [
                VoterInterface::ACCESS_GRANTED,
                ['query' => ['cid' => $course->getId(), 'sid' => $session->getId()]],
            ],
            'no session' => [
                VoterInterface::ACCESS_DENIED,
                ['query' => ['cid' => $course->getId()]],
            ],
        ];

        foreach ($cases as $message => [$expected, $request]) {
            $voter = $this->createVoter($this->getMockedRequestStack($request));
            $this->assertSame($expected, $voter->vote($token, $course, ['VIEW']), $message);
        }
    }

    /**
     * @throws ORMException
     * @throws OptimisticLockException
     */
    public function provideVoteTests(): Generator
    {
        $em = $this->getEntityManager();
        $admin = $this->getAdmin();
        $student = $this->createUser('student');
        $studentWithAccess = $this->createUser('student_access');

        $teacher = $this->createUser('teacher', '', '', 'ROLE_TEACHER');
        $teacherWithAccess = $this->createUser('teacher_with_access', '', '', 'ROLE_TEACHER');

        // Public course.
        $publicCourse = $this->createCourse('public');
        $publicCourse->addSubscriptionForUser($studentWithAccess, 0, null, CourseRelUser::STUDENT);
        $publicCourse->addSubscriptionForUser($teacherWithAccess, 0, null, CourseRelUser::TEACHER);
        $em->persist($publicCourse);
        $em->flush();

        $denied = VoterInterface::ACCESS_DENIED;
        $granted = VoterInterface::ACCESS_GRANTED;

        yield 'admin access to course' => [$granted, $admin, $publicCourse];

        yield 'student access to course' => [$granted, $student, $publicCourse];

        yield 'student access to course' => [$granted, $studentWithAccess, $publicCourse];

        yield 'teacher no access to course' => [$granted, $teacher, $publicCourse];

        yield 'teacher with access to course' => [$granted, $teacherWithAccess, $publicCourse];

        // REGISTERED course.
        $registeredCourse = $this->createCourse('registered');
        $registeredCourse->setVisibility(Course::REGISTERED);
        $registeredCourse->addSubscriptionForUser($studentWithAccess, 0, null, CourseRelUser::STUDENT);
        $registeredCourse->addSubscriptionForUser($teacherWithAccess, 0, null, CourseRelUser::TEACHER);
        $em->persist($registeredCourse);
        $em->flush();

        $admin = $this->getAdmin();

        yield 'admin access to reg course' => [$granted, $admin, $registeredCourse];

        yield 'teacher access to reg course' => [$granted, $teacherWithAccess, $registeredCourse];

        yield 'student access to reg course ' => [$granted, $studentWithAccess, $registeredCourse];

        yield 'teacher no access to reg course' => [$denied, $teacher, $registeredCourse];

        yield 'student no access to reg course' => [$denied, $student, $registeredCourse];

        // Hidden
        $registeredCourse->setVisibility(Course::HIDDEN);
        $em->persist($registeredCourse);
        $em->flush();

        yield 'admin access to reg course' => [$granted, $admin, $registeredCourse];

        yield 'teacher access to reg course' => [$denied, $teacherWithAccess, $registeredCourse];

        yield 'student access to reg course ' => [$denied, $studentWithAccess, $registeredCourse];

        yield 'teacher no access to reg course' => [$denied, $teacher, $registeredCourse];

        yield 'student no access to reg course' => [$denied, $student, $registeredCourse];
    }

    private function createVoter(RequestStack $requestStack): CourseVoter
    {
        $container = $this->getContainer();

        return new CourseVoter(
            $container->get(AccessDecisionManagerInterface::class),
            $container->get('translator'),
            $container->get(SettingsManager::class),
            $container->get(CourseStudentAccessChecker::class),
            $container->get(CourseFromRequestHelper::class),
            $requestStack,
            $container->get(EntityManagerInterface::class),
        );
    }
}
