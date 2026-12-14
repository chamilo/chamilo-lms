<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\PluginBundle\CampusConnect;

use Chamilo\CoreBundle\Helpers\RowLock;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\ParameterType;
use RuntimeException;

require_once __DIR__.'/CampusConnectSchema.php';

/** Local academic assignments only; not remote enrolments or access grants. */
final class AssignmentStore
{
    public const TABLE = 'plugin_campusconnect_assignment';

    public function __construct(
        private readonly Connection $db
    ) {}

    public function install(): void
    {
        CampusConnectSchema::createAssignmentTable($this->db);
    }

    public function available(): bool
    {
        return $this->db->createSchemaManager()->tablesExist([self::TABLE]);
    }

    public function assign(int $portal, int $student, int $actor, string $scope, string $id, array $course, array $details, string $institution): bool
    {
        if ($portal <= 0 || $student <= 0 || $actor <= 0 || !preg_match('~\A[a-f0-9]{64}\z~D', $scope)
            || !preg_match('~\A[1-9][0-9]{0,19}\z~D', $id) || !$details['received'] || $details['owned']
            || $details['ownerPid'] <= 0 || '' === trim($course['courseID'])) {
            throw new RuntimeException('Invalid local assignment.');
        }
        $key = hash('sha256', $course['courseID']);

        try {
            $this->db->insert(self::TABLE, [
                'access_url_id' => $portal,
                'student_id' => $student,
                'assigned_by' => $actor,
                'ecs_scope' => $scope,
                'resource_id' => $id,
                'owner_pid' => $details['ownerPid'],
                'course_key_hash' => $key,
                'course_name' => mb_substr($course['name'], 0, 1024, 'UTF-8'),
                'institution_name' => mb_substr($institution, 0, 255, 'UTF-8'),
                'assigned_at' => gmdate('Y-m-d H:i:s'),
            ]);
        } catch (UniqueConstraintViolationException) {
            // A concurrent submission may have created the same assignment. Never overwrite a different identity.
            $existing = $this->db->fetchAssociative('SELECT owner_pid, course_key_hash FROM '.self::TABLE.' WHERE access_url_id = ? AND student_id = ? AND ecs_scope = ? AND resource_id = ?', [$portal, $student, $scope, $id]);
            if (false === $existing || (int) $existing['owner_pid'] !== $details['ownerPid'] || $existing['course_key_hash'] !== $key) {
                throw new RuntimeException('Assignment identity conflict.');
            }

            return false;
        }

        return true;
    }

    public function find(int $portal, int $id): array|false
    {
        return $this->db->fetchAssociative('SELECT * FROM '.self::TABLE.' WHERE access_url_id = ? AND id = ?', [$portal, $id]);
    }

    /**
     * @param list<int> $studentIds
     */
    public function forStudents(int $portal, array $studentIds): array
    {
        if ([] === $studentIds) {
            return [];
        }

        return $this->db->fetchAllAssociative('SELECT * FROM '.self::TABLE.' WHERE access_url_id = ? AND student_id IN (?) ORDER BY id DESC LIMIT 201', [$portal, $studentIds], [ParameterType::INTEGER, ArrayParameterType::INTEGER]);
    }

    public function revoke(int $portal, int $id, int $student): bool
    {
        return $this->db->transactional(function () use ($portal, $id, $student): bool {
            $row = $this->db->fetchAssociative('SELECT id FROM '.self::TABLE.' WHERE access_url_id = ? AND id = ? AND student_id = ?'.RowLock::forUpdate($this->db), [$portal, $id, $student]);
            if (false === $row) {
                return false;
            }
            $remote = new RemoteEnrolment($this->db);
            if ($remote->available() && null !== $remote->find($portal, $id)) {
                throw new RuntimeException('A remote request exists; retain the local assignment for reconciliation.');
            }

            return 1 === $this->db->delete(self::TABLE, ['access_url_id' => $portal, 'id' => $id, 'student_id' => $student]);
        });
    }
}
