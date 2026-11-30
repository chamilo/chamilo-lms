<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use Chamilo\CoreBundle\Framework\Container;
use Chamilo\Tests\ChamiloTestTrait;
use CourseManager;
use Database;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * Characterization tests for the course catalogue code (CourseManager, CoursesAndSessionsCatalog, CourseCategory,
 * Auth). Fixtures start with "cc4_".
 */
final class CourseCatalogueTier4CharacterizationTest extends KernelTestCase
{
    use ChamiloTestTrait;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();

        Container::setContainer($container);
        Container::setLegacyServices($container);
        $session = new Session(new MockArraySessionStorage());
        Container::setSession($session);
        $request = Request::create('/main/inc/lib/course.lib.php');
        $request->setSession($session);
        Container::setRequest($request);
    }

    private function conn(): Connection
    {
        return Database::getManager()->getConnection();
    }

    public function testCourseCodeFromDirectoryIsCaseSensitiveBetweenTwoDirectoriesDifferingOnlyByCase(): void
    {
        $lower = $this->createCourse('cc4_dir_lower');
        $upper = $this->createCourse('cc4_dir_upper');
        $this->conn()->executeStatement('UPDATE course SET directory = ? WHERE id = ?', ['cc4dirx', $lower->getId()]);
        $this->conn()->executeStatement('UPDATE course SET directory = ? WHERE id = ?', ['CC4DIRX', $upper->getId()]);

        $this->assertSame($lower->getCode(), CourseManager::getCourseCodeFromDirectory('cc4dirx'));
        $this->assertSame($upper->getCode(), CourseManager::getCourseCodeFromDirectory('CC4DIRX'));
        $this->assertFalse(CourseManager::getCourseCodeFromDirectory('Cc4dirx'));
    }
}
