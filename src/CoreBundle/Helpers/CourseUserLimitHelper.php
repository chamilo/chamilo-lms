<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Helpers;

use BuyCoursesPlugin;
use Chamilo\CoreBundle\Entity\CourseRelUser;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\SessionRelCourseRelUser;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Limit of users per course: platform.hosting_limit_users_per_course, or the one bought with the BuyCourses
 * plugin. The users of the course and those of its sessions count, once each.
 */
final class CourseUserLimitHelper
{
    // The HR managers of a course do not count.
    private const int RELATION_TYPE_HRM = 1;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly SettingsManager $settingsManager,
        private readonly TranslatorInterface $translator,
    ) {}

    /**
     * @return int 0 when there is no limit
     */
    public function getLimit(int $courseId): int
    {
        $limit = $courseId > 0 && class_exists(BuyCoursesPlugin::class)
            ? BuyCoursesPlugin::create()->getEffectiveUsersPerCourseLimitForCourse($courseId)
            : $this->settingsManager->getSetting('platform.hosting_limit_users_per_course', true);

        return max(0, (int) $limit);
    }

    public function countStudents(int $courseId): int
    {
        if ($courseId <= 0) {
            return 0;
        }

        return \count($this->mergeIds(
            $this->courseUsers($courseId)->andWhere('r.status = :status')->setParameter('status', CourseRelUser::STUDENT),
            $this->sessionUsers($courseId)->andWhere('r.status = :status')->setParameter('status', Session::STUDENT)
        ));
    }

    /**
     * Whether the course would go over its limit with these users. Those already in it take no new place.
     *
     * @param array<int> $userIds
     * @param int        $newAccounts users to add to them, whose account does not exist yet
     */
    public function wouldExceed(int $courseId, array $userIds, int $newAccounts = 0): bool
    {
        $limit = $this->getLimit($courseId);
        $userIds = array_filter(array_unique(array_map('intval', $userIds)), static fn (int $id): bool => $id > 0);
        if ($limit <= 0 || $courseId <= 0 || ([] === $userIds && $newAccounts <= 0)) {
            return false;
        }

        $already = [] === $userIds ? [] : $this->mergeIds(
            $this->courseUsers($courseId)->andWhere('r.user IN (:users)')->setParameter('users', $userIds),
            $this->sessionUsers($courseId)->andWhere('r.user IN (:users)')->setParameter('users', $userIds)
        );
        $newUsers = \count($userIds) - \count($already) + $newAccounts;

        return $newUsers > 0 && $this->countStudents($courseId) + $newUsers > $limit;
    }

    public function getExceededMessage(int $courseId = 0): string
    {
        if ($courseId > 0 && class_exists(BuyCoursesPlugin::class)) {
            return (string) BuyCoursesPlugin::create()->getUsersPerCourseLimitMessage($courseId);
        }

        $limit = $this->getLimit($courseId);

        return $limit > 0
            ? \sprintf($this->translator->trans('This operation would exceed the limit of %d users allowed for this course.'), $limit)
            : $this->translator->trans('This operation would exceed the allowed user limit for the selected course.');
    }

    private function courseUsers(int $courseId): QueryBuilder
    {
        return $this->entityManager->createQueryBuilder()
            ->select('IDENTITY(r.user)')
            ->from(CourseRelUser::class, 'r')
            ->where('r.course = :course')
            ->andWhere('r.relationType <> :relationType')
            ->setParameter('course', $courseId)
            ->setParameter('relationType', self::RELATION_TYPE_HRM)
        ;
    }

    private function sessionUsers(int $courseId): QueryBuilder
    {
        return $this->entityManager->createQueryBuilder()
            ->select('IDENTITY(r.user)')
            ->from(SessionRelCourseRelUser::class, 'r')
            ->where('r.course = :course')
            ->setParameter('course', $courseId)
        ;
    }

    /**
     * @return array<int>
     */
    private function mergeIds(QueryBuilder $courseUsers, QueryBuilder $sessionUsers): array
    {
        return array_unique(array_map('intval', array_merge(
            $courseUsers->getQuery()->getSingleColumnResult(),
            $sessionUsers->getQuery()->getSingleColumnResult()
        )));
    }
}
