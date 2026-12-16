<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Repository;

use Chamilo\CoreBundle\Entity\SettingsCurrent;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<SettingsCurrent>
 */
class SettingsCurrentRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, SettingsCurrent::class);
    }

    public function update(SettingsCurrent $setting): void
    {
        $this->getEntityManager()->persist($setting);
        $this->getEntityManager()->flush();
    }

    /**
     * Switches off the checkbox and radio rows of a setting for one URL, before the submitted values switch the
     * checked ones back on (admin/settings.php).
     */
    public function resetCheckboxAndRadioValues(string $variable, int $accessUrlId): void
    {
        $this->createQueryBuilder('s')
            ->update()
            ->set('s.selectedValue', ':off')
            ->where('s.variable = :variable')
            ->andWhere('IDENTITY(s.url) = :url')
            ->andWhere('s.type IN (:types)')
            ->setParameter('off', 'false')
            ->setParameter('variable', $variable)
            ->setParameter('url', $accessUrlId)
            ->setParameter('types', ['checkbox', 'radio'])
            ->getQuery()
            ->execute()
        ;
    }

    /**
     * Subkeys of every row of a setting, all URLs together (admin/settings.php).
     *
     * @return array<int, string|null>
     */
    public function findSubkeysByVariable(string $variable): array
    {
        $rows = $this->createQueryBuilder('s')
            ->select('s.subkey AS subkey')
            ->where('s.variable = :variable')
            ->setParameter('variable', $variable)
            ->getQuery()
            ->getArrayResult()
        ;

        return array_column($rows, 'subkey');
    }
}
