<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Controller\Admin;

use Chamilo\CoreBundle\Entity\AccessUrl;
use Chamilo\CoreBundle\Entity\AccessUrlRelCourse;
use Chamilo\CoreBundle\Entity\AccessUrlRelUser;
use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\CourseRelUser;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Entity\UserRelUser;
use Chamilo\CoreBundle\Helpers\AccessUrlHelper;
use Chamilo\CoreBundle\Helpers\AccessUrlScopeHelper;
use Chamilo\CoreBundle\Repository\Node\AccessUrlRepository;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

use const COURSE_RELATION_TYPE_RRHH;
use const DRH;
use const SESSIONADMIN;

/**
 * The users or the courses that a human resources manager follows and, in the other direction, the human resources
 * managers of a user.
 */
#[IsGranted('ROLE_ADMIN')]
final class HrmAssignmentController extends AbstractController
{
    private const int PAGE_SIZE = 50;

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly AccessUrlHelper $accessUrls,
        private readonly AccessUrlRepository $urls,
        private readonly AccessUrlScopeHelper $accessUrlScope,
    ) {}

    #[Route('/admin/hrm-{kind}-data/{id}', name: 'admin_hrm_assignment_data', requirements: ['kind' => 'users|courses|managers', 'id' => '\d+'], methods: ['GET', 'POST'], priority: 10)]
    public function assignments(string $kind, int $id, Request $request): JsonResponse
    {
        $actor = $this->getUser();
        $url = $this->accessUrls->getCurrent();
        $multiple = $this->urls->count([]) > 1;
        if (!$actor instanceof User || !$actor->isActive() || !$url instanceof AccessUrl || !$this->urls->isUrlActiveForUser($url, $actor)
            || ($multiple && $url->getUrl() !== $request->getSchemeAndHttpHost().'/')
        ) {
            throw $this->createAccessDeniedException();
        }

        if ($request->isMethod('POST')) {
            return $this->em->wrapInTransaction(fn (): JsonResponse => $this->process($request, $actor, $url, $id, $kind, $multiple, true));
        }

        return $this->process($request, $actor, $url, $id, $kind, $multiple, false);
    }

    private function process(Request $request, User $actor, AccessUrl $url, int $id, string $kind, bool $multiple, bool $write): JsonResponse
    {
        $courses = 'courses' === $kind;
        $managers = 'managers' === $kind;
        $target = $this->em->find(User::class, $id, $write ? LockMode::PESSIMISTIC_WRITE : LockMode::NONE);
        if (!$target instanceof User || !$target->isActive() || !$this->urls->isUrlActiveForUser($url, $target)) {
            throw $this->createAccessDeniedException();
        }
        if ($managers && !$this->accessUrlScope->canManageAccount($actor, $target)) {
            throw $this->createAccessDeniedException();
        }
        $manager = $managers || $target->isHRM() || $target->isAdmin() || $target->hasRole('ROLE_PLATFORM_ADMIN') || $target->isSuperAdmin() || $target->isSessionAdmin();
        if (!$manager && ($courses || !$target->isStudentBoss())) {
            throw $this->createAccessDeniedException();
        }

        $type = $courses ? COURSE_RELATION_TYPE_RRHH : ($manager ? UserRelUser::USER_RELATION_TYPE_HRM : UserRelUser::USER_RELATION_TYPE_BOSS);
        $field = match ($kind) {
            'courses' => 'course',
            'managers' => 'friend',
            default => 'user',
        };
        $owner = 'users' === $kind ? 'friend' : 'user';
        $portalField = $courses ? 'course' : 'user';
        $relation = $courses ? CourseRelUser::class : UserRelUser::class;
        $membership = $courses ? AccessUrlRelCourse::class : AccessUrlRelUser::class;
        // These links have no portal column. Protect pairs that also share a different portal.
        $shared = 'EXISTS (SELECT peer.id FROM '.$membership.' peer INNER JOIN '.AccessUrlRelUser::class.' managerPortal WITH managerPortal.url = peer.url WHERE peer.'.$portalField.' = item AND peer.url <> :url AND managerPortal.user = :target)';
        $links = $this->em->createQueryBuilder()->select('r', 'item')->from($relation, 'r')
            ->innerJoin('r.'.$field, 'item')
            ->andWhere('r.'.$owner.' = :target AND r.relationType = :type')
            ->setParameter('target', (int) $target->getId())->setParameter('type', $type)
        ;
        $this->scope($links, $membership, $portalField, $url, $courses);
        $editable = [];
        $assigned = [];
        $state = [$actor->getId(), $url->getId(), $id, $kind, $type];
        $protected = [];
        if ($multiple) {
            $protected = array_flip((clone $links)->select('item.id')->andWhere($shared)->getQuery()->getSingleColumnResult());
        }
        foreach ($links->orderBy('r.id', 'ASC')->getQuery()->getResult() as $link) {
            $item = match ($kind) {
                'courses' => $link->getCourse(),
                'managers' => $link->getFriend(),
                default => $link->getUser(),
            };
            $key = $item->getId();
            $locked = isset($protected[$key]);
            $state[] = [$link->getId(), $key, $locked];
            $assigned[$key] = $this->label($item) + ['protected' => $locked];
            if (!$locked) {
                $editable[$key][] = $link;
            }
        }
        $revision = hash('sha256', serialize($state));
        $available = $this->em->createQueryBuilder()->select('item')->from($courses ? Course::class : User::class, 'item')
            ->andWhere('NOT EXISTS (SELECT existing.id FROM '.$relation.' existing WHERE existing.'.$field.' = item AND existing.'.$owner.' = :target AND existing.relationType = :type)')
            ->setParameter('target', (int) $target->getId())->setParameter('type', $type)
        ;
        $this->scope($available, $membership, $portalField, $url, $courses);
        if ($multiple) {
            $available->andWhere('NOT '.$shared);
        }
        if ($managers) {
            $available->andWhere('item.id <> :target AND item.status = :status AND item.active = :active')
                ->setParameter('status', DRH)
                ->setParameter('active', User::ACTIVE)
            ;
        } elseif (!$courses) {
            $available->andWhere('item.id NOT IN (:excluded) AND item.status NOT IN (:statuses)')
                ->setParameter('excluded', [$actor->getId(), $id])
                ->setParameter('statuses', [User::ANONYMOUS, DRH, SESSIONADMIN])
            ;
            if (!$multiple) {
                $available->andWhere('item.active <> :automatic')->setParameter('automatic', User::INACTIVE_AUTOMATIC);
            }
        }

        if ($write) {
            return $this->save($request, $target, $owner, $type, $revision, $editable, $available);
        }

        $page = $request->query->getInt('page', 1);
        if ($page < 1 || $page > 10000) {
            throw new BadRequestHttpException('Invalid page.');
        }
        $this->search($available, $request, $courses);
        $items = $available->orderBy($courses ? 'item.title' : 'item.firstname', 'ASC')->addOrderBy('item.id', 'ASC')
            ->setFirstResult(($page - 1) * self::PAGE_SIZE)->setMaxResults(self::PAGE_SIZE + 1)->getQuery()->getResult()
        ;

        return $this->response([
            'userLabel' => $target->getFullNameWithUsername(),
            'manager' => $manager && !$managers,
            'revision' => $revision,
            'assigned' => array_values($assigned),
            'items' => array_map($this->label(...), \array_slice($items, 0, self::PAGE_SIZE)),
            'hasMore' => \count($items) > self::PAGE_SIZE,
        ]);
    }

    private function scope(QueryBuilder $qb, string $membership, string $field, AccessUrl $url, bool $courses): void
    {
        $qb->innerJoin($membership, 'p', 'WITH', 'p.'.$field.' = item')
            ->andWhere('p.url = :url')->setParameter('url', (int) $url->getId())
        ;
        if ($courses) {
            $qb->andWhere('item.deletedAt IS NULL');
        } else {
            $qb->andWhere('item.active <> :deleted')->setParameter('deleted', User::SOFT_DELETED);
        }
    }

    private function search(QueryBuilder $qb, Request $request, bool $courses): void
    {
        $fields = $courses ? ['code', 'title'] : ['username', 'firstname', 'lastname', 'officialCode', 'email'];
        foreach (array_merge(['q'], $fields) as $key) {
            $text = trim($request->query->getString($key));
            if ('' === $text) {
                continue;
            }
            if (mb_strlen($text) > 150) {
                throw new BadRequestHttpException('Invalid search parameters.');
            }
            $parts = [];
            foreach ('q' === $key ? $fields : [$key] as $field) {
                $parts[] = 'LOWER(item.'.$field.') LIKE :'.$key;
            }
            if (!$courses && 'q' === $key) {
                $parts[] = "LOWER(CONCAT(item.firstname, ' ', item.lastname)) LIKE :q";
            }
            $qb->andWhere('('.implode(' OR ', $parts).')')->setParameter($key, '%'.mb_strtolower($text).'%');
        }
    }

    private function save(Request $request, User $target, string $owner, int $type, string $revision, array $editable, QueryBuilder $available): JsonResponse
    {
        $payload = $request->toArray();
        $add = $payload['added'] ?? null;
        $remove = $payload['removed'] ?? null;
        if (!\is_array($add) || !array_is_list($add) || !\is_array($remove) || !array_is_list($remove)
            || \count($add) + \count($remove) > 200 || !\is_string($payload['revision'] ?? null)
        ) {
            return $this->response(['error' => 'Invalid selection.'], 422);
        }
        $seen = [];
        foreach (array_merge($add, $remove) as $id) {
            if (!\is_int($id) || $id <= 0 || isset($seen[$id])) {
                return $this->response(['error' => 'Invalid selection.'], 422);
            }
            $seen[$id] = true;
        }
        if ($payload['revision'] !== $revision) {
            return $this->response(['error' => 'The selection has changed. Reload before saving.'], 409);
        }
        $items = [] === $add ? [] : $available->andWhere('item.id IN (:ids)')->setParameter('ids', $add)->getQuery()->getResult();
        if (\count($items) !== \count($add) || [] !== array_diff($remove, array_keys($editable))) {
            return $this->response(['error' => 'Invalid selection.'], 422);
        }
        foreach ($remove as $id) {
            foreach ($editable[$id] as $link) {
                // UserRelUserListener would also delete the independent reverse assignment.
                if ($link instanceof UserRelUser) {
                    $this->em->createQueryBuilder()->delete(UserRelUser::class, 'r')
                        ->where('r.id = :id AND r.'.$owner.' = :target AND r.relationType = :type')
                        ->setParameter('id', $link->getId())->setParameter('target', (int) $target->getId())->setParameter('type', $type)
                        ->getQuery()->execute()
                    ;
                } else {
                    $this->em->remove($link);
                }
            }
        }
        foreach ($items as $item) {
            $link = match (true) {
                $item instanceof Course => (new CourseRelUser())->setCourse($item)->setUser($target)->setStatus(DRH)->setProgress(0),
                'user' === $owner => (new UserRelUser())->setUser($target)->setFriend($item),
                default => (new UserRelUser())->setUser($item)->setFriend($target),
            };
            $this->em->persist($link->setRelationType($type));
        }

        return $this->response(['added' => \count($add), 'removed' => \count($remove)]);
    }

    private function label(Course|User $item): array
    {
        return ['id' => $item->getId(), 'label' => $item instanceof User ? $item->getFullNameWithUsername() : $item->getTitleAndCode()];
    }

    private function response(array $data, int $status = 200): JsonResponse
    {
        return $this->json($data, $status, ['Cache-Control' => 'private, no-store']);
    }
}
