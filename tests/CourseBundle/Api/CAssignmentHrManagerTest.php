<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CourseBundle\Api;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Security\ResourceAccessResolver;
use Chamilo\CourseBundle\Entity\CAssignment;
use Chamilo\CourseBundle\Entity\CDocument;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;
use DateTime;

/**
 * An HR manager who follows a session reads its assignments, those of the base course that the session shows
 * included, but not the submissions of its learners.
 */
final class CAssignmentHrManagerTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    public function testHrManagerReadsTheAssignmentsOfTheFollowedSessionOnly(): void
    {
        $em = $this->getEntityManager();
        $hrManager = $this->createUser('hr_work_follower', '', '', 'ROLE_HR');
        $otherHrManager = $this->createUser('hr_work_other', '', '', 'ROLE_HR');
        $coach = $this->createUser('hr_work_coach', '', '', 'ROLE_TEACHER');
        $learner = $this->createUser('hr_work_learner');

        $course = $this->createCourse('HR work course');
        $course->setVisibility(Course::REGISTERED);
        $session = $this->createSession('HR work session');
        $session->addCourse($course);
        $session->addGeneralCoach($coach);
        $session->addUserInSession(Session::DRH, $hrManager);
        $em->persist($session);
        $em->flush();

        $assignment = $this->createWork('HR session work', 'folder', $course, $session, $coach);
        $submission = $this->createWork('HR session submission', 'file', $course, $session, $learner, $assignment);

        $context = '?cid='.$course->getId().'&sid='.$session->getId();
        $item = '/api/c_assignments/'.$assignment->getIid().$context;

        $client = $this->createClientWithCredentials($this->getUserTokenFromUser($hrManager));
        $list = $client->request('GET', '/assignments/student'.$context)->toArray();
        $this->assertSame([$assignment->getIid()], array_column($list['hydra:member'], 'iid'));
        $client->request('GET', $item);
        $this->assertResponseIsSuccessful();
        $client->request('GET', '/assignments/submissions/'.$submission->getIid().'/download'.$context);
        $this->assertResponseStatusCodeSame(403);
        $client->request('GET', '/assignments/student?cid='.$course->getId());
        $this->assertResponseStatusCodeSame(403);

        $client = $this->createClientWithCredentials($this->getUserTokenFromUser($otherHrManager));
        $client->request('GET', '/assignments/student'.$context);
        $this->assertResponseStatusCodeSame(403);
        $client->request('GET', $item);
        $this->assertResponseStatusCodeSame(403);
    }

    public function testHrManagerOfASessionReadsTheContentOfItsBaseCourses(): void
    {
        $em = $this->getEntityManager();
        $hrManager = $this->createUser('hr_base_follower', '', '', 'ROLE_HR');
        $otherHrManager = $this->createUser('hr_base_other', '', '', 'ROLE_HR');
        $course = $this->createCourse('HR base course');
        $session = $this->createSession('HR base session')->addCourse($course)->addUserInSession(Session::DRH, $hrManager);
        $document = (new CDocument())
            ->setFiletype('file')
            ->setTitle('HR base document')
            ->setParent($course)
            ->setCreator($this->getUser('admin'))
            ->addCourseLink($course)
        ;
        $em->persist($session);
        $em->persist($document);
        $em->flush();
        $em->refresh($hrManager);
        $em->refresh($otherHrManager);

        $resolver = self::getContainer()->get(ResourceAccessResolver::class);

        $this->assertTrue($resolver->belongsToResourceCourse($document->getResourceNode(), $hrManager));
        $this->assertFalse($resolver->belongsToResourceCourse($document->getResourceNode(), $otherHrManager));
    }

    private function createWork(string $title, string $filetype, Course $course, Session $session, User $creator, ?CAssignment $parent = null): CAssignment
    {
        $work = (new CAssignment())
            ->setTitle($title)
            ->setParent($parent ?? $course)
            ->setFiletype($filetype)
            ->setWeight(100)
            ->setCreator($creator)
            ->setUser($creator)
            ->setActive(1)
            ->setAccepted(false)
            ->setSentDate(new DateTime())
            ->addCourseLink($course, $session)
        ;
        if (null !== $parent) {
            $work->setPublicationParent($parent);
        }
        $em = $this->getEntityManager();
        $em->persist($work);
        $em->flush();

        return $work;
    }
}
