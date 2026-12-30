<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\CourseRelUser;
use Chamilo\CoreBundle\Entity\Session as CourseSession;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CoreBundle\Repository\SessionRepository;
use Chamilo\CoreBundle\Service\Assignment\AssignmentGroupCategoryResolver;
use Chamilo\CourseBundle\Entity\CAssignment;
use Chamilo\CourseBundle\Entity\CGroup;
use Chamilo\CourseBundle\Entity\CGroupRelTutor;
use Chamilo\CourseBundle\Entity\CGroupRelUser;
use Chamilo\Tests\ChamiloTestTrait;
use ChamiloSession;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

/**
 * The relation helpers of work.lib.php (assigned users and documents, move form) no longer scope by course, so
 * the pages calling them must first prove that the work id taken from the request belongs to the current course
 * (and session). These tests pin the guards doing that, and the "no move into itself/descendant" check.
 * Fixtures are raw prepared inserts, tags start with "wa_" (see WorkCharacterizationTest for the rationale).
 */
final class WorkAccessControlTest extends KernelTestCase
{
    use ChamiloTestTrait;

    private Connection $conn;
    private int $seq = 0;

    public static function setUpBeforeClass(): void
    {
        require_once __DIR__.'/../../../public/main/work/work.lib.php';
    }

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        Container::setContainer($container);
        Container::setLegacyServices($container);
        $session = new Session(new MockArraySessionStorage());
        Container::setSession($session);
        $request = Request::create('/main/work/work.php');
        $request->setSession($session);
        Container::setRequest($request);
        $this->conn = $container->get('doctrine')->getConnection();
    }

    private function work(?int $parent = null, string $type = 'file'): int
    {
        $admin = $this->getUser('admin')->getId();
        $this->conn->insert('c_assignment', [
            'parent_id' => $parent,
            'user_id' => $admin,
            'title' => 'wa_work_'.(++$this->seq),
            'active' => 1,
            'accepted' => 1,
            'post_group_id' => 0,
            'sent_date' => '2020-01-01 10:00:00',
            'filetype' => $type,
            'has_properties' => 0,
            'qualification' => 0,
            'qualificator_id' => 0,
            'weight' => 0,
            'allow_text_assignment' => 0,
            'contains_file' => 0,
            'document_id' => 0,
        ]);

        return (int) $this->conn->lastInsertId();
    }

    private function publish(int $workId, int $courseId, ?int $sessionId = null): void
    {
        $typeId = (int) $this->conn->fetchOne("SELECT id FROM resource_type WHERE title = 'assignments'");
        $now = '2020-01-01 00:00:00';
        $this->conn->executeStatement(
            'INSERT INTO resource_node (resource_type_id, creator_id, title, slug, level, path, created_at, updated_at, public, uuid)
             VALUES (?, ?, ?, ?, 1, ?, ?, ?, 0, UNHEX(REPLACE(UUID(), \'-\', \'\')))',
            [$typeId, $this->getUser('admin')->getId(), 'wa_node_'.$workId, 'wa-node-'.$workId, 'wa-node-'.$workId.'/', $now, $now]
        );
        $nodeId = (int) $this->conn->lastInsertId();
        $this->conn->update('c_assignment', ['resource_node_id' => $nodeId], ['iid' => $workId]);
        $this->conn->insert('resource_link', [
            'resource_node_id' => $nodeId,
            'c_id' => $courseId,
            'session_id' => $sessionId,
            'visibility' => 2,
            'display_order' => 0,
            'resource_type_group' => 0,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    private function session(): int
    {
        $this->conn->insert('session', [
            'title' => 'wa_session_'.(++$this->seq).'_'.uniqid(),
            'nbr_courses' => 0,
            'nbr_users' => 0,
            'nbr_classes' => 0,
            'visibility' => 1,
            'status' => 0,
        ]);

        return (int) $this->conn->lastInsertId();
    }

    public function testWorkOfTheSameCourseIsAccepted(): void
    {
        $id = $this->work(null, 'folder');
        $this->publish($id, 1);

        $this->assertTrue(workBelongsToCourse($id, 1, 0));
    }

    public function testWorkOfAnotherCourseIsRejected(): void
    {
        $id = $this->work(null, 'folder');
        $this->publish($id, 2);

        $this->assertFalse(workBelongsToCourse($id, 1, 0), 'a teacher of course 1 must not reach a course 2 work');
        $this->assertTrue(workBelongsToCourse($id, 2, 0));
    }

    public function testUnknownOrEmptyIdIsRejected(): void
    {
        $this->assertFalse(workBelongsToCourse(999999999, 1, 0));
        $this->assertFalse(workBelongsToCourse(0, 1, 0));
    }

    public function testWorkWithoutResourceLinkIsRejected(): void
    {
        $id = $this->work(null, 'folder');

        $this->assertFalse(workBelongsToCourse($id, 1, 0));
    }

    public function testSessionScoping(): void
    {
        $s1 = $this->session();
        $s2 = $this->session();
        $base = $this->work(null, 'folder');
        $this->publish($base, 1);
        $inSession = $this->work(null, 'folder');
        $this->publish($inSession, 1, $s1);

        $this->assertTrue(workBelongsToCourse($base, 1, $s1), 'base course content is visible inside a session');
        $this->assertTrue(workBelongsToCourse($inSession, 1, $s1));
        $this->assertFalse(workBelongsToCourse($inSession, 1, $s2), 'another session');
        $this->assertFalse(workBelongsToCourse($inSession, 1, 0), 'session content is not base course content');

        $this->assertTrue(workIsInCourseSession($base, 1, 0));
        $this->assertFalse(workIsInCourseSession($base, 1, $s1));
        $this->assertTrue(workIsInCourseSession($inSession, 1, $s1));
        $this->assertFalse(workIsInCourseSession($inSession, 1, $s2));
        $this->assertFalse(workIsInCourseSession($inSession, 1, 0));
    }

    /**
     * The gid of a request is chosen by the user, so the group of an assignment comes from its own link.
     */
    public function testTheAssignmentOfAPrivateGroupIsOpenToItsMembersAndTutorsOnly(): void
    {
        $em = Container::getEntityManager();
        $course = $this->createCourse('wa_group_course');
        $member = $this->createUser('wa_member');
        $tutor = $this->createUser('wa_tutor');
        $outsider = $this->createUser('wa_outsider');
        $courseId = (int) $course->getId();
        $group = (new CGroup())
            ->setTitle('wa_group')
            ->setParent($course)
            ->setCreator($this->getUser('admin'))
            ->setMaxStudent(10)
            ->setWorkState(CGroup::TOOL_PRIVATE)
            ->addCourseLink($course)
        ;
        $em->persist($group);
        $em->persist((new CGroupRelUser())->setStatus(1)->setUser($member)->setGroup($group)->setRole('')->setCId($courseId));
        $em->persist((new CGroupRelTutor())->setUser($tutor)->setGroup($group)->setCId($courseId));

        $workIds = [];
        foreach ([$group, null] as $linkGroup) {
            $work = (new CAssignment())
                ->setTitle('wa_group_work')
                ->setFiletype('folder')
                ->setUser($this->getUser('admin'))
                ->setParent($course)
                ->setCreator($this->getUser('admin'))
                ->addCourseLink($course, null, $linkGroup)
            ;
            $em->persist($work);
            $em->flush();
            $workIds[] = (int) $work->getIid();
        }
        [$ofGroup, $ofCourse] = $workIds;
        ChamiloSession::write('_real_cid', $courseId);

        $this->assertTrue(workGroupIsOpenToUser($ofGroup, $courseId, 0, (int) $member->getId()));
        $this->assertTrue(workGroupIsOpenToUser($ofGroup, $courseId, 0, (int) $tutor->getId()));
        $this->assertFalse(workGroupIsOpenToUser($ofGroup, $courseId, 0, (int) $outsider->getId()));
        $this->assertTrue(workGroupIsOpenToUser($ofCourse, $courseId, 0, (int) $outsider->getId()));

        $coach = $this->createUser('wa_coach', '', '', 'ROLE_TEACHER');
        $sessionRepo = self::getContainer()->get(SessionRepository::class);
        $courseSession = $this->createSession('wa_group_session')->addCourse($course);
        $sessionRepo->update($courseSession);
        $sessionRepo->addUserInCourse(CourseSession::COURSE_COACH, $coach, $course, $courseSession);
        $sessionRepo->update($courseSession);
        $this->assertTrue(workGroupIsOpenToUser($ofGroup, $courseId, (int) $courseSession->getId(), (int) $coach->getId()));
        $this->assertFalse(workGroupIsOpenToUser($ofGroup, $courseId, 0, (int) $coach->getId()));

        $group->setWorkState(CGroup::TOOL_PUBLIC);
        $em->flush();
        $this->assertTrue(workGroupIsOpenToUser($ofGroup, $courseId, 0, (int) $outsider->getId()));
    }

    /**
     * A HR manager reads the assignments of the courses they follow, whatever group they belong to.
     */
    public function testTheAssignmentOfAPrivateGroupIsOpenToTheHrManagerOfTheCourseOnly(): void
    {
        $em = Container::getEntityManager();
        [$course, $workId] = $this->createPrivateGroupWork('wa_drh_course');
        $courseId = (int) $course->getId();
        $follower = $this->createUser('wa_drh', '', '', 'ROLE_HR');
        $stranger = $this->createUser('wa_other_drh', '', '', 'ROLE_HR');
        $em->persist(
            (new CourseRelUser())
                ->setCourse($course)
                ->setUser($follower)
                ->setStatus(CourseRelUser::STUDENT)
                ->setRelationType(COURSE_RELATION_TYPE_RRHH)
        );
        $em->flush();

        $this->logInAs($follower);
        $this->assertTrue(workGroupIsOpenToUser($workId, $courseId, 0, (int) $follower->getId()));

        $this->logInAs($stranger);
        $this->assertFalse(workGroupIsOpenToUser($workId, $courseId, 0, (int) $stranger->getId()));
    }

    /**
     * The same goes for a HR manager who follows only the session.
     */
    public function testTheAssignmentOfAPrivateGroupIsOpenToTheHrManagerOfTheSessionOnly(): void
    {
        [$course, $workId] = $this->createPrivateGroupWork('wa_session_drh_course');
        $courseId = (int) $course->getId();
        $follower = $this->createUser('wa_session_drh', '', '', 'ROLE_HR');
        $stranger = $this->createUser('wa_other_session_drh', '', '', 'ROLE_HR');
        $courseSession = $this->createSession('wa_drh_session')->addCourse($course)->addUserInSession(CourseSession::DRH, $follower);
        self::getContainer()->get(SessionRepository::class)->update($courseSession);
        $sessionId = (int) $courseSession->getId();

        $this->logInAs($follower);
        $this->assertTrue(workGroupIsOpenToUser($workId, $courseId, $sessionId, (int) $follower->getId()));
        $this->assertFalse(workGroupIsOpenToUser($workId, $courseId, 0, (int) $follower->getId()));

        $this->logInAs($stranger);
        $this->assertFalse(workGroupIsOpenToUser($workId, $courseId, $sessionId, (int) $stranger->getId()));
    }

    /**
     * Whoever left the group keeps reading their own submission, but not the assignment.
     */
    public function testAFormerMemberKeepsOnlyTheirOwnSubmission(): void
    {
        [$course, $workId] = $this->createPrivateGroupWork('wa_former_course');
        $courseId = (int) $course->getId();
        $former = $this->createUser('wa_former', '', '', 'ROLE_STUDENT');
        $this->logInAs($former);

        $this->assertFalse(workGroupIsOpenToUser($workId, $courseId, 0, (int) $former->getId()));
        $this->assertTrue(protectWork(api_get_course_info_by_id($courseId), $workId, true));
    }

    /**
     * An assignment shared by groups has no group in its links, but it is not an assignment of the whole course.
     */
    public function testTheAssignmentSharedByGroupsIsOpenToTheUsersOfTheGroupsOnly(): void
    {
        $em = Container::getEntityManager();
        [$course, $ofGroup, $group] = $this->createPrivateGroupWork('wa_shared_course');
        $courseId = (int) $course->getId();
        $member = $this->createUser('wa_shared_member');
        $outsider = $this->createUser('wa_shared_outsider');
        $em->persist((new CGroupRelUser())->setStatus(1)->setUser($member)->setGroup($group)->setRole('')->setCId($courseId));
        $shared = $this->createWork($course)->setGroupCategoryWorkId(AssignmentGroupCategoryResolver::ALL_GROUPS);
        $em->flush();
        $sharedId = (int) $shared->getIid();

        $this->assertTrue(workGroupIsOpenToUser($sharedId, $courseId, 0, (int) $member->getId()));
        $this->assertFalse(workGroupIsOpenToUser($sharedId, $courseId, 0, (int) $outsider->getId()));

        $group->setWorkState(CGroup::TOOL_NOT_AVAILABLE);
        $em->flush();
        $this->assertFalse(workGroupIsOpenToUser($sharedId, $courseId, 0, (int) $member->getId()));
    }

    /**
     * @return array{Course, int, CGroup}
     */
    private function createPrivateGroupWork(string $courseTitle): array
    {
        $em = Container::getEntityManager();
        $course = $this->createCourse($courseTitle);
        $group = (new CGroup())
            ->setTitle($courseTitle.'_group')
            ->setParent($course)
            ->setCreator($this->getUser('admin'))
            ->setMaxStudent(10)
            ->setWorkState(CGroup::TOOL_PRIVATE)
            ->addCourseLink($course)
        ;
        $em->persist($group);
        $work = $this->createWork($course, $group);
        $em->flush();
        ChamiloSession::write('_real_cid', (int) $course->getId());

        return [$course, (int) $work->getIid(), $group];
    }

    private function createWork(Course $course, ?CGroup $group = null): CAssignment
    {
        $work = (new CAssignment())
            ->setTitle('wa_group_work')
            ->setFiletype('folder')
            ->setUser($this->getUser('admin'))
            ->setParent($course)
            ->setCreator($this->getUser('admin'))
            ->addCourseLink($course, null, $group)
        ;
        Container::getEntityManager()->persist($work);

        return $work;
    }

    private function logInAs(User $user): void
    {
        self::getContainer()->get('security.token_storage')->setToken(
            new UsernamePasswordToken($user, 'main', $user->getRoles())
        );
        ChamiloSession::write('_uid', (int) $user->getId());
        ChamiloSession::write('_user', api_get_user_info((int) $user->getId()));
    }

    public function testDescendantCheck(): void
    {
        $root = $this->work(null, 'folder');
        $child = $this->work($root, 'folder');
        $grandChild = $this->work($child, 'folder');
        $other = $this->work(null, 'folder');

        $this->assertTrue(workIsSameOrDescendantOf($root, $root));
        $this->assertTrue(workIsSameOrDescendantOf($child, $root));
        $this->assertTrue(workIsSameOrDescendantOf($grandChild, $root));
        $this->assertFalse(workIsSameOrDescendantOf($root, $grandChild));
        $this->assertFalse(workIsSameOrDescendantOf($other, $root));
    }

    public function testDescendantCheckSurvivesParentCycle(): void
    {
        $a = $this->work(null, 'folder');
        $b = $this->work($a, 'folder');
        $this->conn->update('c_assignment', ['parent_id' => $b], ['iid' => $a]);
        $other = $this->work(null, 'folder');

        $this->assertFalse(workIsSameOrDescendantOf($a, $other));
    }

    public function testDocumentGuardRejectsUnknownAndForeignDocuments(): void
    {
        $this->assertFalse(workDocumentBelongsToCourse(0, 1, 0));
        $this->assertFalse(workDocumentBelongsToCourse(999999999, 1, 0));

        $docId = (int) $this->conn->fetchOne('SELECT d.iid FROM c_document d INNER JOIN resource_link l ON l.resource_node_id = d.resource_node_id WHERE l.c_id IS NOT NULL LIMIT 1');
        if ($docId > 0) {
            $courseId = (int) $this->conn->fetchOne('SELECT l.c_id FROM c_document d INNER JOIN resource_link l ON l.resource_node_id = d.resource_node_id WHERE d.iid = ? LIMIT 1', [$docId]);
            $this->assertFalse(workDocumentBelongsToCourse($docId, 987654, 0));
        }
    }
}
