<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CourseBundle\Api;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Repository\Node\CourseRepository;
use Chamilo\CourseBundle\Entity\CStudentPublication;
use Chamilo\CourseBundle\Entity\CStudentPublicationAssignment;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;
use DateTime;

/**
 * The end date of an assignment is a hard limit: the clients hide the upload form after it,
 * so the upload endpoint must refuse a late submission itself.
 */
final class CStudentPublicationUploadDeadlineTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    public function testLearnerCannotSubmitAfterTheEndDate(): void
    {
        [$course, $learner, $assignment] = $this->bootstrapScenario('ended', new DateTime('-1 day'));

        $this->upload($course, $learner, $assignment);

        $this->assertResponseStatusCodeSame(422);
        $this->assertSame(0, $this->countSubmissions($assignment));
    }

    public function testLearnerCanSubmitBeforeTheEndDate(): void
    {
        [$course, $learner, $assignment] = $this->bootstrapScenario('open', new DateTime('+1 day'));

        $this->upload($course, $learner, $assignment);

        $this->assertResponseStatusCodeSame(201);
        $this->assertSame(1, $this->countSubmissions($assignment));
    }

    public function testTheBodyCannotLinkTheSubmissionToAnotherCourse(): void
    {
        [$course, $learner, $assignment] = $this->bootstrapScenario('foreign', new DateTime('+1 day'));
        $otherCourse = $this->createCourse('Upload Deadline Other Course');

        $this->upload($course, $learner, $assignment, [['cid' => $otherCourse->getId(), 'visibility' => 2]]);

        $this->assertResponseStatusCodeSame(201);
        $submission = $this->getEntityManager()
            ->getRepository(CStudentPublication::class)
            ->findOneBy(['publicationParent' => $assignment->getIid()])
        ;
        foreach ($submission->getResourceNode()->getResourceLinks() as $link) {
            $this->assertSame($course->getId(), $link->getCourse()?->getId());
        }
    }

    /**
     * @return array{Course, User, CStudentPublication}
     */
    private function bootstrapScenario(string $suffix, DateTime $endsOn): array
    {
        $_SERVER['REMOTE_ADDR'] = 'localhost';

        /** @var CourseRepository $courseRepo */
        $courseRepo = self::getContainer()->get(CourseRepository::class);

        $course = $this->createCourse('Upload Deadline Course '.$suffix);
        $course->setVisibility(Course::REGISTERED);
        $teacher = $this->createUser('upload_deadline_teacher_'.$suffix, '', '', 'ROLE_TEACHER');
        $learner = $this->createUser('upload_deadline_learner_'.$suffix, '', '', 'ROLE_STUDENT');
        $course->addUserAsTeacher($teacher);
        $course->addUserAsStudent($learner);
        $courseRepo->update($course);

        $assignment = (new CStudentPublication())
            ->setTitle('Upload Deadline Assignment '.$suffix)
            ->setParent($course)
            ->setFiletype('folder')
            ->setWeight(100)
            ->setUser($teacher)
            ->setCreator($teacher)
            ->setActive(1)
            ->addCourseLink($course)
        ;
        $assignment->setAssignment(
            (new CStudentPublicationAssignment())
                ->setEndsOn($endsOn)
                ->setPublication($assignment)
        );

        $em = $this->getEntityManager();
        $em->persist($assignment);
        $em->flush();

        return [$course, $learner, $assignment];
    }

    private function upload(
        Course $course,
        User $learner,
        CStudentPublication $assignment,
        array $resourceLinkList = [['visibility' => 2]]
    ): void
    {
        $this->createClientWithCredentials($this->getUserTokenFromUser($learner))->request(
            'POST',
            '/api/c_student_publications/upload?cid='.$course->getId(),
            [
                'headers' => ['Content-Type' => 'multipart/form-data'],
                'extra' => [
                    'parameters' => [
                        'title' => 'late.png',
                        'filetype' => 'file',
                        'parentResourceNodeId' => (string) $assignment->getResourceNode()->getId(),
                        'parentId' => (string) $assignment->getIid(),
                        'resourceLinkList' => json_encode($resourceLinkList),
                    ],
                    'files' => ['uploadFile' => $this->getUploadedFile()],
                ],
            ]
        );
    }

    private function countSubmissions(CStudentPublication $assignment): int
    {
        return $this->getEntityManager()
            ->getRepository(CStudentPublication::class)
            ->count(['publicationParent' => $assignment->getIid()])
        ;
    }
}
