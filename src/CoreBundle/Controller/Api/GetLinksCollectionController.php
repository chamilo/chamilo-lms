<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Controller\Api;

use Chamilo\CoreBundle\Helpers\CidReqHelper;
use Chamilo\CourseBundle\Entity\CLink;
use Chamilo\CourseBundle\Entity\CLinkCategory;
use Chamilo\CourseBundle\Repository\CLinkCategoryRepository;
use Chamilo\CourseBundle\Repository\CLinkRepository;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

class GetLinksCollectionController extends BaseResourceFileAction
{
    public function __invoke(Request $request, CLinkRepository $repo, CLinkCategoryRepository $repoCategory, CidReqHelper $cidReqHelper): Response
    {
        // cid/sid travel in the query, so CidReqListener has already resolved the course (from
        // either `cid` or the legacy `cidReq`) and the operation security required course
        // membership for it. Read the authorized course/session from the helper instead of
        // re-parsing the raw query, or a `cidReq`-only request would leak every course's links.
        $course = $cidReqHelper->requireDoctrineCourseEntity();
        $session = $cidReqHelper->getDoctrineSessionEntity();
        $dataResponse = [];

        $qb = $repo->getResourcesByCourse($course, $session, null, null, true, true);
        $qb->andWhere('resource.category = 0 OR resource.category is null');
        $links = $qb->getQuery()->getResult();

        if ($links) {
            /** @var CLink $link */
            foreach ($links as $link) {
                $resourceNode = $link->getResourceNode();

                $dataResponse['linksWithoutCategory'][] = [
                    'id' => $link->getIid(),
                    'title' => $link->getTitle(),
                    'description' => $link->getDescription(),
                    'url' => $link->getUrl(),
                    'iid' => $link->getIid(),
                    'linkVisible' => $link->getFirstResourceLink()->getVisibility(),
                    'position' => $resourceNode->getResourceLinkByContext($course, $session)?->getDisplayOrder(),
                    'sessionId' => $resourceNode->getResourceLinkByContext($course, $session)?->getSession()?->getId(),
                    'target' => $link->getTarget(),
                ];
            }
        }

        $qb = $repoCategory->getResourcesByCourse($course, $session, null, null, true, true);
        $categories = $qb->getQuery()->getResult();
        if ($categories) {
            /** @var CLinkCategory $category */
            foreach ($categories as $category) {
                $categoryId = $category->getIid();
                $qbLink = $repo->getResourcesByCourse($course, $session, null, null, true, true);
                $qbLink->andWhere('resource.category = '.$categoryId);
                $links = $qbLink->getQuery()->getResult();

                $categoryInfo = [
                    'id' => $categoryId,
                    'title' => $category->getTitle(),
                    'description' => $category->getDescription(),
                    'visible' => $category->getFirstResourceLink()->getVisibility(),
                ];
                $dataResponse['categories'][$categoryId]['info'] = $categoryInfo;
                if ($links) {
                    $items = [];

                    /** @var CLink $link */
                    foreach ($links as $link) {
                        $resourceNode = $link->getResourceNode();

                        $items[] = [
                            'id' => $link->getIid(),
                            'title' => $link->getTitle(),
                            'description' => $link->getDescription(),
                            'url' => $link->getUrl(),
                            'iid' => $link->getIid(),
                            'linkVisible' => $link->getFirstResourceLink()->getVisibility(),
                            'position' => $resourceNode->getResourceLinkByContext($course, $session)?->getDisplayOrder(),
                            'sessionId' => $resourceNode->getResourceLinkByContext($course, $session)?->getSession()?->getId(),
                            'target' => $link->getTarget(),
                        ];

                        $dataResponse['categories'][$categoryId]['links'] = $items;
                    }
                }
            }
        }

        return new JsonResponse($dataResponse);
    }
}
