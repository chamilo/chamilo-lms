<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Controller\Admin;

use Chamilo\CoreBundle\Entity\AccessUrl;
use Chamilo\CoreBundle\Entity\AccessUrlRelSession;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\SessionRelUser;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Helpers\AccessUrlHelper;
use Chamilo\CoreBundle\Helpers\SessionAccessHelper;
use Chamilo\CoreBundle\Helpers\SessionUserImportUsernameHelper;
use Chamilo\CoreBundle\Helpers\UserHelper;
use Chamilo\CoreBundle\Repository\Node\AccessUrlRepository;
use Chamilo\CoreBundle\Repository\SessionRepository;
use Chamilo\CoreBundle\Service\Admin\SessionMembershipImportFile;
use Chamilo\CoreBundle\Service\Enrollment\SessionSubscriptionWriter;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\ORM\EntityManagerInterface;
use InvalidArgumentException;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\ExpressionLanguage\Expression;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\FlockStore;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Throwable;

#[IsGranted(new Expression('is_granted("ROLE_ADMIN") or is_granted("ROLE_SESSION_MANAGER")'))]
final class SessionHrmController extends AbstractController
{
    private const int MAX_CHANGES = 200;

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly AccessUrlHelper $accessUrls,
        private readonly AccessUrlRepository $urls,
        private readonly LoggerInterface $logger,
        private readonly SettingsManager $settingsManager,
        private readonly UserHelper $userHelper,
        private readonly SessionAccessHelper $sessionAccessHelper,
        private readonly SessionRepository $sessionRepository,
        private readonly SessionSubscriptionWriter $sessionSubscriptions,
    ) {}

    #[Route('/admin/session-hrm-data/{id}', name: 'admin_session_hrm_data', requirements: ['id' => '\d+'], methods: ['GET'], priority: 10)]
    public function data(int $id, Request $request): JsonResponse
    {
        [$actor, $url] = $this->scope($request);
        $user = $this->target($id, $actor, $url);
        $snapshot = $this->snapshot($id, $url);
        $query = trim($request->query->getString('q'));
        $page = $request->query->getInt('page', 1);
        if (mb_strlen($query) > 150 || $page < 1 || $page > 10000) {
            throw new BadRequestHttpException('Invalid search parameters.');
        }
        $qb = $this->em->createQueryBuilder()->select('DISTINCT s')->from(Session::class, 's')
            ->innerJoin('s.urls', 'portal')->where('portal.url = :url')->setParameter('url', $url->getId())
            ->andWhere('LOWER(s.title) LIKE :query')->setParameter('query', '%'.mb_strtolower($query).'%')
            ->andWhere('NOT EXISTS (SELECT r.id FROM '.SessionRelUser::class.' r WHERE r.session = s AND r.user = :user AND r.relationType = :drh)')
            ->setParameter('user', $id)->setParameter('drh', Session::DRH)
            ->orderBy('s.title', 'ASC')->addOrderBy('s.id', 'ASC')
        ;
        $sessions = $qb->setFirstResult(($page - 1) * 50)->setMaxResults(51)->getQuery()->getResult();
        $items = [];
        foreach (\array_slice($sessions, 0, 50) as $session) {
            if ($this->editable($session, $url)) {
                $items[] = ['id' => (int) $session->getId(), 'label' => $session->getTitle()];
            }
        }

        return $this->response([
            'userLabel' => $user->getFullNameWithUsername(),
            'assigned' => $snapshot['items'],
            'revision' => $snapshot['revision'],
            'items' => $items,
            'hasMore' => \count($sessions) > 50,
        ]);
    }

    #[Route('/admin/session-hrm-data/{id}', name: 'admin_session_hrm_save', requirements: ['id' => '\d+'], methods: ['POST'], priority: 10)]
    public function save(int $id, Request $request): JsonResponse
    {
        [$actor, $url] = $this->scope($request);
        $this->target($id, $actor, $url);

        try {
            $payload = $request->toArray();
        } catch (Throwable $exception) {
            throw new BadRequestHttpException('Invalid selection.', $exception);
        }
        $add = $this->ids($payload['added'] ?? null);
        $remove = $this->ids($payload['removed'] ?? null);
        if (array_intersect($add, $remove) || \count($add) + \count($remove) > self::MAX_CHANGES || !\is_string($payload['revision'] ?? null)) {
            throw new BadRequestHttpException('Invalid selection.');
        }

        return $this->locked(function (callable $acquire) use ($id, $actor, $url, $add, $remove, $payload): JsonResponse {
            $this->target($id, $actor, $url);
            $snapshot = $this->snapshot($id, $url);
            if ($snapshot['revision'] !== $payload['revision']) {
                return $this->response(['error' => 'The selection has changed. Reload before saving.'], 409);
            }
            if (array_diff($remove, $snapshot['editable'])) {
                throw $this->createAccessDeniedException();
            }
            $add = array_values(array_diff($add, $snapshot['editable']));

            return $this->applyPlan([$id => ['add' => $add, 'remove' => $remove]], $url, $acquire);
        });
    }

    #[Route('/admin/session-hrm-import-data', name: 'admin_session_hrm_import_data', methods: ['GET'], priority: 10)]
    public function importData(Request $request): JsonResponse
    {
        $this->scope($request, true);

        return $this->response(['readOnly' => false]);
    }

    #[Route('/admin/session-hrm-import-data', name: 'admin_session_hrm_import_save', methods: ['POST'], priority: 10)]
    public function import(Request $request): JsonResponse
    {
        [$actor, $url] = $this->scope($request, true);
        $file = $request->files->get('import_file');
        if (!$file instanceof UploadedFile || !$file->isValid()) {
            return $this->response(['error' => 'Please select a CSV file to import.'], 422);
        }

        try {
            $rows = SessionMembershipImportFile::read($file->getPathname(), true);
        } catch (InvalidArgumentException $exception) {
            return $this->response(['error' => $exception->getMessage()], 422);
        }
        $replace = $request->request->getString('remove_old_relationships', '0');
        if (!\in_array($replace, ['0', '1'], true)) {
            throw new BadRequestHttpException('Invalid import options.');
        }
        $requested = [];
        $errors = [];
        $pairs = 0;
        foreach ($rows as $index => $row) {
            if (!array_filter($row, static fn (string $cell): bool => '' !== trim($cell))) {
                continue;
            }
            $username = SessionUserImportUsernameHelper::fromCsvRow($row);
            $fields = array_change_key_case($row);
            $sessionId = trim($fields['sessionid'] ?? '');
            $name = trim($fields['sessionname'] ?? '');
            if ('' !== $sessionId) {
                $session = ctype_digit($sessionId) && (int) $sessionId > 0 ? $this->em->find(Session::class, (int) $sessionId) : null;
            } else {
                $matches = '' === $name ? [] : $this->em->createQueryBuilder()->select('DISTINCT s')->from(Session::class, 's')
                    ->innerJoin('s.urls', 'portal')->where('portal.url = :url AND s.title = :title')
                    ->setParameter('url', $url->getId())->setParameter('title', $name)->setMaxResults(2)->getQuery()->getResult()
                ;
                $session = 1 === \count($matches) ? $matches[0] : null;
            }
            if (!$session instanceof Session || !$this->editable($session, $url) || null === $username) {
                $errors[] = ['line' => $index + 2, 'error' => 'Invalid user or course selection.'];

                continue;
            }
            foreach (explode(',', $username) as $part) {
                if (++$pairs > self::MAX_CHANGES) {
                    return $this->response(['error' => 'The import file contains more than 200 enrollment records. Split the file into smaller batches.'], 422);
                }
                $matches = $this->em->createQueryBuilder()->select('DISTINCT u')->from(User::class, 'u')
                    ->innerJoin('u.portals', 'portal')->where('portal.url = :url AND u.username = :username')
                    ->setParameter('url', $url->getId())->setParameter('username', trim($part))->setMaxResults(2)->getQuery()->getResult()
                ;
                if (1 !== \count($matches) || !$this->eligible($matches[0], $actor, $url)) {
                    $errors[] = ['line' => $index + 2, 'error' => 'Invalid user or course selection.'];

                    continue;
                }
                $requested[(int) $matches[0]->getId()][] = (int) $session->getId();
            }
        }
        if ([] !== $errors || [] === $requested) {
            return $this->response(['error' => 'Invalid selection.', 'errors' => $errors], 422);
        }

        return $this->locked(function (callable $acquire) use ($requested, $replace, $actor, $url): JsonResponse {
            $plan = [];
            foreach ($requested as $id => $sessionIds) {
                $this->target($id, $actor, $url);
                $snapshot = $this->snapshot($id, $url);
                $plan[$id] = [
                    'add' => array_values(array_diff(array_unique($sessionIds), $snapshot['editable'])),
                    'remove' => '1' === $replace ? array_values(array_diff($snapshot['editable'], $sessionIds)) : [],
                ];
            }

            return $this->applyPlan($plan, $url, $acquire);
        });
    }

    private function scope(Request $request, bool $bulk = false): array
    {
        $actor = $this->getUser();
        $url = $this->accessUrls->getCurrent();
        if (!$actor instanceof User || !$actor->isActive() || !$url instanceof AccessUrl || null === $url->getId()
            || !$this->urls->isUrlActiveForUser($url, $actor)
            || ($this->urls->count([]) > 1 && $url->getUrl() !== $request->getSchemeAndHttpHost().'/')
            || api_get_user_id() !== $actor->getId() || api_get_current_access_url_id() !== $url->getId()
            || (!$this->userHelper->isPlatformAdmin() && !$this->userHelper->hasRole('ROLE_SESSION_MANAGER'))
            || ($bulk && $this->userHelper->hasRole('ROLE_SESSION_MANAGER') && 'true' === $this->settingsManager->getSetting('limit_session_admin_role', true))
        ) {
            throw $this->createAccessDeniedException();
        }

        return [$actor, $url];
    }

    private function eligible(User $user, User $actor, AccessUrl $url): bool
    {
        return $user->isActive() && ($user->isHRM() || $user->isSessionAdmin() || $user->isAdmin() || $user->isSuperAdmin())
            && (int) $this->em->createQueryBuilder()->select('COUNT(u.id)')->from(User::class, 'u')
                ->innerJoin('u.portals', 'portal')->where('u.id = :user AND portal.url = :url')
                ->setParameter('user', $user->getId())->setParameter('url', $url->getId())->getQuery()->getSingleScalarResult() > 0
            && ($this->userHelper->isPlatformAdmin() || (!$user->isAdmin() && !$user->isSuperAdmin()
                && ('true' !== $this->settingsManager->getSetting('session.prevent_session_admins_to_manage_all_users', true) || $user->getCreatorId() === $actor->getId())))
        ;
    }

    private function target(int $id, User $actor, AccessUrl $url): User
    {
        $user = $this->em->find(User::class, $id);
        if (!$user instanceof User || !$this->eligible($user, $actor, $url)) {
            throw $this->createAccessDeniedException();
        }

        return $user;
    }

    private function editable(Session $session, AccessUrl $url): bool
    {
        $portalIds = array_map('intval', $this->em->createQueryBuilder()->select('IDENTITY(p.url)')->from(AccessUrlRelSession::class, 'p')
            ->where('p.session = :session')->setParameter('session', $session->getId())->getQuery()->getSingleColumnResult());

        return [(int) $url->getId()] === $portalIds && $this->sessionAccessHelper->canManageId((int) $session->getId());
    }

    private function snapshot(int $id, AccessUrl $url): array
    {
        $items = [];
        $editable = [];
        foreach ($this->sessionRepository->getIdsAssignedToHrm($id, (int) $url->getId()) as $sessionId) {
            $session = $this->em->find(Session::class, $sessionId);
            if (!$session instanceof Session || !$this->sessionAccessHelper->canManageId($sessionId)) {
                continue;
            }
            $canEdit = $this->editable($session, $url);
            $items[] = ['id' => $sessionId, 'label' => $session->getTitle(), 'protected' => !$canEdit];
            if ($canEdit) {
                $editable[] = $sessionId;
            }
        }
        sort($editable);
        usort($items, static fn (array $a, array $b): int => [$a['label'], $a['id']] <=> [$b['label'], $b['id']]);

        return ['items' => $items, 'editable' => $editable, 'revision' => hash('sha256', implode(',', $editable))];
    }

    private function ids(mixed $values): array
    {
        if (!\is_array($values) || !array_is_list($values) || \count($values) > self::MAX_CHANGES) {
            throw new BadRequestHttpException('Invalid selection.');
        }
        foreach ($values as $value) {
            if (!\is_int($value) || $value <= 0) {
                throw new BadRequestHttpException('Invalid selection.');
            }
        }

        return array_values(array_unique($values));
    }

    /**
     * Use the enrollment lock for each affected session and a separate lock for HRM plan snapshots.
     */
    private function locked(callable $operation): JsonResponse
    {
        $connection = $this->em->getConnection();
        $mysql = $connection->getDatabasePlatform() instanceof AbstractMySQLPlatform;
        $database = $mysql ? (string) $connection->fetchOne('SELECT DATABASE()') : serialize($connection->getParams());
        $releases = [];
        $acquire = static function (string $scope) use ($connection, $mysql, &$releases): bool {
            $key = hash('sha256', $scope);
            if ($mysql) {
                if (1 !== (int) $connection->fetchOne('SELECT GET_LOCK(?, 0)', [$key])) {
                    return false;
                }
                $releases[] = static fn () => $connection->fetchOne('SELECT RELEASE_LOCK(?)', [$key]);
            } else {
                $lock = (new LockFactory(new FlockStore()))->createLock($key, null);
                if (!$lock->acquire()) {
                    return false;
                }
                $releases[] = static fn () => $lock->release();
            }

            return true;
        };
        if (!$acquire('chamilo:session-hrm:'.$database)) {
            return $this->response(['error' => 'Another session enrollment is in progress. Please try again later.'], 409);
        }

        try {
            return $operation(static fn (int $sessionId): bool => $acquire('chamilo:session-enrollment:'.$database.':'.$sessionId));
        } finally {
            foreach (array_reverse($releases) as $release) {
                $release();
            }
        }
    }

    private function applyPlan(array $plan, AccessUrl $url, callable $acquire): JsonResponse
    {
        $touched = [];
        $added = 0;
        $removed = 0;
        foreach ($plan as $change) {
            $added += \count($change['add']);
            $removed += \count($change['remove']);
            $touched = array_merge($touched, $change['add'], $change['remove']);
        }
        if ($added + $removed > self::MAX_CHANGES) {
            return $this->response(['error' => 'The import file contains more than 200 enrollment records. Split the file into smaller batches.'], 422);
        }
        $touched = array_unique($touched);
        sort($touched);
        foreach ($touched as $id) {
            if (!$acquire($id)) {
                return $this->response(['error' => 'Another session enrollment is in progress. Please try again later.'], 409);
            }
            $session = $this->em->find(Session::class, $id);
            if (!$session instanceof Session) {
                throw $this->createAccessDeniedException();
            }
            if (!$this->editable($session, $url)) {
                throw $this->createAccessDeniedException();
            }
        }
        $connection = $this->em->getConnection();

        try {
            $connection->transactional(function () use ($connection, $plan, $touched): void {
                foreach ($plan as $id => $change) {
                    $this->sessionSubscriptions->unassignHrm($id, $change['remove']);
                    $this->sessionSubscriptions->assignHrm($id, $change['add']);
                }
                foreach ($touched as $id) {
                    // Same counter definition as SessionSubscriptionWriter::subscribeStudents().
                    $connection->executeStatement('UPDATE session SET nbr_users = (SELECT COUNT(*) FROM session_rel_user WHERE session_id = ?) WHERE id = ?', [$id, $id]);
                }
            });
        } catch (Throwable $exception) {
            $this->logger->error('Administrative session HRM assignment failed.', ['exception' => $exception]);

            return $this->response(['error' => 'The session operation did not complete.'], 500);
        }

        return $this->response(['added' => $added, 'removed' => $removed]);
    }

    private function response(array $data, int $status = 200): JsonResponse
    {
        return $this->json($data, $status, ['Cache-Control' => 'private, no-store']);
    }
}
