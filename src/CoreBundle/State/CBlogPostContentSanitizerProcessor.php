<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use Chamilo\CourseBundle\Entity\CBlogPost;
use Security as LegacySecurity;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

use const STUDENT;

/**
 * Sanitizes a blog post's fullText on PATCH, the same way CreateBlogPostWithAttachmentsAction
 * does on POST: a course member allowed to edit a post is not necessarily a teacher, so the
 * content must never be trusted as pre-sanitized HTML (it is rendered with v-html).
 *
 * @implements ProcessorInterface<CBlogPost, CBlogPost>
 */
final readonly class CBlogPostContentSanitizerProcessor implements ProcessorInterface
{
    public function __construct(
        #[Autowire(service: 'api_platform.doctrine.orm.state.persist_processor')]
        private ProcessorInterface $persistProcessor,
    ) {}

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): mixed
    {
        if ($data instanceof CBlogPost) {
            $data->setFullText((string) LegacySecurity::remove_XSS($data->getFullText(), STUDENT));
        }

        return $this->persistProcessor->process($data, $operation, $uriVariables, $context);
    }
}
