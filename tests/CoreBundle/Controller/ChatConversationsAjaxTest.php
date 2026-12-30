<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Controller;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Repository\Node\CourseRepository;
use Chamilo\Tests\ChamiloTestTrait;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Response;

/**
 * GET /resources/chat/conversations/ multiplexes several actions behind the "action" parameter.
 * CsrfProtectionListener only checks state-changing HTTP methods, so a state-changing action
 * (write, reset, chat_logout) accepted over GET has no CSRF protection at all, and resetting the
 * general course chat log (friend = 0) had no teacher check, so any student could wipe every
 * member's conversation.
 */
final class ChatConversationsAjaxTest extends WebTestCase
{
    use ChamiloTestTrait;

    public function testWriteIsRejectedOverGet(): void
    {
        [$client, $course, , $student] = $this->setUpCourse();
        $client->loginUser($student);

        $this->getChat($client, $course, ['action' => 'write', 'message' => 'V3-get-csrf', 'friend' => 0]);

        $this->assertResponseStatusCodeSame(Response::HTTP_METHOD_NOT_ALLOWED);
    }

    public function testResetIsRejectedOverGet(): void
    {
        [$client, $course, $teacher] = $this->setUpCourse();
        $client->loginUser($teacher);

        $this->getChat($client, $course, ['action' => 'reset', 'friend' => 0]);

        $this->assertResponseStatusCodeSame(Response::HTTP_METHOD_NOT_ALLOWED);
    }

    public function testChatLogoutIsRejectedOverGet(): void
    {
        [$client, $course, $teacher] = $this->setUpCourse();
        $client->loginUser($teacher);

        $this->getChat($client, $course, ['action' => 'chat_logout']);

        $this->assertResponseStatusCodeSame(Response::HTTP_METHOD_NOT_ALLOWED);
    }

    public function testStudentCanWriteToTheGeneralCourseChatOverPost(): void
    {
        [$client, $course, , $student] = $this->setUpCourse();
        $client->loginUser($student);

        $this->postChat($client, $course, ['action' => 'write', 'message' => 'hello everyone', 'friend' => 0]);

        $this->assertResponseIsSuccessful();
        $data = json_decode((string) $client->getResponse()->getContent(), true);
        $this->assertTrue($data['status']);
    }

    public function testStudentCannotResetTheGeneralCourseChatLog(): void
    {
        [$client, $course, $teacher, $student] = $this->setUpCourse();

        $client->loginUser($teacher);
        $this->postChat($client, $course, ['action' => 'write', 'message' => 'teacher announcement', 'friend' => 0]);
        $this->assertResponseIsSuccessful();

        $client->loginUser($student);
        $this->postChat($client, $course, ['action' => 'reset', 'friend' => 0]);
        $this->assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        // The message a student was not allowed to erase is still there.
        $this->getChat($client, $course, ['action' => 'track', 'friend' => 0, 'users_online' => 0]);
        $this->assertResponseIsSuccessful();
        $data = json_decode((string) $client->getResponse()->getContent(), true);
        $this->assertStringContainsString('teacher announcement', (string) $data['data']['history']);
    }

    public function testTeacherCanResetTheGeneralCourseChatLog(): void
    {
        [$client, $course, $teacher] = $this->setUpCourse();

        $client->loginUser($teacher);
        $this->postChat($client, $course, ['action' => 'write', 'message' => 'to be erased', 'friend' => 0]);
        $this->assertResponseIsSuccessful();

        $this->postChat($client, $course, ['action' => 'reset', 'friend' => 0]);
        $this->assertResponseIsSuccessful();
        $data = json_decode((string) $client->getResponse()->getContent(), true);
        $this->assertTrue($data['status']);
        $this->assertStringNotContainsString('to be erased', (string) $data['data']);
    }

    /**
     * @return array{0: KernelBrowser, 1: Course, 2: User, 3: User}
     */
    private function setUpCourse(): array
    {
        $client = self::createClient();

        /** @var CourseRepository $courseRepo */
        $courseRepo = self::getContainer()->get(CourseRepository::class);

        $teacher = $this->createUser('chat_ajax_teacher');
        $student = $this->createUser('chat_ajax_student');

        $course = $this->createCourse('Chat ajax course');
        $course->setVisibility(Course::REGISTERED);
        $course->addUserAsTeacher($teacher);
        $course->addUserAsStudent($student);
        $courseRepo->update($course);

        return [$client, $course, $teacher, $student];
    }

    private function chatUrl(Course $course, array $params): string
    {
        return '/resources/chat/conversations/?cid='.$course->getId().'&sid=0&gid=0&'.http_build_query($params);
    }

    private function getChat(KernelBrowser $client, Course $course, array $params): void
    {
        $client->request('GET', $this->chatUrl($course, $params));
    }

    private function postChat(KernelBrowser $client, Course $course, array $params): void
    {
        $client->request(
            'POST',
            '/resources/chat/conversations/?cid='.$course->getId().'&sid=0&gid=0',
            $params,
            [],
            ['HTTP_SEC_FETCH_SITE' => 'same-origin'],
        );
    }
}
