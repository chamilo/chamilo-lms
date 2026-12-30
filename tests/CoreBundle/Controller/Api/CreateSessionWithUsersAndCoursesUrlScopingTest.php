<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Controller\Api;

use Chamilo\CoreBundle\Controller\Api\CreateSessionWithUsersAndCoursesAction;
use Chamilo\CoreBundle\Dto\CreateSessionWithUsersAndCoursesInput;
use Chamilo\CoreBundle\Entity\AccessUrl;
use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\SessionRelCourse;
use Chamilo\CoreBundle\Entity\SessionRelUser;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Entity\UserAuthSource;
use Chamilo\CoreBundle\Repository\Node\AccessUrlRepository;
use Chamilo\CoreBundle\Repository\Node\CourseRepository;
use Chamilo\CoreBundle\Repository\Node\UserRepository;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session as HttpSession;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

/**
 * POST /api/advanced/create-session-with-courses-and-users accepted any course or user id a
 * session manager named, even ones registered on a completely different access URL, enrolling
 * them into a session on the manager's own portal. An admin is unaffected: multi-portal
 * assignment by an actual administrator is existing, intended behavior.
 */
final class CreateSessionWithUsersAndCoursesUrlScopingTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    public function testSessionManagerCannotEnrollCoursesOrUsersOfAnotherAccessUrl(): void
    {
        $suffix = substr(str_replace('.', '', uniqid('', true)), -12);

        $manager = $this->createUser('sesc_mgr_'.$suffix, '', '', 'ROLE_SESSION_MANAGER');
        $ownCourse = $this->createCourse('Own course '.$suffix);
        $ownStudent = $this->createUser('sesc_stu_'.$suffix);

        $foreignUrl = (new AccessUrl())
            ->setUrl('https://sesc-'.$suffix.'.example.org/')
            ->setActive(1)
            ->setCreator($this->getAdmin())
        ;
        self::getContainer()->get(AccessUrlRepository::class)->create($foreignUrl);

        $foreignCourse = (new Course())
            ->setTitle('Foreign course '.$suffix)
            ->addAccessUrl($foreignUrl)
            ->setCreator($this->getAdmin())
            ->setVisibility(Course::OPEN_PLATFORM)
        ;
        self::getContainer()->get(CourseRepository::class)->create($foreignCourse);

        $foreignUser = $this->createUserOnUrl($foreignUrl, 'sesc_fu_'.$suffix);

        $response = $this->createClientWithCredentials($this->getUserTokenFromUser($manager))->request(
            'POST',
            '/api/advanced/create-session-with-courses-and-users',
            [
                'json' => [
                    'title' => 'Scoped session '.$suffix,
                    'courseIds' => [$ownCourse->getId(), $foreignCourse->getId()],
                    'studentIds' => [$ownStudent->getId(), $foreignUser->getId()],
                    'tutorIds' => [],
                ],
            ]
        );

        $this->assertResponseIsSuccessful();
        $sessionId = $response->toArray()['id'];

        $em = $this->getEntityManager();
        $em->clear();

        $courseIds = array_map(
            static fn (SessionRelCourse $relCourse): int => (int) $relCourse->getCourse()->getId(),
            $em->getRepository(SessionRelCourse::class)->findBy(['session' => $sessionId])
        );
        self::assertContains($ownCourse->getId(), $courseIds);
        self::assertNotContains($foreignCourse->getId(), $courseIds);

        $studentIds = array_map(
            static fn (SessionRelUser $relUser): int => (int) $relUser->getUser()->getId(),
            $em->getRepository(SessionRelUser::class)->findBy(['session' => $sessionId, 'relationType' => Session::STUDENT])
        );
        self::assertContains($ownStudent->getId(), $studentIds);
        self::assertNotContains($foreignUser->getId(), $studentIds);
    }

    public function testSessionManagerCanStillCreateASessionWithItsOwnUrlCoursesAndUsers(): void
    {
        $suffix = substr(str_replace('.', '', uniqid('', true)), -12);

        $manager = $this->createUser('sesc_ok_mgr_'.$suffix, '', '', 'ROLE_SESSION_MANAGER');
        $course = $this->createCourse('Legit course '.$suffix);
        $student = $this->createUser('sesc_ok_stu_'.$suffix);

        $response = $this->createClientWithCredentials($this->getUserTokenFromUser($manager))->request(
            'POST',
            '/api/advanced/create-session-with-courses-and-users',
            [
                'json' => [
                    'title' => 'Legit session '.$suffix,
                    'courseIds' => [$course->getId()],
                    'studentIds' => [$student->getId()],
                    'tutorIds' => [],
                ],
            ]
        );

        $this->assertResponseIsSuccessful();
        $sessionId = $response->toArray()['id'];

        $em = $this->getEntityManager();
        $em->clear();

        $courseIds = array_map(
            static fn (SessionRelCourse $relCourse): int => (int) $relCourse->getCourse()->getId(),
            $em->getRepository(SessionRelCourse::class)->findBy(['session' => $sessionId])
        );
        self::assertContains($course->getId(), $courseIds);
    }

    /**
     * A plain ROLE_ADMIN (this platform also grants it separately from ROLE_GLOBAL_ADMIN — see
     * UserRoleOptions) registered in the fixture's root access URL must not be treated as an
     * unrestricted global admin: AccessUrlScopeHelper's root-registration check is role-agnostic,
     * so using it for this role too would wrongly let any root-registered ROLE_ADMIN reach every
     * URL's courses and users.
     */
    public function testPlainRoleAdminCannotEnrollCoursesOrUsersOfAnotherAccessUrl(): void
    {
        $suffix = substr(str_replace('.', '', uniqid('', true)), -12);

        $plainAdmin = $this->createUser('sesc_plain_admin_'.$suffix, '', '', 'ROLE_ADMIN');
        $ownCourse = $this->createCourse('Plain admin own course '.$suffix);
        $ownStudent = $this->createUser('sesc_plain_stu_'.$suffix);

        $foreignUrl = (new AccessUrl())
            ->setUrl('https://sesc-plain-'.$suffix.'.example.org/')
            ->setActive(1)
            ->setCreator($this->getAdmin())
        ;
        self::getContainer()->get(AccessUrlRepository::class)->create($foreignUrl);

        $foreignCourse = (new Course())
            ->setTitle('Plain admin foreign course '.$suffix)
            ->addAccessUrl($foreignUrl)
            ->setCreator($this->getAdmin())
            ->setVisibility(Course::OPEN_PLATFORM)
        ;
        self::getContainer()->get(CourseRepository::class)->create($foreignCourse);
        $foreignUser = $this->createUserOnUrl($foreignUrl, 'sesc_plain_fu_'.$suffix);

        $response = $this->createClientWithCredentials($this->getUserTokenFromUser($plainAdmin))->request(
            'POST',
            '/api/advanced/create-session-with-courses-and-users',
            [
                'json' => [
                    'title' => 'Plain admin session '.$suffix,
                    'courseIds' => [$ownCourse->getId(), $foreignCourse->getId()],
                    'studentIds' => [$ownStudent->getId(), $foreignUser->getId()],
                    'tutorIds' => [],
                ],
            ]
        );

        $this->assertResponseIsSuccessful();
        $sessionId = $response->toArray()['id'];

        $em = $this->getEntityManager();
        $em->clear();

        $courseIds = array_map(
            static fn (SessionRelCourse $relCourse): int => (int) $relCourse->getCourse()->getId(),
            $em->getRepository(SessionRelCourse::class)->findBy(['session' => $sessionId])
        );
        self::assertContains($ownCourse->getId(), $courseIds);
        self::assertNotContains($foreignCourse->getId(), $courseIds);

        $studentIds = array_map(
            static fn (SessionRelUser $relUser): int => (int) $relUser->getUser()->getId(),
            $em->getRepository(SessionRelUser::class)->findBy(['session' => $sessionId, 'relationType' => Session::STUDENT])
        );
        self::assertContains($ownStudent->getId(), $studentIds);
        self::assertNotContains($foreignUser->getId(), $studentIds);
    }

    public function testUrlScopedAdminCannotEnrollCoursesOrUsersOutsideItsSubtree(): void
    {
        $suffix = substr(str_replace('.', '', uniqid('', true)), -12);

        /** @var AccessUrlRepository $urlRepo */
        $urlRepo = self::getContainer()->get(AccessUrlRepository::class);

        $syntheticRoot = (new AccessUrl())
            ->setUrl('https://sesc-root-'.$suffix.'.example.org/')
            ->setActive(1)
            ->setCreator($this->getAdmin())
        ;
        $urlRepo->create($syntheticRoot);

        $childUrl = (new AccessUrl())
            ->setUrl('https://sesc-child-'.$suffix.'.example.org/')
            ->setActive(1)
            ->setCreator($this->getAdmin())
            ->setSuperior($syntheticRoot)
        ;
        $urlRepo->create($childUrl);

        $scopedAdmin = $this->createUserOnUrl($childUrl, 'sesc_scoped_admin_'.$suffix, 'ROLE_GLOBAL_ADMIN');
        $ownCourse = (new Course())
            ->setTitle('Subtree course '.$suffix)
            ->addAccessUrl($childUrl)
            ->setCreator($this->getAdmin())
            ->setVisibility(Course::OPEN_PLATFORM)
        ;
        self::getContainer()->get(CourseRepository::class)->create($ownCourse);
        $ownStudent = $this->createUserOnUrl($childUrl, 'sesc_scoped_stu_'.$suffix);

        $foreignUrl = (new AccessUrl())
            ->setUrl('https://sesc-foreign-'.$suffix.'.example.org/')
            ->setActive(1)
            ->setCreator($this->getAdmin())
        ;
        $urlRepo->create($foreignUrl);

        $foreignCourse = (new Course())
            ->setTitle('Foreign admin-scope course '.$suffix)
            ->addAccessUrl($foreignUrl)
            ->setCreator($this->getAdmin())
            ->setVisibility(Course::OPEN_PLATFORM)
        ;
        self::getContainer()->get(CourseRepository::class)->create($foreignCourse);
        $foreignUser = $this->createUserOnUrl($foreignUrl, 'sesc_scoped_fu_'.$suffix);

        // The real HTTP path (CheckPassportEvent's UserAuthSourceListener/UserAccessUrlListener)
        // authenticates against whichever access URL the request's Host header resolves to, which
        // the test client cannot point at this throwaway childUrl domain. AccessUrlScopeHelper's
        // scoping itself does not depend on the current request's URL at all (only on which
        // access URLs the actor is registered in), so invoke the already-authorized action
        // directly, with the actor's token set the same way a real authenticated request would
        // have it, instead of going through the HTTP/JWT layer.
        self::getContainer()->get(TokenStorageInterface::class)->setToken(
            new UsernamePasswordToken($scopedAdmin, 'main', $scopedAdmin->getRoles())
        );

        // SessionListener::prePersist() reads the access URL to attach to the new session from
        // the current request's PHP session ('access_url_id'), not from the actor: push one.
        $httpSession = new HttpSession(new MockArraySessionStorage());
        $httpSession->set('access_url_id', $childUrl->getId());
        $request = Request::create('/');
        $request->setSession($httpSession);
        self::getContainer()->get('request_stack')->push($request);

        $input = new CreateSessionWithUsersAndCoursesInput();
        $input->setTitle('Admin-scoped session '.$suffix);
        $input->setCourseIds([(int) $ownCourse->getId(), (int) $foreignCourse->getId()]);
        $input->setStudentIds([(int) $ownStudent->getId(), (int) $foreignUser->getId()]);
        $input->setTutorIds([]);

        /** @var CreateSessionWithUsersAndCoursesAction $action */
        $action = self::getContainer()->get(CreateSessionWithUsersAndCoursesAction::class);
        $session = $action($input);
        $sessionId = $session->getId();

        $em = $this->getEntityManager();
        $em->clear();

        $courseIds = array_map(
            static fn (SessionRelCourse $relCourse): int => (int) $relCourse->getCourse()->getId(),
            $em->getRepository(SessionRelCourse::class)->findBy(['session' => $sessionId])
        );
        self::assertContains($ownCourse->getId(), $courseIds);
        self::assertNotContains($foreignCourse->getId(), $courseIds);

        $studentIds = array_map(
            static fn (SessionRelUser $relUser): int => (int) $relUser->getUser()->getId(),
            $em->getRepository(SessionRelUser::class)->findBy(['session' => $sessionId, 'relationType' => Session::STUDENT])
        );
        self::assertContains($ownStudent->getId(), $studentIds);
        self::assertNotContains($foreignUser->getId(), $studentIds);
    }

    private function createUserOnUrl(AccessUrl $accessUrl, string $username, string $role = ''): User
    {
        /** @var UserRepository $repo */
        $repo = self::getContainer()->get(UserRepository::class);

        $user = $repo->createUser()
            ->setLastname($username)
            ->setFirstname($username)
            ->setUsername($username)
            ->setStatus(1)
            ->setPlainPassword($username)
            ->setEmail($username.'@example.com')
            ->setCreator($this->getAdmin())
            ->setCurrentUrl($accessUrl)
            ->addAuthSourceByAuthentication(UserAuthSource::PLATFORM, $accessUrl)
        ;
        if ('' !== $role) {
            $user->addRole($role);
        }
        $repo->updateUser($user);

        return $user;
    }
}
