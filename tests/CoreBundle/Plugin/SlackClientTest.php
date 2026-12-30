<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Plugin;

use ArrayObject;
use Chamilo\PluginBundle\Slack\SlackClient;
use Chamilo\PluginBundle\Slack\SlackMessageBuilder;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Stringable;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

require_once \dirname(__DIR__, 3).'/public/plugin/Slack/src/SlackClient.php';

require_once \dirname(__DIR__, 3).'/public/plugin/Slack/src/SlackMessageBuilder.php';

final class SlackClientTest extends TestCase
{
    private const WEBHOOK = 'https://hooks.slack.com/services/T000/B000/fake';

    /**
     * @var ArrayObject<int, string>
     */
    private ArrayObject $logged;

    protected function setUp(): void
    {
        $this->logged = new ArrayObject();
    }

    public function testWebhookIsUsedWhenNoBotChannelIsSet(): void
    {
        $requests = [];
        $http = new MockHttpClient(static function (string $method, string $url, array $options) use (&$requests): MockResponse {
            $requests[] = [$method, $url, $options['body']];

            return new MockResponse('ok');
        });

        $client = new SlackClient($http, $this->logger(), self::WEBHOOK, '', '');

        self::assertTrue($client->postToChannel(['text' => 'Hello']));
        self::assertSame('POST', $requests[0][0]);
        self::assertSame(self::WEBHOOK, $requests[0][1]);
        self::assertSame(['text' => 'Hello'], json_decode($requests[0][2], true));
    }

    public function testBotTokenAndChannelTakePrecedenceOverTheWebhook(): void
    {
        $requests = [];
        $http = new MockHttpClient(static function (string $method, string $url, array $options) use (&$requests): MockResponse {
            $requests[] = [$url, $options['normalized_headers']['authorization'][0] ?? '', json_decode($options['body'], true)];

            return new MockResponse('{"ok":true}');
        });

        $client = new SlackClient($http, $this->logger(), self::WEBHOOK, 'xoxb-fake', 'C123');

        self::assertTrue($client->postToChannel(['text' => 'Hello']));
        self::assertCount(1, $requests);
        self::assertSame('https://slack.com/api/chat.postMessage', $requests[0][0]);
        self::assertSame('Authorization: Bearer xoxb-fake', $requests[0][1]);
        self::assertSame(['channel' => 'C123', 'text' => 'Hello'], $requests[0][2]);
    }

    public function testCourseChannelReplacesTheConfiguredOneWithTheBotToken(): void
    {
        $requests = [];
        $http = new MockHttpClient(static function (string $method, string $url, array $options) use (&$requests): MockResponse {
            $requests[] = [$url, json_decode($options['body'], true)];

            return new MockResponse('{"ok":true}');
        });

        $client = new SlackClient($http, $this->logger(), self::WEBHOOK, 'xoxb-fake', 'C123');

        self::assertTrue($client->postToChannel(['text' => 'Hello'], 'C0COURSE'));
        self::assertTrue($client->postToChannel(['text' => 'Again'], ''));
        self::assertSame('C0COURSE', $requests[0][1]['channel']);
        self::assertSame('C123', $requests[1][1]['channel'], 'An empty course channel falls back to the platform one.');
    }

    public function testCourseChannelNeverRedirectsAWebhook(): void
    {
        $requests = [];
        $http = new MockHttpClient(static function (string $method, string $url, array $options) use (&$requests): MockResponse {
            $requests[] = [$url, json_decode($options['body'], true)];

            return new MockResponse('ok');
        });

        $client = new SlackClient($http, $this->logger(), self::WEBHOOK, '', '');

        self::assertTrue($client->postToChannel(['text' => 'Hello'], 'C0COURSE'));
        self::assertSame(self::WEBHOOK, $requests[0][0]);
        self::assertSame(['text' => 'Hello'], $requests[0][1], 'A webhook is bound to its own channel: the course one is not sent.');
    }

    public function testDirectMessageLooksTheUserUpOnceAndOpensTheConversation(): void
    {
        $urls = [];
        $http = new MockHttpClient(static function (string $method, string $url) use (&$urls): MockResponse {
            $urls[] = $method.' '.strtok($url, '?');

            return match (true) {
                str_contains($url, 'users.lookupByEmail') => new MockResponse('{"ok":true,"user":{"id":"U1"}}'),
                str_contains($url, 'conversations.open') => new MockResponse('{"ok":true,"channel":{"id":"D1"}}'),
                default => new MockResponse('{"ok":true}'),
            };
        });

        $client = new SlackClient($http, $this->logger(), '', 'xoxb-fake', '');

        self::assertTrue($client->postToUserByEmail('Learner@Example.com', ['text' => 'One']));
        self::assertTrue($client->postToUserByEmail('learner@example.com', ['text' => 'Two']));
        // A bulk grade save must not spend the Tier 3 lookup budget twice on the same learner.
        self::assertSame([
            'GET https://slack.com/api/users.lookupByEmail',
            'POST https://slack.com/api/conversations.open',
            'POST https://slack.com/api/chat.postMessage',
            'POST https://slack.com/api/chat.postMessage',
        ], $urls);
    }

    public function testUserNotInSlackIsSkippedSilently(): void
    {
        $logger = $this->logger();
        $http = new MockHttpClient([new MockResponse('{"ok":false,"error":"users_not_found"}')]);
        $client = new SlackClient($http, $logger, '', 'xoxb-fake', '');

        self::assertFalse($client->postToUserByEmail('nobody@example.com', ['text' => 'Hi']));
        self::assertSame([], $this->logged->getArrayCopy());
    }

    public function testFailuresAreLoggedNeverThrownAndNeverLeakTheToken(): void
    {
        $logger = $this->logger();
        $http = new MockHttpClient([
            new MockResponse('', ['error' => 'Connection timed out']),
            new MockResponse('{"ok":false,"error":"not_in_channel"}'),
            new MockResponse('', ['http_code' => 429, 'response_headers' => ['retry-after' => '30']]),
            new MockResponse('invalid_token', ['http_code' => 403]),
        ]);

        $bot = new SlackClient($http, $logger, '', 'xoxb-secret', 'C123');
        self::assertFalse($bot->postToChannel(['text' => 'a']));
        self::assertFalse($bot->postToChannel(['text' => 'b']));
        self::assertFalse($bot->postToChannel(['text' => 'c']));
        $hook = new SlackClient($http, $logger, self::WEBHOOK, '', '');
        self::assertFalse($hook->postToChannel(['text' => 'd']));

        self::assertCount(4, $this->logged);
        self::assertStringContainsString(TransportException::class, $this->logged->getArrayCopy()[0]);
        self::assertStringContainsString('not_in_channel', $this->logged->getArrayCopy()[1]);
        self::assertStringContainsString('rate limited', $this->logged->getArrayCopy()[2]);
        self::assertStringContainsString('403', $this->logged->getArrayCopy()[3]);
        foreach ($this->logged as $message) {
            self::assertStringNotContainsString('xoxb-secret', $message);
            self::assertStringNotContainsString('fake', $message);
            self::assertStringNotContainsString('invalid_token', $message);
        }
    }

    public function testEndpointsOutsideSlackAreRefusedUnlessAllowed(): void
    {
        $http = new MockHttpClient(static fn (): MockResponse => new MockResponse('ok'));

        $client = new SlackClient($http, $this->logger(), 'http://169.254.169.254/latest/meta-data', '', '');
        self::assertFalse($client->postToChannel(['text' => 'x']));
        self::assertSame(0, $http->getRequestsCount());

        $client = new SlackClient($http, $this->logger(), '', 'xoxb-fake', 'C1', 'https://evil.example.com/api');
        self::assertFalse($client->postToChannel(['text' => 'x']));
        self::assertSame(0, $http->getRequestsCount());

        $client = new SlackClient($http, $this->logger(), 'http://127.0.0.1:9999/hook', '', '', 'https://slack.com/api', true);
        self::assertTrue($client->postToChannel(['text' => 'x']));
        self::assertSame(1, $http->getRequestsCount());
    }

    public function testWebhookMustBeAnIncomingHookAndIsNotRedirected(): void
    {
        $options = [];
        $http = new MockHttpClient(static function (string $method, string $url, array $requestOptions) use (&$options): MockResponse {
            $options = $requestOptions;

            return new MockResponse('ok');
        });

        // slack.com is the Web API, not an incoming webhook. A token is never sent on this path,
        // but the message must not go to an arbitrary Slack URL either.
        $apiHost = new SlackClient($http, $this->logger(), 'https://slack.com/api/chat.postMessage', '', '');
        self::assertFalse($apiHost->postToChannel(['text' => 'x']));

        $confused = new SlackClient($http, $this->logger(), 'https://127.0.0.1@hooks.slack.com/services/T/B/x', '', '');
        self::assertFalse($confused->postToChannel(['text' => 'x']));
        self::assertSame(0, $http->getRequestsCount());

        $client = new SlackClient($http, $this->logger(), self::WEBHOOK, '', '');
        self::assertTrue($client->postToChannel(['text' => 'Hello']));
        self::assertSame(0, $options['max_redirects'] ?? null);
    }

    public function testMessageBuilderNeutralisesChamiloContent(): void
    {
        $message = SlackMessageBuilder::build(
            'New announcement in R&amp;D &lt;course&gt;',
            'Read <!channel> & <https://evil.example|this>',
            'https://lms.example/resources/announcement/5/?cid=1&sid=0',
            'Open',
            '<p>Hello <script>alert(1)</script>&eacute;l&egrave;ves</p>'.str_repeat('x', 400),
            'Posted by <@U123>',
        );

        $section = $message['blocks'][0]['text']['text'];
        // No Slack control sequence (<!channel>, <@user>, <url|label>) survives from user content.
        self::assertSame(
            "*New announcement in R&amp;D &lt;course&gt;*\n<https://lms.example/resources/announcement/5/?cid=1&amp;sid=0|Read &lt;!channel&gt; &amp; &lt;https://evil.example¦this&gt;>",
            $section
        );
        self::assertSame('plain_text', $message['blocks'][1]['text']['type']);
        self::assertStringStartsWith('Hello alert(1)élèves', $message['blocks'][1]['text']['text']);
        self::assertSame(300, mb_strlen($message['blocks'][1]['text']['text']));
        self::assertSame('plain_text', $message['blocks'][2]['elements'][0]['type']);
        self::assertSame('https://lms.example/resources/announcement/5/?cid=1&sid=0', $message['blocks'][3]['elements'][0]['url']);
        self::assertStringNotContainsString('<!channel>', (string) json_encode($message));
    }

    public function testMessageWithoutAnAbsoluteUrlHasNoLinkOrButton(): void
    {
        $message = SlackMessageBuilder::build('Heading', 'Title', '/relative/path', 'Open');

        self::assertSame("*Heading*\nTitle", $message['blocks'][0]['text']['text']);
        self::assertCount(1, $message['blocks']);
    }

    private function logger(): AbstractLogger
    {
        return new class($this->logged) extends AbstractLogger {
            /**
             * @param ArrayObject<int, string> $sink
             */
            public function __construct(
                private readonly ArrayObject $sink
            ) {}

            public function log($level, string|Stringable $message, array $context = []): void
            {
                $replace = [];
                foreach ($context as $key => $value) {
                    $replace['{'.$key.'}'] = (string) $value;
                }
                $this->sink->append(strtr((string) $message, $replace));
            }
        };
    }
}
