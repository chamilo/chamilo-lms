<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\DataProvider\Extension;

use ApiPlatform\Doctrine\Orm\Extension\QueryCollectionExtensionInterface;
use ApiPlatform\Doctrine\Orm\Util\QueryNameGeneratorInterface;
use ApiPlatform\Metadata\Operation;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Helpers\AssignmentCommentVisibilityHelper;
use Chamilo\CourseBundle\Entity\CAssignment;
use Chamilo\CourseBundle\Entity\CAssignmentComment;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use Symfony\Bundle\SecurityBundle\Security;

/**
 * Lists the comments of one submission (publication.iid) to the users who may read that submission, and its
 * teacher-only comments to its teachers. Except for an administrator, a list without that filter is empty.
 */
final readonly class CAssignmentCommentExtension implements QueryCollectionExtensionInterface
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
        if (CAssignmentComment::class !== $resourceClass) {
            return;
        }

        $publicationFilter = $context['filters']['publication.iid'] ?? null;
        if ($this->maySeeTeacherOnlyComments($publicationFilter)) {
            return;
        }

        // Others only get the comments of one submission they may see.
        $submission = $this->findFilteredSubmission($publicationFilter);
        if (null === $submission
            || null === $submission->getResourceNode()
            || !$this->security->isGranted('VIEW', $submission->getResourceNode())
        ) {
            $queryBuilder->andWhere('1 = 0');

            return;
        }

        $rootAlias = $queryBuilder->getRootAliases()[0];
        $parameter = $queryNameGenerator->generateParameterName('teacherOnly');

        $queryBuilder
            ->andWhere($rootAlias.'.teacherOnly = :'.$parameter)
            ->setParameter($parameter, false)
        ;
    }

    private function maySeeTeacherOnlyComments(mixed $publicationFilter): bool
    {
        $user = $this->security->getUser();
        if (!$user instanceof User) {
            return false;
        }

        if ($this->security->isGranted('ROLE_ADMIN')) {
            return true;
        }

        $submission = $this->findFilteredSubmission($publicationFilter);

        return null !== $submission
            && AssignmentCommentVisibilityHelper::canSeeTeacherOnlyComments($submission, $user);
    }

    private function findFilteredSubmission(mixed $publicationFilter): ?CAssignment
    {
        // The Vue client always asks for one submission by its plain numeric id. Anything else
        // (no filter, several ids, nested arrays, IRIs) gets no submission.
        if (\is_array($publicationFilter) && 1 === \count($publicationFilter)) {
            $publicationFilter = reset($publicationFilter);
        }

        if ((!\is_int($publicationFilter) && !\is_string($publicationFilter))
            || !ctype_digit((string) $publicationFilter)
            || (int) $publicationFilter <= 0
        ) {
            return null;
        }

        $submission = $this->entityManager->find(CAssignment::class, (int) $publicationFilter);

        return $submission instanceof CAssignment ? $submission : null;
    }
}
