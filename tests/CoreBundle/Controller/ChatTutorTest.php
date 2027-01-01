<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Controller;

use Chamilo\CoreBundle\AiProvider\AiTutorChatService;
use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Repository\Node\CourseRepository;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\CourseBundle\Entity\CCourseSetting;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

use const JSON_THROW_ON_ERROR;

/**
 * The AI tutor of the chat dock, outside a course and inside one. Only the network is replaced.
 */
final class ChatTutorTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    private const string API = '/account/chat/api/';
    private const int AI = AiTutorChatService::FRIEND_AI;

    private string $reply = 'Venus is the hottest planet.';
    private int $httpCode = 200;

    /**
     * @var list<string>
     */
    private array $sent = [];

    private ?KernelBrowser $client = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setting('chat.allow_global_chat', 'true');
        $this->setting('ai_helpers.enable_ai_helpers', 'true');
        $this->setting('ai_helpers.tutor_chatbot', 'true');
        $this->setting('ai_helpers.ai_providers', json_encode(
            ['openai' => ['api_key' => 'test-key', 'text' => ['max_tokens' => 500]]],
            JSON_THROW_ON_ERROR
        ));
    }

    public function testAConversationOutsideACourseIsKeptForItsUserOnly(): void
    {
        $user = $this->createUser('tutor_global');
        $other = $this->createUser('tutor_global_other');
        $this->login($user);

        $context = $this->call('GET', 'tutor_context');
        $this->assertTrue($context['data']['enabled'], $context['raw']);
        $this->assertSame('global', $context['data']['mode']);

        $this->assertSame(0, $this->call('POST', 'send', ['to' => self::AI, 'message' => '  '])['data']['id']);
        $this->assertSame(422, $this->call('POST', 'send', ['to' => self::AI, 'message' => str_repeat('a', 20000)])['status']);
        $this->assertCount(0, $this->sent);

        $sent = $this->call('POST', 'send', [
            'to' => self::AI,
            'message' => 'Which planet is the hottest?',
            'selected_text' => "<b>Venus</b>\n  and Mars",
            'current_path' => '/my-courses',
        ]);
        $this->assertSame(200, $sent['status'], $sent['raw']);
        $this->assertGreaterThan(0, $sent['data']['id']);
        $this->assertStringContainsString('Venus is the hottest', $sent['data']['assistant']['message']);
        $this->assertStringContainsString('Venus and Mars', $this->sent[0]);
        $this->assertStringNotContainsString('<b>', $this->sent[0]);

        foreach (['history?user_id=', 'history_since?since_id=0&user_id='] as $path) {
            $this->assertCount(2, $this->call('GET', $path.self::AI)['data'], $path);
        }
        $last = $sent['data']['assistant']['id'];
        $this->assertSame(1, $this->call('POST', 'ack', ['peer_id' => self::AI, 'last_seen_id' => $last])['data']['updated']);

        $this->login($other);
        $this->assertSame([], $this->call('GET', 'history?user_id='.self::AI)['data']);
        $this->assertSame(400, $this->call('POST', 'tutor/save')['status'], 'Nothing to save.');
        $this->assertSame(0, $this->call('POST', 'tutor/reset')['data']['deleted']);

        $this->login($user);
        $saved = $this->call('POST', 'tutor/save', ['current_path' => '//elsewhere.example']);
        $this->assertTrue($saved['data']['ok'], $saved['raw']);
        $content = (string) $this->getEntityManager()->getConnection()->fetchOne(
            'SELECT content FROM message WHERE id = ?',
            [$saved['data']['message_id']]
        );
        $this->assertStringContainsString('Which planet is the hottest?', $content);
        $this->assertStringNotContainsString('elsewhere.example', $content);

        $this->assertSame(2, $this->call('POST', 'tutor/reset')['data']['deleted']);
        $this->assertSame([], $this->call('GET', 'history?user_id='.self::AI)['data']);
    }

    public function testAProviderFailurePausesTheTutor(): void
    {
        $this->login($this->createUser('tutor_down'));
        $this->httpCode = 500;

        $sent = $this->call('POST', 'send', ['to' => self::AI, 'message' => 'Anybody there?']);

        $this->assertTrue($sent['data']['temporarily_unavailable'], $sent['raw']);
        $this->assertStringNotContainsString('boom', $sent['raw']);
        $this->assertSame('temporarily_unavailable', $this->call('GET', 'tutor_context')['data']['reason']);
        $requests = \count($this->sent);
        $this->assertTrue($this->call('POST', 'send', ['to' => self::AI, 'message' => 'Again?'])['data']['degraded']);
        $this->assertCount($requests, $this->sent, 'The provider is left alone during the pause.');
    }

    public function testTheTutorOfACourseIsForItsMembers(): void
    {
        $course = $this->tutorCourse('members');
        $student = $this->createUser('tutor_student');
        $em = $this->getEntityManager();
        $em->find(Course::class, $course->getId())->addUserAsStudent($em->find(User::class, $student->getId()));
        $em->flush();
        $cid = (int) $course->getId();
        $query = '?cid='.$cid;

        $this->login($this->createUser('tutor_outsider'));
        $this->assertSame(403, $this->call('GET', 'tutor_context'.$query)['status']);
        foreach (['send', 'tutor/save', 'tutor/reset', 'ack'] as $path) {
            $body = ['cid' => $cid, 'to' => self::AI, 'peer_id' => self::AI, 'last_seen_id' => 1, 'message' => 'Hi'];
            $this->assertSame(403, $this->call('POST', $path, $body)['status'], $path);
        }
        $this->assertSame([], $this->sent);

        $this->login($student);
        $context = $this->call('GET', 'tutor_context'.$query);
        $this->assertTrue($context['data']['enabled'], $context['raw']);
        $this->assertSame($cid, $context['data']['course']['id']);
        $this->assertSame(400, $this->call('POST', 'tutor/save', ['cid' => $cid])['status']);

        $sent = $this->call('POST', 'send'.$query, ['to' => self::AI, 'message' => 'Which planet is the hottest?']);
        $this->assertGreaterThan(0, $sent['data']['id'], $sent['raw']);
        foreach (['history'.$query.'&user_id=', 'history_since'.$query.'&since_id=0&user_id='] as $path) {
            $this->assertCount(2, $this->call('GET', $path.self::AI)['data'], $path);
            $this->assertSame([], $this->call('GET', $path.self::AI.'&ai_provider=unknown')['data'], $path);
        }
        $last = $sent['data']['assistant']['id'];
        $this->assertTrue($this->call('POST', 'ack'.$query, ['peer_id' => self::AI, 'last_seen_id' => $last])['data']['ok']);

        $saved = $this->call('POST', 'tutor/save'.$query);
        $this->assertSame('course', $saved['data']['mode'], $saved['raw']);
        $this->assertTrue($this->call('POST', 'tutor/reset'.$query)['data']['ok']);
        $this->assertSame([], $this->call('GET', 'history'.$query.'&user_id='.self::AI)['data']);
    }

    public function testTheTutorIsOffWhereItIsNotEnabled(): void
    {
        $course = $this->createCourse('Tutor disabled');
        $this->login($this->getUser('admin'));
        $this->setting('ai_helpers.tutor_chatbot', 'false');
        $body = ['to' => self::AI, 'peer_id' => self::AI, 'last_seen_id' => 1, 'message' => 'Hi'];

        foreach (['' => 'not_enabled_at_platform', '?cid='.$course->getId() => 'disabled_for_course'] as $query => $reason) {
            $this->assertSame($reason, $this->call('GET', 'tutor_context'.$query)['data']['reason']);
            foreach (['send', 'tutor/save', 'tutor/reset', 'ack'] as $path) {
                $this->assertSame(403, $this->call('POST', $path.$query, $body)['status'], $path.$query);
            }
            foreach (['history', 'history_since'] as $path) {
                $this->assertSame([], $this->call('GET', $path.('' === $query ? '?' : $query.'&').'user_id='.self::AI)['data']);
            }
        }

        // Sold per course, the tutor cannot be used outside one.
        $this->setting('ai_helpers.tutor_chatbot', 'plugin_defined');
        $this->assertSame('plugin_defined_requires_course', $this->call('GET', 'tutor_context')['data']['reason']);

        $this->setting('chat.allow_global_chat', 'false');
        $this->assertSame('global_chat_disabled', $this->call('GET', 'tutor_context')['data']['reason']);
        $this->assertFalse($this->call('POST', 'tutor/save')['data']['ok']);
        $this->assertFalse($this->call('POST', 'tutor/reset')['data']['ok']);
        $this->assertSame([], $this->sent);
    }

    private function tutorCourse(string $name): Course
    {
        $course = $this->createCourse('Tutor course '.$name);
        $course->setVisibility(Course::REGISTERED);
        self::getContainer()->get(CourseRepository::class)->update($course);

        $em = $this->getEntityManager();
        $em->persist(
            (new CCourseSetting())
                ->setCId((int) $course->getId())
                ->setVariable('tutor_chatbot')
                ->setValue('true')
                ->setTitle('tutor_chatbot')
                ->setCategory('ai_helpers')
        );
        $em->flush();

        return $course;
    }

    private function setting(string $name, string $value): void
    {
        self::getContainer()->get(SettingsManager::class)->updateSetting($name, $value);
    }

    /**
     * The dock uses the browser session, where the pause after a failure is kept.
     */
    private function login(User $user): void
    {
        self::ensureKernelShutdown();
        $this->client = self::createClient()->getKernelBrowser();
        $this->client->setServerParameter('HTTP_SEC_FETCH_SITE', 'same-origin');
        $this->client->disableReboot();
        $this->client->getContainer()->set('http_client', new MockHttpClient(function (string $method, string $url, array $options): MockResponse {
            $this->sent[] = (string) ($options['body'] ?? '');
            if (200 !== $this->httpCode) {
                return new MockResponse('{"error":{"message":"boom"}}', ['http_code' => $this->httpCode]);
            }

            return new MockResponse(json_encode(
                ['choices' => [['message' => ['content' => $this->reply], 'finish_reason' => 'stop']]],
                JSON_THROW_ON_ERROR
            ));
        }));
        $this->client->loginUser($this->client->getContainer()->get('doctrine')->getRepository(User::class)->find($user->getId()));
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return array{status: int, data: mixed, raw: string}
     */
    private function call(string $method, string $path, array $body = []): array
    {
        $this->client->request($method, self::API.$path, $body);
        $response = $this->client->getResponse();
        $raw = (string) $response->getContent();

        return ['status' => $response->getStatusCode(), 'data' => json_decode($raw, true), 'raw' => $raw];
    }
}
