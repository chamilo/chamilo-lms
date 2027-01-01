<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Controller;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\Message;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Repository\Node\CourseRepository;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\CourseBundle\Entity\CCourseSetting;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * Saving document feedback to the inbox writes the course title into a message, so it must be
 * limited to the courses the teacher can edit, like the analysis endpoint it comes from. Being a
 * teacher somewhere must not open the title of a course the teacher does not belong to.
 */
final class AiDocumentFeedbackInboxAccessTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    private const URI = '/ai/document_feedback/save_to_inbox';

    public function setUp(): void
    {
        parent::setUp();

        $settingsManager = self::getContainer()->get(SettingsManager::class);
        $settingsManager->updateSetting('ai_helpers.enable_ai_helpers', 'true');
        $settingsManager->updateSetting('ai_helpers.content_analyser', 'true');
    }

    public function testTeacherOfAnotherCourseCannotSaveFeedbackFromIt(): void
    {
        // A closed course is left out of the course list a teacher can read, so its title is private.
        $victimCourse = $this->createCourse('AI inbox closed victim course');
        $victimCourse->setVisibility(Course::CLOSED);
        $this->createTeacherOf($victimCourse, 'ai_inbox_victim_teacher');

        $attackerCourse = $this->createCourse('AI inbox attacker course');
        $attacker = $this->createTeacherOf($attackerCourse, 'ai_inbox_attacker');

        $response = $this->saveToInbox($attacker, $victimCourse);

        $this->assertResponseStatusCodeSame(403);
        $this->assertSame(0, $this->countMessagesWithCourseTitle($attacker, $victimCourse));
        $this->assertStringNotContainsString('message_id', $response->getContent(false));
    }

    public function testTeacherOfTheCourseSavesFeedbackToTheirInbox(): void
    {
        $course = $this->createCourse('AI inbox own course');
        $teacher = $this->createTeacherOf($course, 'ai_inbox_own_teacher');

        $this->saveToInbox($teacher, $course);

        $this->assertResponseIsSuccessful();
        $this->assertSame(1, $this->countMessagesWithCourseTitle($teacher, $course));
    }

    private function saveToInbox(User $user, Course $course): ResponseInterface
    {
        // On 2.0 only the /api firewall reads a bearer token, so this route needs a session.
        $client = self::createClient();
        $client->getKernelBrowser()->loginUser($user);

        return $client->request(
            'POST',
            self::URI,
            [
                'headers' => ['Accept' => 'application/json', 'Sec-Fetch-Site' => 'same-origin'],
                'json' => [
                    'cid' => $course->getId(),
                    'document_title' => 'AI inbox document',
                    'answer' => 'AI inbox feedback',
                ],
            ]
        );
    }

    private function countMessagesWithCourseTitle(User $sender, Course $course): int
    {
        return (int) $this->getEntityManager()->createQueryBuilder()
            ->select('COUNT(m.id)')
            ->from(Message::class, 'm')
            ->where('m.sender = :sender')
            ->andWhere('m.title LIKE :title')
            ->setParameter('sender', (int) $sender->getId())
            ->setParameter('title', '%'.$course->getTitle().'%')
            ->getQuery()
            ->getSingleScalarResult()
        ;
    }

    private function createTeacherOf(Course $course, string $username): User
    {
        $teacher = $this->createUser($username, '', '', 'ROLE_TEACHER');
        $course->addUserAsTeacher($teacher);
        self::getContainer()->get(CourseRepository::class)->update($course);

        $em = $this->getEntityManager();
        $em->persist(
            (new CCourseSetting())
                ->setCId((int) $course->getId())
                ->setVariable('content_analyser')
                ->setValue('true')
                ->setTitle('content_analyser')
                ->setCategory('ai_helpers')
        );
        $em->flush();

        return $teacher;
    }
}
