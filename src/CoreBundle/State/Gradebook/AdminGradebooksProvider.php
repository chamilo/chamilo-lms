<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\State\Gradebook;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use Chamilo\CoreBundle\ApiResource\Gradebook\AdminGradebooks;
use Chamilo\CoreBundle\Service\Gradebook\AdminGradebookAccess;
use Chamilo\CoreBundle\Service\Gradebook\AdminGradebookReport;
use Chamilo\CoreBundle\Service\Gradebook\AdminGradebookRules;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

/** @implements ProviderInterface<AdminGradebooks> */
final readonly class AdminGradebooksProvider implements ProviderInterface
{
    public function __construct(
        private RequestStack $requests,
        private AdminGradebookAccess $access,
        private AdminGradebookReport $report,
    ) {}

    public function provide(Operation $operation, array $uriVariables = [], array $context = []): AdminGradebooks
    {
        $this->access->admin();
        $params = $this->requests->getCurrentRequest()->query;
        $mode = $params->getString('mode', 'list');
        $page = $params->getInt('page', 1);
        $limit = $params->getInt('limit', 20);
        $keyword = trim($params->getString('keyword'));
        if ($limit < 1 || $limit > 100 || $page < 1 || $page > 2147483647 || mb_strlen($keyword) > 255) {
            throw new BadRequestHttpException('Invalid data');
        }

        $response = new AdminGradebooks();
        $offset = ($page - 1) * $limit;
        if ('courses' === $mode) {
            $query = $this->access->courses()
                ->andWhere('LOCATE(:term, c.title) > 0 OR LOCATE(:term, c.code) > 0')
                ->setParameter('term', $keyword)->orderBy('c.title')->addOrderBy('c.id')->setMaxResults(30)
            ;
            $response->result = ['items' => array_map(AdminGradebookAccess::option(...), $query->getQuery()->getResult())];
        } elseif ('list' === $mode) {
            $query = $this->access->categories();
            if ('' !== $keyword) {
                $query->andWhere('LOCATE(:term, g.title) > 0 OR LOCATE(:term, c.code) > 0 OR LOCATE(:term, c.title) > 0')
                    ->setParameter('term', $keyword)
                ;
            }
            $total = (int) (clone $query)->select('COUNT(DISTINCT g.id)')->getQuery()->getSingleScalarResult();
            $rows = $query->orderBy('g.id', 'DESC')->setFirstResult($offset)->setMaxResults($limit)->getQuery()->getResult();
            $response->result = ['items' => array_map(AdminGradebookAccess::row(...), $rows), 'total' => $total];
        } elseif (\in_array($mode, ['edit', 'detail'], true)) {
            $category = $this->access->category($params->getInt('id'));
            $dependencies = $this->access->courseOptions(AdminGradebookRules::dependencies($category->getDepends()));
            $response->result = AdminGradebookAccess::row($category) + ['depends' => $dependencies];
            if ('detail' === $mode) {
                $response->result += $this->report->build($category, array_column($dependencies, 'id'), $offset, $limit);
            }
        } else {
            throw new BadRequestHttpException('Invalid data');
        }

        return $response;
    }
}
