<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Controller\Admin;

use Chamilo\CoreBundle\Entity\AccessUrl;
use Chamilo\CoreBundle\Entity\AccessUrlRelSession;
use Chamilo\CoreBundle\Entity\Career;
use Chamilo\CoreBundle\Entity\ExtraField;
use Chamilo\CoreBundle\Entity\ExtraFieldValues;
use Chamilo\CoreBundle\Entity\Promotion;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\SysAnnouncement;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Entity\UserCareer;
use Chamilo\CoreBundle\Helpers\AccessUrlHelper;
use Chamilo\CoreBundle\Helpers\RowLock;
use Chamilo\CoreBundle\Helpers\StudentViewHelper;
use Chamilo\CoreBundle\Helpers\UserHelper;
use Chamilo\CoreBundle\Repository\Node\AccessUrlRepository;
use Chamilo\CoreBundle\Service\Admin\CareerDiagramData;
use Chamilo\CoreBundle\Service\Admin\CareerExtraFieldFormService;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Database;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query;
use Event;
use RuntimeException;
use Security;
use SessionManager;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;
use Throwable;

use const COURSEMANAGER;
use const ENT_HTML5;
use const ENT_QUOTES;
use const LOG_CAREER_CREATE;
use const LOG_CAREER_DELETE;
use const LOG_CAREER_ID;
use const LOG_PROMOTION_CREATE;
use const LOG_PROMOTION_DELETE;
use const LOG_PROMOTION_ID;
use const SORT_NUMERIC;

#[IsGranted('ROLE_SESSION_MANAGER')]
#[Route('/admin/career-management-data/{kind}', name: 'admin_career_management_', requirements: ['kind' => 'careers|promotions'])]
final class CareerManagementController extends AbstractController
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly AccessUrlHelper $accessUrls,
        private readonly AccessUrlRepository $urls,
        private readonly StudentViewHelper $studentView,
        private readonly SettingsManager $settings,
        private readonly CareerExtraFieldFormService $extraFields,
        private readonly TranslatorInterface $translator,
        private readonly UserHelper $userHelper,
    ) {}

    #[Route('', name: 'list', methods: ['GET'], priority: 10)]
    public function list(string $kind, Request $request): JsonResponse
    {
        $actor = $this->scope($request, 'careers' === $kind);
        $promotion = 'promotions' === $kind;
        $canManage = $this->isGranted('ROLE_ADMIN');
        $q = trim($request->query->getString('q'));
        $page = max(1, min(100000, $request->query->getInt('page', 1)));
        $limit = max(1, min(100, $request->query->getInt('limit', 20)));
        $sort = $request->query->getString('sort', 'title');
        $order = $request->query->getString('order', 'ASC');
        $columns = ['title' => 'e.title', 'status' => 'e.status'];
        if ($promotion) {
            $columns['careerTitle'] = 'c.title';
        }
        if (mb_strlen($q) > 150 || !isset($columns[$sort]) || !\in_array($order, ['ASC', 'DESC'], true)) {
            return $this->reply(['error' => 'Invalid selection.'], 400);
        }
        $qb = $this->em->createQueryBuilder()->from($this->entityClass($kind), 'e');
        if ($promotion) {
            $qb->innerJoin('e.career', 'c');
        }
        if ('' !== $q) {
            $qb->andWhere($promotion ? '(LOWER(e.title) LIKE :q OR LOWER(c.title) LIKE :q)' : 'LOWER(e.title) LIKE :q')
                ->setParameter('q', '%'.mb_strtolower($q).'%')
            ;
        }
        $total = (int) (clone $qb)->select('COUNT(e.id)')->getQuery()->getSingleScalarResult();
        $qb->select('e.id, e.title, e.description, e.status');
        if ($promotion) {
            $qb->addSelect('c.title AS careerTitle');
        }
        $rows = $qb->orderBy($columns[$sort], $order)->addOrderBy('e.id', 'ASC')
            ->setFirstResult(($page - 1) * $limit)->setMaxResults($limit)->getQuery()->getArrayResult()
        ;
        foreach ($rows as &$row) {
            $row['id'] = (int) $row['id'];
            $row['status'] = (int) $row['status'];
            // The list is plain text; the form preserves rich HTML.
            $row['description'] = html_entity_decode(strip_tags((string) $row['description']), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        }
        unset($row);
        $canReadAdminDiagram = $canManage || $actor->isHRM();
        $canDiagram = !$promotion && 'true' === $this->settings->getSetting('session.allow_career_diagram', true);
        if ($canDiagram && !$canReadAdminDiagram && [] !== $rows) {
            $ids = array_column($rows, 'id');
            $memberships = $this->em->createQueryBuilder()->select('IDENTITY(uc.career)')->from(UserCareer::class, 'uc')
                ->where('uc.user = :user')->andWhere('uc.career IN (:ids)')
                ->setParameter('user', (int) $actor->getId())->setParameter('ids', $ids)
                ->getQuery()->getSingleColumnResult()
            ;
            $identifiers = array_combine($memberships, array_map('strval', $memberships));
            if ([] !== $memberships && 'true' === $this->settings->getSetting('platform.use_career_external_id_as_identifier_in_diagrams', true)) {
                $identifiers = [];
                $values = $this->em->createQueryBuilder()->select('v.itemId, v.fieldValue')->from(ExtraFieldValues::class, 'v')
                    ->join('v.field', 'f')->where('f.itemType = :type')->andWhere('f.variable = :variable')
                    ->andWhere('v.itemId IN (:ids)')->setParameter('type', ExtraField::CAREER_FIELD_TYPE)
                    ->setParameter('variable', 'external_career_id')->setParameter('ids', $memberships)
                    ->orderBy('v.id', 'ASC')->getQuery()->getArrayResult()
                ;
                foreach ($values as $value) {
                    $identifiers[$value['itemId']] ??= (string) $value['fieldValue'];
                }
            }
            foreach ($rows as &$row) {
                $row['personalDiagramId'] = $identifiers[$row['id']] ?? null;
            }
            unset($row);
        }

        return $this->reply([
            'items' => $rows,
            'total' => $total,
            'canManage' => $canManage,
            'canReadAdminDiagram' => $canReadAdminDiagram,
            'canDiagram' => $canDiagram,
        ]);
    }

    #[Route('/form/{id}', name: 'form', requirements: ['id' => '\d+'], methods: ['GET'], priority: 10)]
    #[IsGranted('ROLE_ADMIN')]
    public function form(string $kind, int $id, Request $request): JsonResponse
    {
        $this->scope($request);
        $entity = $id ? $this->find($kind, $id) : null;
        $fields = $entity ? $this->fields($entity) : ['title' => '', 'description' => '', 'status' => 1, 'careerId' => null, 'createdAt' => null];
        $options = [];
        if ('promotions' === $kind) {
            $rows = $this->em->createQueryBuilder()->select('c.id, c.title')->from(Career::class, 'c')
                ->orderBy('c.title', 'ASC')->addOrderBy('c.id', 'ASC')->getQuery()->getArrayResult()
            ;
            foreach ($rows as $row) {
                $options[] = ['value' => (int) $row['id'], 'label' => $row['title']];
            }
        }

        return $this->reply([
            'fields' => $fields, 'careers' => $options, 'revision' => $entity ? $this->revision($entity) : null,
            'extraFields' => 'careers' === $kind ? $this->extraFields->configuration($id) : ['fields' => [], 'unsupported' => [], 'revision' => null],
        ]);
    }

    #[Route('/form/{id}', name: 'save', requirements: ['id' => '\d+'], methods: ['POST'], priority: 10)]
    #[IsGranted('ROLE_ADMIN')]
    public function save(string $kind, int $id, Request $request): JsonResponse
    {
        $actor = $this->scope($request);

        try {
            $data = $request->toArray();
        } catch (Throwable) {
            return $this->reply(['error' => 'Invalid selection.'], 400);
        }
        $title = $data['title'] ?? null;
        $description = $data['description'] ?? null;
        $status = $data['status'] ?? null;
        if (!\is_string($title) || '' === trim(strip_tags($title)) || mb_strlen($title) > 1000
            || !\is_string($description) || \strlen($description) > 60000 || !\in_array($status, [0, 1], true)
        ) {
            return $this->reply(['error' => 'Invalid selection.'], 422);
        }
        $title = trim(strip_tags($title));
        $description = Security::remove_XSS($description, COURSEMANAGER);
        $promotion = 'promotions' === $kind;
        $careerId = $data['careerId'] ?? null;
        if ($promotion && (!\is_int($careerId) || $careerId < 1)) {
            return $this->reply(['error' => 'Invalid selection.'], 422);
        }

        $extraPatch = $data['extraFields'] ?? [];
        if (!\is_array($extraPatch) || ($promotion && [] !== $extraPatch)) {
            return $this->reply(['error' => 'Invalid format'], 422);
        }

        // Status transitions and promotion transfers use the dedicated operations endpoint.
        return $this->em->wrapInTransaction(function () use ($id, $kind, $data, $title, $description, $status, $promotion, $careerId, $actor, $extraPatch): JsonResponse {
            if ($id) {
                $entity = $this->find($kind, $id, true);
                if (!\is_string($data['revision'] ?? null) || !hash_equals($this->revision($entity), $data['revision'])
                    || $status !== $entity->getStatus()
                    || ($entity instanceof Promotion && $careerId !== (int) $entity->getCareer()->getId())
                ) {
                    return $this->reply(['error' => 'Invalid selection.'], 409);
                }
            } else {
                $entity = $promotion ? new Promotion() : new Career();
                if ($entity instanceof Promotion) {
                    $career = $this->em->find(Career::class, $careerId, LockMode::PESSIMISTIC_READ);
                    if (!$career instanceof Career) {
                        return $this->reply(['error' => 'Invalid selection.'], 422);
                    }
                    $entity->setCareer($career);
                }
                $entity->setStatus($status);
            }
            $prepared = null;
            if (!$promotion && [] !== $extraPatch) {
                $configuration = $this->extraFields->configuration($id);
                if (!\is_string($data['extraRevision'] ?? null) || !hash_equals($configuration['revision'], $data['extraRevision'])) {
                    return $this->reply(['error' => 'Invalid selection.'], 409);
                }
                $prepared = $this->extraFields->prepare($configuration, $extraPatch);
                if ([] !== $prepared['errors']) {
                    return $this->reply(['error' => 'Invalid format', 'fieldErrors' => $prepared['errors']], 422);
                }
            }
            if (!$id) {
                $this->em->persist($entity);
            }
            $entity->setTitle($title);
            // Do not rewrite existing rich content when it was not changed.
            if (!$id || $data['description'] !== $this->fields($entity)['description']) {
                $entity->setDescription($description);
            }
            $this->em->flush();
            if (null !== $prepared) {
                $this->extraFields->persist((int) $entity->getId(), $prepared);
            }
            if (!$id) {
                Event::addEvent(
                    $promotion ? LOG_PROMOTION_CREATE : LOG_CAREER_CREATE,
                    $promotion ? LOG_PROMOTION_ID : LOG_CAREER_ID,
                    $entity->getId(),
                    api_get_utc_datetime(),
                    (int) $actor->getId(),
                );
            }

            return $this->reply(['id' => (int) $entity->getId()], $id ? 200 : 201);
        });
    }

    #[Route('/diagram/{id}', name: 'diagram', requirements: ['id' => '[1-9]\d*'], methods: ['GET'], priority: 10)]
    public function diagram(string $kind, int $id, Request $request): JsonResponse
    {
        $this->scope($request, 'careers' === $kind && $this->userHelper->hasRole('ROLE_HR'));
        if ('careers' !== $kind || 'true' !== $this->settings->getSetting('session.allow_career_diagram', true)) {
            throw $this->createAccessDeniedException();
        }
        $career = $this->find($kind, $id);
        $rows = $this->em->createQueryBuilder()->select('f.variable, v.fieldValue')->from(ExtraFieldValues::class, 'v')
            ->join('v.field', 'f')->where('f.itemType = :type')->andWhere('v.itemId = :id')
            ->andWhere('f.variable IN (:variables)')->setParameter('type', ExtraField::CAREER_FIELD_TYPE)
            ->setParameter('id', $id)->setParameter('variables', ['career_diagram', 'career_urls'])
            ->orderBy('v.id', 'ASC')->getQuery()->getArrayResult()
        ;
        $values = [];
        foreach ($rows as $row) {
            $values[$row['variable']][] = $row['fieldValue'];
        }
        $diagram = CareerDiagramData::read($values['career_diagram'][0] ?? null, $values['career_urls'][0] ?? null);
        if (\count($values['career_diagram'] ?? []) > 1) {
            $diagram = CareerDiagramData::read(null, $values['career_urls'][0] ?? null);
            $diagram['unavailable'] = true;
        }

        return $this->reply(['title' => $career->getTitle()] + $diagram);
    }

    #[Route('/operations/{id}', name: 'operations', requirements: ['id' => '[1-9]\d*'], methods: ['GET'], priority: 10)]
    #[IsGranted('ROLE_ADMIN')]
    public function operations(string $kind, int $id, Request $request): JsonResponse
    {
        $this->scope($request);
        $portalId = (int) $this->accessUrls->getCurrent()->getId();
        $entity = $this->find($kind, $id);
        $graph = $this->operationGraph($entity, $portalId);
        $available = [];
        $assigned = [];
        $careers = [];
        if ($entity instanceof Promotion) {
            $rows = $this->em->createQueryBuilder()
                ->select('s.id, s.title, IDENTITY(s.promotion) AS promotionId, p.title AS promotionTitle')
                ->from(Session::class, 's')->innerJoin('s.urls', 'portal')->leftJoin('s.promotion', 'p')
                ->where('IDENTITY(portal.url) = :portal')
                ->andWhere('(SELECT COUNT(r.id) FROM '.AccessUrlRelSession::class.' r WHERE r.session = s) = 1')
                ->setParameter('portal', $portalId)->orderBy('s.title', 'ASC')->addOrderBy('s.id', 'ASC')
                ->getQuery()->getArrayResult()
            ;
            foreach ($rows as $row) {
                $source = (int) $row['promotionId'] ?: null;
                $item = ['id' => (int) $row['id'], 'label' => $row['title'].' (#'.$row['id'].')', 'promotionId' => $source];
                if ($source === $id) {
                    $assigned[] = $item;
                } else {
                    if (null !== $source) {
                        $item['label'] .= ' — '.$row['promotionTitle'];
                    }
                    $available[] = $item;
                }
            }
            foreach ($this->em->getRepository(Career::class)->findBy([], ['title' => 'ASC', 'id' => 'ASC']) as $career) {
                $careers[] = ['value' => (int) $career->getId(), 'label' => $career->getTitle()];
            }
        }

        return $this->reply([
            'title' => $entity->getTitle(),
            'status' => $entity->getStatus(),
            'careerId' => $entity instanceof Promotion ? (int) $entity->getCareer()->getId() : null,
            'careers' => $careers,
            'available' => $available,
            'assigned' => $assigned,
            'sessionCount' => \count($graph['sessions']),
            'promotionCount' => \count($graph['promotions']),
            'protectedCount' => $graph['protectedCount'],
            'revision' => $graph['revision'],
        ]);
    }

    #[Route('/operations/{id}', name: 'apply_operations', requirements: ['id' => '[1-9]\d*'], methods: ['POST'], priority: 10)]
    #[IsGranted('ROLE_ADMIN')]
    public function applyOperations(string $kind, int $id, Request $request): JsonResponse
    {
        $this->scope($request);
        $portalId = (int) $this->accessUrls->getCurrent()->getId();

        try {
            $data = $request->toArray();
        } catch (Throwable) {
            return $this->reply(['error' => 'Invalid selection.'], 400);
        }
        $status = $data['status'] ?? null;
        $careerId = $data['careerId'] ?? null;
        $added = $data['added'] ?? null;
        $removed = $data['removed'] ?? null;
        if (!\in_array($status, [0, 1], true) || !\is_string($data['revision'] ?? null)
            || !\is_array($added) || !array_is_list($added) || !\is_array($removed) || !array_is_list($removed)
            || \count($added) + \count($removed) > 200
            || ('promotions' === $kind ? (!\is_int($careerId) || $careerId < 1) : (null !== $careerId || [] !== $added || [] !== $removed))
        ) {
            return $this->reply(['error' => 'Invalid selection.'], 422);
        }
        $sources = [];
        foreach ($added as $row) {
            if (!\is_array($row) || !\is_int($row['id'] ?? null) || $row['id'] < 1 || !\array_key_exists('promotionId', $row)
                || (null !== $row['promotionId'] && (!\is_int($row['promotionId']) || $row['promotionId'] < 1))
                || \array_key_exists($row['id'], $sources)
            ) {
                return $this->reply(['error' => 'Invalid selection.'], 422);
            }
            $sources[$row['id']] = $row['promotionId'];
        }
        $removals = [];
        foreach ($removed as $sessionId) {
            if (!\is_int($sessionId) || $sessionId < 1 || isset($removals[$sessionId]) || \array_key_exists($sessionId, $sources)) {
                return $this->reply(['error' => 'Invalid selection.'], 422);
            }
            $removals[$sessionId] = true;
        }

        return $this->em->wrapInTransaction(function () use ($kind, $id, $portalId, $data, $status, $careerId, $sources, $removals): JsonResponse {
            $entity = $this->find($kind, $id, true);
            $graph = $this->operationGraph($entity, $portalId, true);
            if (!hash_equals($graph['revision'], $data['revision'])) {
                return $this->reply(['error' => 'The selection has changed. Reload before saving.'], 409);
            }
            $statusChanged = $status !== $entity->getStatus();
            $careerChanged = $entity instanceof Promotion && $careerId !== (int) $entity->getCareer()->getId();
            // Career metadata is global. Do not cascade into shared or foreign portal sessions.
            if (($statusChanged || $careerChanged) && $graph['protectedCount'] > 0) {
                return $this->reply(['error' => 'Some related sessions are shared with or belong to another portal.'], 409);
            }
            $career = null;
            if ($careerChanged) {
                $career = $this->em->find(Career::class, $careerId, LockMode::PESSIMISTIC_WRITE);
                if (!$career instanceof Career) {
                    return $this->reply(['error' => 'Invalid selection.'], 422);
                }
            }
            $changes = [];
            $ids = array_merge(array_keys($sources), array_keys($removals));
            sort($ids, SORT_NUMERIC);
            // Validate every requested session before changing any entity.
            foreach ($ids as $sessionId) {
                $session = $this->em->find(Session::class, $sessionId, LockMode::PESSIMISTIC_WRITE);
                if (!$session instanceof Session || !$this->exclusiveSession($sessionId, $portalId, true)) {
                    return $this->reply(['error' => 'Access denied.'], 403);
                }
                $current = (int) $session->getPromotion()?->getId() ?: null;
                $remove = isset($removals[$sessionId]);
                if ($remove ? $current !== $id : ($current === $id || $current !== $sources[$sessionId])) {
                    return $this->reply(['error' => 'The selection has changed. Reload before saving.'], 409);
                }
                $changes[$sessionId] = $session;
            }
            // Membership changes never change visibility by themselves, matching legacy.
            if ($entity instanceof Promotion) {
                foreach ($changes as $sessionId => $session) {
                    $session->setPromotion(isset($removals[$sessionId]) ? null : $entity);
                }
                if ($career instanceof Career) {
                    $entity->setCareer($career);
                }
            }
            if ($statusChanged) {
                $entity->setStatus($status);
                foreach ($graph['promotions'] as $promotion) {
                    $promotion->setStatus($status);
                }
                // The legacy flag changes visibility, NOT the session lifecycle status.
                foreach ($graph['sessions'] + $changes as $sessionId => $session) {
                    if (!isset($removals[$sessionId])) {
                        $session->setVisibility($status);
                    }
                }
            }
            $this->em->flush();

            return $this->reply(['success' => true]);
        });
    }

    #[Route('/structure/{id}', name: 'structure', requirements: ['id' => '[1-9]\d*'], methods: ['GET'], priority: 10)]
    #[IsGranted('ROLE_ADMIN')]
    public function structure(string $kind, int $id, Request $request): JsonResponse
    {
        $this->scope($request);
        $entity = $this->find($kind, $id);
        $graph = $this->operationGraph($entity, (int) $this->accessUrls->getCurrent()->getId());

        return $this->reply([
            'title' => $entity->getTitle(),
            'revision' => $graph['revision'],
            'sessionCount' => \count($graph['sessions']),
            'promotionCount' => $entity instanceof Career ? \count($graph['promotions']) : 0,
        ]);
    }

    #[Route('/structure/{id}/{action}', name: 'change_structure', requirements: ['id' => '[1-9]\d*', 'action' => 'copy|delete'], methods: ['POST'], priority: 10)]
    #[IsGranted('ROLE_ADMIN')]
    public function changeStructure(string $kind, int $id, string $action, Request $request): JsonResponse
    {
        $actor = $this->scope($request);
        $portalId = (int) $this->accessUrls->getCurrent()->getId();

        try {
            $data = $request->toArray();
        } catch (Throwable) {
            return $this->reply(['error' => 'Invalid selection.'], 400);
        }
        if (!\is_string($data['revision'] ?? null)) {
            return $this->reply(['error' => 'Invalid selection.'], 422);
        }

        return $this->em->wrapInTransaction(function () use ($kind, $id, $action, $actor, $portalId, $data): JsonResponse {
            $entity = $this->find($kind, $id, true);
            $graph = $this->operationGraph($entity, $portalId, true);
            if (!hash_equals($graph['revision'], $data['revision'])) {
                return $this->reply(['error' => 'The selection has changed. Reload before saving.'], 409);
            }
            if ($graph['protectedCount'] > 0) {
                return $this->reply(['error' => 'Some related sessions are shared with or belong to another portal.'], 409);
            }
            if ('delete' === $action) {
                return $this->deleteStructure($entity, $graph, $actor);
            }

            // The legacy copy is synchronous and uses the current legacy user and portal.
            // Reject inconsistent contexts before creating anything.
            if ([] !== $graph['sessions'] && ((int) api_get_user_id() !== (int) $actor->getId()
                || api_get_current_access_url_id() !== $portalId
                || Database::getManager()->getConnection() !== $this->em->getConnection())) {
                return $this->reply(['error' => 'Access denied.'], 403);
            }
            if (\count($graph['sessions']) > 100 || \count($graph['promotions']) > 100) {
                return $this->reply(['error' => 'Maximum 100 promotions and 100 sessions per copy.'], 422);
            }
            $courseIds = [];
            $db = $this->em->getConnection();
            $suffix = RowLock::forUpdate($db);
            foreach ($graph['sessions'] as $sessionId => $session) {
                $courseIds[$sessionId] = $this->sessionCourseIds($sessionId, true);
                foreach ($courseIds[$sessionId] as $courseId) {
                    if (!$db->fetchOne('SELECT 1 FROM access_url_rel_course WHERE c_id = ? AND access_url_id = ?'.$suffix, [$courseId, $portalId])) {
                        return $this->reply(['error' => 'Some related courses are not available on this portal.'], 409);
                    }
                }
                foreach ($session->getGeneralCoaches() as $coach) {
                    if (!$this->urls->isUrlActiveForUser($this->accessUrls->getCurrent(), $coach)) {
                        return $this->reply(['error' => 'Some related coaches are not available on this portal.'], 409);
                    }
                }
            }

            $career = $entity instanceof Career ? new Career() : $entity->getCareer();
            if ($entity instanceof Career) {
                $career->setTitle($entity->getTitle().' '.$this->translator->trans('Copy'))
                    ->setDescription($entity->getDescription() ?? '')->setStatus($entity->getStatus())
                ;
                $this->em->persist($career);
                $this->em->flush();
                $this->logStructure($career, $actor);
            }
            $copies = [];
            foreach ($graph['promotions'] as $promotionId => $promotion) {
                $copy = (new Promotion())->setCareer($career)->setTitle($promotion->getTitle().' '.$this->translator->trans('Copy'))
                    ->setDescription($promotion->getDescription() ?? '')->setStatus($promotion->getStatus())
                ;
                $this->em->persist($copy);
                $copies[$promotionId] = $copy;
            }
            $this->em->flush();
            foreach ($copies as $copy) {
                $this->logStructure($copy, $actor);
            }
            foreach ($graph['sessions'] as $sessionId => $session) {
                // Match Promotion::copy(): copy base-course associations and general coaches,
                // not new base courses, course coaches, learners or session-specific content.
                $copyId = SessionManager::copy($sessionId, true, false, false, true, false);
                if (!$copyId || (int) $copyId === $sessionId) {
                    throw new RuntimeException('The session could not be duplicated.');
                }
                $copy = $this->em->find(Session::class, (int) $copyId);
                if (!$copy instanceof Session || !$this->exclusiveSession((int) $copyId, $portalId, true)
                    || $this->sessionCourseIds((int) $copyId) !== $courseIds[$sessionId]) {
                    throw new RuntimeException('The duplicated session could not be verified.');
                }
                $this->em->refresh($copy);
                $copy->setPromotion($copies[(int) $session->getPromotion()->getId()]);
            }
            $this->em->flush();
            $copyId = $entity instanceof Career ? $career->getId() : $copies[$id]->getId();

            return $this->reply(['id' => (int) $copyId], 201);
        });
    }

    private function deleteStructure(Career|Promotion $entity, array $graph, User $actor): JsonResponse
    {
        $id = (int) $entity->getId();
        $promotion = $entity instanceof Promotion;
        // Both career and promotion are referenced by announcements with ON DELETE CASCADE.
        if ($this->em->getRepository(SysAnnouncement::class)->count([$promotion ? 'promotion' : 'career' => $id]) > 0) {
            return $this->reply(['error' => 'Remove related announcements before deleting this item.'], 409);
        }
        if (!$promotion) {
            if ([] !== $graph['promotions'] || $this->em->getRepository(UserCareer::class)->count(['career' => $id]) > 0) {
                return $this->reply(['error' => 'Remove related promotions and user associations before deleting this career.'], 409);
            }
            $values = $this->em->createQueryBuilder()->select('v')->from(ExtraFieldValues::class, 'v')
                ->innerJoin('v.field', 'f')->where('v.itemId = :id')->andWhere('f.itemType = :type')
                ->setParameter('id', $id)->setParameter('type', ExtraField::CAREER_FIELD_TYPE)
                ->getQuery()->getResult()
            ;
            foreach ($values as $value) {
                $this->em->remove($value);
            }
        } else {
            // Flush the nullable FK before removing the promotion. The database otherwise
            // cascades the promotion deletion to sessions (and their academic records).
            foreach ($graph['sessions'] as $session) {
                $session->setPromotion(null);
            }
            $this->em->flush();
        }
        $this->em->remove($entity);
        $this->em->flush();
        Event::addEvent(
            $promotion ? LOG_PROMOTION_DELETE : LOG_CAREER_DELETE,
            $promotion ? LOG_PROMOTION_ID : LOG_CAREER_ID,
            $id,
            api_get_utc_datetime(),
            (int) $actor->getId(),
        );

        return $this->reply(['success' => true]);
    }

    private function logStructure(Career|Promotion $entity, User $actor): void
    {
        $promotion = $entity instanceof Promotion;
        Event::addEvent(
            $promotion ? LOG_PROMOTION_CREATE : LOG_CAREER_CREATE,
            $promotion ? LOG_PROMOTION_ID : LOG_CAREER_ID,
            $entity->getId(),
            api_get_utc_datetime(),
            (int) $actor->getId(),
        );
    }

    /**
     * @return list<int>
     */
    private function sessionCourseIds(int $sessionId, bool $lock = false): array
    {
        $db = $this->em->getConnection();
        $suffix = $lock ? RowLock::forUpdate($db) : '';

        return array_map('intval', $db->fetchFirstColumn(
            'SELECT c_id FROM session_rel_course WHERE session_id = ? ORDER BY c_id'.$suffix,
            [$sessionId],
        ));
    }

    private function operationGraph(Career|Promotion $entity, int $portalId, bool $lock = false): array
    {
        $promotions = [];
        if ($entity instanceof Career) {
            $query = $this->em->createQueryBuilder()->select('p')->from(Promotion::class, 'p')
                ->where('p.career = :career')->setParameter('career', (int) $entity->getId())->orderBy('p.id', 'ASC')->getQuery()
            ;
            if ($lock) {
                $query->setLockMode(LockMode::PESSIMISTIC_WRITE)->setHint(Query::HINT_REFRESH, true);
            }
            foreach ($query->getResult() as $promotion) {
                $promotions[(int) $promotion->getId()] = $promotion;
            }
        } else {
            $promotions[(int) $entity->getId()] = $entity;
        }
        $sessions = [];
        $protected = 0;
        $snapshot = [];
        if ([] !== $promotions) {
            $query = $this->em->createQueryBuilder()->select('s')->from(Session::class, 's')
                ->where('s.promotion IN (:promotions)')->setParameter('promotions', array_keys($promotions))
                ->orderBy('s.id', 'ASC')->getQuery()
            ;
            if ($lock) {
                $query->setLockMode(LockMode::PESSIMISTIC_WRITE)->setHint(Query::HINT_REFRESH, true);
            }
            foreach ($query->getResult() as $session) {
                $sessionId = (int) $session->getId();
                $sessions[$sessionId] = $session;
                $exclusive = $this->exclusiveSession($sessionId, $portalId, $lock);
                $protected += $exclusive ? 0 : 1;
                $snapshot[] = [$sessionId, $session->getPromotion()?->getId(), $session->getVisibility(), $exclusive];
            }
        }
        $promotionSnapshot = array_map(static fn (Promotion $promotion): array => [$promotion->getId(), $promotion->getStatus()], $promotions);

        return [
            'promotions' => $promotions,
            'sessions' => $sessions,
            'protectedCount' => $protected,
            'revision' => hash('sha256', serialize([$this->revision($entity), $promotionSnapshot, $snapshot])),
        ];
    }

    private function exclusiveSession(int $id, int $portalId, bool $lock): bool
    {
        // Lock the portal relation rows too; a session can be shared across URLs.
        $db = $this->em->getConnection();
        $suffix = $lock ? RowLock::forUpdate($db) : '';
        $portals = $db->fetchFirstColumn('SELECT access_url_id FROM access_url_rel_session WHERE session_id = ? ORDER BY access_url_id'.$suffix, [$id]);

        return [$portalId] === array_map('intval', $portals);
    }

    private function scope(Request $request, bool $allowCareerRead = false): User
    {
        $actor = $this->getUser();
        $portal = $this->accessUrls->getCurrent();
        if (!$actor instanceof User || !$actor->isActive() || !$portal instanceof AccessUrl
            || !$this->urls->isUrlActiveForUser($portal, $actor)
            || ($this->accessUrls->isMultiple() && $portal->getUrl() !== $request->getSchemeAndHttpHost().'/')
            || $this->studentView->isActive()
            || (!$this->isGranted('ROLE_ADMIN') && (!$allowCareerRead || !$actor->isSessionAdmin()
                || 'true' !== $this->settings->getSetting('session.allow_session_admin_read_careers', true)))
        ) {
            throw $this->createAccessDeniedException();
        }

        return $actor;
    }

    private function entityClass(string $kind): string
    {
        return 'promotions' === $kind ? Promotion::class : Career::class;
    }

    private function find(string $kind, int $id, bool $lock = false): Career|Promotion
    {
        $entity = $this->em->find($this->entityClass($kind), $id, $lock ? LockMode::PESSIMISTIC_WRITE : LockMode::NONE);
        if (!$entity instanceof Career && !$entity instanceof Promotion) {
            throw $this->createNotFoundException();
        }

        return $entity;
    }

    private function fields(Career|Promotion $entity): array
    {
        return [
            'title' => $entity->getTitle(),
            'description' => Security::remove_XSS($entity->getDescription() ?? '', COURSEMANAGER),
            'status' => $entity->getStatus(),
            'careerId' => $entity instanceof Promotion ? (int) $entity->getCareer()->getId() : null,
            'createdAt' => $entity->getCreatedAt()?->format('Y-m-d H:i:s'),
        ];
    }

    private function revision(Career|Promotion $entity): string
    {
        return hash('sha256', serialize([$entity->getTitle(), $entity->getDescription(), $entity->getStatus(), $entity instanceof Promotion ? $entity->getCareer()->getId() : null]));
    }

    private function reply(array $data, int $status = 200): JsonResponse
    {
        return $this->json($data, $status, ['Cache-Control' => 'private, no-store']);
    }
}
