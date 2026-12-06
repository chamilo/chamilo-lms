<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Command;

use DateTimeImmutable;
use Doctrine\DBAL\ArrayParameterType;
use Exception;
use RuntimeException;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;

/**
 * Filters shared by the commands that soft-delete or permanently delete learner accounts by first name
 * (chamilo:soft-delete-users, chamilo:purge-users). Administrators are never matched.
 */
trait UserNameFilterTrait
{
    private const int USER_STATUS_STUDENT = 5;

    protected function addUserNameFilterOptions(): void
    {
        $this
            ->addOption('firstname-contains', null, InputOption::VALUE_REQUIRED, 'Term the first name must contain (required).')
            ->addOption('registered-after', null, InputOption::VALUE_REQUIRED, 'Only accounts created at or after this date/time (e.g. "2026-12-04 00:00").')
            ->addOption('registered-before', null, InputOption::VALUE_REQUIRED, 'Only accounts created at or before this date/time.')
            ->addOption('never-logged-in', null, InputOption::VALUE_NONE, 'Only accounts that have never logged in.')
        ;
    }

    /**
     * @param int[] $activeValues values of user.active the accounts must have
     *
     * @return array{0: string, 1: array<string, mixed>, 2: array<string, mixed>} where clause, params, param types
     */
    protected function buildUserNameFilter(InputInterface $input, array $activeValues): array
    {
        $term = trim((string) $input->getOption('firstname-contains'));
        if ('' === $term) {
            throw new RuntimeException('--firstname-contains is required and cannot be empty.');
        }

        $where = [
            'u.firstname LIKE :term',
            'u.active IN (:activeValues)',
            'u.status = :student',
            // Never touch administrators, whatever their legacy status says.
            "u.roles NOT LIKE '%ADMIN%'",
        ];
        $params = [
            'term' => '%'.addcslashes($term, '%_\\').'%',
            'activeValues' => $activeValues,
            'student' => self::USER_STATUS_STUDENT,
        ];
        $types = ['activeValues' => ArrayParameterType::INTEGER];

        foreach (['registered-after' => ['>=', 'after'], 'registered-before' => ['<=', 'before']] as $option => [$operator, $key]) {
            $raw = $input->getOption($option);
            if (null === $raw || '' === trim((string) $raw)) {
                continue;
            }

            try {
                $date = new DateTimeImmutable((string) $raw);
            } catch (Exception) {
                throw new RuntimeException(\sprintf('--%s: "%s" is not a valid date.', $option, $raw));
            }
            $where[] = 'u.created_at '.$operator.' :'.$key;
            $params[$key] = $date->format('Y-m-d H:i:s');
        }

        if ((bool) $input->getOption('never-logged-in')) {
            $where[] = 'u.last_login IS NULL';
        }

        return [implode(' AND ', $where), $params, $types];
    }
}
