<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Migrations\Schema\V310;

use Chamilo\CoreBundle\Migrations\AbstractMigrationChamilo;
use Doctrine\DBAL\Schema\Schema;

final class Version20261204002000 extends AbstractMigrationChamilo
{
    public function getDescription(): string
    {
        return 'Register the optional role-based two-factor policy and per-portal grace state';
    }

    public function up(Schema $schema): void
    {
        if (!$schema->hasTable('user_two_factor_requirement')) {
            $this->addSql('CREATE TABLE user_two_factor_requirement (user_id INT NOT NULL, access_url_id INT NOT NULL, required_since BIGINT NOT NULL, PRIMARY KEY (user_id, access_url_id), CONSTRAINT FK_USER_TWO_FACTOR_REQUIREMENT_USER FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE CASCADE) ENGINE=InnoDB');
        }
        // Keep configured values. Access URL zero in the state table denotes an explicit global re-enrolment requirement.
        $title = 'Require 2FA for these roles';
        $comment = 'JSON. Roles listed here must set up two-factor authentication before using the platform. Requires Enable 2FA. Leave empty to keep 2FA optional. Exempt service accounts explicitly.';
        $example = '{"roles":["ADMIN","GLOBAL_ADMIN"],"include_inherited_roles":true,"grace_period_days":0,"enforce_for_sso":false,"exempt_usernames":[]}';
        $this->addSql('INSERT INTO settings_value_template (variable, description, json_example) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE json_example = VALUES(json_example)', ['2fa_force_roles', $comment, $example]);
        if (!(int) $this->connection->fetchOne('SELECT COUNT(*) FROM settings WHERE variable = ? AND access_url = 1 AND subkey IS NULL', ['2fa_force_roles'])) {
            $this->addSql('INSERT INTO settings (variable, category, title, comment, selected_value, access_url, access_url_changeable, access_url_locked) VALUES (?, ?, ?, ?, ?, 1, 1, 0)', ['2fa_force_roles', 'security', $title, $comment, '']);
        }
        $this->addSql('UPDATE settings SET value_template_id = (SELECT id FROM settings_value_template WHERE variable = ?) WHERE variable = ? AND access_url = 1 AND subkey IS NULL', ['2fa_force_roles', '2fa_force_roles']);
    }

    public function down(Schema $schema): void
    {
        // Do not destroy enforcement state or configured security policies on rollback.
    }
}
