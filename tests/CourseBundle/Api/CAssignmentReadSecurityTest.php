<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CourseBundle\Api;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Repository\Node\CourseRepository;
use Chamilo\CourseBundle\Entity\CAssignment;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;

/**
 * A submission belongs to its author and to the people who correct it. Another learner of the
 * same course may only read it when the course shows new submissions to everybody (show_score
 * 0) and the submission was accepted and published, as in 1.11.x getFile().
 */
final class CAssignmentReadSecurityTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    public function testPeerCannotReadSubmissionWhenOnlyTeachersSeeThem(): void
    {
        $ctx = $this->bootstrapScenario('hidden', 1);

        $this->requestSubmission($ctx['peer'], $ctx['course'], $ctx['submission']);
        $this->assertResponseStatusCodeSame(403);
    }

    public function testPeerDoesNotGetSubmissionInCollection(): void
    {
        $ctx = $this->bootstrapScenario('list', 1);

        $response = $this->createClientWithCredentials($this->getUserTokenFromUser($ctx['peer']))->request(
            'GET',
            '/api/c_assignments?cid='.$ctx['course']->getId(),
            ['headers' => ['Accept' => 'application/json']]
        );

        $this->assertResponseIsSuccessful();
        $iids = array_column($response->toArray(), 'iid');
        $this->assertNotContains($ctx['submission']->getIid(), $iids);
        $this->assertContains($ctx['assignment']->getIid(), $iids);
    }

    /**
     * External applications may still use the paths the API had before 3.1.
     */
    public function testThePreviousApiPathsFollowTheSameRules(): void
    {
        $ctx = $this->bootstrapScenario('legacy_api', 1);
        $path = '/api/c_student_publications/'.$ctx['submission']->getIid().'?cid='.$ctx['course']->getId();

        $this->createClientWithCredentials($this->getUserTokenFromUser($ctx['student']))->request('GET', $path);
        $this->assertResponseIsSuccessful();
        $this->assertJsonContains(['@id' => '/api/c_assignments/'.$ctx['submission']->getIid()]);

        $this->createClientWithCredentials($this->getUserTokenFromUser($ctx['peer']))->request('GET', $path);
        $this->assertResponseStatusCodeSame(403);
    }

    /**
     * An IRI with the previous name is accepted in the body of a request too.
     */
    public function testThePreviousIriIsAcceptedInARequest(): void
    {
        $ctx = $this->bootstrapScenario('legacy_iri', 1);

        $this->createClientWithCredentials($this->getUserTokenFromUser($ctx['teacher']))->request(
            'POST',
            '/api/c_student_publication_rel_users?cid='.$ctx['course']->getId(),
            [
                'headers' => ['Content-Type' => 'application/ld+json'],
                'json' => [
                    'publication' => '/api/c_student_publications/'.$ctx['assignment']->getIid(),
                    'user' => $ctx['student']->getIri(),
                ],
            ]
        );
        $this->assertResponseStatusCodeSame(201);
    }

    /**
     * Contents and e-mails keep links with the previous name of the tool.
     */
    public function testThePreviousFileLinksFollowTheSameRules(): void
    {
        $ctx = $this->bootstrapScenario('legacy_link', 1);
        // This route takes the integer id: MySQL casts a uuid to its leading digits, so it may match another node
        $nodeId = $ctx['submission']->getResourceNode()->getId();

        $teacherStatus = $peerStatus = [];
        foreach (['/r/assignment/assignments/', '/r/student_publication/student_publications/'] as $prefix) {
            $path = $prefix.$nodeId.'/link?cid='.$ctx['course']->getId();

            $client = $this->createClientWithCredentials($this->getUserTokenFromUser($ctx['teacher']));
            $client->request('GET', $path);
            $teacherStatus[] = $client->getResponse()->getStatusCode();

            $client = $this->createClientWithCredentials($this->getUserTokenFromUser($ctx['peer']));
            $client->request('GET', $path);
            $peerStatus[] = $client->getResponse()->getStatusCode();
        }

        // Allowed, but a submission has no link to follow: not found, not denied
        $this->assertSame([404, 404], $teacherStatus);
        $this->assertSame([403, 403], $peerStatus);
    }

    public function testOwnerAndTeacherCanReadSubmission(): void
    {
        $ctx = $this->bootstrapScenario('allowed', 1);

        $this->requestSubmission($ctx['student'], $ctx['course'], $ctx['submission']);
        $this->assertResponseStatusCodeSame(200);

        $this->requestSubmission($ctx['teacher'], $ctx['course'], $ctx['submission']);
        $this->assertResponseStatusCodeSame(200);
    }

    public function testPeerCanReadAcceptedSubmissionWhenVisibleForAll(): void
    {
        $ctx = $this->bootstrapScenario('open', 0);

        $this->requestSubmission($ctx['peer'], $ctx['course'], $ctx['submission']);
        $this->assertResponseStatusCodeSame(200);
    }

    public function testPeerCannotReadUnacceptedSubmissionWhenVisibleForAll(): void
    {
        $ctx = $this->bootstrapScenario('unaccepted', 0, false);

        $this->requestSubmission($ctx['peer'], $ctx['course'], $ctx['submission']);
        $this->assertResponseStatusCodeSame(403);
    }

    private function requestSubmission(User $user, Course $course, CAssignment $submission): void
    {
        $this->createClientWithCredentials($this->getUserTokenFromUser($user))->request(
            'GET',
            '/api/c_assignments/'.$submission->getIid().'?cid='.$course->getId(),
            ['headers' => ['Accept' => 'application/json']]
        );
    }

    /**
     * @return array{course: Course, teacher: User, student: User, peer: User, assignment: CAssignment, submission: CAssignment}
     */
    private function bootstrapScenario(string $suffix, int $showScore, bool $accepted = true): array
    {
        /** @var CourseRepository $courseRepo */
        $courseRepo = self::getContainer()->get(CourseRepository::class);

        $course = $this->createCourse('Publication Read Course '.$suffix);
        $course->setVisibility(Course::REGISTERED);
        $course->setShowScore($showScore);

        $teacher = $this->createUser('pub_read_teacher_'.$suffix);
        $student = $this->createUser('pub_read_student_'.$suffix);
        $peer = $this->createUser('pub_read_peer_'.$suffix);

        $course->addUserAsTeacher($teacher);
        $course->addUserAsStudent($student);
        $course->addUserAsStudent($peer);
        $courseRepo->update($course);

        $assignment = (new CAssignment())
            ->setTitle('Assignment '.$suffix)
            ->setParent($course)
            ->setFiletype('folder')
            ->setWeight(100)
            ->setCreator($teacher)
            ->setUser($teacher)
            ->setActive(1)
            ->setAccepted(true)
            ->addCourseLink($course)
        ;

        $submission = (new CAssignment())
            ->setTitle('Submission '.$suffix)
            ->setParent($assignment)
            ->setPublicationParent($assignment)
            ->setFiletype('file')
            ->setWeight(0)
            ->setCreator($student)
            ->setUser($student)
            ->setActive(1)
            ->setAccepted($accepted)
            ->addCourseLink($course)
        ;

        $em = $this->getEntityManager();
        $em->persist($assignment);
        $em->persist($submission);
        $em->flush();

        return [
            'course' => $course,
            'teacher' => $teacher,
            'student' => $student,
            'peer' => $peer,
            'assignment' => $assignment,
            'submission' => $submission,
        ];
    }
}
