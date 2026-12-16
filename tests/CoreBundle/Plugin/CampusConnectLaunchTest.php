<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Plugin;

use Chamilo\PluginBundle\CampusConnect\EcsClient;
use Chamilo\PluginBundle\CampusConnect\FederatedLaunch;
use Chamilo\PluginBundle\CampusConnect\LaunchTicket;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

use const JSON_THROW_ON_ERROR;

require_once \dirname(__DIR__, 3).'/public/plugin/CampusConnect/src/LaunchTicket.php';

require_once \dirname(__DIR__, 3).'/public/plugin/CampusConnect/src/FederatedLaunch.php';

require_once \dirname(__DIR__, 3).'/public/plugin/CampusConnect/src/EcsClient.php';

final class CampusConnectLaunchTest extends TestCase
{
    private const DESTINATION = 'https://localhost:9444/local/campusconnect/chamilo_lab_launch.php';
    private const NOW = 1796500000;
    private const PROOF = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private const HASH = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';

    private static function route(): array
    {
        return ['person_id' => 'cc-'.str_repeat('c', 48), 'membership_id' => '11', 'catalogue_id' => '9', 'cms_id' => '6', 'lecture_id' => 'CMS-101',
            'sender_mid' => 1, 'receiver_mid' => 2, 'community_id' => 2, 'owner_pid' => 3, 'assignment_id' => 3, 'access_url_id' => 1,
            'student_id' => 17, 'ecs_scope' => str_repeat('d', 64), 'state' => 'submitted'];
    }

    private static function ticket(array $claims, int $now): array
    {
        return LaunchTicket::payload($claims, self::PROOF, self::DESTINATION) + ['hash' => self::HASH, 'pid' => 2, 'sov' => gmdate('c', $now), 'eov' => gmdate('c', $now + 65)];
    }

    public function testValidTicketAndProofAreBoundToReceiver(): void
    {
        $claims = LaunchTicket::claims(self::route(), 2);
        $ticket = self::ticket($claims, self::NOW);
        LaunchTicket::validate($ticket, $claims, self::PROOF, self::HASH, self::NOW, self::DESTINATION);
        self::assertSame(self::DESTINATION, $ticket['url']);
        self::assertSame(hash('sha256', self::PROOF), $ticket['proof_hash']);
        self::assertStringNotContainsString(self::PROOF, json_encode($ticket, JSON_THROW_ON_ERROR));
    }

    #[DataProvider('invalidTicketCases')]
    public function testRejectInvalidTicket(string $case): void
    {
        $claims = LaunchTicket::claims(self::route(), 2);
        $ticket = self::ticket($claims, self::NOW);
        $proof = self::PROOF;
        $hash = self::HASH;

        switch ($case) {
            case 'missing realm': unset($ticket['realm']);

                break;

            case 'wrong realm': $ticket['realm'] = str_repeat('d', 64);

                break;

            case 'wrong issuer': $ticket['pid'] = 99;

                break;

            case 'wrong receiver': $ticket['claims']['receiver_mid'] = 99;

                break;

            case 'wrong identity': $ticket['claims']['person_id'] = 'cc-'.str_repeat('e', 48);

                break;

            case 'wrong membership': $ticket['claims']['membership_id'] = '12';

                break;

            case 'wrong destination': $ticket['url'] = 'https://other.example.org';

                break;

            case 'wrong proof': $proof = str_repeat('f', 64);

                break;

            case 'wrong hash': $hash = str_repeat('e', 40);

                break;

            case 'expired': $ticket['sov'] = gmdate('c', self::NOW - 65);
                $ticket['eov'] = gmdate('c', self::NOW);

                break;

            case 'future': $ticket['sov'] = gmdate('c', self::NOW + 1);

                break;

            case 'missing expiry': unset($ticket['eov']);

                break;

            case 'long window': $ticket['eov'] = gmdate('c', self::NOW + 91);

                break;
        }
        $this->expectException(RuntimeException::class);
        LaunchTicket::validate($ticket, $claims, $proof, $hash, self::NOW, self::DESTINATION);
    }

    public static function invalidTicketCases(): iterable
    {
        foreach (['missing realm', 'wrong realm', 'wrong issuer', 'wrong receiver', 'wrong identity', 'wrong membership', 'wrong destination', 'wrong proof', 'wrong hash', 'expired', 'future', 'missing expiry', 'long window'] as $case) {
            yield $case => [$case];
        }
    }

    public function testStudentCannotLaunchAnotherAssignmentOrWithdrawnRequest(): void
    {
        $route = self::route();
        $assignment = ['id' => 3, 'access_url_id' => 1, 'student_id' => 17, 'ecs_scope' => $route['ecs_scope'], 'resource_id' => '9', 'owner_pid' => 3];
        $map = $route + ['course_key' => '3', 'course_url' => 'https://localhost:9444/local/campusconnect/viewcourse.php?id=3'];
        FederatedLaunch::checkAssignment($assignment, $route, 1, 17, $map, self::DESTINATION);
        foreach ([[1, 18, $route], [2, 17, $route], [1, 17, array_replace($route, ['state' => 'withdrawn'])]] as [$portal, $student, $actual]) {
            try {
                FederatedLaunch::checkAssignment($assignment, $actual, $portal, $student, $map, self::DESTINATION);
                self::fail('Unauthorised launch accepted.');
            } catch (RuntimeException) {
                self::assertTrue(true);
            }
        }
    }

    public function testOperatorEndpointMustMatchCourseOrigin(): void
    {
        $route = self::route();
        $assignment = ['id' => 3, 'access_url_id' => 1, 'student_id' => 17, 'ecs_scope' => $route['ecs_scope'], 'resource_id' => '9', 'owner_pid' => 3];
        $map = $route + ['course_key' => '3', 'course_url' => 'https://university.example.org/course/view.php?id=3'];
        FederatedLaunch::checkAssignment($assignment, $route, 1, 17, $map, 'https://university.example.org/launch.php');
        $this->expectException(RuntimeException::class);
        FederatedLaunch::checkAssignment($assignment, $route, 1, 17, $map, 'https://university.example.org:9444/launch.php');
    }

    #[DataProvider('invalidDestinations')]
    public function testRejectUnsafeDestinations(string $url): void
    {
        $this->expectException(RuntimeException::class);
        LaunchTicket::destination($url);
    }

    public static function invalidDestinations(): iterable
    {
        foreach (['http://example.org/launch', 'https://user@example.org/launch', 'https://example.org/launch?next=x', 'https://example.org/launch#x', 'https://example.org/../launch', 'https://example.org//launch', "https://example.org/launch\n", 'https://example.org/%2e%2e/launch'] as $url) {
            yield [$url];
        }
    }

    public function testExplicitMappingEndpointOverridesPortalDefault(): void
    {
        $url = 'https://university.example.org/launch.php';
        self::assertSame(self::DESTINATION, FederatedLaunch::approvedDestination([], self::DESTINATION));
        self::assertSame($url, FederatedLaunch::approvedDestination(['launch_url' => $url], self::DESTINATION));
        $this->expectException(RuntimeException::class);
        FederatedLaunch::approvedDestination(['launch_url' => 'http://university.example.org/launch.php'], self::DESTINATION);
    }

    public function testTokenReservationRejectsReplay(): void
    {
        $dir = sys_get_temp_dir().'/cc-launch-'.bin2hex(random_bytes(12));
        self::assertTrue(mkdir($dir, 0700));
        $marker = $dir.'/'.hash('sha256', self::HASH);

        try {
            LaunchTicket::reserveOnce($dir, self::HASH);
            self::assertFileExists($marker);
            $this->expectException(RuntimeException::class);
            LaunchTicket::reserveOnce($dir, self::HASH);
        } finally {
            if (is_file($marker)) {
                unlink($marker);
            }
            rmdir($dir);
        }
    }

    public function testEcsPostContainsOnlyProofHashAndRoutesToApprovedReceiver(): void
    {
        $claims = LaunchTicket::claims(self::route(), 2);
        $http = new MockHttpClient(static function (string $method, string $url, array $options) use ($claims): MockResponse {
            self::assertSame('POST', $method);
            self::assertSame('https://ecs.example.org/sys/auths', $url);
            self::assertStringContainsString('x-ecsreceivermemberships: 2', strtolower(implode("\n", $options['headers'])));
            self::assertSame(LaunchTicket::payload($claims, self::PROOF, self::DESTINATION), json_decode($options['body'], true, 32, JSON_THROW_ON_ERROR));
            self::assertStringNotContainsString(self::PROOF, $options['body']);

            return new MockResponse(json_encode(self::ticket($claims, time()), JSON_THROW_ON_ERROR), ['http_code' => 201, 'response_headers' => ['content-type: application/json']]);
        });
        $client = new EcsClient($http, 'https://ecs.example.org', 'test', 'test-password');
        self::assertSame(self::HASH, $client->issueLaunchTicket($claims, self::PROOF, self::DESTINATION));
    }
}
