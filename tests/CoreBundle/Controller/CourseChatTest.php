<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Controller;

use Chamilo\CoreBundle\AiProvider\AiTutorChatService;
use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Repository\Node\CourseRepository;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

use const JSON_THROW_ON_ERROR;

/**
 * The chat tool of a course: its page and the requests the page makes.
 */
final class CourseChatTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    private const string AJAX = '/resources/chat/conversations/';

    private ?KernelBrowser $client = null;

    public function testTheMembersOfACourseTalkInItsChat(): void
    {
        [$course, $teacher, $student] = $this->chatCourse('talk');
        $query = '?cid='.$course->getId();

        $this->login($student);
        $this->assertSame(200, $this->get('/resources/chat/'.$query)[0]);
        $this->assertTrue($this->chat($query, ['action' => 'track'])['status']);
        $sent = $this->chat($query, ['action' => 'write', 'message' => 'Hello <script>alert(1)</script> everyone']);
        $this->assertTrue($sent['data']['writed']);
        $this->assertStringContainsString('everyone', $this->chat($query, ['action' => 'preview', 'message' => 'everyone'])['data']['message']);

        $this->login($teacher);
        $history = $this->chat($query, ['action' => 'track'])['data']['history'];
        $this->assertStringContainsString('everyone', $history);
        $this->assertStringNotContainsString('<script>', $history);

        // A private message is not part of the common conversation.
        $this->assertTrue($this->chat($query, ['action' => 'write', 'message' => 'Between us', 'friend' => $student->getId()])['status']);
        $this->assertStringNotContainsString('Between us', $this->chat($query, ['action' => 'track'])['data']['history']);

        $this->assertStringNotContainsString('everyone', (string) $this->chat($query, ['action' => 'reset'])['data']);
        $this->assertTrue($this->chat($query, ['action' => 'chat_logout'])['status']);
        $this->assertSame('unknown_action', $this->chat($query, ['action' => 'shout'])['error']);
    }

    public function testAnOutsiderStaysOutOfTheChat(): void
    {
        [$course] = $this->chatCourse('closed');
        $this->login($this->createUser('course_chat_outsider'));

        foreach (['/resources/chat/', self::AJAX] as $url) {
            $this->assertSame(403, $this->get($url.'?cid='.$course->getId())[0], $url);
        }
        $this->assertSame(0, $this->storedMessages());
    }

    public function testTheTutorAnswersInTheChatPage(): void
    {
        $settings = self::getContainer()->get(SettingsManager::class);
        $settings->updateSetting('ai_helpers.enable_ai_helpers', 'true');
        $settings->updateSetting('ai_helpers.tutor_chatbot', 'true');
        $settings->updateSetting('ai_helpers.ai_providers', json_encode(
            ['openai' => ['api_key' => 'test-key', 'text' => ['max_tokens' => 500]]],
            JSON_THROW_ON_ERROR
        ));
        [$course, , $student] = $this->chatCourse('tutor');
        $query = '?cid='.$course->getId();
        $ai = ['friend' => AiTutorChatService::FRIEND_AI];
        $this->login($student);

        $written = $this->chat($query, $ai + ['action' => 'write', 'message' => 'Which planet is the hottest?']);
        $this->assertTrue($written['data']['writed']);
        $tracked = $this->chat($query, $ai + ['action' => 'track'])['data'];
        $this->assertStringContainsString('Venus', $tracked['history']);
        $this->assertGreaterThan(0, $tracked['oldFileSize']);

        $this->assertStringNotContainsString('Venus', $this->chat($query, $ai + ['action' => 'reset'])['data']);
    }

    /**
     * @return array{Course, User, User}
     */
    private function chatCourse(string $name): array
    {
        $course = $this->createCourse('Course chat '.$name);
        $course->setVisibility(Course::REGISTERED);
        self::getContainer()->get(CourseRepository::class)->update($course);
        $teacher = $this->createUser('course_chat_'.$name.'_teacher', '', '', 'ROLE_TEACHER');
        $student = $this->createUser('course_chat_'.$name.'_student');
        $em = $this->getEntityManager();
        $managed = $em->find(Course::class, $course->getId());
        $managed->addUserAsTeacher($em->find(User::class, $teacher->getId()));
        $managed->addUserAsStudent($em->find(User::class, $student->getId()));
        $em->flush();

        return [$managed, $teacher, $student];
    }

    private function storedMessages(): int
    {
        return (int) $this->getEntityManager()->getConnection()->fetchOne('SELECT COUNT(*) FROM c_chat_conversation');
    }

    private function login(User $user): void
    {
        self::ensureKernelShutdown();
        $this->client = self::createClient()->getKernelBrowser();
        $this->client->setServerParameter('HTTP_SEC_FETCH_SITE', 'same-origin');
        $this->client->disableReboot();
        $this->client->getContainer()->set('http_client', new MockHttpClient(static fn (): MockResponse => new MockResponse(
            json_encode(['choices' => [['message' => ['content' => 'Venus.'], 'finish_reason' => 'stop']]], JSON_THROW_ON_ERROR)
        )));
        $this->client->loginUser($this->client->getContainer()->get('doctrine')->getRepository(User::class)->find($user->getId()));
    }

    /**
     * @return array{int, string}
     */
    private function get(string $url): array
    {
        $this->client->request('GET', $url);
        $response = $this->client->getResponse();

        return [$response->getStatusCode(), (string) $response->getContent()];
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return array<string, mixed>
     */
    private function chat(string $query, array $body): array
    {
        $this->client->request('POST', self::AJAX.$query, $body);
        $response = $this->client->getResponse();
        $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());

        return json_decode((string) $response->getContent(), true);
    }
}
