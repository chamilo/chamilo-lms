<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Controller;

use Chamilo\CoreBundle\Entity\AccessUrl;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Entity\UserRelUser;
use Chamilo\CoreBundle\Helpers\AccessUrlHelper;
use Chamilo\CoreBundle\Helpers\NameConventionHelper;
use Chamilo\CoreBundle\Repository\Node\AccessUrlRepository;
use Chamilo\CoreBundle\Repository\Node\UserRepository;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Exception\JsonException;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_HR')]
#[Route('/social/student-linking-data')]
final class RequestStudentLinkingController extends AbstractController
{
    private const array TYPES = [UserRelUser::USER_RELATION_TYPE_HRM_REQUEST, UserRelUser::USER_RELATION_TYPE_HRM];
    private const int MAX_REQUESTS = 100;

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly SettingsManager $settings,
        private readonly AccessUrlHelper $accessUrls,
        private readonly AccessUrlRepository $urls,
        private readonly UserRepository $users,
        private readonly NameConventionHelper $nameConventionHelper,
    ) {}

    #[Route('', name: 'social_student_linking_data', methods: ['GET'], priority: 10)]
    public function index(Request $request): JsonResponse
    {
        [$actor, $url] = $this->scope($request);
        $relations = $this->em->createQueryBuilder()->select('r', 'u')->from(UserRelUser::class, 'r')
            ->innerJoin('r.user', 'u')->innerJoin('u.portals', 'p')
            ->where('r.friend = :actor AND p.url = :url AND r.relationType IN (:types)')
            ->setParameter('actor', (int) $actor->getId())->setParameter('url', (int) $url->getId())->setParameter('types', self::TYPES)
            ->orderBy('u.firstname', 'ASC')->addOrderBy('u.lastname', 'ASC')->addOrderBy('u.id', 'ASC')
            ->getQuery()->getResult()
        ;
        $pending = [];
        $linked = [];
        foreach ($relations as $relation) {
            $user = $relation->getUser();
            if (UserRelUser::USER_RELATION_TYPE_HRM_REQUEST === $relation->getRelationType()) {
                $pending[] = $this->userRow($user);
            } else {
                $linked[] = $this->userRow($user);
            }
        }

        return $this->reply(['hrm' => $this->userRow($actor), 'pending' => $pending, 'linked' => $linked]);
    }

    #[Route('/search', name: 'social_student_linking_search', methods: ['GET'], priority: 10)]
    public function search(Request $request): JsonResponse
    {
        [$actor, $url] = $this->scope($request);
        $keyword = trim($request->query->getString('q'));
        if (mb_strlen($keyword) < 3 || mb_strlen($keyword) > 100) {
            return $this->reply(['items' => []]);
        }
        $qb = $this->users->createQueryBuilder('u');
        $this->users->addActiveAndNotAnonUserQueryBuilder($qb);
        $this->users->addAccessUrlQueryBuilder((int) $url->getId(), $qb);
        $qb->andWhere('u.roles LIKE :role AND u.id <> :actorId')
            ->andWhere("(u.firstname LIKE :keyword ESCAPE '!' OR u.lastname LIKE :keyword ESCAPE '!' OR u.username LIKE :keyword ESCAPE '!')")
            ->andWhere('NOT EXISTS (SELECT r.id FROM '.UserRelUser::class.' r WHERE r.user = u AND r.friend = :actor AND r.relationType IN (:types))')
            ->setParameter('role', '%"ROLE_STUDENT"%')->setParameter('actorId', $actor->getId())
            ->setParameter('keyword', '%'.strtr($keyword, ['!' => '!!', '%' => '!%', '_' => '!_']).'%')->setParameter('actor', (int) $actor->getId())->setParameter('types', self::TYPES)
            ->orderBy('u.firstname', 'ASC')->addOrderBy('u.lastname', 'ASC')->addOrderBy('u.id', 'ASC')->setMaxResults(30)
        ;
        $items = [];
        foreach ($qb->getQuery()->getResult() as $user) {
            $items[] = ['id' => $user->getId(), 'label' => $this->nameConventionHelper->getCompleteName($user, true)];
        }

        return $this->reply(['items' => $items]);
    }

    #[Route('', name: 'social_student_linking_request', methods: ['POST'], priority: 10)]
    public function create(Request $request): JsonResponse
    {
        [$actor, $url] = $this->scope($request);

        try {
            $data = $request->toArray();
        } catch (JsonException) {
            return $this->reply(['error' => 'Invalid data'], 422);
        }
        $ids = $data['studentIds'] ?? null;
        if (!\is_array($ids) || !array_is_list($ids) || [] === $ids || \count($ids) > self::MAX_REQUESTS) {
            return $this->reply(['error' => 'Invalid data'], 422);
        }
        foreach ($ids as $id) {
            if (!\is_int($id) || $id <= 0 || $id === $actor->getId()) {
                return $this->reply(['error' => 'Invalid data'], 422);
            }
        }
        $ids = array_values(array_unique($ids));

        try {
            return $this->em->wrapInTransaction(function () use ($actor, $url, $ids): JsonResponse {
                // Serialize submissions by this HR manager. Lock existing relations as well,
                // since the administrator may approve a request while this form is open.
                $this->em->lock($actor, LockMode::PESSIMISTIC_WRITE);
                $students = $this->users->createQueryBuilder('u')->innerJoin('u.portals', 'p')
                    ->where('u.id IN (:ids) AND p.url = :url')->setParameter('ids', $ids)->setParameter('url', (int) $url->getId())
                    ->getQuery()->getResult()
                ;
                if (\count($students) !== \count($ids)) {
                    return $this->reply(['error' => 'Invalid data'], 422);
                }
                foreach ($students as $student) {
                    if (!$student->isStudent() || !$student->isActive()) {
                        return $this->reply(['error' => 'Invalid data'], 422);
                    }
                }
                $existing = $this->em->createQueryBuilder()->select('r')->from(UserRelUser::class, 'r')
                    ->where('r.friend = :actor AND r.user IN (:ids) AND r.relationType IN (:types)')
                    ->setParameter('actor', (int) $actor->getId())->setParameter('ids', $ids)->setParameter('types', self::TYPES)
                    ->getQuery()->setLockMode(LockMode::PESSIMISTIC_WRITE)->getResult()
                ;
                $skip = [];
                foreach ($existing as $relation) {
                    $skip[$relation->getUser()->getId()] = true;
                }
                $added = 0;
                foreach ($students as $student) {
                    if (isset($skip[$student->getId()])) {
                        continue;
                    }
                    $relation = (new UserRelUser())->setUser($student)->setFriend($actor)
                        ->setRelationType(UserRelUser::USER_RELATION_TYPE_HRM_REQUEST)
                    ;
                    $this->em->persist($relation);
                    ++$added;
                }

                return $this->reply(['added' => $added]);
            });
        } catch (UniqueConstraintViolationException) {
            return $this->reply(['error' => 'This student linking request is no longer available.'], 409);
        }
    }

    /**
     * @return array{User, AccessUrl}
     */
    private function scope(Request $request): array
    {
        $actor = $this->getUser();
        $url = $this->accessUrls->getCurrent();
        if (!$actor instanceof User || !$actor->isHRM() || !$actor->isActive() || !$url instanceof AccessUrl || null === $url->getId()
            || !$this->urls->isUrlActiveForUser($url, $actor)
            || ($this->urls->count([]) > 1 && $url->getUrl() !== $request->getSchemeAndHttpHost().'/')
            || !\in_array($this->settings->getSetting('admin.show_link_request_hrm_user', true), ['true', true], true)
        ) {
            throw $this->createAccessDeniedException();
        }

        return [$actor, $url];
    }

    private function userRow(User $user): array
    {
        return [
            'id' => $user->getId(),
            'name' => $this->nameConventionHelper->getCompleteName($user),
            'username' => $user->getUsername(),
            'avatar' => $this->users->getUserPicture($user->getId(), UserRepository::USER_IMAGE_SIZE_ORIGINAL, false),
        ];
    }

    private function reply(array $data, int $status = 200): JsonResponse
    {
        return new JsonResponse($data, $status, ['Cache-Control' => 'private, no-store']);
    }
}
