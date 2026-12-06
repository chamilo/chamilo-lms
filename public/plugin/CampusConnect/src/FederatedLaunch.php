<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\PluginBundle\CampusConnect;

use RuntimeException;

/** Opt-in pilot. The receiving LMS must independently verify live enrolment. */
final class FederatedLaunch
{
    public static function enabled(int $portal): bool
    {
        try {
            self::destination($portal);

            return true;
        } catch (RuntimeException) {
            return false;
        }
    }

    private static function destination(int $portal): string
    {
        $url = getenv('CHAMILO_CAMPUSCONNECT_'.$portal.'_LAB_LAUNCH_URL');
        if (false === $url || '' === $url) {
            throw new RuntimeException('Federation is disabled.');
        }

        return LaunchTicket::destination($url);
    }

    /**
     * The mapping file is operator-owned; never use a URL supplied by the browser or catalogue.
     */
    public static function approvedDestination(array $map, string $defaultDestination): string
    {
        $destination = $map['launch_url'] ?? $defaultDestination;
        if (!\is_string($destination)) {
            throw new RuntimeException('Invalid approved federation endpoint.');
        }

        return LaunchTicket::destination($destination);
    }

    public static function checkAssignment(array $assignment, array $route, int $portal, int $student, array $map, string $destination): void
    {
        if ((int) $assignment['id'] !== $route['assignment_id'] || (int) $assignment['access_url_id'] !== $portal
            || $route['access_url_id'] !== $portal || (int) $assignment['student_id'] !== $student || $route['student_id'] !== $student
            || $assignment['ecs_scope'] !== $route['ecs_scope'] || (string) $assignment['resource_id'] !== $route['catalogue_id']
            || (int) $assignment['owner_pid'] !== $route['owner_pid'] || 'submitted' !== $route['state'] || null === $route['membership_id']) {
            throw new RuntimeException('No eligible remote assignment.');
        }
        foreach (['ecs_scope', 'catalogue_id', 'cms_id', 'lecture_id', 'sender_mid', 'receiver_mid', 'community_id', 'owner_pid'] as $field) {
            if ($route[$field] !== $map[$field]) {
                throw new RuntimeException('Approved federation route changed.');
            }
        }
        if (LaunchTicket::origin(LaunchTicket::destination($destination)) !== LaunchTicket::origin($map['course_url'])) {
            throw new RuntimeException('The pilot destination is not approved.');
        }
    }

    public static function issue(EcsClient $client, array $assignment, array $route, int $portal, int $student): array
    {
        $defaultDestination = self::destination($portal);
        $map = RemoteEnrolment::mapping($assignment, RemoteEnrolment::configuredMappings($portal));
        $destination = self::approvedDestination($map, $defaultDestination);
        self::checkAssignment($assignment, $route, $portal, $student, $map, $destination);
        $client->verifyEnrolmentRoute($route);
        $client->verifyCmsCourse($route);
        $details = $client->courseLinkDetails($route['catalogue_id']);
        $course = $client->courseLink($route['catalogue_id']);
        if (!$details['received'] || $details['owned'] || $details['ownerPid'] !== $route['owner_pid']
            || !\in_array($route['sender_mid'], $details['receiverMids'], true) || $course['courseID'] !== $map['course_key']
            || $course['url'] !== $map['course_url'] || 'online' !== $course['status']
            || !\in_array($route['membership_id'], $client->sentMemberships(), true) || !$client->membershipMatches($route['membership_id'], $route)) {
            throw new RuntimeException('Remote assignment is no longer available.');
        }
        $issuers = [];
        foreach ($client->memberships() as $row) {
            if ($row['self'] && $row['mid'] === $route['sender_mid'] && $row['cid'] === $route['community_id'] && $client->assignmentScope($row['pid']) === $route['ecs_scope']) {
                $issuers[] = $row['pid'];
            }
        }
        if (1 !== \count($issuers)) {
            throw new RuntimeException('No unique launch issuer.');
        }
        $claims = LaunchTicket::claims($route, $issuers[0]);
        $proof = bin2hex(random_bytes(32));
        $hash = $client->issueLaunchTicket($claims, $proof, $destination);

        return ['hash' => $hash, 'proof' => $proof, 'destination' => $destination, 'origin' => LaunchTicket::origin($destination)];
    }
}
