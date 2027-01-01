<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Controller\Admin;

use Chamilo\CoreBundle\Entity\AccessUrlRelSession;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\SessionRelCourse;
use Chamilo\CoreBundle\Entity\SessionRelUser;
use Chamilo\CoreBundle\Event\AbstractEvent;
use Chamilo\CoreBundle\Event\Events;
use Chamilo\CoreBundle\Event\SessionDeletedEvent;
use Chamilo\CoreBundle\Helpers\AccessUrlHelper;
use Chamilo\CoreBundle\Service\Session\SessionDuplicator;
use Chamilo\CoreBundle\Service\Session\SessionListSearch;
use Chamilo\CoreBundle\Service\Session\SessionRefusedException;
use Chamilo\CoreBundle\Service\Session\SessionReportExporter;
use Chamilo\CoreBundle\Settings\SettingsManager;
use DateTime;
use DateTimeZone;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use InvalidArgumentException;
use RuntimeException;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\ExpressionLanguage\Expression;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Throwable;

#[IsGranted(new Expression('is_granted("ROLE_ADMIN") or is_granted("ROLE_SESSION_MANAGER")'))]
#[Route('/admin/session-list-data')]
class SessionListController extends AbstractController
{
    private const array ALLOWED_SORT_FIELDS = [
        'title' => 's.title',
        'categoryName' => 'sc.title',
        'displayStartDate' => 's.displayStartDate',
        'displayEndDate' => 's.displayEndDate',
        'nbrUsers' => 's.nbrUsers',
        'position' => 's.position',
        'visibility' => 's.visibility',
        'status' => 's.status',
    ];

    private const array VISIBILITY_LABELS = [
        Session::READ_ONLY => 'Read only',
        Session::VISIBLE => 'Visible',
        Session::INVISIBLE => 'Invisible',
        Session::AVAILABLE => 'Available',
        Session::LIST_ONLY => 'List only',
    ];

    private const array STATUS_LABELS = [
        Session::STATUS_PLANNED => 'Planned',
        Session::STATUS_PROGRESS => 'In progress',
        Session::STATUS_FINISHED => 'Finished',
        Session::STATUS_CANCELLED => 'Cancelled',
        Session::STATUS_UNKNOWN => 'Unknown',
    ];

    private const array ALLOWED_LIST_TYPES = [
        'all',
        'active',
        'close',
        'custom',
        'replication',
    ];

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly SettingsManager $settingsManager,
        private readonly EventDispatcherInterface $eventDispatcher,
        private readonly AccessUrlHelper $accessUrlHelper,
        private readonly SessionListSearch $sessionListSearch,
    ) {}

    private function resolvePlatformTimezone(): DateTimeZone
    {
        $tz = (string) ($this->settingsManager->getSetting('platform.timezone', false, 'timezones') ?? '');

        try {
            return new DateTimeZone('' !== $tz ? $tz : 'UTC');
        } catch (Throwable) {
            return new DateTimeZone('UTC');
        }
    }

    private function formatSessionDate(?DateTime $date, DateTimeZone $tz): ?string
    {
        if (null === $date) {
            return null;
        }

        return (clone $date)->setTimezone($tz)->format('Y-m-d H:i');
    }

    #[Route('', name: 'admin_session_list_data', methods: ['GET'])]
    public function list(Request $request): JsonResponse
    {
        $page = max(1, (int) $request->query->get('page', '1'));
        $limit = max(1, min(200, (int) $request->query->get('limit', '20')));
        $keyword = trim((string) $request->query->get('keyword', ''));
        $categoryFilter = $request->query->get('category');
        $courseFilter = $request->query->getInt('course');
        $tz = $this->resolvePlatformTimezone();

        try {
            $search = $this->sessionListSearch->parse((string) $request->query->get('filters', ''));
            $matchingIds = [] !== $search['rules'] ? $this->sessionListSearch->findSessionIds($search, $tz) : null;
        } catch (InvalidArgumentException $e) {
            return $this->json(['error' => $e->getMessage()], 400);
        }

        $defaultListType = (string) $this->settingsManager->getSetting('session.default_session_list_view', true);

        if (!\in_array($defaultListType, self::ALLOWED_LIST_TYPES, true)) {
            $defaultListType = 'all';
        }

        $listType = (string) $request->query->get('listType', '');

        if (!\in_array($listType, self::ALLOWED_LIST_TYPES, true)) {
            $listType = $defaultListType;
        }

        $defaultSortField = 'custom' === $listType ? 'displayStartDate' : 'title';
        $defaultSortOrder = 'custom' === $listType ? 'DESC' : 'ASC';
        $sortField = (string) $request->query->get('sortField', $defaultSortField);
        $sortOrder = 'DESC' === strtoupper((string) $request->query->get('sortOrder', $defaultSortOrder)) ? 'DESC' : 'ASC';

        $allowOrder = 'true' === $this->settingsManager->getSetting('session.session_list_order', true);

        // When manual ordering is enabled and the default sort is active, sort by position instead
        if ($allowOrder && 'title' === $sortField) {
            $sortField = 'position';
        }
        $dqlSortField = self::ALLOWED_SORT_FIELDS[$sortField] ?? 's.title';

        $qb = $this->em->createQueryBuilder()
            ->from(Session::class, 's')
            ->leftJoin('s.category', 'sc')
        ;

        $this->applyListTypeFilter($qb, $listType);

        // With several access URLs, only list the sessions of the current one, as the legacy list did
        if ($this->accessUrlHelper->isMultiple()) {
            $accessUrlId = $this->accessUrlHelper->getCurrentId();
            if (-1 !== $accessUrlId) {
                $qb->andWhere(
                    'EXISTS (SELECT 1 FROM '.AccessUrlRelSession::class.' aurs WHERE aurs.session = s AND aurs.url = :accessUrlId)'
                )
                    ->setParameter('accessUrlId', $accessUrlId)
                ;
            }
        }

        // Keyword search
        if ('' !== $keyword) {
            $qb->andWhere('(s.title LIKE :kw OR sc.title LIKE :kw)')
                ->setParameter('kw', '%'.$keyword.'%')
            ;
        }

        // Category filter
        if (null !== $categoryFilter && '' !== $categoryFilter) {
            $qb->andWhere('sc.id = :catId')
                ->setParameter('catId', (int) $categoryFilter)
            ;
        }

        // Course filter
        if ($courseFilter > 0) {
            $qb->andWhere('EXISTS (SELECT 1 FROM '.SessionRelCourse::class.' src WHERE src.session = s AND src.course = :courseId)')
                ->setParameter('courseId', $courseFilter, Types::INTEGER)
            ;
        }

        // Advanced search
        if (null !== $matchingIds) {
            $qb->andWhere('s.id IN (:matchingIds)')
                ->setParameter('matchingIds', $matchingIds ?: [0], ArrayParameterType::INTEGER)
            ;
        }

        // Session admin restriction: only show the sessions they manage, unless the platform
        // lets session admins manage all of them
        $managesAllSessions = 'true' === $this->settingsManager->getSetting(
            'session.allow_session_admins_to_manage_all_sessions',
            true
        );

        if (!$this->isGranted('ROLE_ADMIN') && !$managesAllSessions) {
            $user = $this->getUser();
            $qb->join('s.users', 'sru')
                ->andWhere('sru.user = :currentUser')
                ->andWhere('sru.relationType = :sessionAdminType')
                ->setParameter('currentUser', $user->getId(), Types::INTEGER)
                ->setParameter('sessionAdminType', Session::SESSION_ADMIN)
            ;
        }

        // Count – when GROUP BY / HAVING is active (replication tab), we must
        // count the number of groups rather than a plain COUNT aggregate.
        $countQb = clone $qb;
        if (!empty($countQb->getDQLPart('groupBy'))) {
            $total = \count($countQb->select('s.id')->getQuery()->getSingleColumnResult());
        } else {
            $total = (int) $countQb->select('COUNT(s.id)')->getQuery()->getSingleScalarResult();
        }

        // Data query
        $dataQb = (clone $qb)
            ->select(
                's.id',
                's.title',
                's.displayStartDate',
                's.displayEndDate',
                's.visibility',
                's.nbrUsers',
                's.status',
                's.parentId',
                's.daysToNewRepetition',
                'sc.title AS categoryName',
            )
            ->orderBy($dqlSortField, $sortOrder)
            ->setFirstResult(($page - 1) * $limit)
            ->setMaxResults($limit)
        ;

        $rows = $dataQb->getQuery()->getArrayResult();

        $sessionIds = array_column($rows, 'id');
        $overviewIds = [];
        if ($sessionIds) {
            $overviewIds = array_fill_keys($this->em->createQueryBuilder()
                ->select('DISTINCT s.id')->from(Session::class, 's')
                ->innerJoin('s.urls', 'portal')
                ->where('s.id IN (:ids) AND portal.url = :portal')
                ->setParameter('ids', $sessionIds, ArrayParameterType::INTEGER)
                ->setParameter('portal', $this->accessUrlHelper->getCurrentId())
                ->getQuery()->getSingleColumnResult(), true);
        }
        $showCountUsers = 'true' === $this->settingsManager->getSetting('session.session_list_show_count_users', true);

        $studentCountMap = [];
        $usersLangMap = [];
        $tutorsMap = [];
        if ($showCountUsers) {
            $studentCountMap = $this->getStudentCountBySessionIds($sessionIds);
            $usersLangMap = $this->getUsersLangBySessionIds($sessionIds);
            $tutorsMap = $this->getTutorsBySessionIds($sessionIds);
        }
        $searchedColumns = $this->sessionListSearch->getSearchedColumns($search, $sessionIds);

        $items = [];
        foreach ($rows as $row) {
            $item = [
                'id' => $row['id'],
                'modernOverview' => isset($overviewIds[$row['id']]),
                'title' => $row['title'],
                'categoryName' => $row['categoryName'] ?? '',
                'displayStartDate' => $this->formatSessionDate($row['displayStartDate'], $tz),
                'displayEndDate' => $this->formatSessionDate($row['displayEndDate'], $tz),
                'visibility' => $row['visibility'],
                'visibilityLabel' => self::VISIBILITY_LABELS[$row['visibility']] ?? 'Unknown',
                'status' => $row['status'],
                'statusLabel' => self::STATUS_LABELS[$row['status']] ?? 'Unknown',
                'parentId' => $row['parentId'],
                'usersLang' => $usersLangMap[$row['id']] ?? [],
                'extraFields' => $searchedColumns['values'][$row['id']] ?? [],
            ];

            if ($showCountUsers) {
                $item['nbrUsers'] = $studentCountMap[$row['id']] ?? 0;
                $item['usersLang'] = $usersLangMap[$row['id']] ?? [];
                $item['tutors'] = $tutorsMap[$row['id']] ?? [];
            }

            // For replication tab, mark child sessions
            if ('replication' === $listType && null !== $row['parentId']) {
                $item['isChild'] = true;
            }

            $items[] = $item;
        }

        // For replication tab, fetch child sessions for each parent
        if ('replication' === $listType) {
            $items = $this->enrichWithChildSessions($items, $showCountUsers);
        }

        $isPlatformAdmin = $this->isGranted('ROLE_ADMIN');

        $hideSearch = 'true' === $this->settingsManager->getSetting('session.hide_search_form_in_session_list', true);
        $allowCopyWithContent = 'true' === $this->settingsManager->getSetting('session.duplicate_specific_session_content_on_session_copy', true);

        return $this->json([
            'items' => $items,
            'showCountUsers' => $showCountUsers,
            'hideSearch' => $hideSearch,
            'allowCopyWithContent' => $allowCopyWithContent,
            'allowOrder' => $allowOrder,
            'total' => $total,
            'defaultListType' => $defaultListType,
            'currentListType' => $listType,
            'searchFields' => $hideSearch ? [] : $this->sessionListSearch->getFields(),
            'extraFieldColumns' => $searchedColumns['columns'],
            'statusLabels' => self::STATUS_LABELS,
            'visibilityLabels' => self::VISIBILITY_LABELS,
            'viewer' => [
                'isPlatformAdmin' => $isPlatformAdmin,
            ],
        ]);
    }

    #[Route('-action', name: 'admin_session_list_action', methods: ['POST'])]
    public function action(
        Request $request,
        SessionDuplicator $sessionDuplicator,
        SessionReportExporter $sessionReportExporter
    ): Response {
        $action = (string) $request->request->get('action', '');
        $sessionIds = $request->request->all('sessionIds');
        $isPlatformAdmin = $this->isGranted('ROLE_ADMIN');

        // Reorder doesn't use sessionIds — handle it before the check
        if ('reorder' === $action) {
            if (!$isPlatformAdmin) {
                return $this->json(['error' => 'Only platform admins can reorder sessions.'], 403);
            }
            if ('true' !== $this->settingsManager->getSetting('session.session_list_order', true)) {
                return $this->json(['error' => 'Session ordering is not enabled.'], 400);
            }

            $orderData = $request->request->all('order');
            if (empty($orderData)) {
                return $this->json(['error' => 'No order data provided.'], 400);
            }

            $conn = $this->em->getConnection();
            foreach ($orderData as $entry) {
                $sessionId = (int) ($entry['id'] ?? 0);
                $position = (int) ($entry['position'] ?? 0);
                if ($sessionId > 0) {
                    $conn->executeStatement(
                        'UPDATE session SET position = ? WHERE id = ?',
                        [$position, $sessionId]
                    );
                }
            }

            return $this->json(['success' => true]);
        }

        if (empty($sessionIds)) {
            return $this->json(['error' => 'No sessions selected.'], 400);
        }

        $sessionIds = array_map('intval', $sessionIds);

        switch ($action) {
            case 'delete':
                if (!$isPlatformAdmin) {
                    return $this->json(['error' => 'Only platform admins can delete sessions.'], 403);
                }

                $sessions = $this->em->getRepository(Session::class)->findBy(['id' => $sessionIds]);

                // Listeners drop what references these sessions while they still
                // exist, and they may flush -- so announce every one of them
                // before scheduling any removal.
                foreach ($sessions as $session) {
                    $this->eventDispatcher->dispatch(
                        new SessionDeletedEvent(['session' => $session], AbstractEvent::TYPE_PRE),
                        Events::SESSION_DELETED
                    );
                }

                foreach ($sessions as $session) {
                    $this->em->remove($session);
                }
                $this->em->flush();

                return $this->json(['success' => true, 'message' => 'Sessions deleted.']);

            case 'copy':
            case 'copy_with_content':
                // Session admins may only copy sessions they manage
                if (!$isPlatformAdmin) {
                    $allowedIds = $this->getSessionIdsManagedByCurrentUser();
                    $sessionIds = array_intersect($sessionIds, $allowedIds);
                }

                $copyWithContent = 'copy_with_content' === $action
                    && 'true' === $this->settingsManager->getSetting('session.duplicate_specific_session_content_on_session_copy', true);

                $copied = [];
                $errors = [];
                foreach ($sessionIds as $id) {
                    try {
                        // Loaded for each copy: the entity manager can have been cleared by the previous one.
                        $session = $this->em->find(Session::class, $id);
                        if (null === $session) {
                            $errors[] = $id;

                            continue;
                        }
                        $copied[] = $sessionDuplicator->duplicate($session, true, $copyWithContent);
                    } catch (SessionRefusedException) {
                        $errors[] = $id;
                    }
                }

                return $this->json([
                    'success' => true,
                    'copied' => $copied,
                    'errors' => $errors,
                ]);

            case 'export_csv':
                if (!$isPlatformAdmin) {
                    $allowedIds = $this->getSessionIdsManagedByCurrentUser();
                    $sessionIds = array_intersect($sessionIds, $allowedIds);
                }
                if (empty($sessionIds)) {
                    return $this->json(['error' => 'No sessions to export.'], 400);
                }

                $csv = $sessionReportExporter->getCsv($sessionIds);
                if (null === $csv) {
                    return $this->json(['error' => 'No data to export.'], 400);
                }

                return new Response($csv, Response::HTTP_OK, [
                    'Content-Type' => 'text/csv; charset=UTF-8',
                    'Content-Disposition' => HeaderUtils::makeDisposition(
                        ResponseHeaderBag::DISPOSITION_ATTACHMENT,
                        'export_session_courses_reports_complete_'.date('Y-m-d_H-i-s').'.csv'
                    ),
                ]);

            case 'export_zip':
                if (!$isPlatformAdmin) {
                    $allowedIds = $this->getSessionIdsManagedByCurrentUser();
                    $sessionIds = array_intersect($sessionIds, $allowedIds);
                }
                if (empty($sessionIds)) {
                    return $this->json(['error' => 'No sessions to export.'], 400);
                }

                try {
                    $zipPath = $sessionReportExporter->createZip($sessionIds);
                } catch (RuntimeException $e) {
                    return $this->json(['error' => $e->getMessage()], 400);
                }

                $response = new BinaryFileResponse($zipPath);
                $response->setContentDisposition(ResponseHeaderBag::DISPOSITION_ATTACHMENT, 'sessions_courses_reports.zip');
                $response->deleteFileAfterSend(true);

                return $response;

            default:
                return $this->json(['error' => 'Unknown action.'], 400);
        }
    }

    /**
     * Returns session IDs that the current (non-admin) user manages as session admin.
     */
    private function getSessionIdsManagedByCurrentUser(): array
    {
        $user = $this->getUser();

        return array_map(
            'intval',
            $this->em->createQueryBuilder()
                ->select('IDENTITY(sru.session)')
                ->from(SessionRelUser::class, 'sru')
                ->where('sru.user = :user')
                ->andWhere('sru.relationType = :type')
                ->setParameter('user', $user->getId(), Types::INTEGER)
                ->setParameter('type', Session::SESSION_ADMIN)
                ->getQuery()
                ->getSingleColumnResult()
        );
    }

    private function applyListTypeFilter(QueryBuilder $qb, string $listType): void
    {
        $now = new DateTime('now', new DateTimeZone('UTC'));

        match ($listType) {
            // Active: access_end_date is null OR current date falls within access date range
            'active' => $qb->andWhere(
                $qb->expr()->orX(
                    's.accessEndDate IS NULL',
                    $qb->expr()->andX(
                        's.accessStartDate IS NOT NULL',
                        's.accessEndDate IS NOT NULL',
                        's.accessStartDate <= :now',
                        's.accessEndDate >= :now',
                    ),
                    $qb->expr()->andX(
                        's.accessStartDate IS NULL',
                        's.accessEndDate IS NOT NULL',
                        's.accessEndDate >= :now',
                    ),
                )
            )->setParameter('now', $now, Types::DATETIME_MUTABLE),

            // Closed: current date is past access_end_date
            'close' => $qb->andWhere(
                $qb->expr()->orX(
                    $qb->expr()->andX(
                        's.accessStartDate IS NOT NULL',
                        's.accessEndDate IS NOT NULL',
                        's.accessEndDate < :now',
                    ),
                    $qb->expr()->andX(
                        's.accessStartDate IS NULL',
                        's.accessEndDate IS NOT NULL',
                        's.accessEndDate < :now',
                    ),
                )
            )->setParameter('now', $now, Types::DATETIME_MUTABLE),

            // Custom: only PLANNED or IN PROGRESS status
            'custom' => $qb->andWhere('s.status IN (:customStatuses)')
                ->setParameter('customStatuses', [Session::STATUS_PLANNED, Session::STATUS_PROGRESS], ArrayParameterType::INTEGER),

            // Replication: only sessions configured for repetition with <= 1 child
            'replication' => $qb->andWhere('s.daysToNewRepetition IS NOT NULL')
                ->andWhere('s.parentId IS NULL')
                ->andWhere('(SELECT COUNT(child.id) FROM '.Session::class.' child WHERE child.parentId = s.id) <= 1'),

            // All: no filter
            default => null,
        };
    }

    /**
     * For the replication tab, insert child sessions after their parent.
     */
    private function enrichWithChildSessions(array $items, bool $showCountUsers): array
    {
        $parentIds = array_column($items, 'id');
        if (empty($parentIds)) {
            return $items;
        }

        $children = $this->em->createQueryBuilder()
            ->select(
                's.id',
                's.title',
                's.displayStartDate',
                's.displayEndDate',
                's.visibility',
                's.nbrUsers',
                's.status',
                's.parentId',
                'sc.title AS categoryName',
            )
            ->from(Session::class, 's')
            ->leftJoin('s.category', 'sc')
            ->where('s.parentId IN (:parentIds)')
            ->setParameter('parentIds', $parentIds, ArrayParameterType::INTEGER)
            ->orderBy('s.id', 'ASC')
            ->getQuery()
            ->getArrayResult()
        ;

        $childIds = array_column($children, 'id');
        $childStudentCountMap = [];
        $childUsersLangMap = [];
        $childTutorsMap = [];
        if ($showCountUsers) {
            $childStudentCountMap = $this->getStudentCountBySessionIds($childIds);
            $childUsersLangMap = $this->getUsersLangBySessionIds($childIds);
            $childTutorsMap = $this->getTutorsBySessionIds($childIds);
        }

        $tz = $this->resolvePlatformTimezone();

        $childMap = [];
        foreach ($children as $child) {
            $childItem = [
                'id' => $child['id'],
                'title' => '-- '.$child['title'],
                'categoryName' => $child['categoryName'] ?? '',
                'displayStartDate' => $this->formatSessionDate($child['displayStartDate'], $tz),
                'displayEndDate' => $this->formatSessionDate($child['displayEndDate'], $tz),
                'visibility' => $child['visibility'],
                'visibilityLabel' => self::VISIBILITY_LABELS[$child['visibility']] ?? 'Unknown',
                'status' => $child['status'],
                'statusLabel' => self::STATUS_LABELS[$child['status']] ?? 'Unknown',
                'parentId' => $child['parentId'],
                'usersLang' => $childUsersLangMap[$child['id']] ?? [],
                'isChild' => true,
            ];

            if ($showCountUsers) {
                $childItem['nbrUsers'] = $childStudentCountMap[$child['id']] ?? 0;
                $childItem['usersLang'] = $childUsersLangMap[$child['id']] ?? [];
                $childItem['tutors'] = $childTutorsMap[$child['id']] ?? [];
            }

            $childMap[$child['parentId']][] = $childItem;
        }

        // Interleave: insert children right after their parent
        $result = [];
        foreach ($items as $item) {
            $result[] = $item;
            if (isset($childMap[$item['id']])) {
                foreach ($childMap[$item['id']] as $childItem) {
                    $result[] = $childItem;
                }
            }
        }

        return $result;
    }

    /**
     * Returns the number of students subscribed to each session.
     *
     * @param int[] $sessionIds
     *
     * @return array<int, int> Map of sessionId => student count
     */
    private function getStudentCountBySessionIds(array $sessionIds): array
    {
        if (empty($sessionIds)) {
            return [];
        }

        $conn = $this->em->getConnection();
        $result = $conn->executeQuery(
            'SELECT su.session_id, COUNT(su.user_id) AS cnt
             FROM session_rel_user su
             WHERE su.session_id IN (?)
               AND su.relation_type = ?
             GROUP BY su.session_id',
            [$sessionIds, Session::STUDENT],
            [ArrayParameterType::INTEGER, Types::INTEGER]
        );

        $map = [];
        foreach ($result->fetchAllAssociative() as $row) {
            $map[(int) $row['session_id']] = (int) $row['cnt'];
        }

        return $map;
    }

    /**
     * Returns distinct tutors for each session (first initial + lastname).
     * Includes both course coaches (from session_rel_course_rel_user) and
     * general coaches (from session_rel_user), as general coaches are often
     * the default coaches for courses inside the session.
     *
     * @param int[] $sessionIds
     *
     * @return array<int, list<string>> Map of sessionId => ['J. Doe', 'M. Smith']
     */
    private function getTutorsBySessionIds(array $sessionIds): array
    {
        if (empty($sessionIds)) {
            return [];
        }

        $conn = $this->em->getConnection();

        // Course coaches from session_rel_course_rel_user
        $courseCoaches = $conn->executeQuery(
            'SELECT DISTINCT srcu.session_id, u.firstname, u.lastname
             FROM session_rel_course_rel_user srcu
             INNER JOIN user u ON u.id = srcu.user_id
             WHERE srcu.session_id IN (?)
               AND srcu.status = ?',
            [$sessionIds, Session::COURSE_COACH],
            [ArrayParameterType::INTEGER, Types::INTEGER]
        )->fetchAllAssociative();

        // General coaches from session_rel_user
        $generalCoaches = $conn->executeQuery(
            'SELECT su.session_id, u.firstname, u.lastname
             FROM session_rel_user su
             INNER JOIN user u ON u.id = su.user_id
             WHERE su.session_id IN (?)
               AND su.relation_type = ?',
            [$sessionIds, Session::GENERAL_COACH],
            [ArrayParameterType::INTEGER, Types::INTEGER]
        )->fetchAllAssociative();

        $map = [];
        $seen = [];

        foreach (array_merge($courseCoaches, $generalCoaches) as $row) {
            $sid = (int) $row['session_id'];
            $uid = $row['firstname'].'|'.$row['lastname'];
            if (isset($seen[$sid][$uid])) {
                continue;
            }
            $seen[$sid][$uid] = true;
            $initial = mb_strtoupper(mb_substr(trim($row['firstname']), 0, 1));
            $map[$sid][] = $initial.'. '.$row['lastname'];
        }

        // Sort tutor names alphabetically per session
        foreach ($map as &$tutors) {
            sort($tutors);
        }

        return $map;
    }

    /**
     * Returns user counts per language for the given session IDs (students only).
     *
     * @param int[] $sessionIds
     *
     * @return array<int, array<string, int>> Map of sessionId => [isocode => count]
     */
    private function getUsersLangBySessionIds(array $sessionIds): array
    {
        if (empty($sessionIds)) {
            return [];
        }

        $conn = $this->em->getConnection();
        $result = $conn->executeQuery(
            'SELECT su.session_id, l.isocode, COUNT(u.id) AS cnt
             FROM session_rel_user su
             INNER JOIN user u ON u.id = su.user_id
             INNER JOIN language l ON l.isocode = u.locale
             WHERE su.session_id IN (?)
               AND su.relation_type = ?
             GROUP BY su.session_id, l.isocode',
            [$sessionIds, Session::STUDENT],
            [ArrayParameterType::INTEGER, Types::INTEGER]
        );

        $map = [];
        foreach ($result->fetchAllAssociative() as $row) {
            $map[(int) $row['session_id']][strtoupper($row['isocode'])] = (int) $row['cnt'];
        }

        return $map;
    }
}
