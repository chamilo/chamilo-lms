<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Security\Authorization\Voter;

use Chamilo\CoreBundle\Entity\AccessUrl;
use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\CourseRelUser;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Helpers\AccessUrlHelper;
use Chamilo\CoreBundle\Helpers\AccessUrlScopeHelper;
use Chamilo\CoreBundle\Helpers\SessionVisibilityHelper;
use Chamilo\CoreBundle\Repository\Node\AccessUrlRepository;
use Chamilo\CoreBundle\Repository\SessionRepository;
use Chamilo\CoreBundle\Security\Authorization\Voter\SessionVoter;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\Tests\ChamiloTestTrait;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Security\Core\Authorization\AccessDecisionManagerInterface;
use Symfony\Component\Security\Core\Authorization\Voter\VoterInterface;

class SessionVoterTest extends WebTestCase
{
    use ChamiloTestTrait;

    // @dataProvider provideVoteTests not working
    public function testVote(): void
    {
        $client = static::createClient();
        $tests = $this->provideVoteTests();
        $voter = $this->getContainer()->get(SessionVoter::class);
        foreach ($tests as $message => $test) {
            [$expected, $user, $session] = $test;
            $client->loginUser($user);
            $token = $this->getContainer()->get('security.untracked_token_storage')->getToken();
            $this->assertSame($expected, $voter->vote($token, $session, ['VIEW']), $message);
        }
    }

    /**
     * With several access URLs, a session assigned to one URL is not reachable from another one, not
     * even by its learners, its session admin or an admin of the other URL. A global admin reaches the
     * sessions of their own URL and of its children. The tests run on the first access URL.
     */
    public function testViewEditAndDeleteAreScopedToTheAccessUrlsOfTheSession(): void
    {
        $client = static::createClient();
        $em = $this->getEntityManager();
        $suffix = bin2hex(random_bytes(4));

        $currentUrl = $this->getAccessUrl();
        $childUrl = $this->createChildAccessUrl('https://session-scope-child-'.$suffix.'.example.org/', $currentUrl);
        $siblingUrl = $this->createChildAccessUrl('https://session-scope-sibling-'.$suffix.'.example.org/', $currentUrl);

        // The fixture admin is a global admin of the first (root) access URL.
        $rootGlobalAdmin = $this->getAdmin();
        $urlAdmin = $this->createUser('session_scope_url_admin_'.$suffix, '', '', 'ROLE_ADMIN');
        $childGlobalAdmin = $this->createUser('session_scope_child_global_admin_'.$suffix, '', '', 'ROLE_GLOBAL_ADMIN');
        $em->getConnection()->executeStatement(
            'UPDATE access_url_rel_user SET access_url_id = :childUrl WHERE user_id = :userId',
            ['childUrl' => $childUrl->getId(), 'userId' => $childGlobalAdmin->getId()],
        );
        $sessionAdmin = $this->createUser('session_scope_session_admin_'.$suffix, '', '', 'ROLE_SESSION_MANAGER');
        $learner = $this->createUser('session_scope_learner_'.$suffix, '', '', 'ROLE_STUDENT');
        $course = $this->createCourse('session scope course '.$suffix);

        $currentUrlSession = $this->createSessionOfAccessUrl('session scope current url '.$suffix, $currentUrl);
        $childUrlSession = $this->createSessionOfAccessUrl('session scope child url '.$suffix, $childUrl);
        $siblingUrlSession = $this->createSessionOfAccessUrl('session scope sibling url '.$suffix, $siblingUrl);
        foreach ([$currentUrlSession, $childUrlSession, $siblingUrlSession] as $session) {
            $session->addCourse($course);
            $session->addUserInCourse(Session::STUDENT, $learner, $course);
            $session->addSessionAdmin($sessionAdmin);
            $em->persist($session);
        }
        $em->flush();

        $denied = VoterInterface::ACCESS_DENIED;
        $granted = VoterInterface::ACCESS_GRANTED;
        $cases = [
            'learner, session of the current URL' => [$learner, $currentUrlSession, $granted, $denied],
            'learner, session of another URL' => [$learner, $childUrlSession, $denied, $denied],
            // VIEW only covers coaches and learners; a session admin manages the session through EDIT.
            'session admin, session of the current URL' => [$sessionAdmin, $currentUrlSession, $denied, $granted],
            'session admin, session of another URL' => [$sessionAdmin, $childUrlSession, $denied, $denied],
            'admin of the URL, session of the current URL' => [$urlAdmin, $currentUrlSession, $granted, $granted],
            'admin of the URL, session of another URL' => [$urlAdmin, $childUrlSession, $denied, $denied],
            'global admin of the root URL, session of a child URL' => [$rootGlobalAdmin, $childUrlSession, $granted, $granted],
            'global admin of a child URL, session of that URL' => [$childGlobalAdmin, $childUrlSession, $granted, $granted],
            'global admin of a child URL, session of a sibling URL' => [$childGlobalAdmin, $siblingUrlSession, $denied, $denied],
        ];

        $voter = $this->getContainer()->get(SessionVoter::class);
        foreach ($cases as $message => [$user, $session, $view, $edit]) {
            $client->loginUser($user);
            $token = $this->getContainer()->get('security.untracked_token_storage')->getToken();
            $this->assertSame($view, $voter->vote($token, $session, [SessionVoter::VIEW]), 'VIEW: '.$message);
            $this->assertSame($edit, $voter->vote($token, $session, [SessionVoter::EDIT]), 'EDIT: '.$message);
            $this->assertSame($edit, $voter->vote($token, $session, [SessionVoter::DELETE]), 'DELETE: '.$message);
        }

        // A platform with a single access URL keeps the previous rule, whatever its session-URL rows say.
        $singleUrlHelper = $this->createStub(AccessUrlHelper::class);
        $singleUrlHelper->method('isMultiple')->willReturn(false);
        $container = $this->getContainer();
        $singleUrlVoter = new SessionVoter(
            $container->get(AccessDecisionManagerInterface::class),
            $container->get(SettingsManager::class),
            $container->get(SessionVisibilityHelper::class),
            $singleUrlHelper,
            $container->get(AccessUrlScopeHelper::class),
        );
        $client->loginUser($urlAdmin);
        $token = $this->getContainer()->get('security.untracked_token_storage')->getToken();
        $this->assertSame($granted, $singleUrlVoter->vote($token, $childUrlSession, [SessionVoter::EDIT]), 'single access URL');
    }

    public function provideVoteTests()
    {
        $em = $this->getEntityManager();
        $admin = $this->getAdmin();
        $student = $this->createUser('student');
        $studentWithAccess = $this->createUser('student_access');

        $teacher = $this->createUser('teacher', '', '', 'ROLE_TEACHER');
        $teacherWithAccess = $this->createUser('teacher_with_access', '', '', 'ROLE_TEACHER');

        $session = $this->createSession('session');
        $publicCourse = $this->createCourse('public');
        $publicCourse->addSubscriptionForUser($studentWithAccess, 0, null, CourseRelUser::STUDENT);
        $publicCourse->addSubscriptionForUser($teacherWithAccess, 0, null, CourseRelUser::TEACHER);
        $em->persist($publicCourse);

        $session->addCourse($publicCourse);
        $em->persist($session);
        $em->flush();

        $denied = VoterInterface::ACCESS_DENIED;
        $granted = VoterInterface::ACCESS_GRANTED;

        yield 'admin access to course' => [$granted, $admin, $session];

        yield 'student access to course' => [$denied, $student, $session];

        yield 'studentWithAccess access to course' => [$denied, $studentWithAccess, $session];

        yield 'teacher no access to course' => [$denied, $teacher, $session];

        yield 'teacher with access to course' => [$denied, $teacherWithAccess, $session];

        $session->addUserInCourse(Session::STUDENT, $studentWithAccess, $publicCourse);
        $session->addUserInCourse(Session::COURSE_COACH, $teacherWithAccess, $publicCourse);
        $em->persist($session);
        $em->flush();

        yield 'admin access to course in session' => [$granted, $admin, $session];

        yield 'student access to course in session' => [$denied, $student, $session];

        yield 'studentWithAccess access to course in session' => [$granted, $studentWithAccess, $session];

        yield 'teacher no access to course in session' => [$denied, $teacher, $session];
        // yield 'teacher with access to course in session' => [$granted, $teacherWithAccess, $session];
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

    private function createSessionOfAccessUrl(string $title, AccessUrl $accessUrl): Session
    {
        $session = (new Session())
            ->setTitle($title)
            ->addGeneralCoach($this->getAdmin())
            ->addAccessUrl($accessUrl)
        ;
        $this->getContainer()->get(SessionRepository::class)->update($session);

        return $session;
    }
}
