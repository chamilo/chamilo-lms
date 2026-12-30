<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Controller\Admin;

use Chamilo\CoreBundle\Entity\AccessUrl;
use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\Sequence;
use Chamilo\CoreBundle\Entity\SequenceResource;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CoreBundle\Helpers\AccessUrlHelper;
use Chamilo\CoreBundle\Helpers\CidReqHelper;
use Chamilo\CoreBundle\Helpers\StudentViewHelper;
use Chamilo\CoreBundle\Helpers\UserHelper;
use Chamilo\CoreBundle\Repository\Node\AccessUrlRepository;
use Chamilo\CoreBundle\Service\Admin\ResourceSequenceGraph;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Fhaculty\Graph\Edge\Directed;
use Fhaculty\Graph\Graph;
use InvalidArgumentException;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Throwable;

use const FILTER_VALIDATE_INT;
use const SORT_NUMERIC;

#[IsGranted('ROLE_GLOBAL_ADMIN')]
#[Route('/admin/resource-sequence-data/{type}', name: 'admin_resource_sequence_', requirements: ['type' => '[12]'])]
final class ResourceSequenceController extends AbstractController
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly AccessUrlHelper $accessUrls,
        private readonly AccessUrlRepository $urls,
        private readonly UserHelper $userHelper,
        private readonly CidReqHelper $cidReqHelper,
        private readonly StudentViewHelper $studentView,
    ) {}

    #[Route('', name: 'list', methods: ['GET'], priority: 10)]
    public function list(int $type, Request $request): JsonResponse
    {
        [$portal, $unrestricted] = $this->scope($request);
        $resources = $this->resources($type, $portal, $unrestricted);
        $items = [];
        foreach ($this->em->getRepository(Sequence::class)->findBy([], ['title' => 'ASC', 'id' => 'ASC']) as $sequence) {
            $state = $this->state($sequence, $type, $resources, $unrestricted);
            if (null !== $state) {
                $items[] = ['value' => (int) $sequence->getId(), 'label' => $sequence->getTitle()];
            }
        }

        return $this->reply(['items' => $items, 'resources' => array_values($resources), 'canCreateEmpty' => $unrestricted]);
    }

    #[Route('/{id}', name: 'detail', requirements: ['id' => '\d+'], methods: ['GET'], priority: 10)]
    public function detail(int $type, int $id, Request $request): JsonResponse
    {
        [$portal, $unrestricted] = $this->scope($request);
        $sequence = $this->em->find(Sequence::class, $id);
        $state = $sequence ? $this->state($sequence, $type, $this->resources($type, $portal, $unrestricted), $unrestricted) : null;
        if (null === $state) {
            throw $this->createNotFoundException();
        }

        return $this->reply($state);
    }

    #[Route('/{id}', name: 'save', requirements: ['id' => '\d+'], methods: ['POST'], priority: 10)]
    public function save(int $type, int $id, Request $request): JsonResponse
    {
        [$portal, $unrestricted] = $this->scope($request);

        try {
            $payload = $request->toArray();
            $title = $payload['title'] ?? null;
            if (!\is_string($title) || '' === trim($title) || mb_strlen($title) > 255 || preg_match('/[\x00-\x1f\x7f]/', $title)) {
                throw new InvalidArgumentException('Invalid selection.');
            }
            $resources = $this->resources($type, $portal, $unrestricted);
            $submitted = ResourceSequenceGraph::validate($payload['nodes'] ?? null, $payload['edges'] ?? null, $resources);
            if (!$unrestricted && !$submitted['nodes']) {
                throw new InvalidArgumentException('Select at least one resource for the sequence.');
            }
            $sequence = $this->em->getConnection()->transactional(function () use ($type, $id, $title, $payload, $submitted, $portal, $unrestricted): Sequence {
                $sequence = $id ? $this->em->find(Sequence::class, $id, LockMode::PESSIMISTIC_WRITE) : new Sequence();
                if (!$sequence instanceof Sequence) {
                    throw $this->createNotFoundException();
                }
                // Refresh portal membership and the existing graph under the write transaction.
                $resources = $this->resources($type, $portal, $unrestricted);
                ResourceSequenceGraph::validate($submitted['nodes'], $submitted['edges'], $resources);
                if ($id) {
                    $state = $this->state($sequence, $type, $resources, $unrestricted);
                    if (null === $state) {
                        throw $this->createNotFoundException();
                    }
                    $this->checkRevision($payload, $state);
                }
                if ((!$id || $title !== $sequence->getTitle()) && strip_tags($title) !== $title) {
                    throw new InvalidArgumentException('Invalid selection.');
                }
                $graph = $sequence->hasGraph() ? $sequence->getUnSerializeGraph() : new Graph();
                $wanted = array_fill_keys($submitted['nodes'], true);
                $edges = [];
                foreach ($submitted['edges'] as [$from, $to]) {
                    $edges[$from][$to] = true;
                }
                $oldEdges = [];
                foreach ($graph->getEdges() as $edge) {
                    $oldEdges[] = $edge;
                }
                foreach ($oldEdges as $edge) {
                    $from = (int) $edge->getVertexStart()->getId();
                    $to = (int) $edge->getVertexEnd()->getId();
                    if (!isset($edges[$from][$to])) {
                        $edge->destroy();
                    }
                }
                $oldVertices = [];
                foreach ($graph->getVertices() as $vertex) {
                    $oldVertices[] = $vertex;
                }
                foreach ($oldVertices as $vertex) {
                    if (!isset($wanted[(int) $vertex->getId()])) {
                        $vertex->destroy();
                    }
                }
                foreach ($submitted['nodes'] as $resourceId) {
                    $vertex = $graph->hasVertex($resourceId) ? $graph->getVertex($resourceId) : $graph->createVertex($resourceId);
                    $vertex->setAttribute('graphviz.shape', 'record');
                    $vertex->setAttribute('graphviz.label', $resources[$resourceId]['title']);
                }
                foreach ($submitted['edges'] as [$from, $to]) {
                    $parent = $graph->getVertex($from);
                    $dependent = $graph->getVertex($to);
                    if (!$parent->hasEdgeTo($dependent)) {
                        $parent->createEdgeTo($dependent);
                    }
                }
                $sequence->setTitle(trim($title));
                if ($submitted['nodes']) {
                    $sequence->setGraphAndSerialize($graph);
                } else {
                    $sequence->setGraph('');
                }
                $this->em->persist($sequence);
                $links = $id ? $this->em->getRepository(SequenceResource::class)->findBy(['sequence' => $sequence]) : [];
                foreach ($links as $link) {
                    $resourceId = $link->getResourceId();
                    if (!isset($wanted[$resourceId])) {
                        $this->em->remove($link);
                    }
                    unset($wanted[$resourceId]);
                }
                foreach (array_keys($wanted) as $resourceId) {
                    $this->em->persist((new SequenceResource())->setSequence($sequence)->setType($type)->setResourceId($resourceId));
                }

                $this->em->flush();

                return $sequence;
            });

            return $this->reply(['id' => (int) $sequence->getId()], $id ? 200 : 201);
        } catch (InvalidArgumentException $exception) {
            return $this->reply(['error' => $exception->getMessage()], 422);
        } catch (ConflictHttpException $exception) {
            return $this->reply(['error' => $exception->getMessage()], 409);
        }
    }

    #[Route('/{id}/delete', name: 'delete', requirements: ['id' => '\d+'], methods: ['POST'], priority: 10)]
    public function delete(int $type, int $id, Request $request): JsonResponse
    {
        [$portal, $unrestricted] = $this->scope($request);
        $payload = $request->toArray();
        if (true !== ($payload['confirmed'] ?? false)) {
            return $this->reply(['error' => 'Please confirm your choice'], 422);
        }

        try {
            $this->em->getConnection()->transactional(function () use ($type, $id, $payload, $portal, $unrestricted): void {
                $sequence = $this->em->find(Sequence::class, $id, LockMode::PESSIMISTIC_WRITE);
                $state = $sequence ? $this->state($sequence, $type, $this->resources($type, $portal, $unrestricted), $unrestricted) : null;
                if (null === $state) {
                    throw $this->createNotFoundException();
                }
                $this->checkRevision($payload, $state);
                foreach ($this->em->getRepository(SequenceResource::class)->findBy(['sequence' => $sequence]) as $link) {
                    $this->em->remove($link);
                }
                $this->em->remove($sequence);
                $this->em->flush();
            });
        } catch (ConflictHttpException $exception) {
            return $this->reply(['error' => $exception->getMessage()], 409);
        }

        return $this->reply(['deleted' => true]);
    }

    private function resources(int $type, AccessUrl $portal, bool $unrestricted): array
    {
        $class = SequenceResource::COURSE_TYPE === $type ? Course::class : Session::class;
        $query = $this->em->createQueryBuilder()->select('DISTINCT r.id, r.title')->from($class, 'r')
            ->innerJoin('r.urls', 'portal')->where('portal.url = :portal')->setParameter('portal', $portal->getId())
            ->orderBy('r.title', 'ASC')->addOrderBy('r.id', 'ASC')
        ;
        // Shared resources affect learners in multiple portals. Only an unrestricted
        // global administrator can configure their prerequisites.
        if (!$unrestricted) {
            $query->andWhere('SIZE(r.urls) = 1');
        }
        $items = [];
        foreach ($query->getQuery()->getArrayResult() as $row) {
            $id = (int) $row['id'];
            $items[$id] = ['value' => $id, 'title' => $row['title'], 'label' => $row['title'].' (#'.$id.')'];
        }

        return $items;
    }

    private function state(Sequence $sequence, int $type, array $resources, bool $unrestricted): ?array
    {
        $links = $this->em->getRepository(SequenceResource::class)->findBy(['sequence' => $sequence], ['id' => 'ASC']);
        $nodes = [];
        $linkIds = [];
        foreach ($links as $link) {
            $id = $link->getResourceId();
            if ($type !== $link->getType() || !isset($resources[$id]) || isset($nodes[$id])) {
                return null;
            }
            $nodes[$id] = true;
            $linkIds[] = $link->getId();
        }
        if (!$nodes && !$unrestricted) {
            return null;
        }
        $vertices = [];
        $edges = [];

        try {
            if ($sequence->hasGraph()) {
                $graph = $sequence->getUnSerializeGraph();
                if (!$graph instanceof Graph) {
                    return null;
                }
                foreach ($graph->getVertices() as $vertex) {
                    $id = filter_var($vertex->getId(), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                    if (false === $id || !isset($nodes[$id])) {
                        return null;
                    }
                    $vertices[$id] = true;
                }
                foreach ($graph->getEdges() as $edge) {
                    if (!$edge instanceof Directed) {
                        return null;
                    }
                    $edges[] = [(int) $edge->getVertexStart()->getId(), (int) $edge->getVertexEnd()->getId()];
                }
            }
        } catch (Throwable) {
            return null;
        }
        if (array_diff_key($nodes, $vertices) || array_diff_key($vertices, $nodes)) {
            return null;
        }
        $ids = array_keys($nodes);
        sort($ids, SORT_NUMERIC);
        sort($edges);

        return [
            'id' => (int) $sequence->getId(), 'title' => $sequence->getTitle(), 'nodes' => $ids, 'edges' => $edges,
            'revision' => hash('sha256', serialize([$sequence->getTitle(), $sequence->getGraph(), $linkIds])),
        ];
    }

    private function checkRevision(array $payload, array $state): void
    {
        if (($payload['revision'] ?? null) !== $state['revision']) {
            throw new ConflictHttpException('The data has changed. Please refresh the page.');
        }
    }

    private function scope(Request $request): array
    {
        $actor = $this->getUser();
        $url = $this->accessUrls->getCurrent();
        if (!$actor instanceof User || !$actor->isActive() || !$url instanceof AccessUrl || null === $url->getId()
            || !$this->urls->isUrlActiveForUser($url, $actor)
            || ($this->urls->count([]) > 1 && $url->getUrl() !== $request->getSchemeAndHttpHost().'/')
            || !$this->accessUrls->isLegacyContextOf($actor, $url)
            || !$this->userHelper->isGlobalAdmin() || $this->studentView->isActive()
            || $this->cidReqHelper->hasContext()) {
            throw $this->createAccessDeniedException();
        }

        return [$url, Container::getAccessUrlScopeHelper()->isUnrestricted($actor)];
    }

    private function reply(array $data, int $status = 200): JsonResponse
    {
        return $this->json($data, $status, ['Cache-Control' => 'private, no-store']);
    }
}
