<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Migrations\Schema\V310;

use Chamilo\CoreBundle\Entity\ExtraField;
use Chamilo\CoreBundle\Helpers\FederatedIdentityHelper;
use Chamilo\CoreBundle\Migrations\AbstractMigrationChamilo;
use Doctrine\DBAL\Schema\Schema;

/**
 * The Keycloak and Facebook logins resolve the account by the provider's subject id,
 * stored in these user extra fields. They are not editable by the user.
 */
final class Version20261214100000 extends AbstractMigrationChamilo
{
    private const array FIELDS = [
        FederatedIdentityHelper::FIELD_KEYCLOAK_ID => 'Keycloak ID',
        FederatedIdentityHelper::FIELD_FACEBOOK_ID => 'Facebook ID',
    ];

    public function getDescription(): string
    {
        return 'Add the user extra fields that hold the Keycloak and Facebook subject ids.';
    }

    public function up(Schema $schema): void
    {
        foreach (self::FIELDS as $variable => $displayText) {
            $exists = (int) $this->connection->fetchOne(
                'SELECT COUNT(*) FROM extra_field WHERE variable = ? AND item_type = ?',
                [$variable, ExtraField::USER_FIELD_TYPE],
            );

            if ($exists > 0) {
                continue;
            }

            $this->addSql(
                'INSERT INTO extra_field (item_type, value_type, variable, display_text, changeable, visible_to_self, visible_to_others, filter, created_at)'
                .' VALUES (?, ?, ?, ?, 0, 0, 0, 0, NOW())',
                [ExtraField::USER_FIELD_TYPE, ExtraField::FIELD_TYPE_TEXT, $variable, $displayText],
            );
        }
    }

    public function down(Schema $schema): void {}
}
