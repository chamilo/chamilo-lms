<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Controller;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\GradebookCategory;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\Tests\ChamiloTestTrait;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The access to the course is checked with the session of the request (sid), but the categories are searched with
 * the sessionId parameter: each category must be checked too.
 */
final class GradebookControllerTest extends WebTestCase
{
    use ChamiloTestTrait;

    public function testACoachListsTheCategoriesOfTheirSessionOnly(): void
    {
        $client = self::createClient();
        $em = $this->getEntityManager();
        $coach = $this->createUser('gbc_coach');
        $teacher = $this->createUser('gbc_teacher');

        $course = $this->createCourse('GBC course');
        $course->setVisibility(Course::CLOSED)->addUserAsTeacher($teacher);

        $coached = $this->createSession('GBC coached');
        $coached->addCourse($course)->addUserInCourse(Session::COURSE_COACH, $coach, $course);
        $other = $this->createSession('GBC other');
        $other->addCourse($course);
        $empty = $this->createSession('GBC empty');
        $empty->addCourse($course);

        foreach (['base' => null, 'coached' => $coached, 'other' => $other] as $title => $session) {
            $em->persist(
                (new GradebookCategory())
                    ->setTitle($title)
                    ->setCourse($course)
                    ->setSession($session)
                    ->setWeight(100)
                    ->setVisible(true)
                    ->setLocked(0)
            );
        }
        $em->flush();

        $titles = static function (?Session $session, ?Session $context = null) use ($client, $course): array {
            $client->request('GET', '/gradebook/categories', [
                'courseId' => $course->getId(),
                'cid' => $course->getId(),
                'sid' => $context?->getId(),
                'sessionId' => $session?->getId(),
            ]);
            self::assertResponseIsSuccessful();

            return array_column(json_decode((string) $client->getResponse()->getContent(), true), 'title');
        };

        $client->loginUser($coach);
        $this->assertSame(['coached'], $titles($coached, $coached));
        $this->assertSame([], $titles($other, $coached));
        $this->assertSame([], $titles(null, $coached));
        $this->assertSame([], $titles($empty, $coached));
        $this->assertSame(
            0,
            $this->getEntityManager()->getRepository(GradebookCategory::class)->count(['session' => $empty->getId()]),
            'A GET creates nothing.'
        );

        $client->loginUser($teacher);
        $this->assertSame(['other'], $titles($other));
        $this->assertSame(['base'], $titles(null));
    }
}
