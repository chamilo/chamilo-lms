<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Service\Enrollment;

use Chamilo\CoreBundle\Entity\AccessUrl;
use Chamilo\CoreBundle\Entity\AccessUrlRelCourse;
use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\CourseRelUser;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\SessionRelCourse;
use Chamilo\CoreBundle\Entity\SessionRelCourseRelUser;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Helpers\AccessUrlHelper;
use Chamilo\CoreBundle\Repository\Node\AccessUrlRepository;
use Chamilo\CoreBundle\Repository\SessionRepository;
use CourseManager;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Symfony\Component\HttpFoundation\Request;
use Throwable;

use const FILTER_VALIDATE_INT;

/**
 * Optional, additive learner enrollment during administrator-driven account creation.
 * The caller must enforce ROLE_ADMIN and validate the new user's explicit learner role.
 */
final readonly class UserCreationEnrollmentService
{
    public function __construct(
        private EntityManagerInterface $em,
        private AccessUrlHelper $accessUrlHelper,
        private AccessUrlRepository $accessUrlRepository,
        private LoggerInterface $logger,
        private SessionRepository $sessionRepository,
        private SessionSubscriptionWriter $sessionSubscriptions,
    ) {}

    public function resolveUrl(User $actor, Request $request): ?AccessUrl
    {
        $url = $this->accessUrlHelper->getCurrent();
        if (null === $url || $url->isLoginOnly() || !$this->accessUrlRepository->isUrlActiveForUser($url, $actor)) {
            return null;
        }

        // AccessUrlHelper has a main-portal fallback; that is not sufficient to
        // authorize enrollment on an unknown host in a multi-URL installation.
        if ($this->accessUrlHelper->isMultiple() && (rtrim($url->getUrl(), '/') !== $request->getSchemeAndHttpHost() || $url->getId() !== api_get_current_access_url_id())) {
            return null;
        }

        return $url;
    }

    /**
     * @param list<int>|null $courseIds
     * @param list<int>|null $sessionIds
     *
     * @return array{courses: list<array{value: int, label: string}>, sessions: list<array{value: int, label: string}>}
     */
    public function getOptions(AccessUrl $url, ?array $courseIds = null, ?array $sessionIds = null): array
    {
        $courseQuery = $this->em->createQueryBuilder()
            ->select('DISTINCT c.id AS value, c.title AS title, c.code AS code')
            ->from(Course::class, 'c')
            ->innerJoin('c.urls', 'cu')
            ->where('cu.url = :url')
            ->setParameter('url', $url->getId(), Types::INTEGER)
            ->orderBy('c.title', 'ASC')
            ->addOrderBy('c.id', 'ASC')
        ;
        if (null !== $courseIds && [] !== $courseIds) {
            $courseQuery->andWhere('c.id IN (:courseIds)')->setParameter('courseIds', $courseIds);
        }
        $courses = [] === $courseIds ? [] : $courseQuery->getQuery()->getArrayResult();

        // A session enrollment adds the learner to every course in it. Exclude
        // sessions containing a course not assigned to the current portal as well.
        $sessionQuery = $this->em->createQueryBuilder()
            ->select('DISTINCT s.id AS value, s.title AS label')
            ->from(Session::class, 's')
            ->innerJoin('s.urls', 'su')
            ->where('su.url = :url')
            ->andWhere('NOT EXISTS (SELECT sc.id FROM '.SessionRelCourse::class.' sc WHERE sc.session = s AND NOT EXISTS (SELECT ac.id FROM '.AccessUrlRelCourse::class.' ac WHERE ac.url = :url AND ac.course = sc.course))')
            ->setParameter('url', $url->getId(), Types::INTEGER)
            ->orderBy('s.title', 'ASC')
            ->addOrderBy('s.id', 'ASC')
        ;
        if (null !== $sessionIds && [] !== $sessionIds) {
            $sessionQuery->andWhere('s.id IN (:sessionIds)')->setParameter('sessionIds', $sessionIds);
        }
        $sessions = [] === $sessionIds ? [] : $sessionQuery->getQuery()->getArrayResult();

        return [
            'courses' => array_map(static fn (array $row): array => [
                'value' => (int) $row['value'],
                'label' => $row['title'].' ('.$row['code'].')',
            ], $courses),
            'sessions' => array_map(static fn (array $row): array => [
                'value' => (int) $row['value'],
                'label' => $row['label'],
            ], $sessions),
        ];
    }

    /**
     * @return list<int>|null null indicates malformed input
     */
    public function readIds(mixed $values): ?array
    {
        if (!\is_array($values) || !array_is_list($values)) {
            return null;
        }

        $ids = [];
        foreach ($values as $value) {
            if ((!\is_string($value) && !\is_int($value)) || false === ($id = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]))) {
                return null;
            }
            $ids[$id] = $id;
        }

        return array_values($ids);
    }

    /**
     * @param list<int> $courseIds
     * @param list<int> $sessionIds
     *
     * @return list<array{type: string, id: int, label: string}>|null null if any target is unavailable
     */
    public function validateSelection(AccessUrl $url, array $courseIds, array $sessionIds): ?array
    {
        $options = $this->getOptions($url, $courseIds, $sessionIds);
        $targets = [];
        foreach (['course' => $courseIds, 'session' => $sessionIds] as $type => $ids) {
            $labels = array_column($options[$type.'s'], 'label', 'value');
            foreach ($ids as $id) {
                if (!isset($labels[$id])) {
                    return null;
                }
                $targets[] = ['type' => $type, 'id' => $id, 'label' => $labels[$id]];
            }
        }

        return $targets;
    }

    /**
     * The account has already been created. Keep successful enrollments and report
     * failed or uncertain targets, including failures during notification delivery.
     *
     * @param list<array{type: string, id: int, label: string}> $targets
     *
     * @return list<array{type: string, id: int, label: string}>
     */
    public function enroll(int $userId, AccessUrl $url, array $targets): array
    {
        $errors = [];
        foreach ($targets as $target) {
            try {
                $user = $this->em->find(User::class, $userId);
                if (!$user instanceof User || !$this->accessUrlRepository->isUrlActiveForUser($url, $user)) {
                    throw new RuntimeException('New user is not registered on the enrollment portal.');
                }

                $id = $target['id'];
                // Recheck membership after account creation and its event listeners.
                $isCourse = 'course' === $target['type'];
                if (null === $this->validateSelection($url, $isCourse ? [$id] : [], $isCourse ? [] : [$id])) {
                    throw new RuntimeException('Enrollment target is no longer available on this portal.');
                }

                if ('course' === $target['type']) {
                    if (0 !== api_get_session_id()) {
                        throw new RuntimeException('Unexpected session context for direct enrollment.');
                    }
                    // A user-created listener may have already enrolled the new learner.
                    $course = $this->em->find(Course::class, $id);
                    if (!$course instanceof Course) {
                        throw new RuntimeException('Course no longer exists.');
                    }
                    if ($course->hasUserAsStudent($user)) {
                        continue;
                    }
                    $result = CourseManager::subscribeUser($userId, $id, CourseRelUser::STUDENT, 0, 0, true, ['result' => true, 'flash' => false, 'emails' => true]);
                    if (!\is_array($result) || empty($result['ok'])) {
                        throw new RuntimeException('Course enrollment was refused.');
                    }
                } else {
                    // The students already in the session stay in it.
                    // Register the learner in all session courses, just like the administration screen.
                    if (!$this->sessionSubscriptions->subscribeStudents($id, [$userId])) {
                        throw new RuntimeException('Session enrollment was refused.');
                    }
                    // The legacy method returns true even if an individual course
                    // insertion was skipped; verify every required relation as well.
                    $missing = $this->em->createQueryBuilder()
                        ->select('COUNT(sc.id)')
                        ->from(SessionRelCourse::class, 'sc')
                        ->where('IDENTITY(sc.session) = :sessionId')
                        ->andWhere('NOT EXISTS (SELECT scu.id FROM '.SessionRelCourseRelUser::class.' scu WHERE scu.session = sc.session AND scu.course = sc.course AND IDENTITY(scu.user) = :userId AND scu.status = :status)')
                        ->setParameter('sessionId', $id)
                        ->setParameter('userId', $userId)
                        ->setParameter('status', Session::STUDENT)
                        ->getQuery()
                        ->getSingleScalarResult()
                    ;
                    if (!$this->sessionRepository->isStudentInSession($id, $userId) || 0 !== (int) $missing) {
                        throw new RuntimeException('Session enrollment could not be confirmed.');
                    }
                }
            } catch (Throwable $exception) {
                $this->logger->error('Could not complete an enrollment for a newly created user.', [
                    'userId' => $userId,
                    'targetType' => $target['type'],
                    'targetId' => $target['id'],
                    'exception' => $exception,
                ]);
                $errors[] = $target;
            }
        }

        return $errors;
    }
}
