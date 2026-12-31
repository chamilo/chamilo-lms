<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Service\Assignment;

use Chamilo\CoreBundle\Helpers\RowLock;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\CourseBundle\Entity\CAssignment;
use Chamilo\CourseBundle\Repository\CAssignmentRepository;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

final readonly class AssignmentSubmissionLimit
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private SettingsManager $settingsManager,
        private CAssignmentRepository $assignmentRepository,
    ) {}

    public static function effectiveLimit(int $assignmentLimit, bool $singleSubmission): int
    {
        return $singleSubmission ? 1 : $assignmentLimit;
    }

    public function count(CAssignment $assignment, int $userId): int
    {
        return (int) $this->entityManager->getConnection()->fetchOne(
            "SELECT COUNT(iid) FROM c_assignment WHERE parent_id = ? AND user_id = ? AND filetype = 'file' AND active IN (0, 1)",
            [(int) $assignment->getIid(), $userId],
        );
    }

    /**
     * With work.assignment_prevent_duplicate_upload, a file name is only accepted once in each assignment.
     */
    public function assertNotDuplicated(CAssignment $assignment, string $filename): void
    {
        if ('true' === $this->settingsManager->getSetting('work.assignment_prevent_duplicate_upload', true)
            && $this->assignmentRepository->hasSubmissionNamed($assignment, $filename)
        ) {
            throw new UnprocessableEntityHttpException('You have already sent this file or another file with the same name. Please make sure you only upload each file once.');
        }
    }

    /**
     * Serialize submission creation against the parent row, including mobile and legacy callers.
     * The callback must flush the new submission before returning. Locking reads avoid a stale
     * snapshot on MySQL/MariaDB when a concurrent request has just committed a submission.
     */
    public function save(CAssignment $assignment, int $userId, callable $persist): mixed
    {
        $assignmentId = (int) $assignment->getIid();
        $single = 'true' === $this->settingsManager->getSetting('work.allow_only_one_assignment_per_user');

        return $this->entityManager->getConnection()->transactional(
            static function (Connection $connection) use ($assignmentId, $userId, $single, $persist): mixed {
                if (false === $connection->fetchOne(
                    "SELECT iid FROM c_assignment WHERE iid = ? AND filetype = 'folder'".RowLock::forUpdate($connection),
                    [$assignmentId]
                )) {
                    throw new NotFoundHttpException('Assignment not found.');
                }

                $configuredLimit = (int) $connection->fetchOne(
                    'SELECT max_submissions FROM c_assignment_settings WHERE publication_id = ?'.RowLock::forUpdate($connection),
                    [$assignmentId]
                );
                $limit = self::effectiveLimit($configuredLimit, $single);
                if ($limit > 0) {
                    $ids = $connection->fetchFirstColumn(
                        "SELECT iid FROM c_assignment WHERE parent_id = ? AND user_id = ? AND filetype = 'file' AND active IN (0, 1)".RowLock::forUpdate($connection),
                        [$assignmentId, $userId]
                    );
                    if (\count($ids) >= $limit) {
                        throw new AccessDeniedHttpException('You have reached the maximum number of submissions.');
                    }
                }

                return $persist();
            }
        );
    }
}
