<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Api;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\CourseRelUser;
use Chamilo\CoreBundle\Entity\ResourceLink;
use Chamilo\CoreBundle\Entity\ResourceNode;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Repository\Node\CourseRepository;
use Chamilo\CoreBundle\Repository\SessionRepository;
use Chamilo\CoreBundle\Security\Authorization\Voter\ResourceNodeVoter;
use Chamilo\CoreBundle\Security\ResourceAccessResolver;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\CourseBundle\Entity\CDocument;
use Chamilo\CourseBundle\Entity\CGroup;
use Chamilo\CourseBundle\Entity\CGroupRelUser;
use Chamilo\CourseBundle\Entity\CLp;
use Chamilo\CourseBundle\Entity\CLpItem;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;
use DateTime;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session as HttpSession;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

/**
 * A learner reads a resource only while its link is published, whatever the context the request
 * names: the course, a session of the course or a group of the course. Teachers and coaches keep
 * reading drafts, and a draft stays readable when it is opened from a learning path item.
 *
 * The documents are read straight through the item operation of the API, which is authorized by
 * ResourceNodeVoter, the single authority on who reads a resource.
 */
final class ResourceNodeVoterLearnerVisibilityTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    public function testCourseLearnerReadsPublishedDocumentOnly(): void
    {
        $ctx = $this->bootstrapScenario('course');
        $query = '?cid='.$ctx['course']->getId();

        $this->assertReadStatus($ctx['courseLearner'], $this->document($ctx['course'], ResourceLink::VISIBILITY_PUBLISHED), $query, 200);
        $this->assertReadStatus($ctx['courseLearner'], $this->document($ctx['course'], ResourceLink::VISIBILITY_DRAFT), $query, 403);
    }

    /**
     * Only the admins enter a hidden course, with or without the course in the request.
     */
    public function testNobodyReadsADocumentOfAHiddenCourse(): void
    {
        $ctx = $this->bootstrapScenario('hidden');
        $document = $this->document($ctx['course'], ResourceLink::VISIBILITY_PUBLISHED);
        $sessionDocument = $this->document($ctx['course'], ResourceLink::VISIBILITY_PUBLISHED, $ctx['session']);
        $this->assertReadStatus($ctx['courseLearner'], $document, '', 200);
        $this->assertReadStatus($ctx['sessionLearner'], $sessionDocument, '', 200);

        $em = $this->getEntityManager();
        $em->find(Course::class, $ctx['course']->getId())->setVisibility(Course::HIDDEN);
        $em->flush();

        $this->assertReadStatus($ctx['courseLearner'], $document, '', 403);
        $this->assertReadStatus($ctx['courseLearner'], $document, '?cid='.$ctx['course']->getId(), 403);
        $this->assertReadStatus($ctx['sessionLearner'], $sessionDocument, '', 403);
    }

    /**
     * The other course that shares the document opens it to its own learners, but a link to one of its groups
     * or to one of its users is not a link to the whole course.
     */
    public function testADocumentOfAHiddenCourseKeepsTheAudienceOfItsOtherCourse(): void
    {
        $hidden = $this->bootstrapScenario('hidden_shared');
        $other = $this->bootstrapScenario('other_shared');
        $toCourse = $this->document($hidden['course'], ResourceLink::VISIBILITY_PUBLISHED);
        $toGroup = $this->document($hidden['course'], ResourceLink::VISIBILITY_PUBLISHED);
        $toUser = $this->document($hidden['course'], ResourceLink::VISIBILITY_PUBLISHED);

        $em = $this->getEntityManager();
        $em->clear();
        $em->find(Course::class, $hidden['course']->getId())->setVisibility(Course::HIDDEN);
        $course = $em->find(Course::class, $other['course']->getId());
        $links = [
            $toCourse => new ResourceLink(),
            $toGroup => (new ResourceLink())->setGroup($em->find(CGroup::class, $other['group']->getIid())),
            $toUser => (new ResourceLink())->setUser($em->find(User::class, $other['groupLearner']->getId())),
        ];
        foreach ($links as $documentId => $link) {
            $em->find(CDocument::class, $documentId)->getResourceNode()->addResourceLink(
                $link->setCourse($course)->setVisibility(ResourceLink::VISIBILITY_PUBLISHED)
            );
        }
        $em->flush();

        $this->assertTrue($this->mayOpenFile($other['courseLearner'], $toCourse));
        $this->assertFalse($this->mayOpenFile($other['courseLearner'], $toGroup));
        $this->assertFalse($this->mayOpenFile($other['courseLearner'], $toUser));
        $this->assertFalse($this->mayOpenFile($hidden['courseLearner'], $toCourse));
    }

    /**
     * A hidden course is not a course the learner can still enter, so it does not lift a suspension.
     */
    public function testASuspendedLearnerDoesNotReadThroughAHiddenCourse(): void
    {
        $hidden = $this->bootstrapScenario('hidden_suspended');
        $other = $this->bootstrapScenario('other_suspended');
        $documentId = $this->document($hidden['course'], ResourceLink::VISIBILITY_PUBLISHED);

        $em = $this->getEntityManager();
        $em->clear();
        $em->find(Course::class, $hidden['course']->getId())->setVisibility(Course::HIDDEN);
        $course = $em->find(Course::class, $other['course']->getId());
        $em->find(CDocument::class, $documentId)->getResourceNode()->addResourceLink(
            (new ResourceLink())->setCourse($course)->setVisibility(ResourceLink::VISIBILITY_PUBLISHED)
        );
        $em->flush();
        self::getContainer()->get(SettingsManager::class)->updateSetting('workflows.teacher_defined_student_access_to_course', 'true');
        $this->assertReadStatus($other['courseLearner'], $documentId, '', 200);

        $em = $this->getEntityManager();
        $em->getRepository(CourseRelUser::class)
            ->findOneBy(['course' => $other['course']->getId(), 'user' => $other['courseLearner']->getId()])
            ->setVisibility(0)
        ;
        $em->flush();
        $this->assertReadStatus($other['courseLearner'], $documentId, '', 403);
        $this->assertReadStatus($other['courseLearner'], $documentId, '?cid='.$other['course']->getId(), 403);
    }

    /**
     * A Closed course stays open to its teachers and to the coaches of its sessions, who also read the base
     * content that every session shares.
     */
    public function testOnlyTeachersAndCoachesReadADocumentOfAClosedCourse(): void
    {
        $ctx = $this->bootstrapScenario('closed');
        $document = $this->document($ctx['course'], ResourceLink::VISIBILITY_PUBLISHED);
        $sessionDocument = $this->document($ctx['course'], ResourceLink::VISIBILITY_PUBLISHED, $ctx['session']);
        $outsider = $this->createUser('rnv_outsider_closed');

        $em = $this->getEntityManager();
        $em->clear();
        $em->find(Course::class, $ctx['course']->getId())->setVisibility(Course::CLOSED);
        $courseCoach = $em->find(User::class, $this->createUser('rnv_course_coach_closed')->getId());
        $em->find(Session::class, $ctx['session']->getId())->addUserInCourse(
            Session::COURSE_COACH,
            $courseCoach,
            $em->find(Course::class, $ctx['course']->getId())
        );
        $em->flush();

        $this->assertTrue($this->mayOpenFile($ctx['teacher'], $document));
        foreach ([$ctx['coach'], $courseCoach] as $coach) {
            $this->assertTrue($this->mayOpenFile($coach, $document));
            $this->assertTrue($this->mayOpenFile($coach, $sessionDocument));
        }
        foreach ([$ctx['courseLearner'], $ctx['sessionLearner'], $outsider] as $user) {
            $this->assertFalse($this->mayOpenFile($user, $document), $user->getUsername());
            $this->assertFalse($this->mayOpenFile($user, $sessionDocument), $user->getUsername());
        }
    }

    /**
     * An open course opens what it shares with all its members, not what it sends to a group, a session or a user.
     */
    public function testADocumentOfAClosedCourseIsReadOnlyThroughALinkToAWholeCourse(): void
    {
        $closed = $this->bootstrapScenario('closed_shared');
        $open = $this->bootstrapScenario('open_shared');
        $ids = [];
        foreach (['course', 'group', 'session', 'user'] as $name) {
            $ids[$name] = $this->document($closed['course'], ResourceLink::VISIBILITY_PUBLISHED);
        }

        $em = $this->getEntityManager();
        $em->clear();
        $em->find(Course::class, $closed['course']->getId())->setVisibility(Course::CLOSED);
        $course = $em->find(Course::class, $open['course']->getId());
        $course->setVisibility(Course::OPEN_PLATFORM);
        $links = [
            'course' => new ResourceLink(),
            'group' => (new ResourceLink())->setGroup($em->find(CGroup::class, $open['group']->getIid())),
            'session' => (new ResourceLink())->setSession($em->find(Session::class, $open['session']->getId())),
            'user' => (new ResourceLink())->setUser($em->find(User::class, $open['groupLearner']->getId())),
        ];
        foreach ($links as $name => $link) {
            $em->find(CDocument::class, $ids[$name])->getResourceNode()->addResourceLink(
                $link->setCourse($course)->setVisibility(ResourceLink::VISIBILITY_PUBLISHED)
            );
        }
        $em->flush();

        $this->assertTrue($this->mayOpenFile($closed['courseLearner'], $ids['course']));
        foreach (['group', 'session', 'user'] as $name) {
            $this->assertFalse($this->mayOpenFile($closed['courseLearner'], $ids[$name]), $name);
        }
    }

    /**
     * The first course of the resource must not close it to the teachers of the Closed course that shares it.
     */
    public function testATeacherOfAClosedCourseReadsItsDocumentWhenAnotherCourseHidesIt(): void
    {
        foreach ([Course::HIDDEN, Course::CLOSED] as $visibility) {
            $first = $this->bootstrapScenario('first_'.$visibility);
            $closed = $this->bootstrapScenario('second_'.$visibility);
            $documentId = $this->document($first['course'], ResourceLink::VISIBILITY_PUBLISHED);

            $em = $this->getEntityManager();
            $em->clear();
            $em->find(Course::class, $first['course']->getId())->setVisibility($visibility);
            $course = $em->find(Course::class, $closed['course']->getId())->setVisibility(Course::CLOSED);
            $em->find(CDocument::class, $documentId)->getResourceNode()->addResourceLink(
                (new ResourceLink())->setCourse($course)->setVisibility(ResourceLink::VISIBILITY_PUBLISHED)
            );
            $em->flush();

            $this->assertTrue($this->mayOpenFile($closed['teacher'], $documentId));
            $this->assertTrue($this->mayOpenFile($closed['coach'], $documentId));
            $this->assertFalse($this->mayOpenFile($closed['courseLearner'], $documentId));
            $this->assertFalse($this->mayOpenFile($closed['sessionLearner'], $documentId));
        }
    }

    /**
     * SessionVoter refuses the coach once the session is over: a request without the session must not be a way
     * around it.
     */
    public function testACoachStopsReadingTheClosedCourseWhenTheirSessionIsOver(): void
    {
        $ctx = $this->bootstrapScenario('closed_over');
        $documentId = $this->document($ctx['course'], ResourceLink::VISIBILITY_PUBLISHED);

        $em = $this->getEntityManager();
        $em->clear();
        $course = $em->find(Course::class, $ctx['course']->getId())->setVisibility(Course::CLOSED);
        $courseCoach = $em->find(User::class, $this->createUser('rnv_course_coach_over')->getId());
        $session = $em->find(Session::class, $ctx['session']->getId());
        $session->addUserInCourse(Session::COURSE_COACH, $courseCoach, $course);
        $em->flush();

        foreach ([$ctx['coach'], $courseCoach] as $coach) {
            $this->assertTrue($this->mayOpenFile($coach, $documentId));
        }

        foreach ([Session::INVISIBLE => false, Session::LIST_ONLY => false, Session::READ_ONLY => true] as $visibility => $mayOpen) {
            $em = $this->getEntityManager();
            $em->clear();
            $em->find(Session::class, $ctx['session']->getId())
                ->setAccessStartDate(new DateTime('-2 months'))
                ->setAccessEndDate(new DateTime('-1 month'))
                ->setCoachAccessStartDate(new DateTime('-2 months'))
                ->setCoachAccessEndDate(new DateTime('-1 month'))
                ->setVisibility($visibility)
            ;
            $em->flush();

            foreach ([$ctx['coach'], $courseCoach] as $coach) {
                $this->assertSame($mayOpen, $this->mayOpenFile($coach, $documentId), $coach->getUsername().' '.$visibility);
            }
        }
    }

    /**
     * The rights that come from the teachers of the resource, and not from the request, end too.
     */
    public function testATeacherDoesNotTeachTheResourcesOfAHiddenCourse(): void
    {
        $ctx = $this->bootstrapScenario('hidden_teacher');
        $documentId = $this->document($ctx['course'], ResourceLink::VISIBILITY_PUBLISHED);
        $sessionDocumentId = $this->document($ctx['course'], ResourceLink::VISIBILITY_PUBLISHED, $ctx['session']);
        $teaches = function (User $user, int $id): bool {
            $em = $this->getEntityManager();

            return self::getContainer()->get(ResourceAccessResolver::class)->teachesResourceCourse(
                $em->find(CDocument::class, $id)->getResourceNode(),
                $em->find(User::class, $user->getId())
            );
        };
        $this->assertTrue($teaches($ctx['teacher'], $documentId));
        $this->assertTrue($teaches($ctx['coach'], $sessionDocumentId));

        $em = $this->getEntityManager();
        $em->find(Course::class, $ctx['course']->getId())->setVisibility(Course::HIDDEN);
        $em->flush();

        $this->assertFalse($teaches($ctx['teacher'], $documentId));
        $this->assertFalse($teaches($ctx['coach'], $sessionDocumentId));
    }

    public function testSessionLearnerReadsPublishedSessionDocumentOnly(): void
    {
        $ctx = $this->bootstrapScenario('session');
        $query = '?cid='.$ctx['course']->getId().'&sid='.$ctx['session']->getId();

        $this->assertReadStatus(
            $ctx['sessionLearner'],
            $this->document($ctx['course'], ResourceLink::VISIBILITY_PUBLISHED, $ctx['session']),
            $query,
            200
        );
        $this->assertReadStatus(
            $ctx['sessionLearner'],
            $this->document($ctx['course'], ResourceLink::VISIBILITY_DRAFT, $ctx['session']),
            $query,
            403
        );
    }

    /**
     * Resources of the base course are also shown inside the session of that course.
     */
    public function testSessionLearnerReadsPublishedBaseCourseDocumentOnly(): void
    {
        $ctx = $this->bootstrapScenario('session_base');
        $query = '?cid='.$ctx['course']->getId().'&sid='.$ctx['session']->getId();

        $this->assertReadStatus($ctx['sessionLearner'], $this->document($ctx['course'], ResourceLink::VISIBILITY_PUBLISHED), $query, 200);
        $this->assertReadStatus($ctx['sessionLearner'], $this->document($ctx['course'], ResourceLink::VISIBILITY_DRAFT), $query, 403);
    }

    public function testGroupMemberReadsPublishedGroupDocumentOnly(): void
    {
        $ctx = $this->bootstrapScenario('group');
        $query = '?cid='.$ctx['course']->getId().'&gid='.$ctx['group']->getIid();

        $this->assertReadStatus(
            $ctx['groupLearner'],
            $this->document($ctx['course'], ResourceLink::VISIBILITY_PUBLISHED, null, $ctx['group']),
            $query,
            200
        );
        $this->assertReadStatus(
            $ctx['groupLearner'],
            $this->document($ctx['course'], ResourceLink::VISIBILITY_DRAFT, null, $ctx['group']),
            $query,
            403
        );
    }

    public function testTeachersAndCoachesStillReadDrafts(): void
    {
        $ctx = $this->bootstrapScenario('teachers');
        $cid = '?cid='.$ctx['course']->getId();

        $this->assertReadStatus(
            $ctx['teacher'],
            $this->document($ctx['course'], ResourceLink::VISIBILITY_DRAFT),
            $cid,
            200
        );
        $this->assertReadStatus(
            $ctx['coach'],
            $this->document($ctx['course'], ResourceLink::VISIBILITY_DRAFT, $ctx['session']),
            $cid.'&sid='.$ctx['session']->getId(),
            200
        );
    }

    /**
     * A learning path may carry a document its teacher keeps hidden in the tool: the learner
     * reads it from the item, in the course and also in a session.
     */
    public function testDraftDocumentOfLearningPathItemIsReadableInSession(): void
    {
        $ctx = $this->bootstrapScenario('lp_item');
        $document = $this->document($ctx['course'], ResourceLink::VISIBILITY_DRAFT, $ctx['session']);
        $itemId = $this->createLearningPathItem($ctx['course'], $ctx['session'], $document);
        $query = '?cid='.$ctx['course']->getId().'&sid='.$ctx['session']->getId();

        $this->assertReadStatus($ctx['sessionLearner'], $document, $query, 403);
        $this->assertReadStatus($ctx['sessionLearner'], $document, $query.'&lp_id='.$itemId['lp'].'&lp_item_id='.$itemId['item'], 200);
    }

    /**
     * The item only opens the document while the learner may open its learning path: a hidden or
     * expired path must not turn its items into a way around the document's own visibility.
     */
    public function testDraftDocumentOfClosedLearningPathStaysHidden(): void
    {
        $ctx = $this->bootstrapScenario('lp_closed');
        $query = '?cid='.$ctx['course']->getId().'&sid='.$ctx['session']->getId();

        $document = $this->document($ctx['course'], ResourceLink::VISIBILITY_DRAFT, $ctx['session']);
        $hidden = $this->createLearningPathItem($ctx['course'], $ctx['session'], $document, ResourceLink::VISIBILITY_DRAFT);
        $this->assertReadStatus($ctx['sessionLearner'], $document, $query.'&lp_id='.$hidden['lp'].'&lp_item_id='.$hidden['item'], 403);

        $expired = $this->createLearningPathItem($ctx['course'], $ctx['session'], $document, ResourceLink::VISIBILITY_PUBLISHED, new DateTime('-1 day'));
        $this->assertReadStatus($ctx['sessionLearner'], $document, $query.'&lp_id='.$expired['lp'].'&lp_item_id='.$expired['item'], 403);
    }

    /**
     * A link to a class only records a subscription: asked directly, the voter must not let a learner of the
     * course view a resource whose only link in the course context is a published class link.
     */
    public function testPublishedClassLinkAloneDoesNotGrantViewToALearner(): void
    {
        $ctx = $this->bootstrapScenario('class_link');
        $documentId = $this->document($ctx['course'], ResourceLink::VISIBILITY_PUBLISHED);
        $em = $this->getEntityManager();
        $nodeId = (int) $em->getRepository(CDocument::class)->find($documentId)->getResourceNode()->getId();
        $em->clear();

        $this->assertTrue($this->learnerMayView($ctx['course'], $ctx['courseLearner'], $nodeId), 'sanity: the published course link lets the learner view');

        $em->getConnection()->executeStatement('DELETE FROM resource_link WHERE resource_node_id = ?', [$nodeId]);
        $em->clear();
        $this->assertFalse($this->learnerMayView($ctx['course'], $ctx['courseLearner'], $nodeId), 'sanity: without any link the learner cannot view');

        $node = $em->find(ResourceNode::class, $nodeId);
        $node->addResourceLink(
            (new ResourceLink())
                ->setCourse($em->getRepository(Course::class)->find($ctx['course']->getId()))
                ->setUserGroup($this->createUserGroup('rnv_class_link'))
                ->setVisibility(ResourceLink::VISIBILITY_PUBLISHED)
        );
        $em->flush();
        $em->clear();

        $this->assertFalse($this->learnerMayView($ctx['course'], $ctx['courseLearner'], $nodeId));
    }

    private function learnerMayView(Course $course, User $learner, int $nodeId): bool
    {
        $em = $this->getEntityManager();
        $user = $em->find(User::class, $learner->getId());
        $user->addTemporaryRole('ROLE_CURRENT_COURSE_STUDENT');
        $container = self::getContainer();
        $container->get('security.token_storage')->setToken(new UsernamePasswordToken($user, 'main', $user->getRoles()));
        $request = Request::create('/?cid='.$course->getId());
        $request->setSession(new HttpSession(new MockArraySessionStorage()));
        $container->get('request_stack')->push($request);

        try {
            return $container->get('security.authorization_checker')->isGranted('VIEW', $em->find(ResourceNode::class, $nodeId));
        } finally {
            $container->get('request_stack')->pop();
        }
    }

    /**
     * A private course with a teacher, a learner of the course, a session of the course with a
     * coach and a learner, and a group with a member.
     *
     * @return array{
     *     course: Course,
     *     session: Session,
     *     group: CGroup,
     *     teacher: User,
     *     coach: User,
     *     courseLearner: User,
     *     sessionLearner: User,
     *     groupLearner: User
     * }
     */
    private function bootstrapScenario(string $suffix): array
    {
        $_SERVER['REMOTE_ADDR'] = 'localhost';

        /** @var CourseRepository $courseRepo */
        $courseRepo = self::getContainer()->get(CourseRepository::class);

        /** @var SessionRepository $sessionRepo */
        $sessionRepo = self::getContainer()->get(SessionRepository::class);

        $course = $this->createCourse('RNV '.$suffix);
        $course->setVisibility(Course::REGISTERED);

        $teacher = $this->createUser('rnv_teacher_'.$suffix);
        $coach = $this->createUser('rnv_coach_'.$suffix);
        $courseLearner = $this->createUser('rnv_course_'.$suffix);
        $sessionLearner = $this->createUser('rnv_session_'.$suffix);
        $groupLearner = $this->createUser('rnv_group_'.$suffix);

        $course->addUserAsTeacher($teacher);
        $course->addUserAsStudent($courseLearner);
        $course->addUserAsStudent($groupLearner);
        $courseRepo->update($course);

        $session = $this->createSession('RNV session '.$suffix);
        $session->addCourse($course)->addGeneralCoach($coach);
        $sessionRepo->update($session);
        $sessionRepo->addUserInCourse(Session::STUDENT, $sessionLearner, $course, $session);

        $group = $this->createGroup('RNV group '.$suffix, $course);
        $em = $this->getEntityManager();
        $em->persist(
            (new CGroupRelUser())
                ->setStatus(1)
                ->setUser($groupLearner)
                ->setGroup($group)
                ->setRole('member')
                ->setCId((int) $course->getId())
        );
        $em->flush();

        return [
            'course' => $course,
            'session' => $session,
            'group' => $group,
            'teacher' => $teacher,
            'coach' => $coach,
            'courseLearner' => $courseLearner,
            'sessionLearner' => $sessionLearner,
            'groupLearner' => $groupLearner,
        ];
    }

    /**
     * Uploads a file document as admin, linked to the course (and the session or the group when
     * given) with the given visibility, and returns its iid.
     */
    private function document(Course $course, int $visibility, ?Session $session = null, ?CGroup $group = null): int
    {
        $file = $this->getUploadedFile();
        $link = ['cid' => $course->getId(), 'visibility' => $visibility];
        $query = '?cid='.$course->getId();

        if (null !== $session) {
            $link['sid'] = $session->getId();
            $query .= '&sid='.$session->getId();
        }

        if (null !== $group) {
            $link['gid'] = $group->getIid();
            $query .= '&gid='.$group->getIid();
        }

        // The token is cached: asking for the admin one again after a learner's would return the learner's.
        $adminToken = $this->getUserToken(['username' => 'admin', 'password' => 'admin'], true);
        $response = $this->createClientWithCredentials($adminToken)->request(
            'POST',
            '/api/documents'.$query,
            [
                'headers' => ['Content-Type' => 'multipart/form-data'],
                'extra' => ['files' => ['uploadFile' => $file]],
                'json' => [
                    'filetype' => 'file',
                    'size' => $file->getSize(),
                    'parentResourceNodeId' => $course->getResourceNode()->getId(),
                    'resourceLinkList' => [$link],
                ],
            ]
        );
        $this->assertResponseStatusCodeSame(201);

        return (int) json_decode($response->getContent())->iid;
    }

    /**
     * @return array{lp: int, item: int}
     */
    private function createLearningPathItem(
        Course $course,
        Session $session,
        int $documentId,
        int $visibility = ResourceLink::VISIBILITY_PUBLISHED,
        ?DateTime $expiredOn = null
    ): array {
        // The HTTP requests of the scenario detach the entities created before them.
        $em = $this->getEntityManager();
        $course = $em->getRepository(Course::class)->find($course->getId());
        $session = $em->getRepository(Session::class)->find($session->getId());

        $lp = (new CLp())
            ->setTitle('RNV learning path')
            ->setLpType(CLp::LP_TYPE)
            ->setParent($course)
            ->setCreator($this->getAdmin())
            ->setExpiredOn($expiredOn)
            ->addCourseLink($course, $session, null, $visibility)
        ;
        $em->persist($lp);
        $em->flush();

        $item = (new CLpItem())
            ->setLp($lp)
            ->setItemType('document')
            ->setTitle('RNV item')
            ->setPath((string) $documentId)
            ->setRef((string) $documentId)
            ->setDisplayOrder(1)
        ;
        $em->persist($item);
        $em->flush();

        return ['lp' => (int) $lp->getIid(), 'item' => (int) $item->getIid()];
    }

    private function readStatus(User $user, int $documentId, string $query): int
    {
        return $this->createClientWithCredentials($this->getUserTokenFromUser($user))->request(
            'GET',
            '/api/documents/'.$documentId.$query
        )->getStatusCode();
    }

    /**
     * The file pages ask only the voter; the API also applies the filter of the groups.
     */
    private function mayOpenFile(User $user, int $documentId): bool
    {
        $em = $this->getEntityManager();
        $em->clear();
        $user = $em->find(User::class, $user->getId());

        $token = new UsernamePasswordToken($user, 'main', $user->getRoles());
        // The voter also reads the context roles of the logged in user: not the ones of the last request.
        self::getContainer()->get('security.token_storage')->setToken($token);

        return self::getContainer()->get('security.access.decision_manager')->decide(
            $token,
            [ResourceNodeVoter::VIEW],
            $em->find(CDocument::class, $documentId)->getResourceNode()
        );
    }

    private function assertReadStatus(User $user, int $documentId, string $query, int $expected): void
    {
        $this->createClientWithCredentials($this->getUserTokenFromUser($user))->request(
            'GET',
            '/api/documents/'.$documentId.$query
        );
        $this->assertResponseStatusCodeSame($expected);
    }

    public function testAnonymousReadsPublishedWorldOpenFilesOnly(): void
    {
        /** @var CourseRepository $courseRepo */
        $courseRepo = self::getContainer()->get(CourseRepository::class);

        $course = $this->createCourse('RNV world-open');
        $course->setVisibility(Course::OPEN_WORLD);
        $courseRepo->update($course);

        $publishedDoc = $this->document($course, ResourceLink::VISIBILITY_PUBLISHED);
        $draftDoc = $this->document($course, ResourceLink::VISIBILITY_DRAFT);

        // No account and no course context: the public read branch of ResourceNodeVoter
        // serves the published base-course file but must keep the draft one private.
        self::createClient()->request('GET', '/api/documents/'.$publishedDoc);
        $this->assertResponseStatusCodeSame(200);

        $response = self::createClient()->request('GET', '/api/documents/'.$draftDoc);
        $this->assertContains(
            $response->getStatusCode(),
            [401, 403],
            'A draft file of a world-open course must be denied to anonymous users.'
        );
    }
}
