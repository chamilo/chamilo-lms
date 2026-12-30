<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Repository;

use Chamilo\CoreBundle\Entity\Asset;
use Chamilo\CoreBundle\Entity\SystemTemplate;
use Chamilo\CoreBundle\Entity\SystemTemplatePortal;
use Chamilo\CoreBundle\Helpers\SystemTemplatePortalContext;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\Asset\Packages;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * @extends ServiceEntityRepository<SystemTemplate>
 */
class SystemTemplateRepository extends ServiceEntityRepository
{
    public function __construct(
        ManagerRegistry $registry,
        private readonly SystemTemplatePortalContext $portalContext,
        private readonly AssetRepository $assetRepository,
        private readonly Packages $packages,
    ) {
        parent::__construct($registry, SystemTemplate::class);
    }

    /**
     * The uploaded image or, without one, the preview bundled with the templates installed with Chamilo.
     */
    public function getImageUrl(SystemTemplate $template): ?string
    {
        if ($template->hasImage()) {
            return $this->assetRepository->getAssetUrl($template->getImage());
        }

        $thumbnail = $template->getDefaultThumbnail();

        return null === $thumbnail ? null : $this->packages->getUrl('img/template_thumb/'.$thumbnail);
    }

    public function createVisibleQueryBuilder(string $alias = 'template'): QueryBuilder
    {
        $qb = $this->createQueryBuilder($alias)
            ->leftJoin(SystemTemplatePortal::class, 'templatePortal', 'ON', 'IDENTITY(templatePortal.template) = '.$alias.'.id')
        ;
        $portal = $this->portalContext->getCurrent();
        if (null === $portal) {
            return $qb->andWhere('templatePortal.id IS NULL');
        }

        return $qb->andWhere('(templatePortal.id IS NULL OR IDENTITY(templatePortal.url) = :templatePortalUrl)')
            ->setParameter('templatePortalUrl', (int) $portal->getId())
        ;
    }

    public function createManageableQueryBuilder(string $alias = 'template'): QueryBuilder
    {
        $qb = $this->createVisibleQueryBuilder($alias);
        $this->portalContext->requireCurrent();
        if (!$this->portalContext->canManageShared()) {
            $qb->andWhere('templatePortal.id IS NOT NULL');
        }

        return $qb;
    }

    public function findManageable(int $id): ?SystemTemplate
    {
        return $this->createManageableQueryBuilder()
            ->andWhere('template.id = :templateId')
            ->setParameter('templateId', $id)
            ->getQuery()->getOneOrNullResult()
        ;
    }

    public function requireManageable(int $id): SystemTemplate
    {
        return $this->findManageable($id) ?? throw new AccessDeniedHttpException('The template cannot be managed in this portal.');
    }

    public function findVisible(): array
    {
        return $this->createVisibleQueryBuilder()->getQuery()->getResult();
    }

    public function isVisibleImage(string $filename): bool
    {
        $qb = $this->createVisibleQueryBuilder();
        if (!$this->portalContext->canReadPrivateImage()) {
            $qb->andWhere('templatePortal.id IS NULL');
        }

        return null !== $qb
            ->select('template.id')
            ->innerJoin('template.image', 'image')
            ->andWhere('image.category = :category AND image.title = :filename')
            ->setParameter('category', Asset::SYSTEM_TEMPLATE)
            ->setParameter('filename', $filename)
            ->setMaxResults(1)
            ->getQuery()->getOneOrNullResult()
        ;
    }

    public function findSharedByTitle(string $title): ?SystemTemplate
    {
        return $this->createQueryBuilder('template')
            ->leftJoin(SystemTemplatePortal::class, 'templatePortal', 'ON', 'IDENTITY(templatePortal.template) = template.id')
            ->andWhere('templatePortal.id IS NULL AND template.title = :title')
            ->setParameter('title', $title)
            ->orderBy('template.id', 'ASC')
            ->setMaxResults(1)
            ->getQuery()->getOneOrNullResult()
        ;
    }

    public function findDefaultCertificateTemplate(): ?SystemTemplate
    {
        // Prefer the existing shared default to a custom template with the same title.
        return $this->createVisibleQueryBuilder()
            ->andWhere('template.title = :title')
            ->setParameter('title', SystemTemplate::DEFAULT_CERTIFICATE_TITLE)
            ->addSelect('CASE WHEN templatePortal.id IS NULL THEN 0 ELSE 1 END AS HIDDEN portalPriority')
            ->orderBy('portalPriority', 'ASC')
            ->addOrderBy('template.id', 'ASC')
            ->setMaxResults(1)
            ->getQuery()->getOneOrNullResult()
        ;
    }

    public function findForLanguageFilter(array $languageCandidates): array
    {
        $normalizedCandidates = [];

        foreach ($languageCandidates as $candidate) {
            $candidate = trim((string) $candidate);

            if ('' === $candidate) {
                continue;
            }

            $normalizedCandidates[] = mb_strtolower($candidate);
        }

        $normalizedCandidates = array_values(array_unique($normalizedCandidates));

        $qb = $this->createVisibleQueryBuilder()
            ->orderBy('template.title', 'ASC')
        ;

        if (empty($normalizedCandidates)) {
            $qb->andWhere('(template.language IS NULL OR template.language = :emptyLanguage)');
            $qb->setParameter('emptyLanguage', '');

            return $qb->getQuery()->getResult();
        }

        $qb
            ->andWhere(
                $qb->expr()->orX(
                    'template.language IS NULL',
                    'template.language = :emptyLanguage',
                    'LOWER(template.language) IN (:languages)'
                )
            )
            ->setParameter('emptyLanguage', '')
            ->setParameter('languages', $normalizedCandidates)
        ;

        return $qb->getQuery()->getResult();
    }
}
