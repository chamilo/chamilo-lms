<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Controller\Api;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\ResourceLink;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Helpers\CidReqHelper;
use Chamilo\CourseBundle\Entity\CBlog;
use Chamilo\CourseBundle\Repository\CBlogRepository;
use Chamilo\CourseBundle\Repository\CShortcutRepository;
use Doctrine\ORM\EntityManagerInterface as EntityManager;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Attribute\AsController;

#[AsController]
class CreateCBlogAction extends BaseResourceFileAction
{
    public function __invoke(
        Request $request,
        CBlogRepository $repo,
        EntityManager $em,
        CShortcutRepository $shortcutRepository,
        CidReqHelper $cidReqHelper,
        Security $security
    ): CBlog {
        $data = json_decode($request->getContent(), true) ?: [];

        $title = (string) ($data['title'] ?? '');
        $subtitle = $data['blogSubtitle'] ?? null;
        $parentResourceNodeId = $data['parentResourceNodeId'] ?? null;
        $resourceLinkListRaw = $data['resourceLinkList'] ?? [];
        $showOnHomepage = isset($data['showOnHomepage']) ? (bool) $data['showOnHomepage'] : false;

        if (\is_string($resourceLinkListRaw)) {
            $decoded = json_decode($resourceLinkListRaw, true);
            $resourceLinkList = \is_array($decoded) ? $decoded : [];
        } else {
            $resourceLinkList = \is_array($resourceLinkListRaw) ? $resourceLinkListRaw : [];
        }

        // The link context (cid/sid/gid) is taken from the session-resolved
        // course that gated this operation, not from the request body. This
        // makes it impossible for the body to target a foreign course (IDOR):
        // the body is only allowed to carry the link visibility.
        $resourceLinkList = $this->buildResourceLinkListFromContext(
            $cidReqHelper,
            $resourceLinkList,
            ResourceLink::VISIBILITY_DRAFT
        );

        $blog = (new CBlog())
            ->setTitle($title)
            ->setBlogSubtitle($subtitle)
        ;

        if (!empty($parentResourceNodeId)) {
            $this->assertParentNodeIsInCurrentCourse($cidReqHelper, (int) $parentResourceNodeId, $em);
            $blog->setParentResourceNode((int) $parentResourceNodeId);
        }

        if (!empty($resourceLinkList)) {
            $blog->setResourceLinkArray($resourceLinkList);
        }

        $em->persist($blog);
        $em->flush();

        // Optional: create shortcut on homepage (same behavior as links)
        $this->handleShortcutCreation($resourceLinkList, $em, $security, $blog, $shortcutRepository, $showOnHomepage);

        return $blog;
    }

    private function handleShortcutCreation(
        array $resourceLinkList,
        EntityManager $em,
        Security $security,
        CBlog $blog,
        CShortcutRepository $shortcutRepository,
        bool $onHomepage
    ): void {
        if (!$onHomepage || empty($resourceLinkList)) {
            return;
        }

        $first = reset($resourceLinkList);
        $sid = (int) ($first['sid'] ?? 0);
        $cid = (int) ($first['cid'] ?? 0);

        $course = $cid ? $em->getRepository(Course::class)->find($cid) : null;
        $session = $sid ? $em->getRepository(Session::class)->find($sid) : null;

        /** @var User $currentUser */
        $currentUser = $security->getUser();
        if ($currentUser) {
            $shortcutRepository->addShortCut($blog, $currentUser, $course, $session);
        }
    }
}
