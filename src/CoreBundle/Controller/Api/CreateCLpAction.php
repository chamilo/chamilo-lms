<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Controller\Api;

use Chamilo\CoreBundle\Helpers\CidReqHelper;
use Chamilo\CourseBundle\Entity\CLp;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class CreateCLpAction extends BaseResourceFileAction
{
    public function __invoke(Request $request, CidReqHelper $cidReqHelper): CLp
    {
        $data = json_decode($request->getContent(), true);

        // The course, session and group come from the context that gated the operation, not from the body.
        $course = $cidReqHelper->getDoctrineCourseEntity();
        if (null === $course) {
            throw new BadRequestHttpException('Parameter "cid" (course identifier) is required.');
        }

        if (isset($data['cid']) && (int) $data['cid'] !== (int) $course->getId()) {
            throw new AccessDeniedHttpException('The course does not match the current course.');
        }

        $title = $data['title'] ?? '';
        if ('' === $title) {
            throw new BadRequestHttpException('Parameter "title" is required.');
        }

        $lpType = isset($data['lpType']) ? (int) $data['lpType'] : CLp::LP_TYPE;
        $description = isset($data['description']) ? (string) $data['description'] : '';
        $visibility = isset($data['visibility']) ? (int) $data['visibility'] : 0;

        $resourceNode = $course->getResourceNode();
        if (null === $resourceNode) {
            throw new NotFoundHttpException(\sprintf('Course #%d has no resource node.', $course->getId()));
        }

        $lp = (new CLp())
            ->setTitle($title)
            ->setLpType($lpType)
            ->setDescription($description)
        ;

        $lp->setParentResourceNode($resourceNode->getId());
        $lp->setResourceLinkArray(
            $this->buildResourceLinkListFromContext($cidReqHelper, [['visibility' => $visibility]], 0)
        );

        return $lp;
    }
}
