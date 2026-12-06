<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Controller;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\ResourceLink;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Repository\Node\CourseRepository;
use Chamilo\CoreBundle\Repository\SessionRepository;
use Chamilo\CourseBundle\Entity\CLp;
use Chamilo\CourseBundle\Entity\CLpItem;
use Chamilo\CourseBundle\Entity\CStudentPublication;
use Chamilo\CourseBundle\Repository\CLpItemRepository;
use Chamilo\CourseBundle\Repository\CLpRepository;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;

final class LearningPathAssignmentSessionTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    public function testOpeningBaseAssignmentCreatesOneCopyPerSessionWithoutChangingTheLearningPath(): void
    {
        $course = $this->createCourse('LP assignment session course');
        $course->setVisibility(Course::REGISTERED);
        $student = $this->createUser('lp_assignment_session_student', '', '', 'ROLE_STUDENT');
        $firstCoach = $this->createUser('lp_assignment_coach_a', '', '', 'ROLE_TEACHER');
        $secondCoach = $this->createUser('lp_assignment_coach_b', '', '', 'ROLE_TEACHER');
        $generalCoach = $this->createUser('lp_assignment_general_coach', '', '', 'ROLE_TEACHER');
        $course->addUserAsStudent($student);
        self::getContainer()->get(CourseRepository::class)->update($course);
        $first = $this->createSession('LP assignment first session');
        $second = $this->createSession('LP assignment second session');
        $sessionRepo = self::getContainer()->get(SessionRepository::class);
        foreach ([$first, $second] as $session) {
            $session->setAccessStartDate(null);
            $session->setAccessEndDate(null);
            $session->addCourse($course);
            $sessionRepo->update($session);
            $sessionRepo->addUserInCourse(Session::STUDENT, $student, $course, $session);
        }

        $first->addGeneralCoach($generalCoach);
        $sessionRepo->update($first);
        $sessionRepo->addUserInCourse(Session::COURSE_COACH, $firstCoach, $course, $first);
        $sessionRepo->addUserInCourse(Session::COURSE_COACH, $secondCoach, $course, $second);

        $teacher = $this->getAdmin();
        $assignment = (new CStudentPublication())
            ->setTitle('Original LP assignment')
            ->setQualification(20.0)
            ->setWeight(20.0)
            ->setAllowTextAssignment(0)
            ->setUser($teacher)
            ->setCreator($teacher)
            ->setParent($course)
            ->addCourseLink($course, null, null, ResourceLink::VISIBILITY_PUBLISHED)
        ;
        $em = $this->getEntityManager();
        $em->persist($assignment);
        $em->flush();
        $lp = (new CLp())
            ->setTitle('LP assignment')
            ->setLpType(CLp::LP_TYPE)
            ->setParent($course)
            ->setCreator($teacher)
            ->addCourseLink($course, null, null, ResourceLink::VISIBILITY_PUBLISHED)
        ;
        self::getContainer()->get(CLpRepository::class)->createLp($lp);
        $itemRepo = self::getContainer()->get(CLpItemRepository::class);
        $item = (new CLpItem())
            ->setLp($lp)
            ->setParent($itemRepo->getRootItem((int) $lp->getIid()))
            ->setTitle('Assignment step')
            ->setItemType('student_publication')
            ->setPath((string) $assignment->getIid())
            ->setRef((string) $assignment->getIid())
            ->setDisplayOrder(1)
            ->setPrerequisite('')
        ;
        $itemRepo->create($item);
        $sourceId = $assignment->getIid();
        $itemId = $item->getIid();
        $courseId = $course->getId();
        $firstId = $first->getId();
        $secondId = $second->getId();
        $url = '/api/learning_paths/'.$lp->getIid().'/runtime';
        $studentId = (int) $student->getId();
        $client = $this->createClientWithCredentials($this->getUserTokenFromUser($student));

        $copyIds = [];
        $submissionIds = [];
        foreach ([$firstId, $secondId] as $sid) {
            $query = '?cid='.$courseId.'&sid='.$sid.'&gid=0';
            $before = $client->request('GET', $url.$query.'&itemId='.$itemId);
            self::assertResponseIsSuccessful();
            self::assertSame('', $before->toArray()['contentUrl']);
            self::assertSame(\count($copyIds), $this->getEntityManager()->getRepository(CStudentPublication::class)->count(['publicationParent' => $sourceId, 'filetype' => 'folder']));

            $client->request('POST', $url.'/item'.$query, ['json' => ['itemId' => $itemId]]);
            self::assertResponseStatusCodeSame(204);
            $client->request('POST', $url.'/item'.$query, ['json' => ['itemId' => $itemId]]);
            self::assertResponseStatusCodeSame(204);
            $response = $client->request('GET', $url.$query.'&itemId='.$itemId);
            self::assertResponseIsSuccessful();

            $em = $this->getEntityManager();
            $em->clear();
            $copies = $em->getRepository(CStudentPublication::class)->findBy(['publicationParent' => $sourceId, 'filetype' => 'folder']);
            self::assertCount(\count($copyIds) + 1, $copies);
            $copy = null;
            foreach ($copies as $candidate) {
                if ($sid === $candidate->getFirstResourceLink()->getSession()?->getId()) {
                    $copy = $candidate;
                }
            }
            self::assertInstanceOf(CStudentPublication::class, $copy);
            $copyIds[] = $copy->getIid();
            self::assertStringContainsString('/resources/assignment/'.$copy->getResourceNode()->getId().'/submission/'.$copy->getIid().'?', $response->toArray()['contentUrl']);
            self::assertSame((string) $sourceId, $em->find(CLpItem::class, $itemId)->getPath());

            // Submit through the same endpoint as the assignment embedded in the LP player.
            $response = $client->request('POST', '/api/c_student_publications/upload'.$query, [
                'headers' => ['Content-Type' => 'multipart/form-data'],
                'extra' => ['parameters' => [
                    'title' => 'Session answer '.$sid,
                    'comment' => '<p>Learning path assignment answer</p>',
                    'filetype' => 'file',
                    'submissionFormat' => 'html',
                    'parentId' => (string) $copy->getIid(),
                    'parentResourceNodeId' => (string) $copy->getResourceNode()->getId(),
                ]],
            ]);
            self::assertResponseStatusCodeSame(201);
            $submissionId = (int) $response->toArray()['iid'];
            $submissionIds[] = $submissionId;
            $em = $this->getEntityManager();
            $em->clear();
            $submission = $em->find(CStudentPublication::class, $submissionId);
            self::assertInstanceOf(CStudentPublication::class, $submission);
            self::assertSame($copyIds[\count($copyIds) - 1], $submission->getPublicationParent()->getIid());
            self::assertSame($sid, $submission->getFirstResourceLink()->getSession()->getId());
            self::assertSame($studentId, $submission->getUser()->getId());
        }
        self::assertNotSame($copyIds[0], $copyIds[1]);
        self::assertNotSame($submissionIds[0], $submissionIds[1]);

        // Both teacher views must expose the submitted work to a real session course coach.
        foreach ([$firstCoach, $secondCoach] as $index => $coach) {
            $sid = [$firstId, $secondId][$index];
            $query = '?cid='.$courseId.'&sid='.$sid.'&gid=0';
            $client = $this->createClientWithCredentials($this->getUserTokenFromUser($coach));
            $list = '/assignments/'.$copyIds[$index].'/submissions/teacher';
            $response = $client->request('GET', $list.$query);
            self::assertResponseIsSuccessful();
            $data = $response->toArray();
            self::assertSame(1, $data['hydra:totalItems']);
            self::assertSame([$submissionIds[$index]], array_column($data['hydra:member'], 'iid'));

            $response = $client->request('GET', $list.'/groups'.$query);
            self::assertResponseIsSuccessful();
            $data = $response->toArray();
            self::assertSame(1, $data['hydra:totalItems']);
            self::assertSame($studentId, $data['hydra:member'][0]['userId']);
            self::assertSame(1, $data['hydra:member'][0]['submissionCount']);

            // A valid session context must not expose another session's assignment or grade.
            $other = 1 - $index;
            $client->request('GET', '/assignments/'.$copyIds[$other].'/submissions/teacher'.$query);
            self::assertResponseStatusCodeSame(404);
            $client->request('PATCH', '/api/c_student_publications/'.$submissionIds[$other].$query, [
                'headers' => ['Content-Type' => 'application/merge-patch+json'],
                'json' => ['qualification' => 1],
            ]);
            self::assertResponseStatusCodeSame(403);

            $score = 15 + $index;
            $client->request('PATCH', '/api/c_student_publications/'.$submissionIds[$index].$query, [
                'headers' => ['Content-Type' => 'application/merge-patch+json'],
                'json' => ['qualification' => $score],
            ]);
            self::assertResponseStatusCodeSame(200);
        }

        // A general coach of the first session can also see its submission.
        $client = $this->createClientWithCredentials($this->getUserTokenFromUser($generalCoach));
        $query = '?cid='.$courseId.'&sid='.$firstId.'&gid=0';
        $response = $client->request('GET', '/assignments/'.$copyIds[0].'/submissions/teacher'.$query);
        self::assertResponseIsSuccessful();
        self::assertSame([$submissionIds[0]], array_column($response->toArray()['hydra:member'], 'iid'));
        $client->request('GET', '/assignments/'.$copyIds[1].'/submissions/teacher'.$query);
        self::assertResponseStatusCodeSame(404);

        $em = $this->getEntityManager();
        $em->clear();
        self::assertSame(15.0, $em->find(CStudentPublication::class, $submissionIds[0])->getQualification());
        self::assertSame(16.0, $em->find(CStudentPublication::class, $submissionIds[1])->getQualification());
        self::assertSame(0, $em->getRepository(CStudentPublication::class)->count([
            'publicationParent' => $sourceId,
            'filetype' => 'file',
        ]));
        self::assertSame((string) $sourceId, $em->find(CLpItem::class, $itemId)->getPath());
    }
}
