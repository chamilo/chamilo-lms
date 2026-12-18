<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Security\Authorization\Voter;

use Chamilo\CoreBundle\Entity\AccessUrl;
use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\CourseCategory;
use Chamilo\CoreBundle\Entity\CourseRelUser;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Helpers\AccessUrlHelper;
use Chamilo\CoreBundle\Helpers\AccessUrlScopeHelper;
use Chamilo\CoreBundle\Helpers\CourseFromRequestHelper;
use Chamilo\CoreBundle\Repository\Node\AccessUrlRepository;
use Chamilo\CoreBundle\Repository\Node\CourseRepository;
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
     * Copying a course (as the template of a new course, for instance) hands over everything in it,
     * unpublished documents and test answers included. Being able to see the course is not enough:
     * only its teachers and the administrators may copy it, and only a global admin from another access URL. The
     * courses of the model category are templates for everybody, unless they are closed or hidden.
     */
    public function testCopyContentAndUseAsTemplate(): void
    {
        $client = static::createClient();
        $em = $this->getEntityManager();
        $settingsManager = $this->getContainer()->get(SettingsManager::class);
        $suffix = bin2hex(random_bytes(4));

        // The fixture admin is a global admin.
        $admin = $this->getAdmin();
        $urlAdmin = $this->createUser('copy_url_admin_'.$suffix, '', '', 'ROLE_ADMIN');
        $outsider = $this->createUser('copy_outsider_'.$suffix, '', '', 'ROLE_TEACHER');
        $teacher = $this->createUser('copy_teacher_'.$suffix, '', '', 'ROLE_TEACHER');
        $learner = $this->createUser('copy_learner_'.$suffix, '', '', 'ROLE_STUDENT');

        $closedCourse = $this->createCourse('copy closed '.$suffix);
        $closedCourse->setVisibility(Course::CLOSED);
        $closedCourse->addSubscriptionForUser($teacher, 0, null, CourseRelUser::TEACHER);
        $closedCourse->addSubscriptionForUser($learner, 0, null, CourseRelUser::STUDENT);

        // Open to every registered user: they can view it, but not copy it.
        $openCourse = $this->createCourse('copy open '.$suffix);

        $modelCategory = (new CourseCategory())
            ->setCode('MODEL'.$suffix)
            ->setTitle('Model '.$suffix)
            ->setTreePos(1)
            ->setChildrenCount(0)
            ->setAuthCourseChild('TRUE')
        ;
        $em->persist($modelCategory);
        $modelCourse = $this->createCourse('copy model '.$suffix);
        $modelCourse->addCategory($modelCategory);
        $closedModelCourse = $this->createCourse('copy closed model '.$suffix);
        $closedModelCourse->setVisibility(Course::CLOSED);
        $closedModelCourse->addCategory($modelCategory);

        $otherUrl = (new AccessUrl())
            ->setUrl('https://copy-'.$suffix.'.example.org/')
            ->setActive(1)
            ->setCreator($admin)
            ->setSuperior($this->getAccessUrl())
        ;
        $this->getContainer()->get(AccessUrlRepository::class)->create($otherUrl);
        $otherUrlCourse = (new Course())
            ->setTitle('copy other url '.$suffix)
            ->addAccessUrl($otherUrl)
            ->setCreator($admin)
            ->setVisibility(Course::OPEN_PLATFORM)
        ;
        $this->getContainer()->get(CourseRepository::class)->create($otherUrlCourse);
        $otherUrlCourse->addSubscriptionForUser($teacher, 0, null, CourseRelUser::TEACHER);
        $otherUrlCourse->addCategory($modelCategory);
        $em->flush();

        $settingsManager->updateSetting('course.course_category_code_to_use_as_model', 'MODEL'.$suffix);

        $denied = VoterInterface::ACCESS_DENIED;
        $granted = VoterInterface::ACCESS_GRANTED;
        $cases = [
            'outsider, closed course' => [$outsider, $closedCourse, $denied, $denied],
            'outsider, course open to the platform' => [$outsider, $openCourse, $denied, $denied],
            'learner of the course' => [$learner, $closedCourse, $denied, $denied],
            'teacher of the course' => [$teacher, $closedCourse, $granted, $granted],
            'admin' => [$admin, $closedCourse, $granted, $granted],
            'outsider, model course' => [$outsider, $modelCourse, $denied, $granted],
            'outsider, closed model course' => [$outsider, $closedModelCourse, $denied, $denied],
            'teacher, course of another URL' => [$teacher, $otherUrlCourse, $denied, $denied],
            'admin of the URL, course of another URL' => [$urlAdmin, $otherUrlCourse, $denied, $denied],
            'global admin, course of another URL' => [$admin, $otherUrlCourse, $granted, $granted],
        ];

        $voter = $this->createVoter($this->getMockedRequestStack());
        foreach ($cases as $message => [$user, $course, $copyContent, $useAsTemplate]) {
            $client->loginUser($user);
            $token = $this->getContainer()->get('security.untracked_token_storage')->getToken();
            $this->assertSame($copyContent, $voter->vote($token, $course, [CourseVoter::COPY_CONTENT]), 'COPY_CONTENT: '.$message);
            $this->assertSame($useAsTemplate, $voter->vote($token, $course, [CourseVoter::USE_AS_TEMPLATE]), 'USE_AS_TEMPLATE: '.$message);
        }
    }

    /**
     * With several access URLs, a course assigned to one URL is not reachable from another one, not
     * even by its teachers, its learners or an admin of the other URL. A global admin reaches the
     * courses of their own URL and of its children. The tests run on the first access URL.
     */
    public function testViewEditAndDeleteAreScopedToTheAccessUrlsOfTheCourse(): void
    {
        $client = static::createClient();
        $em = $this->getEntityManager();
        $suffix = bin2hex(random_bytes(4));

        $currentUrl = $this->getAccessUrl();
        $childUrl = $this->createChildAccessUrl('https://scope-child-'.$suffix.'.example.org/', $currentUrl);
        $siblingUrl = $this->createChildAccessUrl('https://scope-sibling-'.$suffix.'.example.org/', $currentUrl);

        // The fixture admin is a global admin of the first (root) access URL.
        $rootGlobalAdmin = $this->getAdmin();
        $urlAdmin = $this->createUser('scope_url_admin_'.$suffix, '', '', 'ROLE_ADMIN');
        $childGlobalAdmin = $this->createUser('scope_child_global_admin_'.$suffix, '', '', 'ROLE_GLOBAL_ADMIN');
        $em->getConnection()->executeStatement(
            'UPDATE access_url_rel_user SET access_url_id = :childUrl WHERE user_id = :userId',
            ['childUrl' => $childUrl->getId(), 'userId' => $childGlobalAdmin->getId()],
        );
        $teacher = $this->createUser('scope_teacher_'.$suffix, '', '', 'ROLE_TEACHER');
        $learner = $this->createUser('scope_learner_'.$suffix, '', '', 'ROLE_STUDENT');

        $currentUrlCourse = $this->createCourse('scope current url '.$suffix);
        $childUrlCourse = $this->createCourseOfAccessUrl('scope child url '.$suffix, $childUrl);
        $siblingUrlCourse = $this->createCourseOfAccessUrl('scope sibling url '.$suffix, $siblingUrl);
        foreach ([$currentUrlCourse, $childUrlCourse, $siblingUrlCourse] as $course) {
            $course->setVisibility(Course::REGISTERED);
            $course->addSubscriptionForUser($teacher, 0, null, CourseRelUser::TEACHER);
            $course->addSubscriptionForUser($learner, 0, null, CourseRelUser::STUDENT);
        }
        $em->flush();

        $denied = VoterInterface::ACCESS_DENIED;
        $granted = VoterInterface::ACCESS_GRANTED;
        $cases = [
            'teacher, course of the current URL' => [$teacher, $currentUrlCourse, $granted, $granted],
            'teacher, course of another URL' => [$teacher, $childUrlCourse, $denied, $denied],
            'learner, course of the current URL' => [$learner, $currentUrlCourse, $granted, $denied],
            'learner, course of another URL' => [$learner, $childUrlCourse, $denied, $denied],
            'admin of the URL, course of the current URL' => [$urlAdmin, $currentUrlCourse, $granted, $granted],
            'admin of the URL, course of another URL' => [$urlAdmin, $childUrlCourse, $denied, $denied],
            'global admin of the root URL, course of a child URL' => [$rootGlobalAdmin, $childUrlCourse, $granted, $granted],
            'global admin of a child URL, course of that URL' => [$childGlobalAdmin, $childUrlCourse, $granted, $granted],
            'global admin of a child URL, course of a sibling URL' => [$childGlobalAdmin, $siblingUrlCourse, $denied, $denied],
        ];

        $voter = $this->createVoter($this->getMockedRequestStack());
        foreach ($cases as $message => [$user, $course, $view, $edit]) {
            $client->loginUser($user);
            $token = $this->getContainer()->get('security.untracked_token_storage')->getToken();
            $this->assertSame($view, $voter->vote($token, $course, [CourseVoter::VIEW]), 'VIEW: '.$message);
            $this->assertSame($edit, $voter->vote($token, $course, [CourseVoter::EDIT]), 'EDIT: '.$message);
            $this->assertSame($edit, $voter->vote($token, $course, [CourseVoter::DELETE]), 'DELETE: '.$message);
        }

        // A platform with a single access URL keeps the previous rule, whatever its course-URL rows say.
        $singleUrlHelper = $this->createStub(AccessUrlHelper::class);
        $singleUrlHelper->method('isMultiple')->willReturn(false);
        $singleUrlVoter = $this->createVoter($this->getMockedRequestStack(), $singleUrlHelper);
        $client->loginUser($teacher);
        $token = $this->getContainer()->get('security.untracked_token_storage')->getToken();
        $this->assertSame($granted, $singleUrlVoter->vote($token, $childUrlCourse, [CourseVoter::EDIT]), 'single access URL');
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

    private function createChildAccessUrl(string $url, AccessUrl $parent): AccessUrl
    {
        $accessUrl = (new AccessUrl())
            ->setUrl($url)
            ->setActive(1)
            ->setCreator($this->getAdmin())
            ->setSuperior($parent)
        ;
        $this->getContainer()->get(AccessUrlRepository::class)->create($accessUrl);

        return $accessUrl;
    }

    private function createCourseOfAccessUrl(string $title, AccessUrl $accessUrl): Course
    {
        $course = (new Course())
            ->setTitle($title)
            ->addAccessUrl($accessUrl)
            ->setCreator($this->getAdmin())
            ->setVisibility(Course::OPEN_PLATFORM)
        ;
        $this->getContainer()->get(CourseRepository::class)->create($course);

        return $course;
    }

    private function createVoter(RequestStack $requestStack, ?AccessUrlHelper $accessUrlHelper = null): CourseVoter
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
            $accessUrlHelper ?? $container->get(AccessUrlHelper::class),
            $container->get(AccessUrlScopeHelper::class),
        );
    }
}
