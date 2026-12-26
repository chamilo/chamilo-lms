<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Helpers;

use Chamilo\CoreBundle\Entity\ExtraField;
use Chamilo\CoreBundle\Entity\ExtraFieldOptions;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Helpers\AccessUrlHelper;
use Chamilo\CoreBundle\Helpers\UserExtraFieldFilterHelper;
use Chamilo\CoreBundle\Repository\ExtraFieldRepository;
use Chamilo\CoreBundle\Repository\ExtraFieldValuesRepository;
use Chamilo\CoreBundle\Repository\TagRepository;
use Chamilo\CoreBundle\Service\User\PrivacyRequestFields;
use Chamilo\Tests\ChamiloTestTrait;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class UserExtraFieldFilterHelperTest extends KernelTestCase
{
    use ChamiloTestTrait;

    private UserExtraFieldFilterHelper $filter;
    private ExtraField $country;
    private ExtraField $skills;
    private User $ana;
    private User $eva;
    private int $urlId;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $this->filter = $container->get(UserExtraFieldFilterHelper::class);
        $this->urlId = $container->get(AccessUrlHelper::class)->getCurrentId();
        $this->ana = $this->createUser('uxf_ana');
        $this->eva = $this->createUser('uxf_eva');
        $this->country = $this->createField('uxf_country', ExtraField::FIELD_TYPE_SELECT, 9001);
        $this->skills = $this->createField('uxf_skills', ExtraField::FIELD_TYPE_TAG, 9002);
        foreach (['fr' => 'France', 'pe' => 'Peru'] as $value => $label) {
            $option = (new ExtraFieldOptions())
                ->setField($this->country)
                ->setValue($value)
                ->setDisplayText($label)
                ->setOptionOrder('pe' === $value ? 1 : 2)
            ;
            $this->getEntityManager()->persist($option);
        }
        $this->getEntityManager()->flush();

        $values = $container->get(ExtraFieldValuesRepository::class);
        $values->saveValue(ExtraField::USER_FIELD_TYPE, 'uxf_country', (int) $this->ana->getId(), 'pe');
        $values->saveValue(ExtraField::USER_FIELD_TYPE, 'uxf_country', (int) $this->eva->getId(), 'fr');
        $tags = $container->get(TagRepository::class);
        $tags->addToUser('piano', (int) $this->ana->getId(), (int) $this->skills->getId());
        $tags->addToUser('chess', (int) $this->ana->getId(), (int) $this->skills->getId());
        $tags->addToUser('chess', (int) $this->eva->getId(), (int) $this->skills->getId());
    }

    public function testOnlyTheFieldsWithTheOptionFilterAreListed(): void
    {
        $this->createField('uxf_hidden', ExtraField::FIELD_TYPE_SELECT, 9003, false);
        $this->createField('uxf_text', ExtraField::FIELD_TYPE_TEXT, 9004);

        $variables = array_column($this->filter->getFields(), 'variable');
        self::assertSame(['uxf_country', 'uxf_skills'], array_values(array_filter(
            $variables,
            static fn (string $variable): bool => str_starts_with($variable, 'uxf_')
        )));
        self::assertNotContains('uxf_skills', array_column($this->filter->getFields([ExtraField::FIELD_TYPE_SELECT]), 'variable'));
    }

    public function testTheOptionsOfAFieldAndTheTagsOfTheUsersOfTheUrl(): void
    {
        $fields = array_column($this->filter->getFields(), null, 'variable');

        self::assertSame(
            [['value' => 'pe', 'label' => 'Peru'], ['value' => 'fr', 'label' => 'France']],
            $this->filter->getOptions($fields['uxf_country'], $this->urlId)
        );
        self::assertSame(
            ['chess', 'piano'],
            array_column($this->filter->getOptions($fields['uxf_skills'], $this->urlId), 'value')
        );
        self::assertSame([], $this->filter->getOptions($fields['uxf_skills'], $this->urlId + 1000));
    }

    public function testTheUsersHaveEveryValueAskedFor(): void
    {
        $ana = (int) $this->ana->getId();
        $eva = (int) $this->eva->getId();

        self::assertNull($this->filter->getUserIds([]));
        self::assertNull($this->filter->getUserIds(['field_uxf_country' => '0', 'field_unknown' => 'x']));
        self::assertSame([$ana], $this->filter->getUserIds(['field_uxf_country' => 'pe']));
        self::assertSame([$ana, $eva], $this->filter->getUserIds(['field_uxf_skills' => 'chess']));
        self::assertSame([$eva], $this->filter->getUserIds(['field_uxf_skills' => 'chess', 'field_uxf_country' => 'fr']));
        self::assertSame([], $this->filter->getUserIds(['field_uxf_skills' => 'piano', 'field_uxf_country' => 'fr']));
        self::assertSame([], $this->filter->getUserIds(['field_uxf_country' => ['pe']]), 'A list is not a value.');
        self::assertNull($this->filter->getUserIds(['field_uxf_skills' => 'piano'], false));
    }

    public function testATagIsGivenOnceToEachUserAndCounted(): void
    {
        $tags = self::getContainer()->get(TagRepository::class);
        $userId = (int) $this->eva->getId();
        $fieldId = (int) $this->skills->getId();

        self::assertTrue($tags->addToUser(' chess ', $userId, $fieldId));
        self::assertFalse($tags->addToUser(' ', $userId, $fieldId));

        $rows = $tags->getRowsByUser($userId, $fieldId);
        self::assertSame(['chess'], array_column($rows, 'tag'));
        self::assertSame([2], array_column($rows, 'count'));
    }

    public function testAValueIsReplacedAndItsDateChanges(): void
    {
        $values = self::getContainer()->get(ExtraFieldValuesRepository::class);
        $userId = (int) $this->ana->getId();
        $connection = $this->getEntityManager()->getConnection();
        $connection->update('extra_field_values', ['updated_at' => '2020-01-01 00:00:00'], ['item_id' => $userId, 'field_id' => $this->country->getId()]);
        $this->getEntityManager()->clear();

        self::assertTrue($values->saveValue(ExtraField::USER_FIELD_TYPE, 'uxf_country', $userId, 'pe'));
        self::assertFalse($values->saveValue(ExtraField::USER_FIELD_TYPE, 'uxf_unknown', $userId, 'pe'));

        $dates = $connection->fetchFirstColumn(
            'SELECT updated_at FROM extra_field_values WHERE item_id = ? AND field_id = ?',
            [$userId, $this->country->getId()]
        );
        self::assertCount(1, $dates);
        self::assertGreaterThan('2020-01-02', $dates[0], 'The privacy requests are found by this date.');
        self::assertSame([$userId], $values->getItemIdsByValue(ExtraField::USER_FIELD_TYPE, 'uxf_country', 'pe'));
        self::assertSame([], $values->getItemIdsByValue(ExtraField::COURSE_FIELD_TYPE, 'uxf_country', 'pe'));
    }

    public function testTheFieldsOfThePrivacyRequestsAreCreatedOnce(): void
    {
        $this->getEntityManager()->createQuery('UPDATE '.ExtraField::class." f SET f.variable = CONCAT('old_', f.variable) WHERE f.variable LIKE :requests")
            ->setParameter('requests', 'request_for_%')
            ->execute()
        ;
        $fields = self::getContainer()->get(PrivacyRequestFields::class);
        $ids = $fields->getIds();

        self::assertSame($ids, $fields->getIds());
        $field = self::getContainer()->get(ExtraFieldRepository::class)
            ->findByVariable(ExtraField::USER_FIELD_TYPE, PrivacyRequestFields::DELETE_ACCOUNT)
        ;
        self::assertSame($ids[PrivacyRequestFields::DELETE_ACCOUNT], $field->getId());
        self::assertSame(ExtraField::FIELD_TYPE_TEXT, $field->getValueType());
        self::assertFalse($field->isVisibleToSelf());
    }

    private function createField(string $variable, int $type, int $order, bool $isFilter = true): ExtraField
    {
        $field = (new ExtraField())
            ->setItemType(ExtraField::USER_FIELD_TYPE)
            ->setValueType($type)
            ->setVariable($variable)
            ->setDisplayText($variable)
            ->setFieldOrder($order)
            ->setFilter($isFilter)
        ;
        $this->getEntityManager()->persist($field);
        $this->getEntityManager()->flush();

        return $field;
    }
}
