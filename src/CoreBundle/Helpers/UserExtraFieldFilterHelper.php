<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Helpers;

use Chamilo\CoreBundle\Entity\ExtraField;
use Chamilo\CoreBundle\Entity\ExtraFieldOptions;
use Chamilo\CoreBundle\Entity\User;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Query\QueryBuilder;
use Doctrine\ORM\EntityManagerInterface;

/**
 * The extra fields of the users that filter the lists of users: those with the option "filter" that are a list of
 * options or tags.
 */
final class UserExtraFieldFilterHelper
{
    private const array TYPES = [ExtraField::FIELD_TYPE_SELECT, ExtraField::FIELD_TYPE_TAG];

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
    ) {}

    /**
     * @param list<int> $types ExtraField::FIELD_TYPE_SELECT and FIELD_TYPE_TAG
     *
     * @return list<array{id: int, type: int, variable: string, label: string}> in their order
     */
    public function getFields(array $types = self::TYPES): array
    {
        $rows = $this->entityManager->createQueryBuilder()
            ->select('f.id', 'f.valueType AS type', 'f.variable', 'f.displayText AS label')
            ->from(ExtraField::class, 'f')
            ->where('f.itemType = :itemType')
            ->andWhere('f.filter = true')
            ->andWhere('f.valueType IN (:types)')
            ->setParameter('itemType', ExtraField::USER_FIELD_TYPE)
            ->setParameter('types', $types)
            ->orderBy('f.fieldOrder')
            ->addOrderBy('f.id')
            ->getQuery()
            ->getArrayResult()
        ;

        return array_map(static fn (array $row): array => ['label' => (string) $row['label']] + $row, $rows);
    }

    /**
     * What can be chosen in a field: its options, or the tags that the users of the URL have.
     *
     * @param array{id: int, type: int, ...} $field one of getFields()
     *
     * @return list<array{value: string, label: string}>
     */
    public function getOptions(array $field, int $accessUrlId): array
    {
        if (ExtraField::FIELD_TYPE_TAG === $field['type']) {
            return array_map(
                static fn (string $tag): array => ['value' => $tag, 'label' => $tag],
                $this->getTags($field['id'], $accessUrlId)
            );
        }

        $rows = $this->entityManager->createQueryBuilder()
            ->select('o.value', 'o.displayText AS label')
            ->from(ExtraFieldOptions::class, 'o')
            ->where('o.field = :field')
            ->setParameter('field', $field['id'])
            ->orderBy('o.optionOrder')
            ->addOrderBy('o.id')
            ->getQuery()
            ->getArrayResult()
        ;

        return array_map(
            static fn (array $row): array => ['value' => (string) $row['value'], 'label' => (string) $row['label']],
            $rows
        );
    }

    /**
     * Users who have the values asked for in every field, without the deleted ones.
     *
     * @param array<string, mixed> $values   by "field_" and the variable of the field. "0" is any value
     * @param bool                 $withTags false to leave out the fields with tags
     *
     * @return list<int>|null null when no field is asked for: the list is not filtered
     */
    public function getUserIds(array $values, bool $withTags = true): ?array
    {
        $qb = $this->entityManager->getConnection()->createQueryBuilder()
            ->select('u.id')
            ->from('user', 'u')
            ->where('u.active <> :deleted')
            ->setParameter('deleted', User::SOFT_DELETED)
            ->orderBy('u.id')
        ;
        $isFiltered = false;
        foreach ($this->getFields($withTags ? self::TYPES : [ExtraField::FIELD_TYPE_SELECT]) as $field) {
            $value = $values['field_'.$field['variable']] ?? '0';
            if ('0' === $value || 0 === $value) {
                continue;
            }
            $isFiltered = true;
            if (\is_string($value)) {
                $qb->andWhere($this->getCondition($qb, $field, $value));
            } else {
                // An array is not a value: nobody has it.
                $qb->andWhere('1 = 0');
            }
        }

        return $isFiltered ? array_map('intval', $qb->executeQuery()->fetchFirstColumn()) : null;
    }

    /**
     * @param array{id: int, type: int, ...} $field
     */
    private function getCondition(QueryBuilder $qb, array $field, string $value): string
    {
        $parameter = 'filter'.$field['id'];
        if (ExtraField::FIELD_TYPE_SELECT === $field['type']) {
            return ExtraFieldFilterApplier::predicate(
                $qb,
                new ExtraFieldFilter($field['id'], ExtraFieldFilter::VALUE, 'eq', [$value]),
                'u.id',
                $parameter
            );
        }

        $condition = ExtraFieldFilterApplier::predicate(
            $qb,
            new ExtraFieldFilter($field['id'], ExtraFieldFilter::TAG, 'cn', [$value]),
            'u.id',
            $parameter
        );
        $qb->setParameter($parameter.'_user_tag', '%'.addcslashes($value, '%_\\').'%');

        // The tags of the users are not with the tags of the other items.
        return "($condition OR EXISTS (SELECT 1 FROM user_rel_tag ut INNER JOIN tag user_tag ON user_tag.id = ut.tag_id"
            ." WHERE ut.user_id = u.id AND user_tag.field_id = :{$parameter}_field AND user_tag.tag LIKE :{$parameter}_user_tag))";
    }

    /**
     * @return list<string>
     */
    private function getTags(int $fieldId, int $accessUrlId): array
    {
        return $this->entityManager->getConnection()->createQueryBuilder()
            ->select('DISTINCT t.tag')
            ->from('tag', 't')
            ->where('t.field_id = :field')
            ->andWhere('EXISTS (
                SELECT 1 FROM user u
                INNER JOIN access_url_rel_user up ON up.user_id = u.id
                WHERE up.access_url_id = :url AND u.active <> :deleted AND u.status NOT IN (:systemStatuses)
                    AND (EXISTS (SELECT 1 FROM user_rel_tag ut WHERE ut.tag_id = t.id AND ut.user_id = u.id)
                        OR EXISTS (SELECT 1 FROM extra_field_rel_tag et WHERE et.tag_id = t.id AND et.field_id = t.field_id AND et.item_id = u.id))
            )')
            ->setParameter('field', $fieldId)
            ->setParameter('url', $accessUrlId)
            ->setParameter('deleted', User::SOFT_DELETED)
            ->setParameter('systemStatuses', [User::ANONYMOUS, User::ROLE_FALLBACK], ArrayParameterType::INTEGER)
            ->orderBy('t.tag')
            ->executeQuery()
            ->fetchFirstColumn()
        ;
    }
}
