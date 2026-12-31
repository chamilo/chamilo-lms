<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Legacy;

use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;
use Database;
use Doctrine\DBAL\Connection;
use SessionManager;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session as HttpSession;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

/**
 * An id taken from a request must be checked against what the CURRENT user may manage, not only against the
 * session the page was protected for: the legacy session pages post lists of session and category ids next to
 * their own id. These tests pin the guard helpers of SessionManager and the page-level pins that use them.
 * Fixtures are raw prepared inserts, tagged "sa2_".
 */
final class SessionAccessControlTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    private int $seq = 0;

    public function setUp(): void
    {
        parent::setUp();

        $httpSession = new HttpSession(new MockArraySessionStorage());
        $httpSession->set('_user', ['id' => $this->getAdmin()->getId()]);
        $httpSession->set('access_url_id', $this->getAccessUrl()->getId());
        $request = new Request();
        $request->setSession($httpSession);
        Container::setSession($httpSession);
        self::getContainer()->get('request_stack')->push($request);
        Container::setContainer(self::getContainer());
        $this->loginAs($this->getAdmin()->getId());
        Database::setManager($this->getEntityManager());
        Database::setConnection($this->getEntityManager()->getConnection());
    }

    // ---------------------------------------------------------------- helpers

    public function testSessionReportsAreLimitedToManagedSessions(): void
    {
        $ajax = (string) file_get_contents(__DIR__.'/../../../public/main/inc/ajax/model.ajax.php');
        foreach (['get_session_lp_progress', 'get_session_progress', 'get_exercise_progress', 'get_session_access_overview', 'get_survey_overview', 'get_exercise_grade'] as $report) {
            $this->assertMatchesRegularExpression(
                "/\\\$action, \\[[^\\]]*'".$report."'[^\\]]*\\], true\\)\\s*&& !api_is_platform_admin\\(\\)/",
                $ajax,
                $report
            );
        }
        $this->assertStringContainsString('SessionManager::canManageSessionId($reportSessionId)', $ajax);
    }

    private function conn(): Connection
    {
        return $this->getEntityManager()->getConnection();
    }

    private function fresh(): void
    {
        $this->getEntityManager()->clear();
    }

    private function one(string $sql, array $params = []): mixed
    {
        return $this->conn()->fetchOne($sql, $params);
    }

    private function loginAs(int $userId): void
    {
        $user = $this->getEntityManager()->getRepository(User::class)->find($userId);
        self::getContainer()->get('security.token_storage')->setToken(
            new UsernamePasswordToken($user, 'main', $user->getRoles())
        );
        Container::getSession()->set('_user', ['id' => $userId]);
        $this->fresh();
    }

    private function setSetting(string $name, string $value): void
    {
        self::getContainer()->get(SettingsManager::class)->updateSetting($name, $value);
        $this->fresh();
    }

    private function rawUser(string $suffix, string $role = 'ROLE_STUDENT', int $status = 5): int
    {
        $name = 'sa2_'.$suffix.'_'.getmypid().'_'.(++$this->seq);
        $this->conn()->executeStatement(
            'INSERT INTO user (username, username_canonical, email, email_canonical, firstname, lastname, locale,
                password, timezone, locked, expired, credentials_expired, salt, roles, status, active, uuid,
                mfa_enabled, created_at, updated_at, official_code)
             VALUES (?, ?, ?, ?, ?, ?, \'en_US\', \'x\', \'UTC\', 0, 0, 0, \'x\', ?, ?, 1,
                UNHEX(REPLACE(UUID(), \'-\', \'\')), 0, NOW(), NOW(), \'\')',
            [$name, $name, $name.'@example.com', $name.'@example.com', 'First'.$suffix, 'Last'.$suffix, json_encode([$role]), $status]
        );
        $id = (int) $this->conn()->lastInsertId();
        $this->conn()->executeStatement('INSERT INTO access_url_rel_user (access_url_id, user_id) VALUES (1, ?)', [$id]);

        return $id;
    }

    private function rawSession(string $title, array $extra = []): int
    {
        $this->conn()->executeStatement(
            'INSERT INTO session (title, nbr_courses, nbr_users, nbr_classes, visibility, status,
                access_start_date, access_end_date, session_category_id, position, description)
             VALUES (?, 0, 0, 0, ?, ?, ?, ?, ?, 0, ?)',
            [
                'sa2_'.$title,
                $extra['visibility'] ?? 1,
                $extra['status'] ?? 0,
                $extra['start'] ?? null,
                $extra['end'] ?? null,
                $extra['category'] ?? null,
                $extra['description'] ?? '',
            ]
        );
        $id = (int) $this->conn()->lastInsertId();
        if (!($extra['no_url'] ?? false)) {
            $this->conn()->executeStatement('INSERT INTO access_url_rel_session (session_id, access_url_id) VALUES (?, 1)', [$id]);
        }

        return $id;
    }

    private function rawCourse(string $title): int
    {
        $code = strtoupper('sa2_'.$title.'_'.getmypid().'_'.(++$this->seq));
        $this->conn()->executeStatement(
            'INSERT INTO course (language_id, title, code, visual_code, directory, visibility, video_url, sticky, creation_date, subscribe, unsubscribe, popularity)
             VALUES ((SELECT MIN(id) FROM language), ?, ?, ?, ?, 2, \'\', 0, NOW(), 1, 0, 0)',
            ['sa2_'.$title, $code, $code, $code]
        );

        return (int) $this->conn()->lastInsertId();
    }

    private function rel(int $sessionId, int $userId, int $type): void
    {
        $this->conn()->executeStatement(
            'INSERT INTO session_rel_user (session_id, user_id, relation_type, duration, registered_at) VALUES (?, ?, ?, 0, NOW())',
            [$sessionId, $userId, $type]
        );
    }

    private array $users = [];

    private function fixture(): array
    {
        $this->setSetting('session.allow_session_admins_to_manage_all_sessions', 'false');
        $this->setSetting('session.allow_teachers_to_create_sessions', 'false');
        $this->users = [
            'owner' => $this->rawUser('own', 'ROLE_SESSION_MANAGER', 3),
            'other' => $this->rawUser('oth', 'ROLE_SESSION_MANAGER', 3),
            'student' => $this->rawUser('stu'),
        ];
        $mine = $this->rawSession('mine');
        $theirs = $this->rawSession('theirs');
        $this->rel($mine, $this->users['owner'], Session::SESSION_ADMIN);
        $this->rel($theirs, $this->users['other'], Session::SESSION_ADMIN);

        return [$mine, $theirs];
    }

    private function actAs(string $role): void
    {
        $this->loginAs('admin' === $role ? $this->getAdmin()->getId() : $this->users[$role]);
    }

    private function category(string $title, ?int $urlId = 1): int
    {
        $this->conn()->executeStatement(
            'INSERT INTO session_category (access_url_id, title, date_start) VALUES (?, ?, \'2030-01-01\')',
            [$urlId, 'sa2_'.$title.'_'.(++$this->seq)]
        );

        return (int) $this->conn()->lastInsertId();
    }

    private function page(string $relative): string
    {
        return (string) file_get_contents(__DIR__.'/../../../public/main/'.$relative);
    }
}
