<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Api;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\ResourceLink;
use Chamilo\CoreBundle\Entity\ResourceNode;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Repository\Node\CourseRepository;
use Chamilo\CoreBundle\Repository\SessionRepository;
use Chamilo\CoreBundle\Security\Authorization\Voter\ResourceNodeVoter;
use Chamilo\CourseBundle\Entity\CDocument;
use Chamilo\CourseBundle\Entity\CGroup;
use Chamilo\CourseBundle\Entity\CGroupRelUser;
use Chamilo\CourseBundle\Entity\CStudentPublication;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;
use DateTime;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

/**
 * Only the teachers of a Closed course and the coaches of its open sessions read its resources, and only the
 * admins read those of a hidden one, unless another course shares them too. The voter is asked directly, as the
 * file pages do.
 */
final class ResourceNodeVoterClosedCourseTest extends AbstractApiTest
{
    use ChamiloTestTrait;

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
     * The subscription to the hidden course must not open what another course shares with its own members.
     */
    public function testALearnerOfAHiddenCourseDoesNotReadThroughACourseOfOthers(): void
    {
        $hidden = $this->bootstrapScenario('hidden_shared');
        $other = $this->bootstrapScenario('registered_shared');
        $documentId = $this->document($hidden['course'], ResourceLink::VISIBILITY_PUBLISHED);

        $em = $this->getEntityManager();
        $em->clear();
        $em->find(Course::class, $hidden['course']->getId())->setVisibility(Course::HIDDEN);
        $em->find(CDocument::class, $documentId)->getResourceNode()->addResourceLink(
            (new ResourceLink())
                ->setCourse($em->find(Course::class, $other['course']->getId()))
                ->setVisibility(ResourceLink::VISIBILITY_PUBLISHED)
        );
        $em->flush();

        $this->assertTrue($this->mayOpenFile($other['courseLearner'], $documentId));
        $this->assertFalse($this->mayOpenFile($hidden['courseLearner'], $documentId));
    }

    /**
     * Without the course in the request, only the membership of the course of the assignment decides.
     */
    public function testOnlyTeachersAndCoachesReadAnAssignmentOfAClosedCourse(): void
    {
        $ctx = $this->bootstrapScenario('assignment');
        $em = $this->getEntityManager();
        $em->clear();
        $course = $em->find(Course::class, $ctx['course']->getId());
        $teacher = $em->find(User::class, $ctx['teacher']->getId());
        $assignment = (new CStudentPublication())
            ->setTitle('RNV assignment')
            ->setFiletype('folder')
            ->setWeight(100)
            ->setActive(1)
            ->setParent($course)
            ->setUser($teacher)
            ->setCreator($teacher)
            ->addCourseLink($course)
        ;
        $em->persist($assignment);
        $em->flush();
        $nodeId = (int) $assignment->getResourceNode()->getId();

        $this->assertTrue($this->mayViewNode($ctx['courseLearner'], $nodeId));
        $this->assertTrue($this->mayViewNode($ctx['sessionLearner'], $nodeId));

        $em = $this->getEntityManager();
        $em->find(Course::class, $ctx['course']->getId())->setVisibility(Course::CLOSED);
        $em->flush();

        $this->assertFalse($this->mayViewNode($ctx['courseLearner'], $nodeId));
        $this->assertFalse($this->mayViewNode($ctx['sessionLearner'], $nodeId));
        $this->assertTrue($this->mayViewNode($ctx['teacher'], $nodeId));
        $this->assertTrue($this->mayViewNode($ctx['coach'], $nodeId));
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

    private function mayOpenFile(User $user, int $documentId): bool
    {
        return $this->mayViewNode(
            $user,
            (int) $this->getEntityManager()->find(CDocument::class, $documentId)->getResourceNode()->getId()
        );
    }

    private function mayViewNode(User $user, int $nodeId): bool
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
            $em->find(ResourceNode::class, $nodeId)
        );
    }
}
