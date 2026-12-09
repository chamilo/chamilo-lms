<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CourseBundle\Api;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Repository\Node\CourseRepository;
use Chamilo\CourseBundle\Entity\CCalendarEvent;
use Chamilo\CourseBundle\Entity\CStudentPublication;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;

/**
 * The calendar event of an assignment links to the assignment page of the Vue tool, where learners
 * submit, not to the legacy pages that the tool replaced.
 */
final class CStudentPublicationCalendarLinkTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    public function testCalendarEventLinksToTheVueAssignmentPage(): void
    {
        $_SERVER['REMOTE_ADDR'] = 'localhost';

        /** @var CourseRepository $courseRepo */
        $courseRepo = self::getContainer()->get(CourseRepository::class);
        $course = $this->createCourse('Calendar Link Course');
        $course->setVisibility(Course::REGISTERED);
        $teacher = $this->createUser('calendar_link_teacher', '', '', 'ROLE_TEACHER');
        $course->addUserAsTeacher($teacher);
        $courseRepo->update($course);

        $response = $this->createClientWithCredentials($this->getUserTokenFromUser($teacher))->request(
            'POST',
            '/api/c_student_publications?cid='.$course->getId(),
            [
                'json' => [
                    'title' => 'Calendar Link Assignment',
                    'description' => '',
                    'parentResourceNode' => (int) $course->getResourceNode()->getId(),
                    'resourceLinkList' => [['visibility' => 2]],
                    'allowTextAssignment' => 0,
                    'addToCalendar' => true,
                    'expiresOn' => gmdate('Y-m-d\TH:i:s\Z', time() + 86400),
                ],
            ]
        );
        $this->assertResponseStatusCodeSame(201);

        $em = $this->getEntityManager();
        $em->clear();
        $assignment = $em->getRepository(CStudentPublication::class)->find($response->toArray()['iid']);
        $this->assertInstanceOf(CStudentPublication::class, $assignment);
        $event = $em->getRepository(CCalendarEvent::class)->find($assignment->getAssignment()->getEventCalendarId());
        $this->assertInstanceOf(CCalendarEvent::class, $event);

        $expected = '/resources/assignment/'.$assignment->getResourceNode()->getId()
            .'/submission/'.$assignment->getIid().'?cid='.$course->getId();
        $this->assertStringContainsString($expected, (string) $event->getContent());
        $this->assertStringNotContainsString('/main/work/', (string) $event->getContent());
    }
}
