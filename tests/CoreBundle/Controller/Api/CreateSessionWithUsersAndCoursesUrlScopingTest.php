<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Controller\Api;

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

    private function createUserOnUrl(AccessUrl $accessUrl, string $username): User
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
        $repo->updateUser($user);

        return $user;
    }
}
