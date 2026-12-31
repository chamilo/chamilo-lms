<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\Metadata\Post as PostOp;
use ApiPlatform\State\ProcessorInterface;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CourseBundle\Entity\CBlogComment;
use Chamilo\CourseBundle\Entity\CBlogPost;
use Chamilo\CourseBundle\Entity\CBlogTask;
use Security as LegacySecurity;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * Assigns the current authenticated user as author on POST if none provided.
 *
 * @implements ProcessorInterface<CBlogPost|CBlogComment|CBlogTask, CBlogPost|CBlogComment|CBlogTask>
 */
final readonly class CBlogAssignAuthorProcessor implements ProcessorInterface
{
    public function __construct(
        private ProcessorInterface $persistProcessor,
        private Security $security,
    ) {}

    /**
     * @param CBlogPost|CBlogComment|CBlogTask|null $data
     */
    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): mixed
    {
        $isCreate = $operation instanceof PostOp;

        if ($isCreate && ($data instanceof CBlogPost || $data instanceof CBlogComment || $data instanceof CBlogTask)) {
            /** @var User|null $user */
            $user = $this->security->getUser();

            if ($user instanceof User) {
                if (method_exists($data, 'getAuthor') && method_exists($data, 'setAuthor') && null === $data->getAuthor()) {
                    $data->setAuthor($user);
                }
            }

            // Extra: for comments, if blog is missing, inherit from post
            if ($data instanceof CBlogComment && null === $data->getBlog() && $data->getPost()) {
                $data->setBlog($data->getPost()->getBlog());
            }

            $this->assertCanWriteToTargetBlog($data);

            // A comment belongs to the blog of its post.
            if ($data instanceof CBlogComment && null !== $data->getPost() && $data->getPost()->getBlog() !== $data->getBlog()) {
                throw new AccessDeniedHttpException('The post is not part of this blog.');
            }
        }

        // The content is rendered as HTML: never trust it as pre-sanitized.
        if ($isCreate && $data instanceof CBlogPost) {
            $data->setFullText((string) LegacySecurity::remove_XSS($data->getFullText(), STUDENT));
        }

        return $this->persistProcessor->process($data, $operation, $uriVariables, $context);
    }

    /**
     * A comment, post or task can only be created in a blog the user can read.
     */
    private function assertCanWriteToTargetBlog(CBlogComment|CBlogPost|CBlogTask $data): void
    {
        $resourceNode = $data->getBlog()?->getResourceNode();

        if (null === $resourceNode || !$this->security->isGranted('VIEW', $resourceNode)) {
            throw new AccessDeniedHttpException('You are not allowed to write to this blog.');
        }
    }
}
