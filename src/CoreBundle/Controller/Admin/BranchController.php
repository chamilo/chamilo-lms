<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Controller\Admin;

use Chamilo\CoreBundle\Controller\BaseController;
use Chamilo\CoreBundle\Helpers\AccessUrlHelper;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query\Expr\Join;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_ADMIN')]
class BranchController extends BaseController
{
    #[Route('/admin/branches/with-counts', name: 'admin_branches_with_counts', methods: ['GET'])]
    public function withCounts(EntityManagerInterface $em, AccessUrlHelper $accessUrlHelper): JsonResponse
    {
        $accessUrlId = $accessUrlHelper->getCurrent()?->getId();
        if (null === $accessUrlId) {
            return $this->json([]);
        }
        $qb = $em->createQueryBuilder();
        $qb->select('b.id, b.title, b.description, COUNT(r.id) AS roomCount')
            ->from('Chamilo\CoreBundle\Entity\Branch', 'b')
            ->leftJoin('Chamilo\CoreBundle\Entity\Room', 'r', Join::ON, 'r.branch = b.id')
            ->where('IDENTITY(b.url) = :accessUrlId')
            ->setParameter('accessUrlId', $accessUrlId)
            ->groupBy('b.id')
            ->addGroupBy('b.title')
            ->addGroupBy('b.description')
            ->orderBy('b.title', 'ASC')
        ;

        return $this->json($qb->getQuery()->getArrayResult());
    }
}
