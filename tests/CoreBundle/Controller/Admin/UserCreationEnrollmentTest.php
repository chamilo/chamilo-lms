<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Controller\Admin;

use Chamilo\CoreBundle\Entity\AccessUrl;
use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\CourseRelUser;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Repository\Node\AccessUrlRepository;
use Chamilo\CoreBundle\Repository\Node\CourseRepository;
use Chamilo\CoreBundle\Repository\Node\UserRepository;
use Chamilo\CoreBundle\Repository\SessionRepository;
use Chamilo\CoreBundle\Service\Enrollment\UserCreationEnrollmentService;
use Chamilo\Tests\ChamiloTestTrait;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

use const JSON_THROW_ON_ERROR;

class UserCreationEnrollmentTest extends WebTestCase
{
    use ChamiloTestTrait;

    public function testCreationAddsAllSelectedSubscriptionsWithoutReplacingExistingLearners(): void
    {
        $client = static::createClient();
        $admin = $this->getAdmin();
        $courseA = $this->createCourse('Enrollment direct A');
        $courseB = $this->createCourse('Enrollment direct B');
        $sessionCourse = $this->createCourse('Enrollment session course');
        $existing = $this->createUser('b32_existing_learner', '', '', 'ROLE_STUDENT');
        $sessionA = $this->createSession('Enrollment session A');
        $sessionA->addCourse($sessionCourse)->setSendSubscriptionNotification(false)->setNotifyBoss(false);
        $sessionA->addUserInSession(Session::STUDENT, $existing);
        $sessionA->addUserInCourse(Session::STUDENT, $existing, $sessionCourse);
        $sessionB = $this->createSession('Enrollment session B');
        $sessionB->addCourse($courseA)->setSendSubscriptionNotification(false)->setNotifyBoss(false);
        $repository = static::getContainer()->get(SessionRepository::class);
        $repository->update($sessionA);
        $repository->update($sessionB);
        $client->loginUser($admin);

        $client->request('POST', '/admin/user-add-action?cid=0&sid=0&gid=0', $this->payload('b32_new_learner') + [
            'courseIds' => [$courseA->getId(), $courseB->getId(), $courseA->getId()],
            'sessionIds' => [$sessionA->getId(), $sessionB->getId(), $sessionA->getId()],
        ], [], ['HTTP_SEC_FETCH_SITE' => 'same-origin']);

        $this->assertResponseIsSuccessful();
        $data = json_decode((string) $client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertTrue($data['success']);
        $this->assertArrayNotHasKey('enrollmentWarning', $data);
        $id = (int) $data['userId'];
        $conn = $this->getEntityManager()->getConnection();
        $direct = $conn->fetchFirstColumn('SELECT c_id FROM course_rel_user WHERE user_id = ? AND c_id IN (?, ?, ?) AND status = ? ORDER BY c_id', [$id, $courseA->getId(), $courseB->getId(), $sessionCourse->getId(), CourseRelUser::STUDENT]);
        $this->assertSame([$courseA->getId(), $courseB->getId()], array_map('intval', $direct));
        foreach ([[$sessionA->getId(), $sessionCourse->getId()], [$sessionB->getId(), $courseA->getId()]] as [$sid, $cid]) {
            $this->assertSame(1, (int) $conn->fetchOne('SELECT COUNT(*) FROM session_rel_user WHERE session_id = ? AND user_id = ? AND relation_type = ?', [$sid, $id, Session::STUDENT]));
            $this->assertSame(1, (int) $conn->fetchOne('SELECT COUNT(*) FROM session_rel_course_rel_user WHERE session_id = ? AND c_id = ? AND user_id = ? AND status = ?', [$sid, $cid, $id, Session::STUDENT]));
        }
        $this->assertSame(1, (int) $conn->fetchOne('SELECT COUNT(*) FROM session_rel_user WHERE session_id = ? AND user_id = ? AND relation_type = ?', [$sessionA->getId(), $existing->getId(), Session::STUDENT]));
        $this->assertSame(1, (int) $conn->fetchOne('SELECT COUNT(*) FROM session_rel_course_rel_user WHERE session_id = ? AND c_id = ? AND user_id = ? AND status = ?', [$sessionA->getId(), $sessionCourse->getId(), $existing->getId(), Session::STUDENT]));
    }

    public function testInvalidTargetRejectsEntireRequestBeforeAccountCreation(): void
    {
        $client = static::createClient();
        $course = $this->createCourse('Enrollment valid target');
        $client->loginUser($this->getAdmin());
        $client->request('POST', '/admin/user-add-action?cid=0&sid=0&gid=0', $this->payload('b32_invalid_target') + [
            'courseIds' => [$course->getId(), 2147483647],
        ], [], ['HTTP_SEC_FETCH_SITE' => 'same-origin']);

        $this->assertResponseStatusCodeSame(403);
        $this->assertNull(static::getContainer()->get(UserRepository::class)->findOneBy(['username' => 'b32_invalid_target']));
    }

    public function testMalformedSelectionIsRejectedBeforeAccountCreation(): void
    {
        $client = static::createClient();
        $client->loginUser($this->getAdmin());
        $client->request('POST', '/admin/user-add-action', $this->payload('b32_malformed') + [
            'courseIds' => [['123']],
        ], [], ['HTTP_SEC_FETCH_SITE' => 'same-origin']);
        $this->assertResponseStatusCodeSame(400);
        $this->assertNull(static::getContainer()->get(UserRepository::class)->findOneBy(['username' => 'b32_malformed']));
    }

    public function testSessionManagerCannotSubmitEnrollmentTargets(): void
    {
        $client = static::createClient();
        $course = $this->createCourse('Enrollment restricted target');
        $manager = $this->createUser('b32_session_manager', '', '', 'ROLE_SESSION_MANAGER');
        $client->loginUser($manager);
        $client->request('POST', '/admin/user-add-action', $this->payload('b32_denied') + [
            'courseIds' => [$course->getId()],
        ], [], ['HTTP_SEC_FETCH_SITE' => 'same-origin']);
        $this->assertResponseStatusCodeSame(403);
        $this->assertNull(static::getContainer()->get(UserRepository::class)->findOneBy(['username' => 'b32_denied']));
    }

    public function testTeacherAccountCannotUseLearnerEnrollment(): void
    {
        $client = static::createClient();
        $course = $this->createCourse('Enrollment learner-only target');
        $client->loginUser($this->getAdmin());
        $payload = $this->payload('b32_teacher_target');
        $payload['roles'] = ['ROLE_TEACHER', 'ROLE_STUDENT'];
        $payload['courseIds'] = [$course->getId()];
        $client->request('POST', '/admin/user-add-action', $payload, [], ['HTTP_SEC_FETCH_SITE' => 'same-origin']);
        $this->assertResponseStatusCodeSame(403);
        $this->assertNull(static::getContainer()->get(UserRepository::class)->findOneBy(['username' => 'b32_teacher_target']));
    }

    public function testOptionsAndValidationExcludeForeignPortalAndMixedPortalSessions(): void
    {
        static::createClient();
        $main = $this->getAccessUrl();
        $other = (new AccessUrl())->setUrl('https://b32-'.uniqid().'.example.org/')->setActive(1)->setCreator($this->getAdmin())->setSuperior($main);
        static::getContainer()->get(AccessUrlRepository::class)->create($other);
        $local = $this->createCourse('Enrollment local course');
        $foreign = (new Course())->setTitle('Enrollment foreign course')->addAccessUrl($other)->setCreator($this->getAdmin())->setVisibility(Course::REGISTERED);
        static::getContainer()->get(CourseRepository::class)->create($foreign);
        $localSession = $this->createSession('Enrollment local session');
        $localSession->addCourse($local);
        $mixedSession = $this->createSession('Enrollment mixed session');
        $mixedSession->addCourse($foreign);
        $foreignSession = (new Session())->setTitle('Enrollment foreign session')->addGeneralCoach($this->getAdmin())->addAccessUrl($other)->addCourse($foreign);
        $repo = static::getContainer()->get(SessionRepository::class);
        $repo->update($localSession);
        $repo->update($mixedSession);
        $repo->update($foreignSession);

        $service = static::getContainer()->get(UserCreationEnrollmentService::class);
        $options = $service->getOptions($main);
        $this->assertContains($local->getId(), array_column($options['courses'], 'value'));
        $this->assertNotContains($foreign->getId(), array_column($options['courses'], 'value'));
        $this->assertContains($localSession->getId(), array_column($options['sessions'], 'value'));
        $this->assertNotContains($mixedSession->getId(), array_column($options['sessions'], 'value'));
        $this->assertNotContains($foreignSession->getId(), array_column($options['sessions'], 'value'));
        $this->assertNull($service->validateSelection($main, [(int) $local->getId(), (int) $foreign->getId()], []));
        $this->assertNull($service->validateSelection($main, [], [(int) $mixedSession->getId()]));
        $this->assertNull($service->validateSelection($main, [], [(int) $foreignSession->getId()]));
        $this->assertCount(2, $service->validateSelection($other, [(int) $foreign->getId()], [(int) $foreignSession->getId()]));
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(string $username): array
    {
        return [
            'firstname' => 'Enrollment',
            'lastname' => 'Test',
            'email' => $username.'@example.com',
            'username' => $username,
            'authSource' => ['platform'],
            'roles' => ['ROLE_STUDENT'],
            'locale' => 'en_US',
            'sendMail' => '0',
            'active' => '1',
            'passwordMode' => 'auto',
        ];
    }
}
