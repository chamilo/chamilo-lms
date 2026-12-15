<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\State\Forum;

use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Security\ResourceAccessResolver;
use Chamilo\CourseBundle\Entity\CForumPost;
use Chamilo\CourseBundle\Repository\CForumPostRepository;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Provides forum posts for action operations without API Platform eager loading.
 *
 * @implements ProviderInterface<CForumPost>
 */
final readonly class ForumPostActionProvider implements ProviderInterface
{
    public function __construct(
        private CForumPostRepository $postRepository,
        private Security $security,
        private ResourceAccessResolver $resourceAccessResolver,
    ) {}

    public function provide(Operation $operation, array $uriVariables = [], array $context = []): ?CForumPost
    {
        $postId = $uriVariables['iid'] ?? null;
        if (null === $postId || !is_numeric($postId)) {
            throw new NotFoundHttpException('Forum post not found.');
        }

        $post = $this->postRepository->find((int) $postId);
        if (!$post instanceof CForumPost) {
            throw new NotFoundHttpException('Forum post not found.');
        }

        if ($operation instanceof Get && !$this->canReadPost($post)) {
            throw new AccessDeniedHttpException('You are not allowed to read this forum post.');
        }

        return $post;
    }

    /**
     * A post that is hidden or not approved is read by its author and by the course managers only.
     */
    private function canReadPost(CForumPost $post): bool
    {
        $status = $post->getStatus() ?? ($post->getVisible() ? CForumPost::STATUS_VALIDATED : CForumPost::STATUS_WAITING_MODERATION);
        if ($post->getVisible() && CForumPost::STATUS_VALIDATED === $status) {
            return true;
        }

        $user = $this->security->getUser();
        if (!$user instanceof User) {
            return false;
        }

        if ($this->security->isGranted('ROLE_ADMIN') || $post->getUser()->getId() === $user->getId()) {
            return true;
        }

        $node = $post->getResourceNode();

        return null !== $node && $this->resourceAccessResolver->teachesResourceCourse($node, $user);
    }
}
