<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use Chamilo\CoreBundle\Framework\Container;
use Chamilo\Tests\ChamiloTestTrait;
use Database;
use Doctrine\DBAL\Connection;
use learnpath;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Uid\Uuid;

use const PREG_OFFSET_CAPTURE;

/**
 * The legacy learning path pages take learning path and category ids from the request. The guard helpers of the
 * learnpath class must prove the id belongs to the CURRENT course (behavioural tests below); the page guards are
 * source-level pins, weak by nature but they fail when a guard is removed. Fixtures: prepared inserts, tag "lc2_".
 */
final class LpAccessControlTest extends KernelTestCase
{
    use ChamiloTestTrait;

    private const COURSE_ID = 1;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        Container::setContainer($container);
        Container::setLegacyServices($container);
        $session = new Session(new MockArraySessionStorage());
        Container::setSession($session);
        $request = Request::create('/main/lp/lp_controller.php');
        $request->setSession($session);
        Container::setRequest($request);
        $session->set('_real_cid', self::COURSE_ID);
        $session->set('_cid', 'TEMP');
    }

    public function testLpOfTheCurrentCourseIsAccepted(): void
    {
        $lpId = $this->lp(self::COURSE_ID);

        $this->assertTrue(learnpath::lpBelongsToCurrentCourse($lpId));
    }

    public function testLpOfAnotherCourseUnknownOrEmptyIdIsRejected(): void
    {
        $foreign = $this->lp($this->otherCourse());

        $this->assertFalse(learnpath::lpBelongsToCurrentCourse($foreign), 'linked to another course only');
        $this->assertFalse(learnpath::lpBelongsToCurrentCourse(999999999));
        $this->assertFalse(learnpath::lpBelongsToCurrentCourse(0));
        $this->assertFalse(learnpath::lpBelongsToCurrentCourse(-5));
    }

    public function testCategoryGuardFollowsTheCourseLink(): void
    {
        $own = $this->category(self::COURSE_ID);
        $foreign = $this->category($this->otherCourse());

        $this->assertTrue(learnpath::categoryBelongsToCurrentCourse($own));
        $this->assertFalse(learnpath::categoryBelongsToCurrentCourse($foreign));
        $this->assertFalse(learnpath::categoryBelongsToCurrentCourse(0));
        $this->assertFalse(learnpath::categoryBelongsToCurrentCourse(999999999));
    }

    public function testScormPackageIsOnlyReplacedThroughTheApi(): void
    {
        // The legacy page replaced the package of any learning path id; the API processor checks it is in the course.
        $page = 'public/main/lp/lp_update_scorm.php';
        $this->assertFileDoesNotExist(__DIR__.'/../../../'.$page);
        $this->assertContains($page, json_decode($this->source('UPDATE-METADATA.json'), true)['remove']);
    }

    /**
     * The subscription pages load the path or category by the id of the request: the course guard has to deny the
     * request before the first write.
     */
    #[DataProvider('subscriptionPages')]
    public function testSubscriptionPagesOnlyChangeResourcesOfTheCurrentCourse(string $path, string $guard): void
    {
        $code = $this->source($path);
        $this->assertSame(1, preg_match('/if \(!'.preg_quote($guard, '/').'\) \{\s*api_not_allowed\(true\);/', $code, $match, PREG_OFFSET_CAPTURE), $path);
        $this->assertLessThan(strpos($code, '->flush('), $match[0][1], $path);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function subscriptionPages(): array
    {
        return [
            'lp_subscribe_users' => ['public/main/lp/lp_subscribe_users.php', 'learnpath::lpBelongsToCurrentCourse($lpId)'],
            'lp_subscribe_users_to_category' => ['public/main/lp/lp_subscribe_users_to_category.php', 'learnpath::categoryBelongsToCurrentCourse($categoryId)'],
        ];
    }

    private function conn(): Connection
    {
        return Database::getManager()->getConnection();
    }

    private function node(string $title, int $type): int
    {
        $this->conn()->executeStatement(
            'INSERT INTO resource_node (resource_type_id, title, slug, created_at, updated_at, public, uuid)
             VALUES (?, ?, ?, NOW(), NOW(), 0, ?)',
            [$type, $title, $title.'-'.uniqid(), Uuid::v4()->toBinary()]
        );

        return (int) $this->conn()->lastInsertId();
    }

    private function link(int $nodeId, int $courseId, int $type): void
    {
        $this->conn()->executeStatement(
            'INSERT INTO resource_link (resource_node_id, c_id, session_id, visibility, display_order, resource_type_group, created_at, updated_at)
             VALUES (?, ?, NULL, 2, 0, ?, NOW(), NOW())',
            [$nodeId, $courseId, $type]
        );
    }

    private function otherCourse(): int
    {
        return (int) $this->conn()->fetchOne('SELECT MIN(id) FROM course WHERE id <> ?', [self::COURSE_ID]);
    }

    private function lp(int $courseId): int
    {
        $this->conn()->executeStatement(
            "INSERT INTO c_lp (lp_type, title, path, force_commit, content_maker, content_license, js_lib, debug, theme,
                author, prerequisite, hide_toc_frame, seriousgame_mode, autolaunch, max_attempts, subscribe_users,
                created_on, modified_on)
             VALUES (1, 'lc2_lp', '', 0, '', '', '', 0, '', '', 0, 0, 0, 0, 0, 0, '2030-01-01 00:00:00', '2030-01-01 00:00:00')"
        );
        $lpId = (int) $this->conn()->lastInsertId();
        $node = $this->node('lc2_lp', 40);
        $this->conn()->executeStatement('UPDATE c_lp SET resource_node_id = ? WHERE iid = ?', [$node, $lpId]);
        $this->link($node, $courseId, 40);

        return $lpId;
    }

    private function category(int $courseId): int
    {
        $node = $this->node('lc2_cat', 41);
        $this->conn()->executeStatement('INSERT INTO c_lp_category (resource_node_id, title) VALUES (?, ?)', [$node, 'lc2_cat']);
        $id = (int) $this->conn()->lastInsertId();
        $this->link($node, $courseId, 41);

        return $id;
    }

    private function source(string $path): string
    {
        $code = file_get_contents(__DIR__.'/../../../'.$path);
        $this->assertNotFalse($code);

        return $code;
    }
}
