<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Security\Authorization\Voter;

use Chamilo\CoreBundle\Entity\AccessUrl;
use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\CourseCategory;
use Chamilo\CoreBundle\Entity\CourseRelUser;
use Chamilo\CoreBundle\Helpers\AccessUrlHelper;
use Chamilo\CoreBundle\Helpers\AccessUrlScopeHelper;
use Chamilo\CoreBundle\Repository\Node\AccessUrlRepository;
use Chamilo\CoreBundle\Repository\Node\CourseRepository;
use Chamilo\CoreBundle\Security\Authorization\Voter\CourseVoter;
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
        $request_stack = $this->getMockedRequestStack([
            'query' => ['sid' => 1],
        ]);
        $voter = $this->createVoter($request_stack);
        foreach ($tests as $message => $test) {
            [$expected, $user, $course] = $test;
            $client->loginUser($user);
            $token = $this->getContainer()->get('security.untracked_token_storage')->getToken();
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
            $requestStack,
            $container->get(EntityManagerInterface::class),
            $container->get(AccessUrlHelper::class),
            new AccessUrlScopeHelper($container->get('doctrine')->getConnection()),
        );
    }
}
