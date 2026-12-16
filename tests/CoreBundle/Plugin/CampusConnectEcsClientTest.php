<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Plugin;

use Chamilo\PluginBundle\CampusConnect\CourseExchange;
use Chamilo\PluginBundle\CampusConnect\EcsClient;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

use const JSON_THROW_ON_ERROR;

require_once \dirname(__DIR__, 3).'/public/plugin/CampusConnect/src/EcsClient.php';

require_once \dirname(__DIR__, 3).'/public/plugin/CampusConnect/src/CourseExchange.php';

final class CampusConnectEcsClientTest extends TestCase
{
    public function testMembershipDiscoveryOnlyReturnsRequiredFields(): void
    {
        $body = '[{"community":{"cid":1,"name":"Network"},"participants":[{"mid":2,"pid":3,"name":"Chamilo","itsyou":true,"email":"private@example.org"}]}]';
        $http = new MockHttpClient(function (string $method, string $url, array $options) use ($body): MockResponse {
            self::assertSame('GET', $method);
            self::assertSame('https://ecs.example.org/service/sys/memberships', $url);
            self::assertSame(0, $options['max_redirects']);

            return new MockResponse($body, ['response_headers' => ['content-type: application/json; charset=utf-8']]);
        });
        $client = new EcsClient($http, 'https://ecs.example.org/service/', 'participant', 'secret');
        self::assertSame([[
            'community' => 'Network', 'cid' => 1, 'participant' => 'Chamilo',
            'mid' => 2, 'pid' => 3, 'self' => true,
        ]], $client->memberships());
    }

    public function testCourseReferencesAreNotFollowed(): void
    {
        $http = new MockHttpClient(function (string $method, string $url): MockResponse {
            self::assertSame('GET', $method);
            self::assertSame('https://ecs.example.org/campusconnect/courselinks', $url);

            return new MockResponse("# Links\r\ncourselinks/9\r\n/campusconnect/courselinks/12\r\ncourselinks/9\r\n", ['response_headers' => ['content-type: text/uri-list']]);
        });
        $client = new EcsClient($http, 'https://ecs.example.org', 'participant', 'secret');
        self::assertSame(['9', '12'], $client->receivedCourseLinks());
        self::assertSame(1, $http->getRequestsCount());
    }

    public function testEmptyResourceListIsValid(): void
    {
        $client = new EcsClient(new MockHttpClient(new MockResponse('')), 'https://ecs.example.org', 'participant', 'secret');
        self::assertSame([], $client->receivedCourseLinks());
    }

    public function testEmptyEcs8MembershipResponseIsValid(): void
    {
        $http = new MockHttpClient(new MockResponse('', [
            'http_code' => 200,
            'response_headers' => ['content-type: application/json; charset=utf-8'],
        ]));
        $client = new EcsClient($http, 'https://ecs.example.org', 'participant', 'secret');
        self::assertSame([], $client->memberships());
    }

    #[DataProvider('invalidMembershipResponses')]
    public function testInvalidMembershipResponsesFailClosed(int $status, string $contentType, string $body): void
    {
        $http = new MockHttpClient(new MockResponse($body, [
            'http_code' => $status,
            'response_headers' => ['content-type: '.$contentType],
        ]));
        $client = new EcsClient($http, 'https://ecs.example.org', 'participant', 'secret');
        $this->expectException(RuntimeException::class);
        $client->memberships();
    }

    public static function invalidMembershipResponses(): iterable
    {
        yield 'unauthorized' => [401, 'application/json', '[]'];

        yield 'empty unauthorized' => [401, 'application/json', ''];

        yield 'empty HTML' => [200, 'text/html', ''];

        yield 'missing JSON content type' => [200, '', ''];

        yield 'whitespace only' => [200, 'application/json', ' '];

        yield 'redirect' => [302, 'application/json', '[]'];

        yield 'HTML login' => [200, 'text/html', '<html>login</html>'];

        yield 'object instead of list' => [200, 'application/json', '{}'];

        yield 'invalid JSON' => [200, 'application/json', '{'];

        yield 'oversized' => [200, 'application/json', str_repeat(' ', 524289)];
    }

    #[DataProvider('unsafeUrls')]
    public function testUnsafeConfigurationIsRejected(string $url): void
    {
        $this->expectException(InvalidArgumentException::class);
        new EcsClient(new MockHttpClient(), $url, 'participant', 'secret');
    }

    public static function unsafeUrls(): iterable
    {
        yield ['http://ecs.example.org'];

        yield ['https://user:pass@ecs.example.org'];

        yield ['https://ecs.example.org?url=evil'];

        yield ['https://ecs.example.org#fragment'];

        yield ['https://ecs.example.org/a\b'];
    }

    public function testUnexpectedUriIsRejectedWithoutAnotherRequest(): void
    {
        $http = new MockHttpClient(new MockResponse('https://external.example.org/courselinks/7', ['response_headers' => ['content-type: text/uri-list']]));
        $client = new EcsClient($http, 'https://ecs.example.org', 'participant', 'secret');
        $this->expectException(RuntimeException::class);

        try {
            $client->receivedCourseLinks();
        } finally {
            self::assertSame(1, $http->getRequestsCount());
        }
    }

    public function testCourseMetadataIsParsedWithoutFollowingItsUrl(): void
    {
        $http = new MockHttpClient(function (string $method, string $url): MockResponse {
            self::assertSame('GET', $method);
            self::assertSame('https://ecs.example.org/campusconnect/courselinks/1', $url);

            return self::jsonResponse(self::course());
        });
        $client = new EcsClient($http, 'https://ecs.example.org', 'participant', 'secret');
        self::assertSame(self::course(), $client->courseLink('1'));
        self::assertSame(1, $http->getRequestsCount());
    }

    public function testMoodleAbstractIsUsedWhenDescriptionIsAbsent(): void
    {
        $body = '{"title":"CampusConnect AI - Moodle Lab","courseID":"2","url":"https://localhost:9444/local/campusconnect/viewcourse.php?id=2","abstract":"Independent Moodle course for CampusConnect interoperability tests.","status":"online","lang":"en"}';
        $course = EcsClient::parseCourse($body);
        self::assertSame('CampusConnect AI - Moodle Lab', $course['name']);
        self::assertSame('2', $course['courseID']);
        self::assertSame('Independent Moodle course for CampusConnect interoperability tests.', $course['description']);
    }

    public function testExplicitDescriptionTakesPrecedenceOverAbstract(): void
    {
        $body = '{"name":"Course","url":"https://ecs.example.org/course","description":"","abstract":"Fallback"}';
        self::assertSame('', EcsClient::parseCourse($body)['description']);
        $body = '{"name":"Course","url":"https://ecs.example.org/course","description":"Original","abstract":"Fallback"}';
        self::assertSame('Original', EcsClient::parseCourse($body)['description']);
    }

    public function testInvalidMoodleAbstractIsRejected(): void
    {
        $this->expectException(RuntimeException::class);
        EcsClient::parseCourse('{"name":"Course","url":"https://ecs.example.org/course","abstract":[]}');
    }

    public function testSentListUsesSenderFilter(): void
    {
        $http = new MockHttpClient(function (string $method, string $url): MockResponse {
            self::assertSame('GET', $method);
            self::assertSame('https://ecs.example.org/campusconnect/courselinks?sender=true', $url);

            return new MockResponse('courselinks/9', ['response_headers' => ['content-type: text/uri-list']]);
        });
        $client = new EcsClient($http, 'https://ecs.example.org', 'participant', 'secret');
        self::assertSame(['9'], $client->sentCourseLinks());
    }

    public function testPublishUsesRecipientAndConfirmsAgainstConfiguredServer(): void
    {
        $course = self::course();
        $requests = [];
        $http = new MockHttpClient(function (string $method, string $url, array $options) use (&$requests, $course): MockResponse {
            $requests[] = [$method, $url];
            self::assertSame(0, $options['max_redirects']);

            return match (\count($requests)) {
                1 => self::jsonResponse(self::memberships()),
                2 => $this->createdResponse($method, $options, $course),
                3 => self::jsonResponse(self::details(true, false)),
                4 => self::jsonResponse($course),
                default => throw new RuntimeException('Unexpected request'),
            };
        });
        $client = new EcsClient($http, 'https://ecs.example.org', 'participant', 'secret');
        self::assertSame('9', $client->publishCourse($course, 2));
        self::assertSame([
            ['GET', 'https://ecs.example.org/sys/memberships'],
            ['POST', 'https://ecs.example.org/campusconnect/courselinks'],
            ['GET', 'https://ecs.example.org/campusconnect/courselinks/9/details'],
            ['GET', 'https://ecs.example.org/campusconnect/courselinks/9'],
        ], $requests);
    }

    public function testSelfRecipientIsRejectedBeforeWriting(): void
    {
        $http = new MockHttpClient(self::jsonResponse(self::memberships()));
        $client = new EcsClient($http, 'https://ecs.example.org', 'participant', 'secret');
        $this->expectException(RuntimeException::class);

        try {
            $client->publishCourse(self::course(), 1);
        } finally {
            self::assertSame(1, $http->getRequestsCount());
        }
    }

    public function testReceiverCannotWithdrawEvenThoughEcsAllowsReceiptDeletion(): void
    {
        $http = new MockHttpClient(self::jsonResponse(self::details(false, true)));
        $client = new EcsClient($http, 'https://ecs.example.org', 'participant', 'secret');
        $this->expectException(RuntimeException::class);

        try {
            $client->withdrawCourse('9', 'local-1', self::course()['url']);
        } finally {
            self::assertSame(1, $http->getRequestsCount());
        }
    }

    public function testOwnedResourceFromAnotherLocalCourseCannotBeWithdrawn(): void
    {
        $http = new MockHttpClient([self::jsonResponse(self::details(true, false)), self::jsonResponse(self::course())]);
        $client = new EcsClient($http, 'https://ecs.example.org', 'participant', 'secret');
        $this->expectException(RuntimeException::class);

        try {
            $client->withdrawCourse('9', 'other-course', self::course()['url']);
        } finally {
            self::assertSame(2, $http->getRequestsCount());
        }
    }

    public function testUpdatePreservesOwnershipAndReplacesRecipient(): void
    {
        $course = self::course();
        $updated = array_replace($course, ['name' => 'Updated title']);
        $requests = [];
        $http = new MockHttpClient(function (string $method, string $url, array $options) use (&$requests, $course, $updated): MockResponse {
            $requests[] = $method;
            if ('PUT' === $method) {
                self::assertSame($updated + [
                    'id' => $updated['courseID'],
                    'title' => $updated['name'],
                    'abstract' => $updated['description'],
                ], json_decode($options['body'], true, 32, JSON_THROW_ON_ERROR));
            }

            return match (\count($requests)) {
                1 => self::jsonResponse(self::memberships()),
                2, 5 => self::jsonResponse(self::details(true, false)),
                3 => self::jsonResponse($course),
                4 => new MockResponse('', ['http_code' => 200]),
                6 => self::jsonResponse($updated),
                default => throw new RuntimeException('Unexpected request'),
            };
        });
        $client = new EcsClient($http, 'https://ecs.example.org', 'participant', 'secret');
        $client->updateCourse('9', $updated, 2);
        self::assertSame(['GET', 'GET', 'GET', 'PUT', 'GET', 'GET'], $requests);
    }

    public function testWithdrawChecksOwnershipAndConfirmsRemoval(): void
    {
        $requests = [];
        $http = new MockHttpClient(function (string $method, string $url) use (&$requests): MockResponse {
            $requests[] = $method;

            return match (\count($requests)) {
                1 => self::jsonResponse(self::details(true, false)),
                2 => self::jsonResponse(self::course()),
                3 => new MockResponse('', ['http_code' => 200]),
                4 => new MockResponse('', ['response_headers' => ['content-type: text/uri-list']]),
                default => throw new RuntimeException('Unexpected request'),
            };
        });
        $client = new EcsClient($http, 'https://ecs.example.org', 'participant', 'secret');
        $client->withdrawCourse('9', self::course()['courseID'], self::course()['url']);
        self::assertSame(['GET', 'GET', 'DELETE', 'GET'], $requests);
    }

    public function testDuplicatePublicationIsRejectedBeforePost(): void
    {
        $http = new MockHttpClient([
            new MockResponse('courselinks/9', ['response_headers' => ['content-type: text/uri-list']]),
            self::jsonResponse(self::course()),
        ]);
        $client = new EcsClient($http, 'https://ecs.example.org', 'participant', 'secret');
        $this->expectException(RuntimeException::class);

        try {
            (new CourseExchange($client))->publish(self::course(), 2);
        } finally {
            self::assertSame(2, $http->getRequestsCount());
        }
    }

    public function testPathTraversalIsRejectedBeforeRequest(): void
    {
        $http = new MockHttpClient();
        $client = new EcsClient($http, 'https://ecs.example.org', 'participant', 'secret');
        $this->expectException(InvalidArgumentException::class);

        try {
            $client->courseLink('../sys/auths');
        } finally {
            self::assertSame(0, $http->getRequestsCount());
        }
    }

    public function testUnsafeCourseUrlIsRejected(): void
    {
        $this->expectException(RuntimeException::class);
        EcsClient::parseCourse('{"name":"Bad","url":"javascript:alert(1)"}');
    }

    public function testDetailsMustMatchRequestedResource(): void
    {
        $this->expectException(RuntimeException::class);
        EcsClient::parseDetails(json_encode(self::details(true, false), JSON_THROW_ON_ERROR), '8');
    }

    private function createdResponse(string $method, array $options, array $course): MockResponse
    {
        self::assertSame('POST', $method);
        self::assertStringContainsString('x-ecsreceivermemberships: 2', strtolower(implode("\n", $options['headers'])));
        self::assertSame($course + [
            'id' => $course['courseID'],
            'title' => $course['name'],
            'abstract' => $course['description'],
        ], json_decode($options['body'], true, 32, JSON_THROW_ON_ERROR));

        // ECS may report an internal origin; the client must never follow it.
        return new MockResponse('', ['http_code' => 201, 'response_headers' => ['location: http://127.0.0.1:9777/campusconnect/courselinks/9']]);
    }

    private static function jsonResponse(array $data): MockResponse
    {
        return new MockResponse(json_encode($data, JSON_THROW_ON_ERROR), ['response_headers' => ['content-type: application/json']]);
    }

    private static function course(): array
    {
        return ['name' => 'Course', 'url' => 'https://lms.example.org/course/1/home?sid=0&gid=0', 'courseID' => 'local-1', 'description' => '', 'status' => 'online', 'lang' => 'en_US'];
    }

    private static function memberships(): array
    {
        return [['community' => ['cid' => 2, 'name' => 'Network'], 'participants' => [
            ['mid' => 1, 'pid' => 2, 'name' => 'Local', 'itsyou' => true],
            ['mid' => 2, 'pid' => 3, 'name' => 'Remote', 'itsyou' => false],
        ]]];
    }

    private static function details(bool $owned, bool $received): array
    {
        return ['owner' => ['pid' => $owned ? 2 : 3, 'itsyou' => $owned], 'url' => 'courselinks/9', 'receivers' => [['mid' => 2, 'itsyou' => $received]]];
    }
}
