<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Helpers;

use Chamilo\CoreBundle\Entity\ExtraField;
use Chamilo\CoreBundle\Entity\ExtraFieldValues;
use Chamilo\CoreBundle\Helpers\UserAnonymizationHelper;
use Chamilo\Tests\ChamiloTestTrait;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * UserAnonymizationHelper looks the user extra fields up by their item type: a lookup on a property that does not
 * exist makes every anonymization throw, before anything is saved. This runs the whole path on a real user.
 */
final class UserAnonymizationHelperTest extends KernelTestCase
{
    use ChamiloTestTrait;

    private function field(string $variable, bool $autoRemove): ExtraField
    {
        $em = $this->getEntityManager();
        $field = $em->getRepository(ExtraField::class)->findOneBy([
            'itemType' => ExtraField::USER_FIELD_TYPE,
            'variable' => $variable,
        ]);
        if (null === $field) {
            $field = (new ExtraField())
                ->setItemType(ExtraField::USER_FIELD_TYPE)
                ->setValueType(ExtraField::FIELD_TYPE_TEXT)
                ->setVariable($variable)
                ->setDisplayText($variable)
            ;
            $em->persist($field);
        }
        $field->setAutoRemove($autoRemove);

        return $field;
    }

    private function value(ExtraField $field, int $userId): void
    {
        $this->getEntityManager()->persist((new ExtraFieldValues())->setField($field)->setItemId($userId)->setFieldValue('secret'));
    }

    private function countValues(ExtraField $field, int $userId): int
    {
        return (int) $this->getEntityManager()->getConnection()->fetchOne(
            'SELECT COUNT(*) FROM extra_field_values WHERE field_id = ? AND item_id = ?',
            [$field->getId(), $userId]
        );
    }

    public function testAnonymizeErasesPersonalDataConsentAndAutoRemoveFieldsOnly(): void
    {
        self::bootKernel();

        $user = $this->createUser('anon_helper_user', '', '', 'ROLE_STUDENT');
        $user->setPhone('+3200000000')->setBiography('my life')->setAddress('1 rue X');
        $userId = (int) $user->getId();

        $consent = $this->field('legal_accept', false);
        $auto = $this->field('anon_helper_auto_remove', true);
        $kept = $this->field('anon_helper_kept', false);
        $this->getEntityManager()->flush();
        foreach ([$consent, $auto, $kept] as $field) {
            $this->value($field, $userId);
        }
        // Historical imports can leave multiple values for one user/field pair.
        $this->value($auto, $userId);
        $this->value($consent, $userId);
        $this->getEntityManager()->flush();

        $conn = $this->getEntityManager()->getConnection();
        $conn->executeStatement(
            "INSERT INTO track_e_login (login_user_id, login_date, user_ip) VALUES (?, '2026-01-01 10:00:00', '203.0.113.7')",
            [$userId]
        );

        $this->assertTrue(self::getContainer()->get(UserAnonymizationHelper::class)->anonymize($user));

        $row = $conn->fetchAssociative('SELECT username, email, firstname, phone, biography, address FROM user WHERE id = ?', [$userId]);
        $this->assertMatchesRegularExpression('/^anon[0-9a-f]{13}[0-9]\.[0-9]{8}$/', $row['username']);
        $this->assertSame($row['username'].'@example.com', $row['email']);
        $this->assertSame($row['username'], $row['firstname']);
        $this->assertSame('', (string) $row['phone']);
        $this->assertSame('', (string) $row['biography']);
        $this->assertSame('', (string) $row['address']);
        $this->assertSame(0, $this->countValues($consent, $userId));
        $this->assertSame(0, $this->countValues($auto, $userId));
        $this->assertSame(1, $this->countValues($kept, $userId), 'Fields that are neither consent records nor "auto remove" are left alone.');
        $this->assertSame('127.0.0.1', $conn->fetchOne('SELECT user_ip FROM track_e_login WHERE login_user_id = ?', [$userId]));
    }
}
