<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Controller\Api;

use Chamilo\CoreBundle\Helpers\AiDisclosureHelper;
use Chamilo\CoreBundle\Helpers\CidReqHelper;
use Chamilo\CourseBundle\Entity\CGlossary;
use Chamilo\CourseBundle\Repository\CGlossaryRepository;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

final class GetGlossaryCollectionController extends BaseResourceFileAction
{
    public function __construct(
        private readonly AiDisclosureHelper $aiDisclosureHelper,
    ) {}

    public function __invoke(Request $request, CGlossaryRepository $repo, CidReqHelper $cidReqHelper): Response
    {
        // cid/sid travel in the query, so CidReqListener has already resolved the course (from
        // either `cid` or the legacy `cidReq`) and the operation security required course
        // membership for it. Read the authorized course/session from the helper instead of
        // re-parsing the raw query, or a `cidReq`-only request would leak every course's terms.
        $course = $cidReqHelper->requireDoctrineCourseEntity();
        $session = $cidReqHelper->getDoctrineSessionEntity();
        $q = $request->query->get('q');
        $categoryId = $request->query->getInt('categoryId');

        $qb = $repo->getResourcesByCourse($course, $session, null, null, true, true);
        if ($q) {
            $qb->andWhere($qb->expr()->like('resource.title', ':title'))
                ->setParameter('title', '%'.$q.'%')
            ;
        }
        if ($categoryId > 0) {
            $qb->andWhere('IDENTITY(resource.category) = :categoryId')
                ->setParameter('categoryId', $categoryId)
            ;
        }
        $glossaries = $qb->getQuery()->getResult();
        $discloseEnabled = $this->aiDisclosureHelper->isDisclosureEnabled();
        $dataResponse = [];
        foreach ($glossaries as $item) {
            if (!$item instanceof CGlossary) {
                continue;
            }

            $iid = (int) ($item->getIid() ?? 0);
            $raw = $iid > 0 ? $this->aiDisclosureHelper->isAiAssistedExtraField('glossary', $iid) : false;
            $dataResponse[] = [
                'iid' => $iid,
                'id' => $iid,
                'title' => $item->getTitle(),
                'description' => $item->getDescription(),
                'category' => $item->getCategory() ? [
                    'iid' => (int) ($item->getCategory()?->getIid() ?? 0),
                    'title' => $item->getCategory()?->getTitle(),
                ] : null,
                'sessionId' => $item->getFirstResourceLink()->getSession()
                    ? $item->getFirstResourceLink()->getSession()->getId()
                    : null,
                'ai_assisted_raw' => (bool) $raw,
                'ai_assisted' => $discloseEnabled && (bool) $raw,
            ];
        }

        return new JsonResponse($dataResponse);
    }
}
