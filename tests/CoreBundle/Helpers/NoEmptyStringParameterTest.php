<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Helpers;

use Chamilo\CoreBundle\Entity\ExtraField;
use Chamilo\CoreBundle\Entity\ExtraFieldValues;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Helpers\WeakPasswordCheckerHelper;
use Chamilo\CoreBundle\Repository\ExtraFieldValuesRepository;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;

/**
 * Oracle has no empty string: a value bound as '' is NULL there, and "<> NULL" is never true. Both filters leave out the
 * empty values, so the empty string is written in the query, where the rewriter reads it as "IS NOT NULL".
 */
final class NoEmptyStringParameterTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    public function testTheLegalAcceptanceOfAUserIsFoundAndAnEmptyOneIsNot(): void
    {
        $em = $this->getEntityManager();
        $field = $em->getRepository(ExtraField::class)->findOneBy(['itemType' => ExtraField::USER_FIELD_TYPE, 'variable' => 'legal_accept']);
        if (!$field instanceof ExtraField) {
            $field = (new ExtraField())
                ->setItemType(ExtraField::USER_FIELD_TYPE)
                ->setVariable('legal_accept')
                ->setDisplayText('Legal accept')
                ->setValueType(ExtraField::FIELD_TYPE_TEXT)
            ;
            $em->persist($field);
        }
        $accepted = $this->createUser('legal_accepted');
        $empty = $this->createUser('legal_empty');
        $em->persist((new ExtraFieldValues())->setField($field)->setItemId((int) $accepted->getId())->setFieldValue('1450000000:1:1450000001'));
        $em->persist((new ExtraFieldValues())->setField($field)->setItemId((int) $empty->getId())->setFieldValue(''));
        $em->flush();

        $repository = self::getContainer()->get(ExtraFieldValuesRepository::class);

        self::assertSame('1450000000:1:1450000001', $repository->findLegalAcceptByItemId($accepted->getId())['value'] ?? null);
        self::assertNull($repository->findLegalAcceptByItemId($empty->getId()));
    }

    public function testOnlyTheUsersWithAnEmailAreScanned(): void
    {
        $admin = $this->getUser('admin');
        $withEmail = $this->createUser('scan_with_email');
        $withoutEmail = $this->createUser('scan_without_email');
        $withoutEmail->setEmail('');
        $this->getEntityManager()->flush();

        $helper = self::getContainer()->get(WeakPasswordCheckerHelper::class);
        $scanned = array_map(static fn (User $user): int => (int) $user->getId(), $helper->scanUsersBatch(0, 500, $admin)['scanned_users']);

        self::assertContains((int) $withEmail->getId(), $scanned);
        self::assertNotContains((int) $withoutEmail->getId(), $scanned);
    }
}
