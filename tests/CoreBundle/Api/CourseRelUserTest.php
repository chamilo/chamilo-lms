<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Api;

use Chamilo\CoreBundle\Entity\AccessUrl;
use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\CourseRelUser;
use Chamilo\CoreBundle\Entity\Sequence;
use Chamilo\CoreBundle\Entity\SequenceResource;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Repository\CourseRelUserRepository;
use Chamilo\CoreBundle\Repository\Node\AccessUrlRepository;
use Chamilo\CoreBundle\Repository\Node\CourseRepository;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;
use Doctrine\ORM\EntityManagerInterface;
use Fhaculty\Graph\Graph;

class CourseRelUserTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    // -------------------------------------------------------------------------
    // Helpers
    // -------------------------------------------------------------------------

    private function createAdminUser(string $suffix): User
    {
        return $this->createUser('cru_admin_'.$suffix, 'cru_admin_'.$suffix, '', 'ROLE_ADMIN');
    }

    private function getCourseIri(Course $course): string
    {
        return '/api/courses/'.$course->getId();
    }

    private function subscription(Course $course, User $user): CourseRelUser
    {
        $subscription = $this->getEntityManager()->getRepository(CourseRelUser::class)
            ->findOneBy(['course' => $course->getId(), 'user' => $user->getId()])
        ;
        self::assertInstanceOf(CourseRelUser::class, $subscription);

        return $subscription;
    }

    private function assertSubscriptionStatus(int $expected, User $user, CourseRelUser $subscription, string $message = '', string $query = ''): void
    {
        $status = $this->createClientWithCredentials($this->getUserTokenFromUser($user))
            ->request('GET', '/api/course_rel_users/'.$subscription->getId().$query)
            ->getStatusCode()
        ;
        self::assertSame($expected, $status, $message);
    }

    /**
     * The users of the course that the collection returns without the course filter.
     *
     * @return list<int>
     */
    private function listedUsers(User $user, int $courseId): array
    {
        $data = $this->createClientWithCredentials($this->getUserTokenFromUser($user))
            ->request('GET', '/api/course_rel_users?itemsPerPage=1000')
            ->toArray()
        ;
        $em = $this->getEntityManager();
        $em->clear();
        $ids = [];
        foreach ($data['hydra:member'] as $member) {
            $subscription = $em->find(CourseRelUser::class, (int) basename((string) $member['@id']));
            if ($courseId === $subscription?->getCourse()->getId()) {
                $ids[] = (int) $subscription->getUser()->getId();
            }
        }

        return $ids;
    }

    // -------------------------------------------------------------------------
    // GET /api/course_rel_users/{id}
    // -------------------------------------------------------------------------

    public function testGetSingleCourseRelUserAsAdmin(): void
    {
        $course = $this->createCourse('Test Course Get Single');
        $student = $this->createUser('student_get_single');
        $admin = $this->createAdminUser('get_single');

        $em = $this->getEntityManager();
        $subscription = (new CourseRelUser())
            ->setCourse($course)
            ->setUser($student)
            ->setStatus(CourseRelUser::STUDENT)
            ->setRelationType(0)
        ;
        $em->persist($subscription);
        $em->flush();

        $tokenAdmin = $this->getUserTokenFromUser($admin);

        $this->createClientWithCredentials($tokenAdmin)->request(
            'GET',
            '/api/course_rel_users/'.$subscription->getId(),
        );

        $this->assertResponseIsSuccessful();
        $this->assertResponseStatusCodeSame(200);
        $this->assertResponseHeaderSame('content-type', 'application/ld+json');
        $this->assertJsonContains([
            '@context' => '/api/contexts/CourseRelUser',
            '@type' => 'CourseRelUser',
            'status' => CourseRelUser::STUDENT,
        ]);
    }

    public function testGetSingleCourseRelUserAsOwnerStudent(): void
    {
        $course = $this->createCourse('Test Course Owner Student');
        $student = $this->createUser('student_owner');

        $em = $this->getEntityManager();
        $subscription = (new CourseRelUser())
            ->setCourse($course)
            ->setUser($student)
            ->setStatus(CourseRelUser::STUDENT)
            ->setRelationType(0)
        ;
        $em->persist($subscription);
        $em->flush();

        $tokenStudent = $this->getUserTokenFromUser($student);

        $this->createClientWithCredentials($tokenStudent)->request(
            'GET',
            '/api/course_rel_users/'.$subscription->getId(),
        );

        $this->assertResponseIsSuccessful();
        $this->assertResponseStatusCodeSame(200);
    }

    public function testGetSingleCourseRelUserForbiddenForOtherUser(): void
    {
        $course = $this->createCourse('Test Course Forbidden Single');
        $student = $this->createUser('student_for_bid');
        $otherUser = $this->createUser('other_user_get');

        $em = $this->getEntityManager();
        $subscription = (new CourseRelUser())
            ->setCourse($course)
            ->setUser($student)
            ->setStatus(CourseRelUser::STUDENT)
            ->setRelationType(0)
        ;
        $em->persist($subscription);
        $em->flush();

        $tokenOther = $this->getUserTokenFromUser($otherUser);

        $this->createClientWithCredentials($tokenOther)->request(
            'GET',
            '/api/course_rel_users/'.$subscription->getId(),
        );

        $this->assertResponseStatusCodeSame(403);
    }

    public function testGetSingleCourseRelUserAsTeacher(): void
    {
        $course = $this->createCourse('Test Course Teacher View');
        $student = $this->createUser('student_viewed_by_teacher');
        $teacher = $this->createUser('teacher_viewer', '', '', 'ROLE_TEACHER');

        $em = $this->getEntityManager();
        $subscription = (new CourseRelUser())
            ->setCourse($course)
            ->setUser($student)
            ->setStatus(CourseRelUser::STUDENT)
            ->setRelationType(0)
        ;
        $em->persist($subscription);
        $course->addUserAsTeacher($teacher);
        $em->flush();

        $this->assertSubscriptionStatus(200, $teacher, $subscription);
        $this->assertSubscriptionStatus(
            403,
            $this->createUser('teacher_of_nothing', '', '', 'ROLE_TEACHER'),
            $subscription,
            'the teacher role alone does not open the courses of others'
        );
    }

    /**
     * Leaving the course filter out must not show what the course voter refuses with it.
     */
    public function testALearnerReadsNoOtherSubscriptionOfACourseTheyCannotEnter(): void
    {
        $course = $this->createCourse('Closed subscriptions');
        $course->setVisibility(Course::REGISTERED);
        $learner = $this->createUser('cru_closed_learner');
        $other = $this->createUser('cru_closed_other');
        $teacher = $this->createUser('cru_closed_teacher', '', '', 'ROLE_TEACHER');
        $course->addUserAsStudent($learner);
        $course->addUserAsStudent($other);
        $course->addUserAsTeacher($teacher);
        $this->getEntityManager()->flush();
        $courseId = (int) $course->getId();
        $own = $this->subscription($course, $learner);
        $foreign = $this->subscription($course, $other);

        $this->assertCount(3, $this->listedUsers($learner, $courseId));
        $this->assertSubscriptionStatus(200, $learner, $foreign);

        foreach ([Course::CLOSED, Course::HIDDEN] as $visibility) {
            $em = $this->getEntityManager();
            $em->find(Course::class, $courseId)->setVisibility($visibility);
            $em->flush();

            $this->assertSame([$learner->getId()], $this->listedUsers($learner, $courseId));
            $this->assertSubscriptionStatus(200, $learner, $own);
            $this->assertSubscriptionStatus(403, $learner, $foreign);
            $this->assertCount(Course::CLOSED === $visibility ? 3 : 1, $this->listedUsers($teacher, $courseId));
            $this->assertSubscriptionStatus(Course::CLOSED === $visibility ? 200 : 403, $teacher, $foreign);
        }
    }

    public function testASuspendedLearnerDoesNotReadTheOtherSubscriptions(): void
    {
        $course = $this->createCourse('Suspended subscriptions');
        $learner = $this->createUser('cru_suspended_learner');
        $other = $this->createUser('cru_suspended_other');
        $course->addUserAsStudent($learner);
        $course->addUserAsStudent($other);
        $session = $this->createSession('Suspended subscriptions session');
        $session->addCourse($course);
        $this->getEntityManager()->flush();
        $session->addUserInCourse(Session::STUDENT, $learner, $course);
        $this->getEntityManager()->flush();
        $foreign = $this->subscription($course, $other);
        self::getContainer()->get(SettingsManager::class)->updateSetting('workflows.teacher_defined_student_access_to_course', 'true');
        $this->assertSubscriptionStatus(200, $learner, $foreign);

        $this->subscription($course, $learner)->setVisibility(0);
        $this->getEntityManager()->flush();

        $this->assertSubscriptionStatus(403, $learner, $foreign);
        $this->assertSubscriptionStatus(403, $learner, $foreign, 'the session of the learner does not lift the suspension', '?sid='.$session->getId());
        $this->assertNotContains($other->getId(), $this->listedUsers($learner, (int) $course->getId()));
    }

    public function testALearnerReadsNoOtherSubscriptionOfACourseLockedByItsPrerequisites(): void
    {
        $required = $this->createCourse('Required subscriptions');
        $locked = $this->createCourse('Locked subscriptions');
        $learner = $this->createUser('cru_locked_learner');
        $other = $this->createUser('cru_locked_other');
        foreach ([$required, $locked] as $course) {
            $course->setVisibility(Course::REGISTERED);
            $course->addUserAsStudent($learner);
            $course->addUserAsStudent($other);
        }
        $this->getEntityManager()->flush();
        $foreign = $this->subscription($locked, $other);
        $this->assertCount(2, $this->listedUsers($learner, (int) $locked->getId()));

        $graph = new Graph();
        $graph->createVertex((int) $required->getId())->createEdgeTo($graph->createVertex((int) $locked->getId()));
        $em = $this->getEntityManager();
        $sequence = (new Sequence())->setTitle('Prerequisites of the subscriptions')->setGraphAndSerialize($graph);
        $em->persist($sequence);
        foreach ([$required, $locked] as $course) {
            $em->persist(
                (new SequenceResource())
                    ->setSequence($sequence)
                    ->setResourceId((int) $course->getId())
                    ->setType(SequenceResource::COURSE_TYPE)
            );
        }
        $em->flush();

        $this->assertSubscriptionStatus(403, $learner, $foreign);
        $this->assertSame([$learner->getId()], $this->listedUsers($learner, (int) $locked->getId()));
        $this->assertCount(2, $this->listedUsers($learner, (int) $required->getId()), 'the required course is open');
    }

    public function testASessionAdminReadsTheSubscriptionsOfTheirSessionsOnly(): void
    {
        self::getContainer()->get(SettingsManager::class)->updateSetting('session.allow_session_admins_to_manage_all_sessions', 'false');
        $manager = $this->createUser('cru_session_admin', '', '', 'ROLE_SESSION_MANAGER');
        $learner = $this->createUser('cru_session_admin_learner');
        $managed = $this->createCourse('Managed subscriptions');
        $unmanaged = $this->createCourse('Unmanaged subscriptions');
        foreach ([$managed, $unmanaged] as $course) {
            $course->setVisibility(Course::REGISTERED);
            $course->addUserAsStudent($learner);
        }
        $session = $this->createSession('Managed subscriptions session');
        $session->addCourse($managed);
        $session->addSessionAdmin($manager);
        $this->createSession('Unmanaged subscriptions session')->addCourse($unmanaged);
        $this->getEntityManager()->flush();

        $this->assertSame([$learner->getId()], $this->listedUsers($manager, (int) $managed->getId()));
        $this->assertSame([], $this->listedUsers($manager, (int) $unmanaged->getId()));
        $this->assertSubscriptionStatus(200, $manager, $this->subscription($managed, $learner));
        $this->assertSubscriptionStatus(403, $manager, $this->subscription($unmanaged, $learner));

        // The filter takes the IRI of the course too, which the interface sends.
        $client = $this->createClientWithCredentials($this->getUserTokenFromUser($manager));
        foreach (['', '/api/courses/'] as $prefix) {
            $client->request('GET', '/api/course_rel_users?course='.$prefix.$managed->getId());
            $this->assertResponseIsSuccessful();
            $client->request('GET', '/api/course_rel_users?course='.$prefix.$unmanaged->getId());
            $this->assertResponseStatusCodeSame(403);
        }
    }

    public function testSubscriptionsOfAnotherAccessUrlStayThere(): void
    {
        $suffix = bin2hex(random_bytes(4));
        $otherUrl = (new AccessUrl())
            ->setUrl('https://cru-'.$suffix.'.example.org/')
            ->setActive(1)
            ->setCreator($this->getAdmin())
            ->setSuperior($this->getAccessUrl())
        ;
        self::getContainer()->get(AccessUrlRepository::class)->create($otherUrl);
        $course = (new Course())
            ->setTitle('Subscriptions of another url '.$suffix)
            ->addAccessUrl($otherUrl)
            ->setCreator($this->getAdmin())
            ->setVisibility(Course::OPEN_PLATFORM)
        ;
        self::getContainer()->get(CourseRepository::class)->create($course);
        $learner = $this->createUser('cru_url_learner_'.$suffix);
        $other = $this->createUser('cru_url_other_'.$suffix);
        $course->addUserAsStudent($learner);
        $course->addUserAsStudent($other);
        $this->getEntityManager()->flush();
        $foreign = $this->subscription($course, $other);

        $this->assertSame([], $this->listedUsers($learner, (int) $course->getId()));
        $this->assertSubscriptionStatus(403, $learner, $foreign);
        $this->assertSubscriptionStatus(403, $this->createAdminUser('url_'.$suffix), $foreign);
    }

    // -------------------------------------------------------------------------
    // GET /api/course_rel_users (collection)
    // -------------------------------------------------------------------------

    public function testGetCollectionAsAdminReturnsAll(): void
    {
        $course = $this->createCourse('Collection Admin Course');
        $studentA = $this->createUser('student_coll_a');
        $studentB = $this->createUser('student_coll_b');
        $admin = $this->createAdminUser('coll_all');

        $em = $this->getEntityManager();
        foreach ([$studentA, $studentB] as $student) {
            $sub = (new CourseRelUser())
                ->setCourse($course)
                ->setUser($student)
                ->setStatus(CourseRelUser::STUDENT)
                ->setRelationType(0)
            ;
            $em->persist($sub);
        }
        $em->flush();

        $tokenAdmin = $this->getUserTokenFromUser($admin);

        $this->createClientWithCredentials($tokenAdmin)->request(
            'GET',
            '/api/course_rel_users',
        );

        $this->assertResponseIsSuccessful();
        $this->assertResponseStatusCodeSame(200);
        $this->assertJsonContains([
            '@context' => '/api/contexts/CourseRelUser',
            '@type' => 'hydra:Collection',
        ]);
    }

    public function testGetCollectionAsStudentReturnsOwnCoursesOnly(): void
    {
        $courseA = $this->createCourse('Student Coll Course A');
        $courseB = $this->createCourse('Student Coll Course B');
        $studentX = $this->createUser('student_coll_x');
        $studentY = $this->createUser('student_coll_y');

        $em = $this->getEntityManager();

        // studentX subscribed to courseA
        $subX = (new CourseRelUser())
            ->setCourse($courseA)
            ->setUser($studentX)
            ->setStatus(CourseRelUser::STUDENT)
            ->setRelationType(0)
        ;
        $em->persist($subX);

        // studentY subscribed to courseB (different course, unrelated)
        $subY = (new CourseRelUser())
            ->setCourse($courseB)
            ->setUser($studentY)
            ->setStatus(CourseRelUser::STUDENT)
            ->setRelationType(0)
        ;
        $em->persist($subY);
        $em->flush();

        $tokenX = $this->getUserTokenFromUser($studentX);

        $response = $this->createClientWithCredentials($tokenX)->request(
            'GET',
            '/api/course_rel_users',
        );

        $this->assertResponseIsSuccessful();
        $data = $response->toArray();

        // studentX must see only subscriptions for courses they belong to.
        // studentY's courseB subscription must NOT appear.
        foreach ($data['hydra:member'] as $member) {
            $courseIri = \is_array($member['course']) ? $member['course']['@id'] : $member['course'];
            $this->assertStringNotContainsString((string) $courseB->getId(), $courseIri);
        }
    }

    public function testGetCollectionUnauthenticatedReturns401(): void
    {
        static::createClient()->request('GET', '/api/course_rel_users');

        $this->assertResponseStatusCodeSame(401);
    }

    // -------------------------------------------------------------------------
    // GET /me/courses (UserCourseSubscriptionsStateProvider)
    // -------------------------------------------------------------------------

    public function testGetMeCoursesAsStudent(): void
    {
        $course = $this->createCourse('Me Courses Student Course');
        $student = $this->createUser('student_me_courses');

        $em = $this->getEntityManager();
        $sub = (new CourseRelUser())
            ->setCourse($course)
            ->setUser($student)
            ->setStatus(CourseRelUser::STUDENT)
            ->setRelationType(0)
        ;
        $em->persist($sub);
        $em->flush();

        $token = $this->getUserTokenFromUser($student);

        $response = $this->createClientWithCredentials($token)->request(
            'GET',
            '/api/me/courses.jsonld',
        );

        $this->assertResponseIsSuccessful();
        $this->assertResponseStatusCodeSame(200);
        $this->assertResponseHeaderSame('content-type', 'application/ld+json');
        $this->assertJsonContains([
            '@context' => '/api/contexts/CourseRelUser',
            '@type' => 'hydra:Collection',
        ]);

        $data = $response->toArray();
        $this->assertGreaterThanOrEqual(1, $data['hydra:totalItems']);
    }

    public function testGetMeCoursesUnauthenticatedReturns401(): void
    {
        static::createClient()->request('GET', '/api/me/courses.jsonld');

        $this->assertResponseStatusCodeSame(401);
    }

    // -------------------------------------------------------------------------
    // POST /api/course_rel_users
    // -------------------------------------------------------------------------

    public function testPostSubscribeStudentToPublicCourse(): void
    {
        /** @var CourseRepository $courseRepo */
        $courseRepo = self::getContainer()->get(CourseRepository::class);

        $course = $this->createCourse('Post Public Course');
        // Make course visible in public catalogue (OPEN_WORLD = 3).
        $course->setVisibility(Course::OPEN_WORLD);
        $courseRepo->update($course);

        $student = $this->createUser('student_post_pub');

        $token = $this->getUserTokenFromUser($student);

        $response = $this->createClientWithCredentials($token)->request(
            'POST',
            '/api/course_rel_users',
            [
                'json' => [
                    'course' => $this->getCourseIri($course),
                    'user' => $student->getIri(),
                    'relationType' => 0,
                ],
            ]
        );

        $this->assertResponseIsSuccessful();
        $this->assertResponseStatusCodeSame(201);
        $this->assertResponseHeaderSame('content-type', 'application/ld+json');
        $this->assertJsonContains([
            '@context' => '/api/contexts/CourseRelUser',
            '@type' => 'CourseRelUser',
            'status' => CourseRelUser::STUDENT,
        ]);
    }

    public function testPostSubscribeStudentToNonPublicCourseForbidden(): void
    {
        /** @var CourseRepository $courseRepo */
        $courseRepo = self::getContainer()->get(CourseRepository::class);

        $course = $this->createCourse('Post Private Course');
        // CLOSED and HIDDEN courses are excluded from the public catalogue.
        $course->setVisibility(Course::CLOSED);
        $courseRepo->update($course);

        $student = $this->createUser('student_post_priv');

        $token = $this->getUserTokenFromUser($student);

        $this->createClientWithCredentials($token)->request(
            'POST',
            '/api/course_rel_users',
            [
                'json' => [
                    'course' => $this->getCourseIri($course),
                    'user' => $student->getIri(),
                    'relationType' => 0,
                ],
            ]
        );

        $this->assertResponseStatusCodeSame(403);
    }

    /**
     * A catalogue rule of the student on another course (allowed or denied) must not open every course to them:
     * the rule used to be OR-ed with the whole catalogue query, which also dropped the course id condition.
     */
    public function testPostSubscribeStudentWithCatalogueRuleToNonPublicCourseForbidden(): void
    {
        /** @var CourseRepository $courseRepo */
        $courseRepo = self::getContainer()->get(CourseRepository::class);

        $closedCourse = $this->createCourse('Post Closed Course With Rules');
        $closedCourse->setVisibility(Course::CLOSED);
        $courseRepo->update($closedCourse);

        $ruleCourseIds = [
            1 => $this->createCourse('Post Allowed Rule Course')->getId(),
            0 => $this->createCourse('Post Denied Rule Course')->getId(),
        ];

        $student = $this->createUser('student_post_rule');
        $studentId = $student->getId();
        $token = $this->getUserTokenFromUser($student);

        foreach ($ruleCourseIds as $visible => $ruleCourseId) {
            $connection = self::getContainer()->get(EntityManagerInterface::class)->getConnection();
            $connection->executeStatement('DELETE FROM course_rel_user_catalogue WHERE user_id = ?', [$studentId]);
            $connection->insert('course_rel_user_catalogue', [
                'user_id' => $studentId,
                'c_id' => $ruleCourseId,
                'visible' => $visible,
            ]);

            $this->createClientWithCredentials($token)->request(
                'POST',
                '/api/course_rel_users',
                [
                    'json' => [
                        'course' => $this->getCourseIri($closedCourse),
                        'user' => $student->getIri(),
                        'relationType' => 0,
                    ],
                ]
            );

            $this->assertResponseStatusCodeSame(403, 'Catalogue rule with visible='.$visible);
        }
    }

    public function testPostSubscribeAsAdminBypassesCatalogueCheck(): void
    {
        $course = $this->createCourse('Admin Post Private Course');
        $admin = $this->createAdminUser('post_bypass');

        $tokenAdmin = $this->getUserTokenFromUser($admin);

        $response = $this->createClientWithCredentials($tokenAdmin)->request(
            'POST',
            '/api/course_rel_users',
            [
                'json' => [
                    'course' => $this->getCourseIri($course),
                    'user' => $admin->getIri(),
                    'relationType' => 0,
                ],
            ]
        );

        $this->assertResponseIsSuccessful();
        $this->assertResponseStatusCodeSame(201);
    }

    public function testPostSubscribeDuplicateReturnsConflict(): void
    {
        /** @var CourseRepository $courseRepo */
        $courseRepo = self::getContainer()->get(CourseRepository::class);

        $course = $this->createCourse('Duplicate Subscription Course');
        $course->setVisibility(Course::OPEN_WORLD);
        $courseRepo->update($course);

        $student = $this->createUser('student_duplicate');

        $token = $this->getUserTokenFromUser($student);

        $payload = [
            'json' => [
                'course' => $this->getCourseIri($course),
                'user' => $student->getIri(),
                'relationType' => 0,
            ],
        ];

        $this->createClientWithCredentials($token)->request('POST', '/api/course_rel_users', $payload);
        $this->assertResponseStatusCodeSame(201);

        // A second subscription of the same user to the same course is rejected.
        $this->createClientWithCredentials($token)->request('POST', '/api/course_rel_users', $payload);
        $this->assertResponseStatusCodeSame(409);
    }

    public function testPostSubscribeUnauthenticatedReturns401(): void
    {
        $course = $this->createCourse('Unauth Post Course');

        static::createClient()->request(
            'POST',
            '/api/course_rel_users',
            [
                'json' => [
                    'course' => $this->getCourseIri($course),
                    'user' => '/api/users/1',
                    'relationType' => 0,
                ],
            ]
        );

        $this->assertResponseStatusCodeSame(401);
    }

    public function testPostSubscribeStudentForAnotherUserForbidden(): void
    {
        /** @var CourseRepository $courseRepo */
        $courseRepo = self::getContainer()->get(CourseRepository::class);

        $course = $this->createCourse('Post Other User Course');
        $course->setVisibility(Course::OPEN_WORLD);
        $courseRepo->update($course);

        $studentA = $this->createUser('student_post_a');
        $studentB = $this->createUser('student_post_b');

        $tokenA = $this->getUserTokenFromUser($studentA);

        // studentA tries to subscribe studentB — securityPostDenormalize blocks this.
        $this->createClientWithCredentials($tokenA)->request(
            'POST',
            '/api/course_rel_users',
            [
                'json' => [
                    'course' => $this->getCourseIri($course),
                    'user' => $studentB->getIri(),
                    'relationType' => 0,
                ],
            ]
        );

        $this->assertResponseStatusCodeSame(403);
    }

    // -------------------------------------------------------------------------
    // Status / role checks
    // -------------------------------------------------------------------------

    public function testStudentStatusIsSetByDefault(): void
    {
        /** @var CourseRepository $courseRepo */
        $courseRepo = self::getContainer()->get(CourseRepository::class);

        $course = $this->createCourse('Default Status Course');
        $course->setVisibility(Course::OPEN_WORLD);
        $courseRepo->update($course);

        $student = $this->createUser('student_default_status');

        $token = $this->getUserTokenFromUser($student);

        $response = $this->createClientWithCredentials($token)->request(
            'POST',
            '/api/course_rel_users',
            [
                'json' => [
                    'course' => $this->getCourseIri($course),
                    'user' => $student->getIri(),
                    'relationType' => 0,
                ],
            ]
        );

        $this->assertResponseIsSuccessful();
        $data = $response->toArray();

        $this->assertSame(CourseRelUser::STUDENT, $data['status']);
    }

    public function testStudentCannotEscalateToTeacherViaStatus(): void
    {
        /** @var CourseRepository $courseRepo */
        $courseRepo = self::getContainer()->get(CourseRepository::class);

        $course = $this->createCourse('Status Escalation Course');
        $course->setVisibility(Course::OPEN_WORLD);
        $courseRepo->update($course);

        $student = $this->createUser('student_status_escalation');

        $token = $this->getUserTokenFromUser($student);

        // A self-enrolling user is always persisted as a student, even if they send status = TEACHER.
        $response = $this->createClientWithCredentials($token)->request(
            'POST',
            '/api/course_rel_users',
            [
                'json' => [
                    'course' => $this->getCourseIri($course),
                    'user' => $student->getIri(),
                    'status' => CourseRelUser::TEACHER,
                    'relationType' => 0,
                ],
            ]
        );

        $this->assertResponseIsSuccessful();
        $data = $response->toArray();

        $this->assertSame(CourseRelUser::STUDENT, $data['status']);
    }

    public function testTeacherCanSubscribeAnotherUserAsTeacherToOwnCourse(): void
    {
        /** @var CourseRepository $courseRepo */
        $courseRepo = self::getContainer()->get(CourseRepository::class);

        $course = $this->createCourse('Teacher Assigns Teacher Course');
        $course->setVisibility(Course::OPEN_WORLD);

        $teacher = $this->createUser('teacher_assigns_teacher', '', '', 'ROLE_TEACHER');
        $course->addUserAsTeacher($teacher);
        $courseRepo->update($course);

        $colleague = $this->createUser('colleague_as_teacher');

        $tokenTeacher = $this->getUserTokenFromUser($teacher);

        // A teacher of the course may assign the TEACHER status to another user.
        $response = $this->createClientWithCredentials($tokenTeacher)->request(
            'POST',
            '/api/course_rel_users',
            [
                'json' => [
                    'course' => $this->getCourseIri($course),
                    'user' => $colleague->getIri(),
                    'status' => CourseRelUser::TEACHER,
                    'relationType' => 0,
                ],
            ]
        );

        $this->assertResponseIsSuccessful();
        $data = $response->toArray();

        $this->assertSame(CourseRelUser::TEACHER, $data['status']);
    }

    public function testAdminCanSubscribeToClosedCourseBypassingCatalogueCheck(): void
    {
        /** @var CourseRepository $courseRepo */
        $courseRepo = self::getContainer()->get(CourseRepository::class);

        // A CLOSED course is excluded from the public catalogue.
        $course = $this->createCourse('Admin Closed Course Subscription');
        $course->setVisibility(Course::CLOSED);
        $courseRepo->update($course);

        $admin = $this->createAdminUser('sub_closed');

        $tokenAdmin = $this->getUserTokenFromUser($admin);

        // Admin can subscribe themselves to a course regardless of catalogue status.
        $response = $this->createClientWithCredentials($tokenAdmin)->request(
            'POST',
            '/api/course_rel_users',
            [
                'json' => [
                    'course' => $this->getCourseIri($course),
                    'user' => $admin->getIri(),
                    'relationType' => 0,
                ],
            ]
        );

        $this->assertResponseIsSuccessful();
        $this->assertResponseStatusCodeSame(201);
    }

    public function testAdminCanSubscribeAnotherUserViaApi(): void
    {
        /** @var CourseRepository $courseRepo */
        $courseRepo = self::getContainer()->get(CourseRepository::class);

        $course = $this->createCourse('Admin Subscribe Other User Course');
        $course->setVisibility(Course::OPEN_WORLD);
        $courseRepo->update($course);

        $admin = $this->createAdminUser('sub_other');
        $teacher = $this->createUser('teacher_sub_other', '', '', 'ROLE_TEACHER');

        $tokenAdmin = $this->getUserTokenFromUser($admin);

        // securityPostDenormalize grants ROLE_ADMIN a bypass, so an admin may subscribe any user.
        $response = $this->createClientWithCredentials($tokenAdmin)->request(
            'POST',
            '/api/course_rel_users',
            [
                'json' => [
                    'course' => $this->getCourseIri($course),
                    'user' => $teacher->getIri(),
                    'relationType' => 0,
                ],
            ]
        );

        $this->assertResponseIsSuccessful();
        $this->assertResponseStatusCodeSame(201);

        // The subscription is created for the target user, not the acting admin.
        $data = $response->toArray();
        $this->assertSame($teacher->getUsername(), $data['user']['username']);
    }

    public function testAdminCanSubscribeAnotherUserToClosedCourseBypassingCatalogueCheck(): void
    {
        /** @var CourseRepository $courseRepo */
        $courseRepo = self::getContainer()->get(CourseRepository::class);

        // A CLOSED course is excluded from the public catalogue.
        $course = $this->createCourse('Admin Subscribe Other User Closed Course');
        $course->setVisibility(Course::CLOSED);
        $courseRepo->update($course);

        $admin = $this->createAdminUser('sub_other_closed');
        $teacher = $this->createUser('teacher_sub_other_closed', '', '', 'ROLE_TEACHER');

        $tokenAdmin = $this->getUserTokenFromUser($admin);

        // CourseRelUserVoter grants ROLE_ADMIN a full bypass of both the owner check and the
        // public-catalogue check.
        $response = $this->createClientWithCredentials($tokenAdmin)->request(
            'POST',
            '/api/course_rel_users',
            [
                'json' => [
                    'course' => $this->getCourseIri($course),
                    'user' => $teacher->getIri(),
                    'relationType' => 0,
                ],
            ]
        );

        $this->assertResponseIsSuccessful();
        $this->assertResponseStatusCodeSame(201);

        $data = $response->toArray();
        $this->assertSame($teacher->getUsername(), $data['user']['username']);
    }

    public function testTeacherCanSubscribeAnotherUserToOwnCourse(): void
    {
        /** @var CourseRepository $courseRepo */
        $courseRepo = self::getContainer()->get(CourseRepository::class);

        // A CLOSED course is excluded from the public catalogue.
        $course = $this->createCourse('Teacher Own Course Subscription');
        $course->setVisibility(Course::CLOSED);

        $teacher = $this->createUser('teacher_owner_subscriber', '', '', 'ROLE_TEACHER');
        $course->addUserAsTeacher($teacher);
        $courseRepo->update($course);

        $student = $this->createUser('student_subscribed_by_owner_teacher');

        $tokenTeacher = $this->getUserTokenFromUser($teacher);

        // A teacher may subscribe any user to a course they teach, catalogue status notwithstanding.
        $response = $this->createClientWithCredentials($tokenTeacher)->request(
            'POST',
            '/api/course_rel_users',
            [
                'json' => [
                    'course' => $this->getCourseIri($course),
                    'user' => $student->getIri(),
                    'relationType' => 0,
                ],
            ]
        );

        $this->assertResponseIsSuccessful();
        $this->assertResponseStatusCodeSame(201);

        $data = $response->toArray();
        $this->assertSame($student->getUsername(), $data['user']['username']);
    }

    public function testTeacherCannotSubscribeAnotherUserToCourseTheyDoNotTeach(): void
    {
        /** @var CourseRepository $courseRepo */
        $courseRepo = self::getContainer()->get(CourseRepository::class);

        // Public course, but the acting teacher does not teach it.
        $course = $this->createCourse('Teacher Foreign Course Subscription');
        $course->setVisibility(Course::OPEN_WORLD);
        $courseRepo->update($course);

        $teacher = $this->createUser('teacher_foreign_subscriber', '', '', 'ROLE_TEACHER');
        $student = $this->createUser('student_not_subscribed_by_foreign_teacher');

        $tokenTeacher = $this->getUserTokenFromUser($teacher);

        // The teacher bypass only covers courses the teacher teaches; subscribing a third party elsewhere is denied.
        $this->createClientWithCredentials($tokenTeacher)->request(
            'POST',
            '/api/course_rel_users',
            [
                'json' => [
                    'course' => $this->getCourseIri($course),
                    'user' => $student->getIri(),
                    'relationType' => 0,
                ],
            ]
        );

        $this->assertResponseStatusCodeSame(403);
    }

    // -------------------------------------------------------------------------
    // Filtering
    // -------------------------------------------------------------------------

    public function testGetCollectionFilterByCourse(): void
    {
        $course = $this->createCourse('Filter By Course');
        $otherCourse = $this->createCourse('Other Course Filter');
        $student = $this->createUser('student_filter_course');
        $admin = $this->createAdminUser('filter_course');

        $em = $this->getEntityManager();
        $sub = (new CourseRelUser())
            ->setCourse($course)
            ->setUser($student)
            ->setStatus(CourseRelUser::STUDENT)
            ->setRelationType(0)
        ;
        $em->persist($sub);
        $em->flush();

        $tokenAdmin = $this->getUserTokenFromUser($admin);

        $response = $this->createClientWithCredentials($tokenAdmin)->request(
            'GET',
            '/api/course_rel_users?course='.$course->getId(),
        );

        $this->assertResponseIsSuccessful();
        $data = $response->toArray();

        foreach ($data['hydra:member'] as $member) {
            $courseIri = \is_array($member['course']) ? $member['course']['@id'] : $member['course'];
            $this->assertStringNotContainsString((string) $otherCourse->getId(), $courseIri);
        }
    }

    public function testGetCollectionFilterByStatus(): void
    {
        $course = $this->createCourse('Filter By Status Course');
        $teacher = $this->createUser('teacher_filter_status', '', '', 'ROLE_TEACHER');
        $admin = $this->createAdminUser('filter_status');

        $em = $this->getEntityManager();
        $sub = (new CourseRelUser())
            ->setCourse($course)
            ->setUser($teacher)
            ->setStatus(CourseRelUser::TEACHER)
            ->setRelationType(0)
        ;
        $em->persist($sub);
        $em->flush();

        $tokenAdmin = $this->getUserTokenFromUser($admin);

        $response = $this->createClientWithCredentials($tokenAdmin)->request(
            'GET',
            '/api/course_rel_users?status='.CourseRelUser::TEACHER,
        );

        $this->assertResponseIsSuccessful();
        $data = $response->toArray();

        foreach ($data['hydra:member'] as $member) {
            $this->assertSame(CourseRelUser::TEACHER, $member['status']);
        }
    }

    // -------------------------------------------------------------------------
    // CourseRelUserRepository helpers
    // -------------------------------------------------------------------------

    public function testRepositoryCountTaughtCoursesForUser(): void
    {
        $course = $this->createCourse('Taught Course Count');
        $teacher = $this->createUser('teacher_count_taught');

        $em = $this->getEntityManager();
        $sub = (new CourseRelUser())
            ->setCourse($course)
            ->setUser($teacher)
            ->setStatus(CourseRelUser::TEACHER)
            ->setRelationType(0)
        ;
        $em->persist($sub);
        $em->flush();

        /** @var CourseRelUserRepository $repo */
        $repo = self::getContainer()->get(CourseRelUserRepository::class);

        $count = $repo->countTaughtCoursesForUser($teacher);

        $this->assertGreaterThanOrEqual(1, $count);
    }
}
