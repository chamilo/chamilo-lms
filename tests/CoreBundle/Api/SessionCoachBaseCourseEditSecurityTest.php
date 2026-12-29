<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Api;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\ResourceLink;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Repository\Node\CourseRepository;
use Chamilo\CoreBundle\Repository\SessionRepository;
use Chamilo\CourseBundle\Entity\CDocument;
use Chamilo\CourseBundle\Repository\CDocumentRepository;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;

/**
 * A resource linked only to the base course (no session) is shared by every session of that
 * course. A session coach who is not a teacher of the base course may read it like any other
 * member of their session, but must not edit, replace or move content shared by the base course
 * and every other session: that belongs to a base-course teacher (api-coursebundle-04).
 */
final class SessionCoachBaseCourseEditSecurityTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    public function testSessionCoachCannotEditBaseCourseDocument(): void
    {
        $ctx = $this->bootstrapScenario('edit');

        $this->createClientWithCredentials($this->getUserTokenFromUser($ctx['coach']))->request(
            'PUT',
            '/api/documents/'.$ctx['baseDocument']->getIid().'?cid='.$ctx['course']->getId().'&sid='.$ctx['session']->getId(),
            ['json' => ['title' => 'renamed by coach']],
        );
        $this->assertResponseStatusCodeSame(403);

        $em = $this->getEntityManager();
        $em->clear();
        $document = $em->getRepository(CDocument::class)->find($ctx['baseDocument']->getIid());
        $this->assertNotSame('renamed by coach', $document->getTitle());
    }

    public function testSessionCoachCanStillViewBaseCourseDocument(): void
    {
        $ctx = $this->bootstrapScenario('view');

        $this->createClientWithCredentials($this->getUserTokenFromUser($ctx['coach']))->request(
            'GET',
            '/api/documents/'.$ctx['baseDocument']->getIid().'?cid='.$ctx['course']->getId().'&sid='.$ctx['session']->getId(),
        );
        $this->assertResponseStatusCodeSame(200);
    }

    public function testSessionCoachCanEditDocumentLinkedToTheirOwnSession(): void
    {
        $ctx = $this->bootstrapScenario('sessiondoc');

        $this->createClientWithCredentials($this->getUserTokenFromUser($ctx['coach']))->request(
            'PUT',
            '/api/documents/'.$ctx['sessionDocument']->getIid().'?cid='.$ctx['course']->getId().'&sid='.$ctx['session']->getId(),
            ['json' => ['title' => 'renamed by coach']],
        );
        $this->assertResponseStatusCodeSame(200);
    }

    public function testBaseCourseTeacherCanStillEditFromWithinTheSession(): void
    {
        $ctx = $this->bootstrapScenario('teacher');

        $this->createClientWithCredentials($this->getUserTokenFromUser($ctx['teacher']))->request(
            'PUT',
            '/api/documents/'.$ctx['baseDocument']->getIid().'?cid='.$ctx['course']->getId().'&sid='.$ctx['session']->getId(),
            ['json' => ['title' => 'renamed by teacher']],
        );
        $this->assertResponseStatusCodeSame(200);
    }

    /**
     * @return array{course: Course, session: Session, teacher: User, coach: User, baseDocument: CDocument, sessionDocument: CDocument}
     */
    private function bootstrapScenario(string $suffix): array
    {
        /** @var CourseRepository $courseRepo */
        $courseRepo = self::getContainer()->get(CourseRepository::class);

        /** @var SessionRepository $sessionRepo */
        $sessionRepo = self::getContainer()->get(SessionRepository::class);

        /** @var CDocumentRepository $documentRepo */
        $documentRepo = self::getContainer()->get(CDocumentRepository::class);

        $course = $this->createCourse('SCB course '.$suffix);
        $course->setVisibility(Course::REGISTERED);
        $teacher = $this->createUser('scb_teacher_'.$suffix, '', '', 'ROLE_TEACHER');
        $coach = $this->createUser('scb_coach_'.$suffix, '', '', 'ROLE_TEACHER');
        $course->addUserAsTeacher($teacher);
        $courseRepo->update($course);

        $session = $this->createSession('SCB session '.$suffix)->addCourse($course);
        $sessionRepo->update($session);
        $sessionRepo->addUserInCourse(Session::COURSE_COACH, $coach, $course, $session);
        // The teacher also manages this session, as the general coach, so SessionVoter lets
        // them in with &sid= like any real base-course teacher who follows their own session.
        $session->addGeneralCoach($teacher);
        $sessionRepo->update($session);

        $baseDocument = (new CDocument())
            ->setFiletype('file')
            ->setTitle('scb-base-'.$suffix)
            ->setTemplate(false)
            ->setReadonly(false)
            ->setParent($course)
            ->setCreator($teacher)
            ->addCourseLink($course, null, null, ResourceLink::VISIBILITY_PUBLISHED)
        ;
        $documentRepo->create($baseDocument);

        $sessionDocument = (new CDocument())
            ->setFiletype('file')
            ->setTitle('scb-session-'.$suffix)
            ->setTemplate(false)
            ->setReadonly(false)
            ->setParent($course)
            ->setCreator($teacher)
            ->addCourseLink($course, $session, null, ResourceLink::VISIBILITY_PUBLISHED)
        ;
        $documentRepo->create($sessionDocument);

        return [
            'course' => $course,
            'session' => $session,
            'teacher' => $teacher,
            'coach' => $coach,
            'baseDocument' => $baseDocument,
            'sessionDocument' => $sessionDocument,
        ];
    }
}
