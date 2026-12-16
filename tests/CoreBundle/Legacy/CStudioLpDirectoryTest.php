<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CourseBundle\Entity\CLp;
use Chamilo\CourseBundle\Repository\CLpRepository;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;

/**
 * get_directory() and getDirectoryRender() of the CStudio plugin: the directory of the course a learning path is
 * linked to. They joined c_lp.c_id, a column that no longer exists (an SQL error on every call): the course is now
 * the one of the resource link of the learning path.
 */
final class CStudioLpDirectoryTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    protected function setUp(): void
    {
        parent::setUp();
        self::bootKernel();
        Container::setContainer(self::getContainer());
        Container::setLegacyServices(self::getContainer());

        require_once api_get_path(SYS_PLUGIN_PATH).'CStudio/ajax/inc/functions.php';

        // The file the plugin pages load (a shim over dal.chamilo_object.php since there is one implementation).
        require_once api_get_path(SYS_PLUGIN_PATH).'CStudio/0_dal/dal.chamidoc_object.php';
    }

    private function lpIn(object $course): CLp
    {
        $lp = (new CLp())
            ->setLpType(1)
            ->setTitle('w6 lp')
            ->setCreator($this->getUser('admin'))
            ->setParent($course)
            ->addCourseLink($course)
        ;
        self::getContainer()->get(CLpRepository::class)->createLp($lp);

        return $lp;
    }

    public function testTheDirectoryIsTheOneOfTheCourseOfTheLearningPath(): void
    {
        $course = $this->createCourse('cstudio-dir-a');
        $other = $this->createCourse('cstudio-dir-b');
        $conn = $this->getEntityManager()->getConnection();
        $conn->update('course', ['directory' => 'W6_DIR_A'], ['id' => $course->getId()]);
        $conn->update('course', ['directory' => 'W6_DIR_B'], ['id' => $other->getId()]);
        $lp = $this->lpIn($course);
        $otherLp = $this->lpIn($other);

        $this->assertSame('W6_DIR_A', get_directory($lp->getIid()));
        $this->assertSame('W6_DIR_A', getDirectoryRender((string) $lp->getIid()));
        $this->assertSame('W6_DIR_B', get_directory($otherLp->getIid()));
    }

    public function testTheCourseOfALearningPathIsFoundThroughItsResourceLink(): void
    {
        $course = $this->createCourse('cstudio-dir-c');
        $lp = $this->lpIn($course);

        $this->assertSame($course->getId(), getCourseIdFromLp($lp->getIid()));
        $this->assertSame((int) $course->getResourceNode()->getId(), getCourseResourceNodeIdFromLp($lp->getIid()));
        $this->assertNull(getCourseIdFromLp(987654));
        $this->assertSame(0, getCourseResourceNodeIdFromLp(987654));
    }

    public function testAnUnknownLearningPathHasNoDirectory(): void
    {
        $this->assertSame('', get_directory(987654));
        $this->assertSame('', getDirectoryRender(0));
    }
}
