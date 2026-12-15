<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Plugin;

use Chamilo\PluginBundle\CampusConnect\AssignmentStore;
use Chamilo\PluginBundle\CampusConnect\EcsClient;
use Chamilo\PluginBundle\CampusConnect\RemoteEnrolment;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\AbstractSchemaManager;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

use const JSON_THROW_ON_ERROR;
use const PHP_URL_PATH;

require_once \dirname(__DIR__, 3).'/public/plugin/CampusConnect/src/EcsClient.php';

require_once \dirname(__DIR__, 3).'/public/plugin/CampusConnect/src/RemoteEnrolment.php';

require_once \dirname(__DIR__, 3).'/public/plugin/CampusConnect/src/AssignmentStore.php';

final class CampusConnectRemoteEnrolmentTest extends TestCase
{
    public function testMappingBindsCatalogueOwnerScopeAndCourseIdentity(): void
    {
        $assignment = self::assignment();
        self::assertSame(self::mapping(), RemoteEnrolment::mapping($assignment, [self::mapping()]));
        $mapping = self::mapping();
        $mapping['course_key'] = 'other';
        $this->expectException(RuntimeException::class);
        RemoteEnrolment::mapping($assignment, [$mapping]);
    }

    public function testAmbiguousMappingRejected(): void
    {
        $this->expectException(RuntimeException::class);
        RemoteEnrolment::mapping(self::assignment(), [self::mapping(), self::mapping()]);
    }

    public function testWrongInstitutionRejected(): void
    {
        $mapping = self::mapping();
        $mapping['owner_pid'] = 99;
        $this->expectException(RuntimeException::class);
        RemoteEnrolment::mapping(self::assignment(), [$mapping]);
    }

    public function testMembershipPayloadOnlyContainsOpaqueIdentityAndStudentRole(): void
    {
        $route = self::route();
        self::assertSame(['lectureID' => 'CMS-101', 'members' => [['personID' => $route['person_id'], 'personIDtype' => 'ecs_loginUID', 'role' => 1]]], RemoteEnrolment::payload($route + ['role' => 2, 'email' => 'private@example.org']));
        $route['person_id'] = 'admin';
        $this->expectException(RuntimeException::class);
        RemoteEnrolment::payload($route);
    }

    public function testRouteCannotCrossCommunity(): void
    {
        $http = new MockHttpClient([self::jsonResponse(self::memberships())]);
        $route = self::route();
        $route['community_id'] = 99;
        $this->expectException(RuntimeException::class);
        self::client($http)->verifyEnrolmentRoute($route);
    }

    public function testMembershipReferenceMustBeRelativeAndOfCorrectType(): void
    {
        $http = new MockHttpClient([new MockResponse('https://other.example.org/campusconnect/course_members/7', ['response_headers' => ['content-type: text/uri-list']])]);
        $this->expectException(RuntimeException::class);
        self::client($http)->sentMemberships();
    }

    public function testSubmissionReservesIdentityBeforePostAndConfirmsReadback(): void
    {
        $db = $this->createMock(Connection::class);
        $assignment = self::assignment();
        $route = null;
        $db->method('transactional')->willReturnCallback(static fn (callable $callback) => $callback($db));
        $db->method('fetchAssociative')->willReturnOnConsecutiveCalls($assignment, false);
        $db->expects(self::once())->method('insert')->with(RemoteEnrolment::TABLE, self::callback(static function (array $data) use (&$route): bool {
            $route = $data;
            self::assertSame('submitting', $data['state']);
            self::assertMatchesRegularExpression('~^cc-[a-f0-9]{48}$~D', $data['person_id']);

            return true;
        }))->willReturn(1);
        $db->expects(self::once())->method('update')->with(RemoteEnrolment::TABLE, self::callback(static fn (array $data): bool => 'submitted' === $data['state'] && '7' === $data['membership_id']), ['access_url_id' => 1, 'assignment_id' => 3, 'state' => 'submitting'])->willReturn(1);
        $http = new MockHttpClient(function (string $method, string $url, array $options) use (&$route): MockResponse {
            if ('POST' === $method) {
                self::assertNotNull($route);
                self::assertSame('https://ecs.example.org/campusconnect/course_members', $url);
                self::assertSame(RemoteEnrolment::payload($route), json_decode($options['body'], true, 32, JSON_THROW_ON_ERROR));
                self::assertStringContainsString('x-ecsreceivermemberships: 2', strtolower(implode("\n", $options['headers'])));

                return new MockResponse('', ['http_code' => 201, 'response_headers' => ['location: http://internal.example.org/campusconnect/course_members/7']]);
            }

            return match (parse_url($url, PHP_URL_PATH)) {
                '/sys/memberships' => self::jsonResponse(self::memberships()),
                '/campusconnect/courselinks/9/details' => self::jsonResponse(['owner' => ['pid' => 3, 'itsyou' => false], 'url' => 'courselinks/9', 'receivers' => [['mid' => 1, 'itsyou' => true]]]),
                '/campusconnect/courselinks/9' => self::jsonResponse(['name' => 'External', 'url' => 'https://moodle.example.org/course/view.php?id=3', 'courseID' => '3', 'status' => 'online']),
                '/campusconnect/courses/6' => self::jsonResponse(['lectureID' => 'CMS-101']),
                '/campusconnect/courses/6/details' => self::jsonResponse(self::details('courses/6')),
                '/campusconnect/course_members' => new MockResponse('', ['response_headers' => ['content-type: text/uri-list']]),
                '/campusconnect/course_members/7' => self::jsonResponse(RemoteEnrolment::payload($route)),
                '/campusconnect/course_members/7/details' => self::jsonResponse(self::details('course_members/7')),
                default => throw new RuntimeException('Unexpected request'),
            };
        });
        (new RemoteEnrolment($db))->submit(self::client($http), $assignment, [self::mapping()]);
        self::assertSame(9, $http->getRequestsCount());
    }

    public function testRecipientCannotWithdrawSomeoneElsesResource(): void
    {
        $route = self::route();
        $details = self::details('course_members/7');
        $details['owner']['itsyou'] = false;
        $http = new MockHttpClient([self::jsonResponse(RemoteEnrolment::payload($route)), self::jsonResponse($details)]);
        $this->expectException(RuntimeException::class);

        try {
            self::client($http)->withdrawMembership('7', $route);
        } finally {
            self::assertSame(2, $http->getRequestsCount());
        }
    }

    public function testUncertainPostIsReconciledWithoutAnotherPost(): void
    {
        $route = self::route() + ['state' => 'submitting', 'membership_id' => null];
        $db = $this->createMock(Connection::class);
        $db->expects(self::once())->method('update')->with(RemoteEnrolment::TABLE, self::callback(static fn (array $data): bool => 'submitted' === $data['state'] && '7' === $data['membership_id']), ['access_url_id' => 1, 'assignment_id' => 3, 'state' => 'submitting'])->willReturn(1);
        $http = new MockHttpClient([
            self::jsonResponse(self::memberships()),
            new MockResponse('course_members/7', ['response_headers' => ['content-type: text/uri-list']]),
            self::jsonResponse(RemoteEnrolment::payload($route)),
            self::jsonResponse(self::details('course_members/7')),
        ]);
        (new RemoteEnrolment($db))->refresh(self::client($http), $route);
        self::assertSame(4, $http->getRequestsCount());
    }

    public function testEmptyReconciliationDoesNotClearWriteIntent(): void
    {
        $route = self::route() + ['state' => 'submitting', 'membership_id' => null];
        $db = $this->createMock(Connection::class);
        $db->expects(self::never())->method('update');
        $http = new MockHttpClient([self::jsonResponse(self::memberships()), new MockResponse('', ['response_headers' => ['content-type: text/uri-list']])]);
        $this->expectException(RuntimeException::class);
        (new RemoteEnrolment($db))->refresh(self::client($http), $route);
    }

    public function testLocalAssignmentCannotBeDeletedWithOutstandingJournal(): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('transactional')->willReturnCallback(static fn (callable $callback) => $callback($db));
        $schema = $this->createMock(AbstractSchemaManager::class);
        $schema->method('tablesExist')->with([RemoteEnrolment::TABLE])->willReturn(true);
        $db->method('createSchemaManager')->willReturn($schema);
        $db->method('fetchAssociative')->willReturnOnConsecutiveCalls(['id' => 3], self::route());
        $db->expects(self::never())->method('delete');
        $this->expectException(RuntimeException::class);
        (new AssignmentStore($db))->revoke(1, 3, 17);
    }

    private static function client(MockHttpClient $http): EcsClient
    {
        return new EcsClient($http, 'https://ecs.example.org', 'local', 'secret');
    }

    private static function assignment(): array
    {
        return ['id' => 3, 'access_url_id' => 1, 'student_id' => 17, 'owner_pid' => 3, 'resource_id' => '9', 'ecs_scope' => self::client(new MockHttpClient())->assignmentScope(2), 'course_key_hash' => hash('sha256', '3')];
    }

    private static function mapping(): array
    {
        return ['ecs_scope' => self::assignment()['ecs_scope'], 'catalogue_id' => '9', 'owner_pid' => 3, 'course_key' => '3', 'course_url' => 'https://moodle.example.org/course/view.php?id=3', 'cms_id' => '6', 'lecture_id' => 'CMS-101', 'sender_mid' => 1, 'receiver_mid' => 2, 'community_id' => 2];
    }

    private static function route(): array
    {
        return self::mapping() + ['assignment_id' => 3, 'access_url_id' => 1, 'student_id' => 17, 'person_id' => 'cc-'.str_repeat('a', 48)];
    }

    private static function memberships(): array
    {
        return [['community' => ['cid' => 2, 'name' => 'Network'], 'participants' => [
            ['mid' => 1, 'pid' => 2, 'name' => 'Local', 'itsyou' => true],
            ['mid' => 2, 'pid' => 3, 'name' => 'Remote', 'itsyou' => false],
        ]]];
    }

    private static function details(string $url): array
    {
        return ['owner' => ['pid' => 2, 'itsyou' => true], 'url' => $url, 'senders' => [['mid' => 1]], 'receivers' => [['mid' => 2, 'pid' => 3, 'cid' => 2, 'itsyou' => false]]];
    }

    private static function jsonResponse(array $body): MockResponse
    {
        return new MockResponse(json_encode($body, JSON_THROW_ON_ERROR), ['response_headers' => ['content-type: application/json']]);
    }
}
