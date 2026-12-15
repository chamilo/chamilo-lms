<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\PluginBundle\CampusConnect;

use Chamilo\CoreBundle\Helpers\RowLock;
use Doctrine\DBAL\Connection;
use RuntimeException;

use const FILTER_VALIDATE_URL;

require_once __DIR__.'/CampusConnectSchema.php';

/** Durable outbound requests. ECS delivery is not evidence of remote enrolment. */
final class RemoteEnrolment
{
    public const TABLE = 'plugin_campusconnect_remote_enrolment';
    private const NUMERIC_FIELDS = ['assignment_id', 'access_url_id', 'student_id', 'owner_pid', 'sender_mid', 'receiver_mid', 'community_id'];

    public function __construct(
        private readonly Connection $db
    ) {}

    public function install(): void
    {
        CampusConnectSchema::createRemoteEnrolmentTable($this->db);
    }

    public function available(): bool
    {
        return $this->db->createSchemaManager()->tablesExist([self::TABLE]);
    }

    public function find(int $portal, int $assignment): ?array
    {
        $row = $this->db->fetchAssociative('SELECT * FROM '.self::TABLE.' WHERE access_url_id = ? AND assignment_id = ?', [$portal, $assignment]);
        if (false === $row) {
            return null;
        }
        foreach (self::NUMERIC_FIELDS as $field) {
            $row[$field] = (int) $row[$field];
        }

        return $row;
    }

    /**
     * Explicit operator-owned mappings only. No mappings inferred from arbitrary catalogue URLs.
     */
    public static function mapping(array $assignment, array $mappings): array
    {
        $matches = [];
        foreach ($mappings as $mapping) {
            if (!\is_array($mapping) || ($mapping['ecs_scope'] ?? null) !== $assignment['ecs_scope']
                || ($mapping['catalogue_id'] ?? null) !== (string) $assignment['resource_id']) {
                continue;
            }
            $matches[] = $mapping;
        }
        if (1 !== \count($matches)) {
            throw new RuntimeException('No unique approved CMS course mapping.');
        }
        $map = $matches[0];
        if (!\is_int($map['owner_pid'] ?? null) || $map['owner_pid'] <= 0 || $map['owner_pid'] !== (int) $assignment['owner_pid']
            || !\is_string($map['course_key'] ?? null) || hash('sha256', $map['course_key']) !== $assignment['course_key_hash']
            || !\is_string($map['cms_id'] ?? null) || !preg_match('~\A[1-9][0-9]{0,19}\z~D', $map['cms_id'])
            || !\is_string($map['lecture_id'] ?? null) || !preg_match('~\A[A-Za-z0-9_.:-]{1,255}\z~D', $map['lecture_id'])
            || !\is_string($map['course_url'] ?? null) || !str_starts_with($map['course_url'], 'https://')
            || !filter_var($map['course_url'], FILTER_VALIDATE_URL)) {
            throw new RuntimeException('Invalid approved CMS course mapping.');
        }
        foreach (['sender_mid', 'receiver_mid', 'community_id'] as $key) {
            if (!\is_int($map[$key] ?? null) || $map[$key] <= 0) {
                throw new RuntimeException('Invalid approved CMS route.');
            }
        }
        if ($map['sender_mid'] === $map['receiver_mid']) {
            throw new RuntimeException('Invalid approved CMS route.');
        }

        return $map;
    }

    public static function configuredMappings(int $portal): array
    {
        $file = getenv('CHAMILO_CAMPUSCONNECT_'.$portal.'_ENROLMENT_MAP_FILE');
        if (false === $file || '' === $file) {
            return [];
        }
        if (!is_file($file) || !is_readable($file)) {
            throw new RuntimeException('CMS mapping file is unavailable.');
        }
        $body = @file_get_contents($file, false, null, 0, 32769);
        if (false === $body || \strlen($body) > 32768) {
            throw new RuntimeException('CMS mapping file is invalid.');
        }
        $maps = json_decode($body, true, 16);
        if (!\is_array($maps) || !array_is_list($maps)) {
            throw new RuntimeException('CMS mapping file is invalid.');
        }

        return $maps;
    }

    public static function payload(array $route): array
    {
        if (!\is_string($route['person_id'] ?? null) || !preg_match('~\Acc-[a-f0-9]{48}\z~D', $route['person_id'])
            || !\is_string($route['lecture_id'] ?? null) || !preg_match('~\A[A-Za-z0-9_.:-]{1,255}\z~D', $route['lecture_id'])) {
            throw new RuntimeException('Invalid isolated membership identity.');
        }

        return ['lectureID' => $route['lecture_id'], 'members' => [['personID' => $route['person_id'], 'personIDtype' => 'ecs_loginUID', 'role' => 1]]];
    }

    /**
     * Reserve a durable identity before any POST; an uncertain POST is never retried automatically.
     */
    public function submit(EcsClient $client, array $assignment, array $mappings): void
    {
        $map = self::mapping($assignment, $mappings);
        $portal = (int) $assignment['access_url_id'];
        $id = (int) $assignment['id'];
        $route = [
            'assignment_id' => $id, 'access_url_id' => $portal, 'student_id' => (int) $assignment['student_id'],
            'ecs_scope' => $assignment['ecs_scope'], 'owner_pid' => $map['owner_pid'], 'catalogue_id' => (string) $assignment['resource_id'],
            'cms_id' => $map['cms_id'], 'lecture_id' => $map['lecture_id'], 'sender_mid' => $map['sender_mid'],
            'receiver_mid' => $map['receiver_mid'], 'community_id' => $map['community_id'], 'person_id' => 'cc-'.bin2hex(random_bytes(24)),
            'state' => 'submitting', 'updated_at' => gmdate('Y-m-d H:i:s'),
        ];
        $client->verifyEnrolmentRoute($route);
        $details = $client->courseLinkDetails($route['catalogue_id']);
        $course = $client->courseLink($route['catalogue_id']);
        if (!$details['received'] || $details['owned'] || $details['ownerPid'] !== $route['owner_pid']
            || !\in_array($route['sender_mid'], $details['receiverMids'], true) || $course['courseID'] !== $map['course_key']
            || $course['url'] !== $map['course_url'] || 'online' !== $course['status']) {
            throw new RuntimeException('External course identity or availability changed.');
        }
        $client->verifyCmsCourse($route);
        // Probe the authorised endpoint before recording a write intent.
        $client->sentMemberships();
        $this->db->transactional(function () use ($assignment, $route, $portal, $id): void {
            $current = $this->db->fetchAssociative('SELECT * FROM '.AssignmentStore::TABLE.' WHERE access_url_id = ? AND id = ?'.RowLock::forUpdate($this->db), [$portal, $id]);
            if (false === $current || $current !== $assignment || null !== $this->find($portal, $id)) {
                throw new RuntimeException('Assignment changed or already has a remote request.');
            }
            $this->db->insert(self::TABLE, $route);
        });
        $membership = $client->publishMembership($route);
        if (!$client->membershipMatches($membership, $route)) {
            throw new RuntimeException('ECS membership identity could not be confirmed.');
        }
        $this->transition($route, 'submitted', $membership);
    }

    /**
     * Recover uncertain POSTs by matching the exact persistent identity in the sent resources.
     */
    public function refresh(EcsClient $client, array $route): void
    {
        $client->verifyEnrolmentRoute($route);
        $ids = $client->sentMemberships();
        $membership = $route['membership_id'];
        if (null !== $membership) {
            if (\in_array($membership, $ids, true)) {
                if ('withdrawn' === $route['state'] || 'missing' === $route['state']) {
                    throw new RuntimeException('A previously absent ECS membership reappeared. Manual reconciliation required.');
                }
                if (!$client->membershipMatches($membership, $route)) {
                    throw new RuntimeException('ECS membership identity changed.');
                }

                return;
            }
            if ('withdrawing' === $route['state']) {
                $this->transition($route, 'withdrawn', $membership);
            } elseif ('submitted' === $route['state']) {
                $this->transition($route, 'missing', $membership);
            }

            return;
        }
        if ('submitting' !== $route['state'] || \count($ids) > 30) {
            throw new RuntimeException('Manual reconciliation required.');
        }
        $matches = [];
        $started = microtime(true);
        foreach ($ids as $id) {
            if (microtime(true) - $started > 10) {
                throw new RuntimeException('ECS membership reconciliation timed out.');
            }
            if ($client->membershipMatches($id, $route)) {
                $matches[] = $id;
            }
        }
        if (1 !== \count($matches)) {
            throw new RuntimeException('No unique remote request found. Manual reconciliation required; do not repeat POST.');
        }
        $this->transition($route, 'submitted', $matches[0]);
    }

    public function withdraw(EcsClient $client, array $route): void
    {
        if (!\in_array($route['state'], ['submitted', 'withdrawing', 'missing'], true) || null === $route['membership_id']) {
            throw new RuntimeException('Reconcile the request before withdrawing it.');
        }
        $client->verifyEnrolmentRoute($route);
        $id = $route['membership_id'];
        if ('withdrawing' !== $route['state']) {
            $this->transition($route, 'withdrawing', $id);
            $route['state'] = 'withdrawing';
        }
        if (\in_array($id, $client->sentMemberships(), true)) {
            $client->withdrawMembership($id, $route);
        }
        $this->transition($route, 'withdrawn', $id);
    }

    private function transition(array $route, string $state, string $membership): void
    {
        $changed = $this->db->update(self::TABLE, ['state' => $state, 'membership_id' => $membership, 'updated_at' => gmdate('Y-m-d H:i:s')], [
            'access_url_id' => $route['access_url_id'], 'assignment_id' => $route['assignment_id'], 'state' => $route['state'],
        ]);
        if (1 !== $changed) {
            throw new RuntimeException('Remote request changed concurrently. Refresh before retrying.');
        }
    }
}
