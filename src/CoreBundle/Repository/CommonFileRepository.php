<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Repository;

use Chamilo\CoreBundle\Entity\AccessUrl;
use Chamilo\CoreBundle\Entity\CommonFile;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<CommonFile>
 */
class CommonFileRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, CommonFile::class);
    }

    /**
     * @return CommonFile[]
     */
    public function findByUrl(AccessUrl $url): array
    {
        return $this->createQueryBuilder('f')
            ->where('f.url = :url')
            ->setParameter('url', (int) $url->getId())
            ->orderBy('f.title', 'ASC')
            ->getQuery()
            ->getResult()
        ;
    }

    public function findOneOfUrl(int $id, AccessUrl $url): ?CommonFile
    {
        return $this->findOneBy(['id' => $id, 'url' => $url]);
    }

    public function fileNameExists(AccessUrl $url, string $fileName): bool
    {
        return null !== $this->findOneBy(['url' => $url, 'fileName' => $fileName]);
    }
}
