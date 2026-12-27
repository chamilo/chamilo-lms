<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Controller\Admin;

use Chamilo\CoreBundle\Entity\AccessUrl;
use Chamilo\CoreBundle\Entity\AccessUrlRelSession;
use Chamilo\CoreBundle\Entity\SequenceResource;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\SessionCategory;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CoreBundle\Helpers\AccessUrlHelper;
use Chamilo\CoreBundle\Helpers\DateTimeHelper;
use Chamilo\CoreBundle\Helpers\RowLock;
use Chamilo\CoreBundle\Helpers\SessionAccessHelper;
use Chamilo\CoreBundle\Helpers\UserHelper;
use Chamilo\CoreBundle\Repository\Node\AccessUrlRepository;
use Chamilo\CoreBundle\Repository\SessionCategoryRepository;
use Chamilo\CoreBundle\Repository\SessionRepository;
use Chamilo\CoreBundle\Service\Enrollment\SessionSubscriptionWriter;
use Chamilo\CoreBundle\Service\Session\SessionCategoryWriter;
use Chamilo\CoreBundle\Service\Session\SessionWriter;
use Chamilo\CoreBundle\Settings\SettingsManager;
use DateTime;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\ORM\EntityManagerInterface;
use InvalidArgumentException;
use Psr\Log\LoggerInterface;
use Security;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\ExpressionLanguage\Expression;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\FlockStore;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Throwable;

use const SORT_NUMERIC;

#[IsGranted(new Expression('is_granted("ROLE_ADMIN") or is_granted("ROLE_SESSION_MANAGER")'))]
#[Route('/admin/session-category-data', name: 'admin_session_category_')]
final class SessionCategoryAdminController extends AbstractController
{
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
        private readonly SessionWriter $sessionWriter,
        private readonly SessionCategoryWriter $categoryWriter,
        private readonly SessionCategoryRepository $categoryRepository,
    ) {}

    #[Route('', name: 'list', methods: ['GET'], priority: 10)]
    public function list(Request $request): JsonResponse
    {
        $url = $this->scope($request, true);
        $q = trim($request->query->getString('q'));
        $sort = $request->query->getString('sort', 'title');
        $order = $request->query->getString('order', 'ASC');
        $limit = max(1, min(100, $request->query->getInt('limit', 20)));
        $page = max(1, min(100000, $request->query->getInt('page', 1)));
        if (mb_strlen($q) > 150 || !\in_array($sort, ['title', 'nbr_session', 'date_start', 'date_end'], true) || !\in_array($order, ['ASC', 'DESC'], true)) {
            return $this->response(['error' => 'Invalid selection.'], 400);
        }
        $result = $this->categoryRepository->getPageByUrl((int) $url->getId(), $q, $sort, 'DESC' === $order, $limit, ($page - 1) * $limit);
        $items = [];
        foreach ($result['rows'] as $row) {
            $id = (int) $row['id'];
            $category = $this->category($id, $url);
            $members = $this->members($id);
            $row['revision'] = $this->revision($category, $members);
            $row['canDelete'] = $this->allManageable($members, $url);
            $items[] = $row;
        }

        return $this->response(['items' => $items, 'total' => $result['total']]);
    }

    #[Route('/form/{id}', name: 'form', requirements: ['id' => '\d+'], methods: ['GET'], priority: 10)]
    public function form(int $id, Request $request): JsonResponse
    {
        $url = $this->scope($request);
        $row = $id ? $this->category($id, $url) : ['id' => 0, 'title' => '', 'date_start' => substr(DateTimeHelper::localTimeYmdHis(), 0, 10), 'date_end' => null];
        $members = $id ? $this->members($id) : [];

        return $this->response(['fields' => $row, 'revision' => $id ? $this->revision($row, $members) : null, 'canList' => $this->canList()]);
    }

    #[Route('/form/{id}', name: 'save', requirements: ['id' => '\d+'], methods: ['POST'], priority: 10)]
    public function save(int $id, Request $request): JsonResponse
    {
        $url = $this->scope($request);

        return $this->locked(function (callable $lockSessions) use ($id, $url, $request): JsonResponse {
            $payload = $this->payload($request);
            $name = $payload['title'] ?? null;
            if (!\is_string($name) || '' === trim($name) || mb_strlen(trim($name)) > 50) {
                throw new InvalidArgumentException('Please give a name to the sessions category');
            }
            $name = trim(Security::remove_XSS($name));
            if ('' === $name) {
                throw new InvalidArgumentException('Please give a name to the sessions category');
            }
            $start = $this->date($payload['date_start'] ?? null, 'Invalid start date was given.');
            $end = empty($payload['date_end']) ? null : $this->date($payload['date_end'], 'Invalid end date was given.');
            if (null !== $end && $start >= $end) {
                throw new InvalidArgumentException('The first date should be before the end date');
            }
            if ($id) {
                $category = $this->category($id, $url, true);
                $members = $this->members($id, true);
                $lockSessions($members);
                $this->assertRevision($payload['revision'] ?? null, $this->revision($category, $this->members($id, true)));
                foreach ($members as $member) {
                    if (!$this->exclusive($member, $url, true)) {
                        throw new ConflictHttpException('Shared sessions cannot be modified from this form.');
                    }
                }
                $entity = $this->em->find(SessionCategory::class, $id);
                if (null === $entity) {
                    throw new ConflictHttpException('The selection has changed. Reload before saving.');
                }
                $this->categoryWriter->update($entity, $name, $start, $end);
            } else {
                $id = (int) $this->categoryWriter->create($url, $name, $start, $end)->getId();
            }

            return $this->response(['id' => $id]);
        });
    }

    #[Route('/assignment/{id}', name: 'assignment', requirements: ['id' => '\d+'], methods: ['GET'], priority: 10)]
    public function assignment(int $id, Request $request): JsonResponse
    {
        $url = $this->scope($request);
        $categories = $this->categoryRepository->getRowsByUrl((int) $url->getId());
        $options = array_map(static fn (array $row): array => ['id' => $row['id'], 'title' => $row['title']], $categories);
        if (!$id) {
            return $this->response(['categories' => $options, 'canList' => $this->canList()]);
        }
        $category = $this->category($id, $url);
        $members = $this->members($id);
        $rows = $this->em->createQueryBuilder()->select('s.id AS id', 's.title AS title', 'IDENTITY(s.category) AS categoryId')
            ->from(Session::class, 's')->innerJoin('s.urls', 'portal')->leftJoin('s.category', 'category')
            ->where('IDENTITY(portal.url) = :url')->andWhere('(s.category IS NULL OR IDENTITY(category.url) = :url)')
            ->andWhere('(SELECT COUNT(rel.id) FROM '.AccessUrlRelSession::class.' rel WHERE rel.session = s) = 1')
            ->setParameter('url', $url->getId())->orderBy('s.title')->addOrderBy('s.id')->getQuery()->getArrayResult()
        ;
        $available = [];
        $assigned = [];
        foreach ($rows as $row) {
            $sessionId = (int) $row['id'];
            if (!$this->sessionAccessHelper->canManageId($sessionId)) {
                continue;
            }
            $item = ['id' => $sessionId, 'title' => $row['title'], 'categoryId' => null === $row['categoryId'] ? null : (int) $row['categoryId']];
            if ($id === $item['categoryId']) {
                $assigned[] = $item;
            } else {
                $available[] = $item;
            }
        }

        return $this->response([
            'categories' => $options, 'category' => $category, 'available' => $available, 'assigned' => $assigned,
            'protectedCount' => max(0, \count($members) - \count($assigned)), 'revision' => $this->revision($category, $members),
            'canList' => $this->canList(),
        ]);
    }

    #[Route('/assignment/{id}', name: 'assign', requirements: ['id' => '[1-9]\d*'], methods: ['POST'], priority: 10)]
    public function assign(int $id, Request $request): JsonResponse
    {
        $url = $this->scope($request);

        return $this->locked(function (callable $lockSessions) use ($id, $url, $request): JsonResponse {
            $payload = $this->payload($request);
            $category = $this->category($id, $url, true);
            $removed = $this->ids($payload['removed'] ?? null);
            $added = $payload['added'] ?? null;
            if (!\is_array($added) || !array_is_list($added) || \count($added) + \count($removed) > 200) {
                throw new InvalidArgumentException('Maximum 200 changes per save.');
            }
            $sources = [];
            foreach ($added as $item) {
                if (!\is_array($item) || !isset($item['id']) || !\is_int($item['id']) || $item['id'] <= 0 || !\array_key_exists('categoryId', $item) || (null !== $item['categoryId'] && (!\is_int($item['categoryId']) || $item['categoryId'] <= 0)) || \array_key_exists($item['id'], $sources)) {
                    throw new InvalidArgumentException('Invalid selection.');
                }
                $sources[$item['id']] = $item['categoryId'];
            }
            $addIds = array_keys($sources);
            if (array_intersect($addIds, $removed)) {
                throw new InvalidArgumentException('Invalid selection.');
            }
            $members = $this->members($id, true);
            $lockSessions(array_merge($members, $addIds, $removed));
            $members = $this->members($id, true);
            $this->assertRevision($payload['revision'] ?? null, $this->revision($category, $members));
            foreach (array_merge($addIds, $removed) as $sessionId) {
                if (!$this->allManageable([$sessionId], $url, true)) {
                    throw $this->createAccessDeniedException();
                }
                $current = $this->em->getConnection()->fetchAssociative('SELECT session_category_id FROM session WHERE id = ?'.$this->forUpdate(), [$sessionId]);
                if (false === $current) {
                    throw $this->createAccessDeniedException();
                }
                $currentId = null === $current['session_category_id'] ? null : (int) $current['session_category_id'];
                if (null !== $currentId) {
                    $this->category($currentId, $url, true);
                }
                if (\in_array($sessionId, $removed, true) ? $currentId !== $id : ($currentId === $id || $currentId !== $sources[$sessionId])) {
                    throw new ConflictHttpException('The selection has changed. Reload before saving.');
                }
            }
            // The legacy assignment requires at least one selected session.
            if ([] === array_diff(array_merge($members, $addIds), $removed)) {
                throw new InvalidArgumentException('Select category and sessions');
            }
            $this->sessionSubscriptions->setCategory($removed, null);
            $this->sessionSubscriptions->setCategory($addIds, $id);

            return $this->response(['success' => true]);
        });
    }

    #[Route('/delete', name: 'delete', methods: ['POST'], priority: 10)]
    public function delete(Request $request): JsonResponse
    {
        $url = $this->scope($request, true);

        return $this->locked(function (callable $lockSessions) use ($url, $request): JsonResponse {
            $payload = $this->payload($request);
            $ids = $this->ids($payload['ids'] ?? null);
            $cascade = $payload['deleteSessions'] ?? null;
            $revisions = $payload['revisions'] ?? null;
            if ([] === $ids || !\is_bool($cascade) || !\is_array($revisions)) {
                throw new InvalidArgumentException('Invalid selection.');
            }
            $membersByCategory = [];
            foreach ($ids as $id) {
                $this->category($id, $url, true);
                $membersByCategory[$id] = $this->members($id, true);
            }
            $sessions = array_values(array_unique(array_merge(...array_values($membersByCategory))));
            $lockSessions($sessions);
            foreach ($ids as $id) {
                $category = $this->category($id, $url, true);
                $members = $this->members($id, true);
                $this->assertRevision($revisions[$id] ?? null, $this->revision($category, $members));
                if ($members !== $membersByCategory[$id]) {
                    throw new ConflictHttpException('The selection has changed. Reload before saving.');
                }
                if (!$this->allManageable($members, $url, true)) {
                    throw $this->createAccessDeniedException();
                }
            }
            if ($cascade && [] !== $sessions) {
                // Reject known blockers before starting any deletion.
                foreach ($sessions as $sessionId) {
                    if (Container::getSequenceResourceRepository()->findRequirementForResource($sessionId, SequenceResource::SESSION_TYPE)) {
                        throw new ConflictHttpException('There is a sequence resource linked to this session. You must delete this link first.');
                    }
                }
                $children = $this->em->createQueryBuilder()->select('s.id')->from(Session::class, 's')
                    ->where('s.parentId IN (:ids)')->andWhere('s.id NOT IN (:ids)')->setParameter('ids', $sessions)->setMaxResults(1)->getQuery()->getOneOrNullResult()
                ;
                if (null !== $children) {
                    throw new ConflictHttpException('A session outside the selection depends on a selected session.');
                }
                foreach ($sessions as $sessionId) {
                    $session = $this->em->find(Session::class, $sessionId);
                    if (!$session instanceof Session) {
                        throw new ConflictHttpException('The selection has changed. Reload before saving.');
                    }
                    // A session image is an Asset and can be shared. Do not cascade its removal.
                    if ($session->hasImage()) {
                        $session->setImage(null);
                        $this->em->flush();
                    }
                    $this->sessionWriter->delete($session);
                }
            }
            if ($cascade) {
                foreach ($ids as $id) {
                    if ([] !== $this->members($id, true)) {
                        throw new ConflictHttpException('The selection has changed. Reload before saving.');
                    }
                }
            }
            $this->categoryWriter->delete($ids);

            return $this->response(['success' => true]);
        });
    }

    private function scope(Request $request, bool $requireList = false): AccessUrl
    {
        $actor = $this->getUser();
        $url = $this->accessUrls->getCurrent();
        if (!$actor instanceof User || !$actor->isActive() || !$url instanceof AccessUrl || null === $url->getId()
            || !$this->urls->isUrlActiveForUser($url, $actor)
            || ($this->urls->count([]) > 1 && $url->getUrl() !== $request->getSchemeAndHttpHost().'/')
            || api_get_user_id() !== $actor->getId() || api_get_current_access_url_id() !== $url->getId()
            || !$this->userHelper->isPlatformAdmin(true) || ($requireList && !$this->canList())
        ) {
            throw $this->createAccessDeniedException();
        }

        return $url;
    }

    private function canList(): bool
    {
        return !$this->userHelper->hasRole('ROLE_SESSION_MANAGER') || 'true' !== $this->settingsManager->getSetting('limit_session_admin_role', true);
    }

    private function category(int $id, AccessUrl $url, bool $lock = false): array
    {
        if ($lock) {
            $row = $this->em->getConnection()->fetchAssociative('SELECT id, title, date_start, date_end FROM session_category WHERE id = ? AND access_url_id = ?'.$this->forUpdate(), [$id, $url->getId()]);
            if (false === $row) {
                throw $this->createNotFoundException();
            }
            $row['id'] = (int) $row['id'];
            // Oracle (beta) gives a date with its time: the revision must match the one of the unlocked read.
            foreach (['date_start', 'date_end'] as $key) {
                $row[$key] = null === $row[$key] ? null : substr((string) $row[$key], 0, 10);
            }

            return $row;
        }
        $row = $this->em->createQueryBuilder()->select('c.id AS id', 'c.title AS title', 'c.dateStart AS date_start', 'c.dateEnd AS date_end')
            ->from(SessionCategory::class, 'c')->where('c.id = :id AND IDENTITY(c.url) = :url')
            ->setParameter('id', $id)->setParameter('url', $url->getId())->getQuery()->getOneOrNullResult()
        ;
        if (null === $row) {
            throw $this->createNotFoundException();
        }
        $row['id'] = (int) $row['id'];
        $row['date_start'] = $row['date_start']?->format('Y-m-d');
        $row['date_end'] = $row['date_end']?->format('Y-m-d');

        return $row;
    }

    private function members(int $id, bool $lock = false): array
    {
        if ($lock) {
            return array_map('intval', $this->em->getConnection()->fetchFirstColumn('SELECT id FROM session WHERE session_category_id = ? ORDER BY id'.$this->forUpdate(), [$id]));
        }

        return $this->sessionRepository->getIdsByCategory($id);
    }

    private function exclusive(int $id, AccessUrl $url, bool $lock = false): bool
    {
        $portals = $this->em->getConnection()->fetchFirstColumn('SELECT access_url_id FROM access_url_rel_session WHERE session_id = ?'.($lock ? $this->forUpdate() : ''), [$id]);

        return [(int) $url->getId()] === array_map('intval', $portals);
    }

    private function allManageable(array $ids, AccessUrl $url, bool $lock = false): bool
    {
        foreach ($ids as $id) {
            if (!$this->exclusive($id, $url, $lock) || !$this->sessionAccessHelper->canManageId($id)) {
                return false;
            }
        }

        return true;
    }

    private function forUpdate(): string
    {
        return RowLock::forUpdate($this->em->getConnection());
    }

    private function revision(array $category, array $members): string
    {
        return hash('sha256', serialize([(int) $category['id'], $category['title'], $category['date_start'], $category['date_end'], $members]));
    }

    private function assertRevision(mixed $actual, string $expected): void
    {
        if (!\is_string($actual) || !hash_equals($expected, $actual)) {
            throw new ConflictHttpException('The selection has changed. Reload before saving.');
        }
    }

    private function date(mixed $value, string $error): DateTime
    {
        if (!\is_string($value) || !preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $value, $parts) || (int) $parts[1] < 1000 || !checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])) {
            throw new InvalidArgumentException($error);
        }

        return new DateTime($value);
    }

    private function ids(mixed $value): array
    {
        if (!\is_array($value) || !array_is_list($value) || \count($value) > 200) {
            throw new InvalidArgumentException('Invalid selection.');
        }
        foreach ($value as $id) {
            if (!\is_int($id) || $id <= 0) {
                throw new InvalidArgumentException('Invalid selection.');
            }
        }

        return array_values(array_unique($value));
    }

    private function payload(Request $request): array
    {
        try {
            return $request->toArray();
        } catch (Throwable $exception) {
            throw new InvalidArgumentException('Invalid selection.', 0, $exception);
        }
    }

    private function locked(callable $operation): JsonResponse
    {
        $db = $this->em->getConnection();
        $mysql = $db->getDatabasePlatform() instanceof AbstractMySQLPlatform;
        $database = $mysql ? (string) $db->fetchOne('SELECT DATABASE()') : serialize($db->getParams());
        $locks = [];
        $acquire = function (string $name) use ($db, $mysql, &$locks): void {
            $key = hash('sha256', $name);
            if (\array_key_exists($key, $locks)) {
                return;
            }
            $lock = $mysql ? null : (new LockFactory(new FlockStore()))->createLock($key, null);
            if (!($mysql ? 1 === (int) $db->fetchOne('SELECT GET_LOCK(?, 0)', [$key]) : $lock->acquire())) {
                throw new ConflictHttpException('Another session enrollment is in progress. Please try again later.');
            }
            $locks[$key] = $lock;
        };

        try {
            $acquire('chamilo:session-category:'.$database);
            $lockSessions = static function (array $ids) use ($acquire, $database): void {
                $ids = array_unique($ids);
                sort($ids, SORT_NUMERIC);
                foreach ($ids as $id) {
                    $acquire('chamilo:session-enrollment:'.$database.':'.$id);
                }
            };

            return $db->transactional(static fn (): JsonResponse => $operation($lockSessions));
        } catch (InvalidArgumentException $exception) {
            return $this->response(['error' => $exception->getMessage()], 400);
        } catch (ConflictHttpException $exception) {
            return $this->response(['error' => $exception->getMessage()], 409);
        } catch (AccessDeniedException|HttpExceptionInterface $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            $this->logger->error('Administrative session category operation failed.', ['exception' => $exception]);

            return $this->response(['error' => 'The session operation did not complete.'], 500);
        } finally {
            foreach (array_reverse($locks, true) as $key => $lock) {
                if ($mysql) {
                    $db->fetchOne('SELECT RELEASE_LOCK(?)', [$key]);
                } else {
                    $lock->release();
                }
            }
        }
    }

    private function response(array $data, int $status = 200): JsonResponse
    {
        return $this->json($data, $status, ['Cache-Control' => 'private, no-store']);
    }
}
