<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CourseBundle\Api;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\ResourceLink;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CourseBundle\Entity\CDocument;
use Chamilo\CourseBundle\Entity\CGroup;
use Chamilo\CourseBundle\Entity\CGroupRelUser;
use Chamilo\CourseBundle\Entity\CStudentPublication;
use Chamilo\CourseBundle\Repository\CDocumentRepository;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;

/**
 * A group tool in the private state is for the members of the group and for the people who teach
 * the course, tutors of the group or not. The other learners of the course do not reach it.
 */
final class CourseGroupToolPrivacyTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    /**
     * The documents list links to the files without the course, so both addresses must work.
     */
    public function testTheTeacherOfTheCourseReadsAFileOfAMember(): void
    {
        $ctx = $this->bootstrapScenario('teacher');
        $file = $this->createGroupFile($ctx, null);

        foreach ([$this->groupQuery($ctx), ''] as $query) {
            $this->assertFileStatus(200, $ctx['teacher'], $file, $query);
            $this->assertFileStatus(200, $ctx['member'], $file, $query);
            $this->assertFileStatus(403, $ctx['outsider'], $file, $query);
        }
    }

    /**
     * On a course open to the platform, a coach only gets the learner role of the course.
     */
    public function testTheCoachesOfTheSessionReadAFileOfAMemberInAnOpenCourse(): void
    {
        $ctx = $this->bootstrapScenario('coach');
        $ctx['course']->setVisibility(Course::OPEN_PLATFORM);
        $generalCoach = $this->createUser('grp_priv_general_coach');
        $courseCoach = $this->createUser('grp_priv_course_coach');
        $otherCoach = $this->createUser('grp_priv_other_coach');

        $session = $this->createSessionWithCourse('Session of the group', $ctx['course']);
        $session->addGeneralCoach($generalCoach);
        $session->addUserInCourse(Session::COURSE_COACH, $courseCoach, $ctx['course']);
        $otherSession = $this->createSessionWithCourse('Another session', $ctx['course']);
        $otherSession->addGeneralCoach($otherCoach);
        $this->getEntityManager()->flush();

        $file = $this->createGroupFile($ctx, $session);

        foreach ([$this->groupQuery($ctx, $session), ''] as $query) {
            $this->assertFileStatus(200, $generalCoach, $file, $query);
            $this->assertFileStatus(200, $courseCoach, $file, $query);
            $this->assertFileStatus(403, $ctx['outsider'], $file, $query);
        }
        $this->assertFileStatus(403, $otherCoach, $file, '');
    }

    /**
     * The link that opens the assignment must be the one the user takes part in: here the learner
     * belongs to the course of the group, and the open link belongs to a course they are not in.
     */
    public function testAnotherLinkDoesNotOpenThePrivateAssignmentOfAGroup(): void
    {
        $ctx = $this->bootstrapScenario('links');
        $otherCourse = $this->createCourse('Group privacy other course');
        $otherCourse->setVisibility(Course::REGISTERED);
        $otherLearner = $this->createUser('grp_priv_other_learner');
        $otherCourse->addUserAsStudent($otherLearner);

        $assignment = (new CStudentPublication())
            ->setTitle('group-assignment')
            ->setParent($ctx['course'])
            ->setFiletype('folder')
            ->setWeight(100)
            ->setCreator($ctx['teacher'])
            ->setUser($ctx['teacher'])
            ->setActive(1)
            ->setAccepted(true)
            ->addCourseLink($ctx['course'], null, $ctx['group'], ResourceLink::VISIBILITY_PUBLISHED)
            ->addCourseLink($otherCourse, null, null, ResourceLink::VISIBILITY_PUBLISHED)
        ;
        $em = $this->getEntityManager();
        $em->persist($assignment);
        $em->flush();

        $url = '/api/resource_nodes/'.$assignment->getResourceNode()->getId();
        $query = '?cid='.$ctx['course']->getId();
        $this->assertStatus(403, $ctx['outsider'], $url.$query);
        $this->assertStatus(200, $ctx['member'], $url.$query);
        $this->assertStatus(200, $ctx['teacher'], $url.$query);
        $this->assertStatus(200, $otherLearner, $url.'?cid='.$otherCourse->getId());
    }

    /**
     * The files are served outside the API, with the login of the browser session.
     */
    private function assertFileStatus(int $status, User $user, CDocument $file, string $query): void
    {
        $url = '/r/document/files/'.$file->getResourceNode()->getUuid().'/view?'.$query;
        $client = self::createClient();
        $client->loginUser($user);
        $client->request('GET', $url);
        $this->assertResponseStatusCodeSame($status, $user->getUsername().' '.$url);
    }

    private function assertStatus(int $status, User $user, string $url): void
    {
        $this->createClientWithCredentials($this->getUserTokenFromUser($user))->request('GET', $url);
        $this->assertResponseStatusCodeSame($status, $user->getUsername().' '.$url);
    }

    /**
     * @param array{course: Course, group: CGroup} $ctx
     */
    private function groupQuery(array $ctx, ?Session $session = null): string
    {
        return http_build_query([
            'cid' => $ctx['course']->getId(),
            'sid' => (int) $session?->getId(),
            'gid' => $ctx['group']->getIid(),
        ]);
    }

    private function createSessionWithCourse(string $title, Course $course): Session
    {
        $session = $this->createSession($title);
        $session->addCourse($course);
        $this->getEntityManager()->flush();

        return $session;
    }

    /**
     * @param array{course: Course, group: CGroup, member: User} $ctx
     */
    private function createGroupFile(array $ctx, ?Session $session): CDocument
    {
        $em = $this->getEntityManager();
        $document = (new CDocument())
            ->setFiletype('file')
            ->setTitle('group-file')
            ->setTemplate(false)
            ->setReadonly(false)
            ->setParent($ctx['course'])
            ->setCreator($ctx['member'])
            ->addCourseLink($ctx['course'], $session, $ctx['group'], ResourceLink::VISIBILITY_PUBLISHED)
        ;
        $em->persist($document);
        $em->flush();

        self::getContainer()->get(CDocumentRepository::class)->addFile($document, $this->getUploadedFile());
        $em->flush();

        return $document;
    }

    /**
     * A course with a group in its default state (every tool private), one learner in the group
     * and one outside it, and a teacher who is not a tutor of the group.
     *
     * @return array{course: Course, group: CGroup, teacher: User, member: User, outsider: User}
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
        $em->flush();
        $em->refresh($group);

        return [
            'course' => $course,
            'group' => $group,
            'teacher' => $teacher,
            'member' => $member,
            'outsider' => $outsider,
        ];
    }
}
