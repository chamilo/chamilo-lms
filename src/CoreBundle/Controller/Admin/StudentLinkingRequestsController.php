<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Controller\Admin;

use Chamilo\CoreBundle\Entity\AccessUrl;
use Chamilo\CoreBundle\Entity\AccessUrlRelUser;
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
use Doctrine\ORM\QueryBuilder;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_ADMIN')]
#[Route('/admin/student-linking-requests-data')]
final class StudentLinkingRequestsController extends AbstractController
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly SettingsManager $settings,
        private readonly AccessUrlHelper $accessUrls,
        private readonly AccessUrlRepository $urls,
        private readonly UserRepository $users,
        private readonly NameConventionHelper $nameConventionHelper,
    ) {}

    #[Route('', name: 'admin_student_linking_requests_data', methods: ['GET'], priority: 10)]
    public function index(Request $request): JsonResponse
    {
        $this->scope($request);

        return $this->reply(['enabled' => true]);
    }

    #[Route('/search', name: 'admin_student_linking_requests_search', methods: ['GET'], priority: 10)]
    public function search(Request $request): JsonResponse
    {
        $url = $this->scope($request);
        $keyword = trim($request->query->getString('q'));
        if (mb_strlen($keyword) < 3 || mb_strlen($keyword) > 100) {
            return $this->reply(['items' => []]);
        }

        // Use the same HR manager search as the former user_by_role AJAX action.
        $users = $this->users->findByRole('ROLE_HR', $keyword, (int) $url->getId());
        $items = [];
        foreach (\array_slice($users, 0, 30) as $user) {
            $items[] = $this->hrmLabel($user);
        }

        return $this->reply(['items' => $items]);
    }

    #[Route('/{hrmId}', name: 'admin_student_linking_requests_list', requirements: ['hrmId' => '[1-9]\d*'], methods: ['GET'], priority: 10)]
    public function list(Request $request, int $hrmId): JsonResponse
    {
        $url = $this->scope($request);
        $hrm = $this->findHrm($hrmId, $url);
        $pending = [];
        $linked = [];

        $relations = $this->relations($hrm, $url)
            ->addSelect('u')
            ->orderBy('u.firstname', 'ASC')
            ->addOrderBy('u.lastname', 'ASC')
            ->addOrderBy('r.id', 'ASC')
            ->getQuery()->getResult()
        ;
        foreach ($relations as $relation) {
            $user = $relation->getUser();
            $row = [
                'id' => $relation->getId(),
                'userId' => $user->getId(),
                'name' => $this->nameConventionHelper->getCompleteName($user),
            ];
            if (UserRelUser::USER_RELATION_TYPE_HRM_REQUEST === $relation->getRelationType()) {
                $pending[] = $row;
            } else {
                $linked[] = $row;
            }
        }

        return $this->reply(['hrm' => $this->hrmLabel($hrm), 'pending' => $pending, 'linked' => $linked]);
    }

    #[Route('/{hrmId}/{relationId}/{action}', name: 'admin_student_linking_requests_action', requirements: ['hrmId' => '[1-9]\d*', 'relationId' => '[1-9]\d*', 'action' => 'accept|reject|remove'], methods: ['POST'], priority: 10)]
    public function change(Request $request, int $hrmId, int $relationId, string $action): JsonResponse
    {
        $url = $this->scope($request);

        try {
            return $this->em->wrapInTransaction(function () use ($url, $hrmId, $relationId, $action): JsonResponse {
                $hrm = $this->findHrm($hrmId, $url);
                $relation = $this->relations($hrm, $url)
                    ->andWhere('r.id = :id')->setParameter('id', $relationId)
                    ->getQuery()->setLockMode(LockMode::PESSIMISTIC_WRITE)->getOneOrNullResult()
                ;
                if (!$relation instanceof UserRelUser) {
                    return $this->reply(['error' => 'This student linking request is no longer available.'], 404);
                }
                $expected = 'remove' === $action ? UserRelUser::USER_RELATION_TYPE_HRM : UserRelUser::USER_RELATION_TYPE_HRM_REQUEST;
                if ($expected !== $relation->getRelationType()) {
                    return $this->reply(['error' => 'This student linking request is no longer available.'], 409);
                }

                if ('accept' === $action) {
                    if ($this->em->getRepository(UserRelUser::class)->count([
                        'user' => $relation->getUser(),
                        'friend' => $hrm,
                        'relationType' => UserRelUser::USER_RELATION_TYPE_HRM,
                    ]) > 0) {
                        return $this->reply(['error' => 'This student is already linked to the Human Resources Manager.'], 409);
                    }
                    $relation->setRelationType(UserRelUser::USER_RELATION_TYPE_HRM);
                } else {
                    // HR manager links are directional. The generic postRemove listener also
                    // removes the inverse relation, which may be an independent HR manager link.
                    // Delete only the locked row, not a reciprocal social relation.
                    $this->em->createQueryBuilder()->delete(UserRelUser::class, 'r')
                        ->where('r.id = :id AND r.relationType = :type')
                        ->setParameter('id', $relationId)->setParameter('type', $expected)
                        ->getQuery()->execute()
                    ;
                    $this->em->detach($relation);
                }

                return $this->reply(['id' => $relationId]);
            });
        } catch (UniqueConstraintViolationException) {
            return $this->reply(['error' => 'This student is already linked to the Human Resources Manager.'], 409);
        }
    }

    private function scope(Request $request): AccessUrl
    {
        $actor = $this->getUser();
        $url = $this->accessUrls->getCurrent();
        if (!$actor instanceof User || !$actor->isActive() || !$url instanceof AccessUrl || null === $url->getId()
            || !$this->urls->isUrlActiveForUser($url, $actor)
            || ($this->urls->count([]) > 1 && $url->getUrl() !== $request->getSchemeAndHttpHost().'/')
            || !\in_array($this->settings->getSetting('admin.show_link_request_hrm_user', true), ['true', true], true)
        ) {
            throw $this->createAccessDeniedException();
        }

        return $url;
    }

    private function findHrm(int $id, AccessUrl $url): User
    {
        $user = $this->users->find($id);
        if (!$user instanceof User || !$user->isHRM() || !$this->em->getRepository(AccessUrlRelUser::class)->count(['user' => $user, 'url' => $url])) {
            throw $this->createNotFoundException();
        }

        return $user;
    }

    private function relations(User $hrm, AccessUrl $url): QueryBuilder
    {
        return $this->em->createQueryBuilder()->select('r')->from(UserRelUser::class, 'r')
            ->innerJoin('r.user', 'u')->innerJoin('u.portals', 'p')
            ->innerJoin('r.friend', 'h')->innerJoin('h.portals', 'hp')
            ->where('r.friend = :hrm AND p.url = :url AND hp.url = :url AND r.relationType IN (:types)')
            ->setParameter('hrm', (int) $hrm->getId())->setParameter('url', (int) $url->getId())
            ->setParameter('types', [UserRelUser::USER_RELATION_TYPE_HRM_REQUEST, UserRelUser::USER_RELATION_TYPE_HRM])
        ;
    }

    private function hrmLabel(User $user): array
    {
        return ['id' => $user->getId(), 'label' => $this->nameConventionHelper->getCompleteName($user, true)];
    }

    private function reply(array $data, int $status = 200): JsonResponse
    {
        return new JsonResponse($data, $status, ['Cache-Control' => 'private, no-store']);
    }
}
