<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CourseBundle\Api;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\ResourceLink;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Repository\SessionRepository;
use Chamilo\CourseBundle\Entity\CDocument;
use Chamilo\CourseBundle\Entity\CGroup;
use Chamilo\CourseBundle\Entity\CGroupRelUser;
use Chamilo\CourseBundle\Entity\CStudentPublication;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;

/**
 * A group tool in the private state is for the members of the group. A learner of the course
 * who is not a member must reach neither the tool's endpoints in the group context nor its
 * resources one by one, whatever the route.
 */
final class CourseGroupToolPrivacyTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    public function testANonMemberCannotListThePrivateToolsOfTheGroup(): void
    {
        $ctx = $this->bootstrapScenario('list');
        $client = $this->createClientWithCredentials($this->getUserTokenFromUser($ctx['outsider']));
        $query = $this->groupQuery($ctx);

        foreach (['/api/documents', '/api/c_calendar_events', '/api/c_student_publications'] as $endpoint) {
            $client->request('GET', $endpoint.'?'.$query);
            $this->assertResponseStatusCodeSame(403, $endpoint);
        }
    }

    public function testAMemberListsThePrivateDocumentsOfTheGroup(): void
    {
        $ctx = $this->bootstrapScenario('member');
        $response = $this->createClientWithCredentials($this->getUserTokenFromUser($ctx['member']))
            ->request('GET', '/api/documents?'.$this->groupQuery($ctx))
        ;

        $this->assertResponseIsSuccessful();
        $this->assertStringContainsString($ctx['document']->getTitle(), $response->getContent());
    }

    /**
     * A tool in the public state is open to every learner of the course.
     */
    public function testANonMemberListsTheDocumentsOfAGroupWhoseDocumentsArePublic(): void
    {
        $ctx = $this->bootstrapScenario('public');
        $ctx['group']->setDocState(CGroup::TOOL_PUBLIC);
        $this->getEntityManager()->flush();

        $response = $this->createClientWithCredentials($this->getUserTokenFromUser($ctx['outsider']))
            ->request('GET', '/api/documents?'.$this->groupQuery($ctx))
        ;

        $this->assertResponseIsSuccessful();
        $this->assertStringContainsString($ctx['document']->getTitle(), $response->getContent());
    }

    /**
     * Entering the group through a public tool does not open the private ones: the resource
     * itself checks the state of its own tool.
     */
    public function testAPublicToolDoesNotOpenTheResourcesOfAPrivateOne(): void
    {
        $ctx = $this->bootstrapScenario('mixed');
        $ctx['group']->setForumState(CGroup::TOOL_PUBLIC);
        $this->getEntityManager()->flush();

        $nodeId = $ctx['document']->getResourceNode()->getId();
        $this->createClientWithCredentials($this->getUserTokenFromUser($ctx['outsider']))
            ->request('GET', '/api/resource_nodes/'.$nodeId.'?'.$this->groupQuery($ctx))
        ;
        $this->assertResponseStatusCodeSame(403);

        $this->createClientWithCredentials($this->getUserTokenFromUser($ctx['member']))
            ->request('GET', '/api/resource_nodes/'.$nodeId.'?'.$this->groupQuery($ctx))
        ;
        $this->assertResponseIsSuccessful();
    }

    /**
     * The assignment pages are not API Platform operations: their group context must still
     * follow the state of the assignments tool, not the one of another tool of the group.
     */
    public function testAPublicToolDoesNotListThePrivateAssignmentsOfTheGroup(): void
    {
        $ctx = $this->bootstrapScenario('assignment_list');
        $ctx['group']->setForumState(CGroup::TOOL_PUBLIC);
        $this->getEntityManager()->flush();
        $url = '/assignments/student?'.$this->groupQuery($ctx);

        $this->createClientWithCredentials($this->getUserTokenFromUser($ctx['outsider']))->request('GET', $url);
        $this->assertResponseStatusCodeSame(403);

        $response = $this->createClientWithCredentials($this->getUserTokenFromUser($ctx['member']))
            ->request('GET', $url)
        ;
        $this->assertResponseIsSuccessful();
        $this->assertStringContainsString($ctx['assignment']->getTitle(), $response->getContent());
    }

    /**
     * Without a group in the request, the course context alone must not open a group assignment.
     */
    public function testANonMemberCannotReadAPrivateGroupAssignmentOutsideTheGroup(): void
    {
        $ctx = $this->bootstrapScenario('assignment');
        $nodeId = $ctx['assignment']->getResourceNode()->getId();
        $query = 'cid='.$ctx['course']->getId().'&sid=0';

        $this->createClientWithCredentials($this->getUserTokenFromUser($ctx['outsider']))
            ->request('GET', '/api/resource_nodes/'.$nodeId.'?'.$query)
        ;
        $this->assertResponseStatusCodeSame(403);

        $this->createClientWithCredentials($this->getUserTokenFromUser($ctx['member']))
            ->request('GET', '/api/resource_nodes/'.$nodeId.'?'.$query)
        ;
        $this->assertResponseIsSuccessful();

        $this->createClientWithCredentials($this->getUserTokenFromUser($ctx['teacher']))
            ->request('GET', '/api/resource_nodes/'.$nodeId.'?'.$query)
        ;
        $this->assertResponseIsSuccessful();
    }

    /**
     * The coach of the course in the session of the request uses every group tool, as a teacher
     * does: the private assignment of a group of the base course stays readable to them.
     */
    public function testTheCoachOfTheRequestSessionReadsAPrivateGroupAssignment(): void
    {
        $ctx = $this->bootstrapScenario('coach');
        [$session, $coach] = $this->createSessionWithCoach($ctx['course'], 'coach');
        $nodeId = $ctx['assignment']->getResourceNode()->getId();

        $this->createClientWithCredentials($this->getUserTokenFromUser($coach))
            ->request('GET', '/api/resource_nodes/'.$nodeId.'?cid='.$ctx['course']->getId().'&sid='.$session->getId())
        ;
        $this->assertResponseIsSuccessful();
    }

    /**
     * The coach of another session of the course gets nothing from the session of the request.
     */
    public function testTheCoachOfAnotherSessionCannotReadAPrivateGroupAssignment(): void
    {
        $ctx = $this->bootstrapScenario('other_coach');
        [$session] = $this->createSessionWithCoach($ctx['course'], 'other_coach_a');
        [, $otherCoach] = $this->createSessionWithCoach($ctx['course'], 'other_coach_b');
        $nodeId = $ctx['assignment']->getResourceNode()->getId();

        $this->createClientWithCredentials($this->getUserTokenFromUser($otherCoach))
            ->request('GET', '/api/resource_nodes/'.$nodeId.'?cid='.$ctx['course']->getId().'&sid='.$session->getId())
        ;
        $this->assertResponseStatusCodeSame(403);
    }

    /**
     * @return array{0: Session, 1: User}
     */
    private function createSessionWithCoach(Course $course, string $suffix): array
    {
        $sessionRepo = self::getContainer()->get(SessionRepository::class);

        $coach = $this->createUser('grp_priv_coach_'.$suffix, '', '', 'ROLE_TEACHER');
        $session = $this->createSession('Group privacy session '.$suffix);
        $session->addCourse($course);
        $sessionRepo->update($session);
        $sessionRepo->addUserInCourse(Session::COURSE_COACH, $coach, $course, $session);
        $sessionRepo->update($session);

        return [$session, $coach];
    }

    /**
     * @param array{course: Course, group: CGroup, ...} $ctx
     */
    private function groupQuery(array $ctx): string
    {
        return http_build_query([
            'cid' => $ctx['course']->getId(),
            'sid' => 0,
            'gid' => $ctx['group']->getIid(),
            'resourceNode.parent' => $ctx['course']->getResourceNode()->getId(),
        ]);
    }

    /**
     * A course with a group in its default state (every tool private), one learner in the group
     * and one outside it, and a document and an assignment of the group.
     *
     * @return array{course: Course, group: CGroup, teacher: User, member: User, outsider: User, document: CDocument, assignment: CStudentPublication}
     */
    private function bootstrapScenario(string $suffix): array
    {
        $em = $this->getEntityManager();

        $course = $this->createCourse('Group privacy '.$suffix);
        $course->setVisibility(Course::REGISTERED);
        $teacher = $this->createUser('grp_priv_teacher_'.$suffix);
        $member = $this->createUser('grp_priv_member_'.$suffix);
        $outsider = $this->createUser('grp_priv_outsider_'.$suffix);
        $course->addUserAsTeacher($teacher);
        $course->addUserAsStudent($member);
        $course->addUserAsStudent($outsider);
        $em->flush();

        $group = $this->createGroup('Private group '.$suffix, $course);
        $em->persist(
            (new CGroupRelUser())
                ->setStatus(1)
                ->setUser($member)
                ->setGroup($group)
                ->setRole('')
                ->setCId($course->getId())
        );

        $document = (new CDocument())
            ->setFiletype('file')
            ->setTitle('group-doc-'.$suffix)
            ->setTemplate(false)
            ->setReadonly(false)
            ->setParent($course)
            ->setCreator($teacher)
            ->addCourseLink($course, null, $group, ResourceLink::VISIBILITY_PUBLISHED)
        ;
        $em->persist($document);

        $assignment = (new CStudentPublication())
            ->setTitle('group-assignment-'.$suffix)
            ->setParent($course)
            ->setFiletype('folder')
            ->setWeight(100)
            ->setCreator($teacher)
            ->setUser($teacher)
            ->setActive(1)
            ->setAccepted(true)
            ->addCourseLink($course, null, $group, ResourceLink::VISIBILITY_PUBLISHED)
        ;
        $em->persist($assignment);
        $em->flush();
        $em->refresh($group);

        return [
            'course' => $course,
            'group' => $group,
            'teacher' => $teacher,
            'member' => $member,
            'outsider' => $outsider,
            'document' => $document,
            'assignment' => $assignment,
        ];
    }
}
