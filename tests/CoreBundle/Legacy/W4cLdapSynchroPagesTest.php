<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use PHPUnit\Framework\TestCase;

/**
 * Source pins for the two disabled LDAP synchronisation pages (they begin with exit() and need an LDAP server,
 * so only their source can be pinned): no reference to the table of 1.11 classes (session_rel_class) is left,
 * their reads go through the entities, and the trigger of the import is a POST with the token.
 */
final class W4cLdapSynchroPagesTest extends TestCase
{
    private function page(string $name): string
    {
        return (string) file_get_contents(__DIR__.'/../../../public/main/admin/'.$name);
    }

    /**
     * @dataProvider pages
     */
    public function testNoReferenceToTheRemovedClassTableNorRawQueryIsLeft(string $page): void
    {
        $source = $this->page($page);

        self::assertStringNotContainsString('session_rel_class', $source);
        self::assertStringNotContainsString('SESSION_CLASS', $source);
        self::assertStringNotContainsString('Database::query', $source);
        self::assertStringNotContainsString('Database::get_main_table', $source);
        self::assertStringNotContainsString('$_REQUEST', $source);
        self::assertStringNotContainsString('$_GET', $source);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function pages(): array
    {
        return ['ldap_synchro' => ['ldap_synchro.php'], 'ldap_users_synchro' => ['ldap_users_synchro.php']];
    }

    public function testTheSynchronisationReadsSessionsAndTheirCoursesThroughTheEntities(): void
    {
        $source = $this->page('ldap_synchro.php');

        self::assertStringContainsString('getRepository(Session::class)->findAll()', $source);
        self::assertStringContainsString('$sessionEntity->getCourses()', $source);
        self::assertStringContainsString('SessionManager::insertUsersInCourses($UserList, $CourseList, $id_session)', $source);
    }

    public function testTheImportIsTriggeredByAPostFormCheckedWithTheToken(): void
    {
        $source = $this->page('ldap_users_synchro.php');

        self::assertStringContainsString('<form method="post"', $source);
        self::assertStringNotContainsString('<form method="get"', $source);
        self::assertStringContainsString('name="sec_token"', $source);
        self::assertStringContainsString("\$action = \$_POST['action'] ?? null;", $source);
        self::assertStringContainsString("if (!Security::check_token('post')) {\n        api_not_allowed(true);", $source);
        self::assertLessThan(
            (int) strpos($source, "require 'ldap_synchro.php';"),
            (int) strpos($source, "Security::check_token('post')"),
            'the token is checked before the import runs'
        );
    }
}
