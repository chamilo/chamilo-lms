<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\DataProvider\Extension;

use ApiPlatform\Doctrine\Orm\Extension\QueryCollectionExtensionInterface;
use ApiPlatform\Doctrine\Orm\Util\QueryNameGeneratorInterface;
use ApiPlatform\Metadata\Operation;
use Chamilo\CourseBundle\Entity\CStudentPublication;
use Chamilo\CourseBundle\Entity\CStudentPublicationComment;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use Symfony\Bundle\SecurityBundle\Security;

/**
 * Lists the comments of one submission (publication.iid) only to whoever may see that submission.
 */
final readonly class CStudentPublicationCommentExtension implements QueryCollectionExtensionInterface
{
    public function __construct(
        private Security $security,
        private EntityManagerInterface $entityManager,
    ) {}

    public function applyToCollection(
        QueryBuilder $queryBuilder,
        QueryNameGeneratorInterface $queryNameGenerator,
        string $resourceClass,
        ?Operation $operation = null,
        array $context = []
    ): void {
        if (CStudentPublicationComment::class !== $resourceClass) {
            return;
        }

        if ($this->security->isGranted('ROLE_ADMIN')) {
            return;
        }

        $publicationFilter = $context['filters']['publication.iid'] ?? null;
        if (\is_array($publicationFilter) && 1 === \count($publicationFilter)) {
            $publicationFilter = reset($publicationFilter);
        }

        $submission = null;
        if ((\is_int($publicationFilter) || \is_string($publicationFilter))
            && ctype_digit((string) $publicationFilter)
            && (int) $publicationFilter > 0
        ) {
            $submission = $this->entityManager->find(CStudentPublication::class, (int) $publicationFilter);
        }

        if (!$submission instanceof CStudentPublication
            || null === $submission->getResourceNode()
            || !$this->security->isGranted('VIEW', $submission->getResourceNode())
        ) {
            $queryBuilder->andWhere('1 = 0');
        }
    }
}
