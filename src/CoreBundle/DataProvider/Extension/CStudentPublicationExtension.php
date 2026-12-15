<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\DataProvider\Extension;

use ApiPlatform\Doctrine\Orm\Extension\QueryCollectionExtensionInterface;
use ApiPlatform\Doctrine\Orm\Util\QueryNameGeneratorInterface;
use ApiPlatform\Metadata\Operation;
use Chamilo\CoreBundle\Entity\ResourceLink;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CourseBundle\Entity\CStudentPublication;
use Doctrine\ORM\QueryBuilder;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

class CStudentPublicationExtension implements QueryCollectionExtensionInterface
{
    use CourseLinkExtensionTrait;

    public function __construct(
        private readonly Security $security,
        private readonly RequestStack $requestStack
    ) {}

    public function applyToCollection(
        QueryBuilder $queryBuilder,
        QueryNameGeneratorInterface $queryNameGenerator,
        string $resourceClass,
        ?Operation $operation = null,
        array $context = []
    ): void {
        if (CStudentPublication::class !== $resourceClass) {
            return;
        }

        $user = $this->security->getUser();
        if (!$user instanceof User) {
            throw new AccessDeniedException();
        }

        $this->addCourseLinkWithVisibilityConditions($queryBuilder, true);

        if ($this->canViewDraftResources()) {
            return;
        }

        // A learner lists their own submissions, and those of others only where the course shows
        // accepted submissions to everybody, as the item read does.
        $alias = $queryBuilder->getRootAliases()[0];
        $queryBuilder
            ->leftJoin('resource_links.course', 'publication_course')
            ->andWhere(
                "$alias.filetype <> :submissionFiletype"
                ." OR $alias.user = :currentUser"
                ." OR ($alias.accepted = true AND resource_links.visibility = :publishedVisibility"
                .' AND COALESCE(publication_course.showScore, 0) = 0)'
            )
            ->setParameter('submissionFiletype', 'file')
            ->setParameter('currentUser', (int) $user->getId())
            ->setParameter('publishedVisibility', ResourceLink::VISIBILITY_PUBLISHED)
        ;
    }
}
