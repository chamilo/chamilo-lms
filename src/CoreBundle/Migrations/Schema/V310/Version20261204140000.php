<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Migrations\Schema\V310;

use Chamilo\CoreBundle\Migrations\AbstractMigrationChamilo;
use Doctrine\DBAL\Schema\Schema;

final class Version20261204140000 extends AbstractMigrationChamilo
{
    public function getDescription(): string
    {
        return 'Create learner analysis and notice storage and register opt-in per-URL settings';
    }

    public function up(Schema $schema): void
    {
        if (!$schema->hasTable('student_success_learner_analysis')) {
            $this->addSql('CREATE TABLE student_success_learner_analysis (id INT AUTO_INCREMENT NOT NULL, user_id INT NOT NULL, course_id INT NOT NULL, session_id INT DEFAULT NULL, access_url_id INT NOT NULL, status VARCHAR(20) NOT NULL, share_allowed TINYINT(1) NOT NULL DEFAULT 0, error_code VARCHAR(50) DEFAULT NULL, audience VARCHAR(20) NOT NULL, language VARCHAR(20) NOT NULL, prompt_version VARCHAR(40) NOT NULL, ai_provider VARCHAR(50) DEFAULT NULL, ai_model VARCHAR(255) DEFAULT NULL, ai_request_id INT DEFAULT NULL, prompt_tokens INT DEFAULT NULL, completion_tokens INT DEFAULT NULL, total_tokens INT DEFAULT NULL, usage_estimated TINYINT(1) NOT NULL DEFAULT 0, payload_sha256 VARCHAR(64) DEFAULT NULL, payload_stats JSON DEFAULT NULL, result JSON DEFAULT NULL, created_at DATETIME NOT NULL, completed_at DATETIME DEFAULT NULL, deleted_at DATETIME DEFAULT NULL, INDEX idx_ssla_user_ctx (user_id, course_id, session_id, created_at), INDEX idx_ssla_url_created (access_url_id, created_at), INDEX idx_ssla_course_ctx (course_id, session_id, created_at), INDEX idx_ssla_status (status), INDEX idx_ssla_session (session_id), PRIMARY KEY(id), CONSTRAINT fk_ssla_user FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE CASCADE, CONSTRAINT fk_ssla_course FOREIGN KEY (course_id) REFERENCES course (id) ON DELETE CASCADE, CONSTRAINT fk_ssla_session FOREIGN KEY (session_id) REFERENCES session (id) ON DELETE CASCADE, CONSTRAINT fk_ssla_url FOREIGN KEY (access_url_id) REFERENCES access_url (id) ON DELETE CASCADE) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE=InnoDB ROW_FORMAT=DYNAMIC');
        }
        if (!$schema->hasTable('student_success_learner_notice')) {
            $this->addSql('CREATE TABLE student_success_learner_notice (id INT AUTO_INCREMENT NOT NULL, user_id INT NOT NULL, course_id INT NOT NULL, access_url_id INT NOT NULL, notice_version VARCHAR(64) NOT NULL, accepted_at DATETIME NOT NULL, PRIMARY KEY(id), UNIQUE INDEX uniq_ssln_context (user_id, course_id, access_url_id), INDEX idx_ssln_course (course_id), INDEX idx_ssln_url (access_url_id), CONSTRAINT fk_ssln_user FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE CASCADE, CONSTRAINT fk_ssln_course FOREIGN KEY (course_id) REFERENCES course (id) ON DELETE CASCADE, CONSTRAINT fk_ssln_url FOREIGN KEY (access_url_id) REFERENCES access_url (id) ON DELETE CASCADE) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE=InnoDB');
        }
        // The shared fixtures sync may already have run. Insert only these new settings and preserve configured values.
        foreach ([
            ['student_success_self_service', 'false', 'Enable learner self-service analysis', 'Allow learners to request aggregate study advice when explicitly enabled in their course.'],
            ['student_success_self_service_max_requests', '3', 'Maximum learner analyses', 'Completed analyses per learner and course context per quota period. Zero means unlimited.'],
            ['student_success_self_service_period', 'week', 'Learner analysis quota period', 'Calendar day, week or month.'],
            ['student_success_self_service_cooldown_minutes', '60', 'Learner analysis cooldown minutes', 'Minimum elapsed minutes between completed analyses.'],
            ['student_success_self_service_monthly_token_budget', '0', 'Learner analysis monthly token budget', 'Optional per-portal token budget. Usage may be estimated. Zero means unlimited.'],
            ['student_success_self_service_young_learner_mode', 'auto', 'Learner analysis audience', 'Use a young learner prompt automatically, always or never.'],
            ['student_success_self_service_young_learner_age', '16', 'Learner analysis age threshold', 'Young learner age threshold, between 1 and 18.'],
            ['student_success_self_service_share_with_teachers', 'false', 'Share learner analyses with teachers', 'Allow teachers to read learner-requested analyses. Disabled by default for privacy.'],
            ['student_success_self_service_retention_days', '365', 'Learner analysis retention days', 'Days to retain analysis content. Zero means keep until deleted.'],
        ] as [$name, $default, $title, $comment]) {
            $this->addSql('INSERT INTO settings (variable, category, title, comment, selected_value, access_url, access_url_changeable, access_url_locked) SELECT ?, ?, ?, ?, ?, 1, 1, 0 WHERE NOT EXISTS (SELECT 1 FROM settings WHERE variable = ? AND access_url = 1 AND subkey IS NULL)', [$name, 'ai_helpers', $title, $comment, $default, $name]);
            $this->addSql('UPDATE settings SET access_url_changeable = 1 WHERE variable = ? AND access_url = 1 AND subkey IS NULL', [$name]);
        }
    }

    public function down(Schema $schema): void
    {
        // Never destroy learner history on a routine downgrade. Disable the feature first.
        $this->throwIrreversibleMigrationException('Learner history must be retained or explicitly erased before removing storage.');
    }
}
