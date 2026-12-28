<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Repository;

use Chamilo\CoreBundle\Entity\ExtraField;
use Chamilo\CoreBundle\Entity\ExtraFieldOptions;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<ExtraField>
 */
class ExtraFieldRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, ExtraField::class);
    }

    /**
     * @return ExtraField[]
     */
    public function getExtraFields(int $type): array
    {
        $qb = $this->createQueryBuilder('f');
        $qb
            ->addSelect(
                'CASE WHEN f.fieldOrder IS NULL THEN -1 ELSE f.fieldOrder END AS HIDDEN list_order_is_null'
            )
            ->where(
                $qb->expr()->eq('f.visibleToSelf', true),
            )
            ->andWhere(
                $qb->expr()->eq('f.itemType', $type)
            )
            ->orderBy('list_order_is_null', 'ASC')
        ;

        return $qb->getQuery()->getResult();
    }

    public function getHandlerFieldInfoByFieldVariable(string $variable, int $itemType): array|bool
    {
        $extraField = $this->findOneBy([
            'variable' => $variable,
            'itemType' => $itemType,
        ]);

        if (!$extraField) {
            return false;
        }

        $fieldInfo = [
            'id' => $extraField->getId(),
            'variable' => $extraField->getVariable(),
            'display_text' => $extraField->getDisplayText(),
            'type' => $extraField->getValueType(),
            'options' => [],
        ];

        $options = $this->getEntityManager()->getRepository(ExtraFieldOptions::class)->findBy([
            'field' => $extraField,
        ]);

        foreach ($options as $option) {
            $fieldInfo['options'][$option->getId()] = [
                'id' => $option->getId(),
                'value' => $option->getValue(),
                'display_text' => $option->getDisplayText(),
                'option_order' => $option->getOptionOrder(),
            ];
        }

        return $fieldInfo;
    }

    public function findByVariable(int $itemType, string $variable): ?ExtraField
    {
        return $this->findOneBy(['variable' => $variable, 'itemType' => $itemType]);
    }

    /**
     * Creates a text field at the end of those of its type, hidden and that the users cannot change.
     */
    public function createTextField(int $itemType, string $variable, string $label): ExtraField
    {
        $lastOrder = (int) $this->createQueryBuilder('f')
            ->select('MAX(f.fieldOrder)')
            ->where('f.itemType = :itemType')
            ->setParameter('itemType', $itemType)
            ->getQuery()
            ->getSingleScalarResult()
        ;
        $field = (new ExtraField())
            ->setItemType($itemType)
            ->setValueType(ExtraField::FIELD_TYPE_TEXT)
            ->setVariable($variable)
            ->setDisplayText($label)
            ->setDefaultValue('')
            ->setFieldOrder($lastOrder + 1)
        ;
        $this->getEntityManager()->persist($field);
        $this->getEntityManager()->flush();

        return $field;
    }
}
