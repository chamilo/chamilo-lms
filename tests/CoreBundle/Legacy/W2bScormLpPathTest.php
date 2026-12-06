<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use Chamilo\CoreBundle\Framework\Container;
use Database;
use Doctrine\DBAL\Connection;
use ReflectionClass;
use ReflectionMethod;
use scorm;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * scorm::getLpPathFromDb(), the learning path lookup of scorm::export_zip() (public/main/lp/scorm.class.php).
 */
final class W2bScormLpPathTest extends KernelTestCase
{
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
    }

    private function conn(): Connection
    {
        return Database::getManager()->getConnection();
    }

    private function lp(string $path): int
    {
        $this->conn()->executeStatement(
            "INSERT INTO c_lp (lp_type, title, path, force_commit, content_maker, content_license, js_lib, debug, theme,
                author, prerequisite, hide_toc_frame, seriousgame_mode, autolaunch, max_attempts, subscribe_users,
                created_on, modified_on)
             VALUES (2, 'w2b scorm', ?, 0, '', '', '', 0, '', '', 0, 0, 0, 0, 0, 0, '2030-01-01 00:00:00', '2030-01-01 00:00:00')",
            [$path]
        );

        return (int) $this->conn()->lastInsertId();
    }

    private function pathOf(mixed $lpId): ?string
    {
        $scorm = (new ReflectionClass(scorm::class))->newInstanceWithoutConstructor();
        $method = new ReflectionMethod(scorm::class, 'getLpPathFromDb');

        return $method->invoke($scorm, $lpId);
    }

    public function testThePathOfTheRequestedLearningPathIsReturned(): void
    {
        $first = $this->lp('w2b_first/imsmanifest.xml');
        $second = $this->lp('w2b_second/imsmanifest.xml');

        $this->assertSame('w2b_first/imsmanifest.xml', $this->pathOf($first));
        $this->assertSame('w2b_second/imsmanifest.xml', $this->pathOf($second));
    }

    public function testAnUnknownLearningPathGivesNull(): void
    {
        $this->lp('w2b_first/imsmanifest.xml');

        $this->assertNull($this->pathOf(999999999));
    }

    public function testAnEmptyPathIsReturnedAsAnEmptyString(): void
    {
        $this->assertSame('', $this->pathOf($this->lp('')));
    }
}
