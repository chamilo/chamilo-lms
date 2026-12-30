<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Api;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\Listener\ResourceListener;
use Chamilo\CoreBundle\Entity\PersonalFile;
use Chamilo\CoreBundle\Entity\ResourceLink;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Repository\Node\CourseRepository;
use Chamilo\CourseBundle\Entity\CAttendance;
use Chamilo\CourseBundle\Entity\CCalendarEvent;
use Chamilo\CourseBundle\Entity\CDocument;
use Chamilo\CourseBundle\Entity\CLinkCategory;
use Chamilo\CourseBundle\Entity\CStudentPublication;
use Chamilo\CourseBundle\Repository\CDocumentRepository;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;
use Closure;
use DateTime;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session as HttpSession;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

/**
 * The resource links sent in a request body decide where a resource becomes visible, so they
 * may only name the context that authorized the request or another course where the user may
 * edit, and other users for a personal file being shared. Otherwise anyone able to create or
 * edit one resource could publish it into any course or into any user's files.
 *
 * Every denied case has a positive twin proving the 403 does not come from a broken setup.
 */
final class ResourceLinkListContextApiTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    public function testUserCannotCreatePersonalFileLinkedToCourse(): void
    {
        $course = $this->createCourse('RLLC personal course');
        $student = $this->createUser('rllc_student_create');

        $this->postPersonalFile($student, [['cid' => (int) $course->getId(), 'visibility' => 2]]);

        $this->assertSame(0, $this->countCourseLinks(PersonalFile::class, $course));
    }

    public function testUserCanCreateAndSharePersonalFile(): void
    {
        $owner = $this->createUser('rllc_owner_share');
        $receiver = $this->createUser('rllc_receiver_share');

        $fileId = $this->postPersonalFile($owner, []);

        $this->createClientWithCredentials($this->getUserTokenFromUser($owner))->request(
            'PUT',
            '/api/personal_files/'.$fileId,
            ['json' => ['resourceLinkListFromEntity' => [['uid' => (int) $receiver->getId(), 'visibility' => 2]]]],
        );
        $this->assertResponseStatusCodeSame(200);
    }

    public function testOwnerCannotLinkPersonalFileToCourseOnUpdate(): void
    {
        $course = $this->createCourse('RLLC personal update course');
        $owner = $this->createUser('rllc_owner_update');

        $fileId = $this->postPersonalFile($owner, []);

        $this->createClientWithCredentials($this->getUserTokenFromUser($owner))->request(
            'PUT',
            '/api/personal_files/'.$fileId,
            ['json' => ['resourceLinkListFromEntity' => [['cid' => (int) $course->getId(), 'visibility' => 2]]]],
        );
        $this->assertResponseStatusCodeSame(403);
        $this->assertSame(0, $this->countCourseLinks(PersonalFile::class, $course));
    }

    public function testOwnerCannotMovePersonalFileIntoCourseTree(): void
    {
        $course = $this->createCourse('RLLC personal move course');
        $owner = $this->createUser('rllc_owner_move');

        $fileId = $this->postPersonalFile($owner, []);

        $this->createClientWithCredentials($this->getUserTokenFromUser($owner))->request(
            'PUT',
            '/api/personal_files/'.$fileId,
            ['json' => ['parentResourceNodeId' => (int) $course->getResourceNode()->getId()]],
        );
        $this->assertResponseStatusCodeSame(403);
    }

    public function testTeacherCanChangeVisibilityOfOwnDocument(): void
    {
        $ctx = $this->bootstrapDocumentScenario('own');
        $linkId = (int) $ctx['document']->getResourceNode()->getResourceLinks()->first()->getId();

        $this->putDocument($ctx, [
            'resourceLinkListFromEntity' => [['id' => $linkId, 'visibility' => ResourceLink::VISIBILITY_DRAFT]],
        ]);
        $this->assertResponseStatusCodeSame(200);
    }

    public function testTeacherCannotLinkOwnDocumentToAnotherCourse(): void
    {
        $ctx = $this->bootstrapDocumentScenario('link');

        $this->putDocument($ctx, [
            'resourceLinkListFromEntity' => [['cid' => (int) $ctx['foreignCourse']->getId(), 'visibility' => 2]],
        ]);
        $this->assertResponseStatusCodeSame(403);

        // A link id that does not belong to the document must not turn into a new link either.
        $this->putDocument($ctx, [
            'resourceLinkListFromEntity' => [
                ['id' => 999999999, 'cid' => (int) $ctx['foreignCourse']->getId(), 'visibility' => 2],
            ],
        ]);

        $this->assertSame(0, $this->countCourseLinks(CDocument::class, $ctx['foreignCourse']));
    }

    public function testTeacherCannotChangeVisibilityOfDocumentLinkInAnotherCourse(): void
    {
        $ctx = $this->bootstrapSharedDocumentScenario('shared');

        $this->putDocument($ctx, [
            'resourceLinkListFromEntity' => [
                ['id' => $ctx['foreignLinkId'], 'visibility' => ResourceLink::VISIBILITY_PUBLISHED],
            ],
        ]);
        $this->assertResponseStatusCodeSame(403);
        $this->assertSame(ResourceLink::VISIBILITY_DRAFT, $this->getLinkVisibility($ctx['foreignLinkId']));

        // The same teacher still manages the link of the course that authorized the request.
        $this->putDocument($ctx, [
            'resourceLinkListFromEntity' => [
                ['id' => $ctx['localLinkId'], 'visibility' => ResourceLink::VISIBILITY_DRAFT],
            ],
        ]);
        $this->assertResponseStatusCodeSame(200);
        $this->assertSame(ResourceLink::VISIBILITY_DRAFT, $this->getLinkVisibility($ctx['localLinkId']));
    }

    public function testCreatorCannotChangeVisibilityInAnotherCourseByRequestingItsContext(): void
    {
        $ctx = $this->bootstrapSharedDocumentScenario('ctxswitch');

        /** @var CourseRepository $courseRepo */
        $courseRepo = self::getContainer()->get(CourseRepository::class);
        // Any member of the other course, or any user if the course is open, may request its context.
        $ctx['foreignCourse']->addUserAsStudent($ctx['teacher']);
        $courseRepo->update($ctx['foreignCourse']);

        $this->requestDocument($ctx, 'PUT', '', $ctx['foreignCourse'], [
            'resourceLinkListFromEntity' => [
                ['id' => $ctx['foreignLinkId'], 'visibility' => ResourceLink::VISIBILITY_PUBLISHED],
            ],
        ]);
        $this->assertResponseStatusCodeSame(403);

        $this->requestDocument($ctx, 'PATCH', '/toggle_visibility', $ctx['foreignCourse'], []);
        $this->assertResponseStatusCodeSame(403);

        $this->assertSame(ResourceLink::VISIBILITY_DRAFT, $this->getLinkVisibility($ctx['foreignLinkId']));
    }

    public function testCreatorCannotMoveDocumentInAnotherCourseByRequestingItsContext(): void
    {
        $ctx = $this->bootstrapSharedDocumentScenario('mvswitch');
        $childLinkIds = $this->createChildFolder($ctx, 'mvswitch', [
            [$ctx['course'], ResourceLink::VISIBILITY_PUBLISHED],
            [$ctx['foreignCourse'], ResourceLink::VISIBILITY_PUBLISHED],
        ]);
        $foreignChildLinkId = $childLinkIds[(int) $ctx['foreignCourse']->getId()];

        $em = $this->getEntityManager();
        // In the other course, the child sits in the shared folder.
        $em->find(ResourceLink::class, $foreignChildLinkId)
            ->setParent($em->find(ResourceLink::class, $ctx['foreignLinkId']))
        ;
        $em->flush();

        /** @var CourseRepository $courseRepo */
        $courseRepo = self::getContainer()->get(CourseRepository::class);
        $ctx['foreignCourse']->addUserAsStudent($ctx['teacher']);
        $courseRepo->update($ctx['foreignCourse']);

        /** @var CDocumentRepository $documentRepo */
        $documentRepo = self::getContainer()->get(CDocumentRepository::class);
        $child = $documentRepo->findOneBy([
            'resourceNode' => $em->find(ResourceLink::class, $foreignChildLinkId)->getResourceNode(),
        ]);
        $this->assertInstanceOf(CDocument::class, $child);
        $childCtx = ['document' => $child] + $ctx;
        $payload = ['parentResourceNodeId' => (int) $ctx['course']->getResourceNode()->getId()];

        $this->requestDocument($childCtx, 'PUT', '', $ctx['foreignCourse'], $payload);
        $this->assertResponseStatusCodeSame(403);

        $em->clear();
        $this->assertSame(
            $ctx['foreignLinkId'],
            $em->find(ResourceLink::class, $foreignChildLinkId)->getParent()?->getId(),
        );

        // The same teacher still moves it in the course that authorized the request.
        $this->requestDocument($childCtx, 'PUT', '', $ctx['course'], $payload);
        $this->assertResponseStatusCodeSame(200);
    }

    public function testTeacherCanToggleVisibilityOfDocumentInOwnCourse(): void
    {
        $ctx = $this->bootstrapSharedDocumentScenario('toggleown');

        $this->requestDocument($ctx, 'PATCH', '/toggle_visibility', $ctx['course'], []);
        $this->assertResponseStatusCodeSame(200);

        $this->assertSame(ResourceLink::VISIBILITY_DRAFT, $this->getLinkVisibility($ctx['localLinkId']));
        $this->assertSame(ResourceLink::VISIBILITY_DRAFT, $this->getLinkVisibility($ctx['foreignLinkId']));
    }

    public function testTeacherCanSaveDocumentSharedWithAnotherCourseWithoutChangingItsLink(): void
    {
        $ctx = $this->bootstrapSharedDocumentScenario('keep');

        // The edit form sends back every link it loaded, the other course's included.
        $this->putDocument($ctx, [
            'title' => 'rllc-renamed-keep',
            'resourceLinkListFromEntity' => [
                ['id' => $ctx['localLinkId'], 'visibility' => ResourceLink::VISIBILITY_PUBLISHED],
                ['id' => $ctx['foreignLinkId'], 'visibility' => ResourceLink::VISIBILITY_DRAFT],
            ],
        ]);
        $this->assertResponseStatusCodeSame(200);
        $this->assertSame(ResourceLink::VISIBILITY_DRAFT, $this->getLinkVisibility($ctx['foreignLinkId']));
    }

    public function testHidingFolderAlsoHidesItsChildren(): void
    {
        $ctx = $this->bootstrapDocumentScenario('hide');
        $folderLinkId = (int) $ctx['document']->getResourceNode()->getResourceLinks()->first()->getId();
        $childLinkIds = $this->createChildFolder($ctx, 'hide', [
            [$ctx['course'], ResourceLink::VISIBILITY_PUBLISHED],
        ]);

        $this->putDocument($ctx, [
            'resourceLinkListFromEntity' => [['id' => $folderLinkId, 'visibility' => ResourceLink::VISIBILITY_DRAFT]],
        ]);
        $this->assertResponseStatusCodeSame(200);

        $this->assertSame(ResourceLink::VISIBILITY_DRAFT, $this->getLinkVisibility($childLinkIds[(int) $ctx['course']->getId()]));
    }

    public function testHidingSharedFolderOnlyHidesChildrenInTheCurrentCourse(): void
    {
        $ctx = $this->bootstrapSharedDocumentScenario('hideshared');
        $childLinkIds = $this->createChildFolder($ctx, 'hideshared', [
            [$ctx['course'], ResourceLink::VISIBILITY_PUBLISHED],
            [$ctx['foreignCourse'], ResourceLink::VISIBILITY_PUBLISHED],
        ]);

        // The form sends back the other course's link unchanged, after the one that changes.
        $this->putDocument($ctx, [
            'resourceLinkListFromEntity' => [
                ['id' => $ctx['localLinkId'], 'visibility' => ResourceLink::VISIBILITY_DRAFT],
                ['id' => $ctx['foreignLinkId'], 'visibility' => ResourceLink::VISIBILITY_DRAFT],
            ],
        ]);
        $this->assertResponseStatusCodeSame(200);

        $this->assertSame(ResourceLink::VISIBILITY_DRAFT, $this->getLinkVisibility($childLinkIds[(int) $ctx['course']->getId()]));
        // The other course decides the visibility of its own children.
        $this->assertSame(ResourceLink::VISIBILITY_PUBLISHED, $this->getLinkVisibility($childLinkIds[(int) $ctx['foreignCourse']->getId()]));
    }

    public function testTeacherCannotMoveOwnDocumentIntoAnotherCourse(): void
    {
        $ctx = $this->bootstrapDocumentScenario('move');

        $this->putDocument($ctx, [
            'parentResourceNodeId' => (int) $ctx['foreignCourse']->getResourceNode()->getId(),
        ]);
        $this->assertResponseStatusCodeSame(403);
    }

    public function testLinkCategoryIsOnlyLinkedToTheCurrentCourse(): void
    {
        $ctx = $this->bootstrapDocumentScenario('lcat');

        $this->createClientWithCredentials($this->getUserTokenFromUser($ctx['teacher']))->request(
            'POST',
            '/api/link_categories?cid='.$ctx['course']->getId().'&sid=0&gid=0',
            ['json' => [
                'category_title' => 'rllc category',
                'description' => '',
                'parentResourceNodeId' => (int) $ctx['course']->getResourceNode()->getId(),
                'resourceLinkList' => json_encode([
                    ['cid' => (int) $ctx['course']->getId(), 'visibility' => 2],
                    ['cid' => (int) $ctx['foreignCourse']->getId(), 'visibility' => 2],
                ]),
            ]],
        );
        $this->assertResponseStatusCodeSame(201);

        $this->assertSame(1, $this->countCourseLinks(CLinkCategory::class, $ctx['course']));
        $this->assertSame(0, $this->countCourseLinks(CLinkCategory::class, $ctx['foreignCourse']));
    }

    /**
     * @param class-string                                                  $class
     * @param Closure(int, int, int): array<int|string, array<string, int>> $links
     *
     * @dataProvider linksOutsideTheContext
     */
    public function testTeacherCannotPublishOutsideTheCurrentContext(string $uri, string $class, Closure $links): void
    {
        [$teacher, $course, $foreignCourse] = $this->createTeacherOfOneCourse('out');
        $session = $this->createSession('RLLC session');

        $this->postCourseContent($uri, $teacher, $course, [
            'resourceLinkList' => $links((int) $course->getId(), (int) $foreignCourse->getId(), (int) $session->getId()),
        ]);

        // A list with one entry is bound to the current course, any other list needs rights in each course.
        $this->assertSame(0, $this->countCourseLinks($class, $foreignCourse));
        $this->assertSame(0, $this->countSessionLinks($class, $session));
    }

    /**
     * Assignments and attendance sheets are created straight from the request body.
     *
     * @return iterable<string, array{string, class-string, Closure(int, int, int): array<int|string, array<string, int>>}>
     */
    public static function linksOutsideTheContext(): iterable
    {
        $lists = [
            'another course and an empty entry' => static fn (int $own, int $foreign, int $session): array => [
                ['cid' => $foreign, 'visibility' => 2], ['visibility' => 2],
            ],
            'one entry with another key' => static fn (int $own, int $foreign, int $session): array => [
                'a' => ['cid' => $foreign, 'visibility' => 2],
            ],
            'one entry with a user' => static fn (int $own, int $foreign, int $session): array => [
                ['cid' => $foreign, 'uid' => 1, 'visibility' => 2],
            ],
            'a session that is not the current one' => static fn (int $own, int $foreign, int $session): array => [
                ['cid' => $own, 'visibility' => 2], ['cid' => $own, 'sid' => $session, 'visibility' => 2],
            ],
            'a session without a course' => static fn (int $own, int $foreign, int $session): array => [
                ['cid' => $own, 'visibility' => 2], ['sid' => $session, 'visibility' => 2],
            ],
            'an unknown group' => static fn (int $own, int $foreign, int $session): array => [
                ['cid' => $own, 'visibility' => 2], ['cid' => $own, 'gid' => 2147483000, 'visibility' => 2],
            ],
        ];

        foreach (['/api/c_student_publications' => CStudentPublication::class, '/api/attendances' => CAttendance::class] as $uri => $class) {
            foreach ($lists as $name => $list) {
                yield "$uri: $name" => [$uri, $class, $list];
            }
        }
    }

    public function testTeacherCreatesCourseContentInTheirOwnCourseOnly(): void
    {
        [$teacher, $course, $foreignCourse] = $this->createTeacherOfOneCourse('own');

        foreach (['/api/c_student_publications' => CStudentPublication::class, '/api/attendances' => CAttendance::class] as $uri => $class) {
            $this->postCourseContent($uri, $teacher, $course, ['resourceLinkList' => [['visibility' => 2]]]);
            $this->assertResponseStatusCodeSame(201);
            $this->assertSame(1, $this->countCourseLinks($class, $course));

            $this->postCourseContent($uri, $teacher, $course, [
                'resourceLinkList' => [['visibility' => 2]],
                'parentResourceNodeId' => (int) $foreignCourse->getResourceNode()->getId(),
                'parentResourceNode' => (int) $foreignCourse->getResourceNode()->getId(),
            ]);
            $this->assertResponseStatusCodeSame(403, 'The parent folder belongs to another course.');
        }
    }

    /**
     * A resource may belong to several courses, so each link asks for edit rights in the course that it names.
     */
    public function testALinkToAnotherCourseNeedsEditRightsThere(): void
    {
        [$teacher, $course, $foreignCourse] = $this->createTeacherOfOneCourse('multi');
        $courseRepo = self::getContainer()->get(CourseRepository::class);
        $secondCourse = $this->createCourse('RLLC multi second');
        $secondCourse->addUserAsTeacher($teacher);
        $courseRepo->update($secondCourse);
        $coach = $this->createUser('rllc_coach_multi');
        $session = $this->createOpenSession('RLLC multi session', $coach, [$course, $secondCourse]);
        $otherSession = $this->createOpenSession('RLLC multi other session', $coach, [$course]);

        $own = ['cid' => (int) $course->getId(), 'visibility' => 2];
        $second = ['cid' => (int) $secondCourse->getId(), 'visibility' => 2];
        $foreign = ['cid' => (int) $foreignCourse->getId(), 'visibility' => 2];
        $inSession = ['sid' => (int) $session->getId()];
        $inOtherSession = ['sid' => (int) $otherSession->getId()];

        $this->assertTrue($this->mayLink($teacher, $course, null, [$own, $second]));
        $this->assertTrue($this->mayLink($teacher, $course, null, [$own, $second + $inSession]));
        $this->assertFalse($this->mayLink($teacher, $course, null, [$own, $foreign]));
        $this->assertFalse($this->mayLink($teacher, $course, null, [$own, $second, $foreign]));
        $this->assertFalse($this->mayLink($teacher, $course, null, [$own, $second + $inOtherSession]), 'The session does not have the course.');
        $this->assertFalse($this->mayLink($teacher, $course, null, [$own, $second + ['gid' => 2147483000]]));

        // The rights of a coach end at the courses of the session.
        $this->assertTrue($this->mayLink($coach, $course, $session, [$own + $inSession, $second + $inSession]));
        $this->assertFalse($this->mayLink($coach, $course, $session, [$own + $inSession, $own]));
        $this->assertFalse($this->mayLink($coach, $course, $session, [$own + $inSession, $second]));
        $this->assertFalse($this->mayLink($coach, $course, $session, [$own + $inSession, $foreign + $inSession]));
    }

    public function testTeacherPublishesInSeveralOfTheirCourses(): void
    {
        [$teacher, $course, $foreignCourse] = $this->createTeacherOfOneCourse('several');
        $secondCourse = $this->createCourse('RLLC several second');
        $secondCourse->addUserAsTeacher($teacher);
        self::getContainer()->get(CourseRepository::class)->update($secondCourse);
        $own = ['cid' => (int) $course->getId(), 'visibility' => 2];
        $second = ['cid' => (int) $secondCourse->getId(), 'visibility' => 2];
        $foreign = ['cid' => (int) $foreignCourse->getId(), 'visibility' => 2];

        foreach (['/api/c_student_publications' => CStudentPublication::class, '/api/attendances' => CAttendance::class] as $uri => $class) {
            $this->postCourseContent($uri, $teacher, $course, ['resourceLinkList' => [$own, $second]]);
            $this->assertResponseStatusCodeSame(201);
            $this->postCourseContent($uri, $teacher, $course, ['resourceLinkList' => [$own, $second, $foreign]]);
            $this->assertResponseStatusCodeSame(403);

            $this->assertSame(1, $this->countCourseLinks($class, $course));
            $this->assertSame(1, $this->countCourseLinks($class, $secondCourse));
            $this->assertSame(0, $this->countCourseLinks($class, $foreignCourse));
        }
    }

    /**
     * The voter of the calendar checks each link, so a teacher may send one event to several of their courses.
     */
    public function testTeacherSendsOneEventToTheirCoursesOnly(): void
    {
        [$teacher, $course, $foreignCourse] = $this->createTeacherOfOneCourse('event');
        $secondCourse = $this->createCourse('RLLC event second');
        $secondCourse->addUserAsTeacher($this->getUser($teacher->getUsername()));
        self::getContainer()->get(CourseRepository::class)->update($secondCourse);

        foreach ([[$secondCourse, 201], [$foreignCourse, 403]] as [$other, $status]) {
            $this->postCourseContent('/api/c_calendar_events', $teacher, $course, [
                'content' => 'Content',
                'startDate' => '2040-06-30T11:00',
                'endDate' => '2040-06-30T15:00',
                'collective' => false,
                'resourceLinkList' => [
                    ['cid' => (int) $course->getId(), 'visibility' => 2],
                    ['cid' => (int) $other->getId(), 'visibility' => 2],
                ],
            ]);
            $this->assertResponseStatusCodeSame($status);
        }
    }

    public function testAnEventNeedsRightsInTheCourseThatReceivesIt(): void
    {
        [$teacher, $course, $foreignCourse] = $this->createTeacherOfOneCourse('agenda');
        $courseId = (int) $course->getId();
        $foreignId = (int) $foreignCourse->getId();
        $ownNodeId = (int) $teacher->getResourceNode()->getId();
        $foreignNodeId = (int) $foreignCourse->getResourceNode()->getId();

        $this->postEvent($teacher, $course, [['cid' => $courseId, 'visibility' => 2]], $ownNodeId);
        $this->assertResponseStatusCodeSame(201);

        // The check and the link must read the same entry, whatever its key is.
        $this->postEvent($teacher, $foreignCourse, [5 => ['cid' => $courseId, 'visibility' => 2]], $ownNodeId);
        $this->assertResponseStatusCodeSame(403);
        $this->postEvent($teacher, $foreignCourse, [5 => ['visibility' => 2]], $ownNodeId);
        $this->assertResponseStatusCodeSame(403);

        // An id that is not a number must not load another course than the one that was checked.
        $this->postEvent($teacher, $course, [
            ['cid' => $courseId, 'visibility' => 2], ['cid' => ['id' => $foreignId], 'visibility' => 2],
        ], $ownNodeId);

        $this->postEvent($teacher, $course, [['cid' => $courseId, 'visibility' => 2]], $foreignNodeId);
        $this->assertResponseStatusCodeSame(403, 'The parent folder belongs to another course.');

        $this->assertSame(0, $this->countCourseLinks(CCalendarEvent::class, $foreignCourse));
    }

    public function testAnEventIdThatIsNotANumberNeverReachesAnotherCourse(): void
    {
        // An array becomes 1 as an integer, so the attack needs rights in the course with that id.
        $courseRepo = self::getContainer()->get(CourseRepository::class);
        $firstCourse = $courseRepo->find(1) ?? $this->createCourse('RLLC first');
        if (1 !== $firstCourse->getId()) {
            $this->markTestSkipped('There is no course with the id 1.');
        }

        [$teacher, , $foreignCourse] = $this->createTeacherOfOneCourse('first');
        $firstCourse->addUserAsTeacher($teacher);
        $courseRepo->update($firstCourse);

        $this->postEvent($teacher, $firstCourse, [
            ['cid' => 1, 'visibility' => 2], ['cid' => ['id' => (int) $foreignCourse->getId()], 'visibility' => 2],
        ], (int) $teacher->getResourceNode()->getId());

        $this->assertSame(0, $this->countCourseLinks(CCalendarEvent::class, $foreignCourse));
    }

    public function testAGeneralCoachSendsAnEventToTheCoursesOfTheSessionOnly(): void
    {
        [, $course, $foreignCourse] = $this->createTeacherOfOneCourse('coach');
        $coach = $this->createUser('rllc_general_coach');
        $session = $this->createOpenSession('RLLC coach session', $coach, [$course]);
        $courseId = (int) $course->getId();
        $sessionId = (int) $session->getId();
        $ownNodeId = (int) $coach->getResourceNode()->getId();
        $own = ['cid' => $courseId, 'sid' => $sessionId, 'visibility' => 2];
        $foreign = ['cid' => (int) $foreignCourse->getId(), 'visibility' => 2];

        $this->postEvent($coach, $course, [$own], $ownNodeId, $sessionId);
        $this->assertResponseStatusCodeSame(201);

        foreach ([$foreign, $foreign + ['sid' => $sessionId]] as $link) {
            $this->postEvent($coach, $course, [$own, $link], $ownNodeId, $sessionId);
            $this->assertResponseStatusCodeSame(403);
        }
    }

    /**
     * @param Course[] $courses
     */
    private function createOpenSession(string $title, User $coach, array $courses): Session
    {
        // A new session is read-only for its coaches until it has access dates.
        $session = $this->createSession($title)
            ->setAccessStartDate(new DateTime('-1 day'))
            ->setAccessEndDate(new DateTime('+1 day'))
            ->setCoachAccessStartDate(new DateTime('-1 day'))
            ->setCoachAccessEndDate(new DateTime('+1 day'))
        ;
        foreach ($courses as $course) {
            $session->addCourse($course);
        }
        $session->addGeneralCoach($coach);
        $em = $this->getEntityManager();
        $em->persist($session);
        $em->flush();

        return $session;
    }

    /**
     * Asks the listener directly: most API operations already bind their links to the current course.
     *
     * @param array<int, array<string, int>> $links
     */
    private function mayLink(User $user, Course $course, ?Session $session, array $links): bool
    {
        $container = self::getContainer();
        $httpSession = new HttpSession(new MockArraySessionStorage());
        $httpSession->set('course', $course);
        $httpSession->set('session', $session);
        $request = Request::create('/api/resources', 'POST');
        $request->setSession($httpSession);
        $requestStack = $container->get('request_stack');
        $requestStack->push($request);
        $container->get('security.token_storage')->setToken(new UsernamePasswordToken($user, 'main', $user->getRoles()));

        $resource = (new CDocument())->setTitle('rllc multi')->setResourceLinkArray($links);

        try {
            $container->get(ResourceListener::class)->normalizeSingleLinkContextFromSession($resource, $this->getEntityManager());
            $this->assertSame($links, $resource->getResourceLinkArray());

            return true;
        } catch (AccessDeniedHttpException) {
            return false;
        } finally {
            $requestStack->pop();
        }
    }

    /**
     * @param array<int, array<string, mixed>> $links
     */
    private function postEvent(User $user, Course $course, array $links, int $parentNodeId, int $sessionId = 0): void
    {
        $this->createClientWithCredentials($this->getUserTokenFromUser($user))->request(
            'POST',
            '/api/c_calendar_events?cid='.$course->getId().($sessionId ? '&sid='.$sessionId : ''),
            ['json' => [
                'title' => 'RLLC event',
                'content' => 'Content',
                'startDate' => '2040-06-30T11:00',
                'endDate' => '2040-06-30T15:00',
                'collective' => false,
                'parentResourceNode' => $parentNodeId,
                'resourceLinkList' => $links,
            ]],
        );
    }

    /**
     * @return array{User, Course, Course}
     */
    private function createTeacherOfOneCourse(string $suffix): array
    {
        $courseRepo = self::getContainer()->get(CourseRepository::class);
        $teacher = $this->createUser('rllc_teacher_'.$suffix);
        $course = $this->createCourse('RLLC own '.$suffix);
        $course->addUserAsTeacher($teacher);
        $courseRepo->update($course);

        return [$teacher, $course, $this->createCourse('RLLC foreign '.$suffix)];
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function postCourseContent(string $uri, User $teacher, Course $course, array $payload): void
    {
        $nodeId = (int) $course->getResourceNode()->getId();

        $this->createClientWithCredentials($this->getUserTokenFromUser($teacher))->request(
            'POST',
            $uri.'?cid='.$course->getId(),
            ['json' => $payload + ['title' => 'RLLC content', 'parentResourceNodeId' => $nodeId, 'parentResourceNode' => $nodeId]],
        );
    }

    /**
     * @param class-string $resourceClass
     */
    private function countSessionLinks(string $resourceClass, Session $session): int
    {
        return (int) $this->getEntityManager()->createQueryBuilder()
            ->select('COUNT(l.id)')
            ->from($resourceClass, 'r')
            ->innerJoin('r.resourceNode', 'n')
            ->innerJoin('n.resourceLinks', 'l')
            ->where('l.session = :session')
            ->setParameter('session', (int) $session->getId())
            ->getQuery()
            ->getSingleScalarResult()
        ;
    }

    /**
     * @param array<int, array<string, int>> $resourceLinkList
     */
    private function postPersonalFile(User $user, array $resourceLinkList): int
    {
        $response = $this->createClientWithCredentials($this->getUserTokenFromUser($user))->request(
            'POST',
            '/api/personal_files',
            [
                'headers' => ['Content-Type' => 'multipart/form-data'],
                'extra' => ['files' => ['uploadFile' => $this->getUploadedFile()]],
                'json' => [
                    'filetype' => 'file',
                    'parentResourceNodeId' => (int) $user->getResourceNode()->getId(),
                    'resourceLinkList' => $resourceLinkList,
                ],
            ],
        );
        $this->assertResponseStatusCodeSame(201);

        return (int) $response->toArray()['id'];
    }

    /**
     * @return array{teacher: User, course: Course, foreignCourse: Course, document: CDocument}
     */
    private function bootstrapDocumentScenario(string $suffix): array
    {
        /** @var CourseRepository $courseRepo */
        $courseRepo = self::getContainer()->get(CourseRepository::class);

        /** @var CDocumentRepository $documentRepo */
        $documentRepo = self::getContainer()->get(CDocumentRepository::class);

        $course = $this->createCourse('RLLCA'.$suffix);
        $foreignCourse = $this->createCourse('RLLCB'.$suffix);
        $teacher = $this->createUser('rllc_teacher_'.$suffix);

        $course->addUserAsTeacher($teacher);
        $courseRepo->update($course);

        $document = (new CDocument())
            ->setFiletype('folder')
            ->setTitle('rllc-folder-'.$suffix)
            ->setTemplate(false)
            ->setReadonly(false)
            ->setParent($course)
            ->setCreator($teacher)
            ->addCourseLink($course, null, null, ResourceLink::VISIBILITY_PUBLISHED)
        ;
        $documentRepo->create($document);

        return [
            'teacher' => $teacher,
            'course' => $course,
            'foreignCourse' => $foreignCourse,
            'document' => $document,
        ];
    }

    /**
     * A document whose node is linked to the teacher's course (published) and to another
     * course (draft).
     *
     * @return array{teacher: User, course: Course, foreignCourse: Course, document: CDocument, localLinkId: int, foreignLinkId: int}
     */
    private function bootstrapSharedDocumentScenario(string $suffix): array
    {
        $ctx = $this->bootstrapDocumentScenario($suffix);

        /** @var CDocumentRepository $documentRepo */
        $documentRepo = self::getContainer()->get(CDocumentRepository::class);

        $ctx['document']->addCourseLink($ctx['foreignCourse'], null, null, ResourceLink::VISIBILITY_DRAFT);
        $documentRepo->update($ctx['document']);

        $localLinkId = 0;
        $foreignLinkId = 0;
        foreach ($ctx['document']->getResourceNode()->getResourceLinks() as $link) {
            if ($link->getCourse()?->getId() === $ctx['course']->getId()) {
                $localLinkId = (int) $link->getId();
            } elseif ($link->getCourse()?->getId() === $ctx['foreignCourse']->getId()) {
                $foreignLinkId = (int) $link->getId();
            }
        }
        $this->assertGreaterThan(0, $localLinkId);
        $this->assertGreaterThan(0, $foreignLinkId);

        return $ctx + ['localLinkId' => $localLinkId, 'foreignLinkId' => $foreignLinkId];
    }

    /**
     * Creates a folder inside the scenario's folder, with one link per given course.
     *
     * @param array{teacher: User, course: Course, foreignCourse: Course, document: CDocument, ...} $ctx
     * @param array<int, array{0: Course, 1: int}>                                                  $links
     *
     * @return array<int, int> link id by course id
     */
    private function createChildFolder(array $ctx, string $suffix, array $links): array
    {
        /** @var CDocumentRepository $documentRepo */
        $documentRepo = self::getContainer()->get(CDocumentRepository::class);

        $child = (new CDocument())
            ->setFiletype('folder')
            ->setTitle('rllc-child-'.$suffix)
            ->setTemplate(false)
            ->setReadonly(false)
            ->setParent($ctx['document'])
            ->setCreator($ctx['teacher'])
        ;
        foreach ($links as [$course, $visibility]) {
            $child->addCourseLink($course, null, null, $visibility);
        }
        $documentRepo->create($child);

        $linkIds = [];
        foreach ($child->getResourceNode()->getResourceLinks() as $link) {
            $linkIds[(int) $link->getCourse()?->getId()] = (int) $link->getId();
        }
        $this->assertCount(\count($links), $linkIds);

        return $linkIds;
    }

    private function getLinkVisibility(int $linkId): int
    {
        $em = $this->getEntityManager();
        $em->clear();

        return (int) $em->find(ResourceLink::class, $linkId)->getVisibility();
    }

    /**
     * @param array{teacher: User, course: Course, foreignCourse: Course, document: CDocument, ...} $ctx
     * @param array<string, mixed>                                                                  $payload
     */
    private function putDocument(array $ctx, array $payload): void
    {
        $this->createClientWithCredentials($this->getUserTokenFromUser($ctx['teacher']))->request(
            'PUT',
            '/api/documents/'.$ctx['document']->getIid().'?cid='.$ctx['course']->getId().'&sid=0&gid=0',
            ['json' => $payload],
        );
    }

    /**
     * Sends a request on the scenario's document as its teacher, in the context of the given course.
     *
     * @param array{teacher: User, course: Course, foreignCourse: Course, document: CDocument, ...} $ctx
     * @param array<string, mixed>                                                                  $payload
     */
    private function requestDocument(array $ctx, string $method, string $suffix, Course $course, array $payload): void
    {
        $this->createClientWithCredentials($this->getUserTokenFromUser($ctx['teacher']))->request(
            $method,
            '/api/documents/'.$ctx['document']->getIid().$suffix.'?cid='.$course->getId().'&sid=0&gid=0',
            [
                'headers' => ['Content-Type' => 'PATCH' === $method ? 'application/merge-patch+json' : 'application/json'],
                'json' => $payload,
            ],
        );
    }

    /**
     * @param class-string $resourceClass
     */
    private function countCourseLinks(string $resourceClass, Course $course): int
    {
        $em = $this->getEntityManager();
        $em->clear();

        return (int) $em->createQueryBuilder()
            ->select('COUNT(l.id)')
            ->from($resourceClass, 'r')
            ->innerJoin('r.resourceNode', 'n')
            ->innerJoin('n.resourceLinks', 'l')
            ->where('l.course = :course')
            ->setParameter('course', (int) $course->getId())
            ->getQuery()
            ->getSingleScalarResult()
        ;
    }
}
