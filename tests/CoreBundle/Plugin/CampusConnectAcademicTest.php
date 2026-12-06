<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Plugin;

use Chamilo\CoreBundle\Entity\AccessUrl;
use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Repository\Node\UserRepository;
use Chamilo\PluginBundle\CampusConnect\AcademicAccess;
use Chamilo\PluginBundle\CampusConnect\AssignmentStore;
use Chamilo\PluginBundle\CampusConnect\EcsClient;
use Chamilo\PluginBundle\CampusConnect\RemoteEnrolment;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\AbstractSchemaManager;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\HttpClient\MockHttpClient;

require_once \dirname(__DIR__, 3).'/public/plugin/CampusConnect/src/AcademicAccess.php';

require_once \dirname(__DIR__, 3).'/public/plugin/CampusConnect/src/AssignmentStore.php';

require_once \dirname(__DIR__, 3).'/public/plugin/CampusConnect/src/EcsClient.php';

require_once \dirname(__DIR__, 3).'/public/plugin/CampusConnect/src/RemoteEnrolment.php';

final class CampusConnectAcademicTest extends TestCase
{
    public function testNonManagerCannotResolveStudents(): void
    {
        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects(self::never())->method('getRepository');
        $actor = $this->createMock(User::class);
        $actor->method('isHRM')->willReturn(false);
        $access = new AcademicAccess($em, $this->createMock(AccessUrl::class), $actor, false);
        self::assertFalse($access->canManage());
        self::assertNull($access->student(12));
        self::assertSame([], $access->students());
    }

    public function testInactiveStudentCannotBeAssignedEvenByAdmin(): void
    {
        $em = $this->createMock(EntityManagerInterface::class);
        $repo = $this->createMock(UserRepository::class);
        $student = $this->createMock(User::class);
        $student->method('isActive')->willReturn(false);
        $repo->method('find')->with(12)->willReturn($student);
        $em->method('getRepository')->with(User::class)->willReturn($repo);
        $em->expects(self::never())->method('createQueryBuilder');
        $access = new AcademicAccess($em, $this->createMock(AccessUrl::class), $this->createMock(User::class), true);
        self::assertNull($access->student(12));
    }

    public function testHiddenAndClosedCoursesCannotBePublished(): void
    {
        foreach ([0 => false, 1 => true, 2 => true, 3 => true, 4 => false] as $visibility => $allowed) {
            $course = $this->createMock(Course::class);
            $course->method('getVisibility')->willReturn($visibility);
            self::assertSame($allowed, AcademicAccess::publishable($course));
        }
    }

    public function testScopeSeparatesParticipantsEndpointsAndCredentialsWithoutUsingPassword(): void
    {
        $http = new MockHttpClient();
        $client = new EcsClient($http, 'https://ecs.example.org', 'a', 'secret');
        self::assertSame($client->assignmentScope(2), (new EcsClient($http, 'https://ecs.example.org/', 'a', 'other'))->assignmentScope(2));
        self::assertNotSame($client->assignmentScope(2), $client->assignmentScope(3));
        self::assertNotSame($client->assignmentScope(2), (new EcsClient($http, 'https://ecs.example.org', 'b', 'secret'))->assignmentScope(2));
        self::assertNotSame($client->assignmentScope(2), (new EcsClient($http, 'https://other.example.org', 'a', 'secret'))->assignmentScope(2));
        self::assertSame(0, $http->getRequestsCount());
    }

    public function testAssignmentStoresOnlyLocalSnapshotAndVerifiedIdentity(): void
    {
        $db = $this->createMock(Connection::class);
        $db->expects(self::once())->method('insert')->with(AssignmentStore::TABLE, self::callback(static function (array $data): bool {
            self::assertSame(1, $data['access_url_id']);
            self::assertSame(12, $data['student_id']);
            self::assertSame(14, $data['assigned_by']);
            self::assertSame('1', $data['resource_id']);
            self::assertSame(3, $data['owner_pid']);
            self::assertSame(hash('sha256', 'AI-101'), $data['course_key_hash']);
            self::assertSame('AI course', $data['course_name']);
            self::assertArrayNotHasKey('url', $data);
            self::assertArrayNotHasKey('password', $data);

            return true;
        }))->willReturn(1);
        self::assertTrue((new AssignmentStore($db))->assign(1, 12, 14, str_repeat('a', 64), '1', ['name' => 'AI course', 'courseID' => 'AI-101', 'url' => 'https://example.org'], ['received' => true, 'owned' => false, 'ownerPid' => 3], 'University Test'));
    }

    public function testOwnedResourceCannotBecomeExternalAssignment(): void
    {
        $db = $this->createMock(Connection::class);
        $db->expects(self::never())->method('insert');
        $this->expectException(RuntimeException::class);
        (new AssignmentStore($db))->assign(1, 12, 14, str_repeat('a', 64), '1', ['name' => 'AI course', 'courseID' => 'AI-101'], ['received' => true, 'owned' => true, 'ownerPid' => 3], 'University Test');
    }

    public function testEmptyAuthorizedStudentSetNeverQueriesAssignments(): void
    {
        $db = $this->createMock(Connection::class);
        $db->expects(self::never())->method('fetchAllAssociative');
        self::assertSame([], (new AssignmentStore($db))->forStudents(1, []));
    }

    public function testRevocationIsScopedToPortalAndStudent(): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('transactional')->willReturnCallback(static fn (callable $callback) => $callback($db));
        $db->expects(self::once())->method('fetchAssociative')->with(self::stringContains('FOR UPDATE'), [1, 7, 12])->willReturn(['id' => 7]);
        $schema = $this->createMock(AbstractSchemaManager::class);
        $schema->method('tablesExist')->with([RemoteEnrolment::TABLE])->willReturn(false);
        $db->method('createSchemaManager')->willReturn($schema);
        $db->expects(self::once())->method('delete')->with(AssignmentStore::TABLE, ['access_url_id' => 1, 'id' => 7, 'student_id' => 12])->willReturn(1);
        self::assertTrue((new AssignmentStore($db))->revoke(1, 7, 12));
    }
}
