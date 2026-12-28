<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\ResourceLink;
use Chamilo\CoreBundle\Repository\Node\CourseRepository;
use Chamilo\CourseBundle\Entity\CLp;
use Chamilo\CourseBundle\Repository\CLpRepository;
use Chamilo\Tests\ChamiloTestTrait;
use VirtualDatabase;

/**
 * The cached files of a CStudio project (exports, uploaded assets) are found by the folder name of the project.
 * Knowing that name must not be enough: the access follows the rights on the project which owns the folder.
 */
final class CStudioProjectCacheAccessTest extends PluginCharacterizationTestCase
{
    use ChamiloTestTrait;

    private VirtualDatabase $vdb;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        $pdo = PluginTestDatabase::pdo();
        $pdo->exec(
            "CREATE TABLE IF NOT EXISTS plugin_oel_tools_teachdoc(
                id INT NOT NULL AUTO_INCREMENT, id_user INT, title LONGTEXT NOT NULL, id_parent INT, order_lst INT,
                type_node INT, type_base INT, colors VARCHAR(25) NOT NULL, quizztheme VARCHAR(25) NOT NULL, id_url INT,
                lp_id INT, behavior TINYINT NOT NULL DEFAULT '0', leveldoc TINYINT NOT NULL DEFAULT '0',
                local_folder VARCHAR(255) NOT NULL, date_create VARCHAR(12) NOT NULL, base_html LONGTEXT NOT NULL,
                base_css LONGTEXT NOT NULL, gpscomps LONGTEXT NOT NULL, gpsstyle LONGTEXT NOT NULL,
                recent_save TINYINT NOT NULL DEFAULT '0', options LONGTEXT NOT NULL, PRIMARY KEY (id))"
        );
    }

    public static function tearDownAfterClass(): void
    {
        $pdo = PluginTestDatabase::pdo();
        $pdo->exec('DROP TABLE IF EXISTS plugin_oel_tools_teachdoc');
        parent::tearDownAfterClass();
    }

    protected function setUp(): void
    {
        parent::setUp();

        $dir = api_get_path(SYS_PLUGIN_PATH).'CStudio/';

        require_once $dir.'ajax/inc/functions.php';

        require_once $dir.'0_dal/dal.vdatabase.php';

        require_once $dir.'0_dal/dal.save.php';

        $this->vdb = new VirtualDatabase();
        $this->conn->executeStatement('DELETE FROM plugin_oel_tools_teachdoc');
    }

    public function testOnlyThoseWhoMayEditTheProjectReachItsFolder(): void
    {
        $courseA = $this->createCourse('cstudio_cache_course_a');
        $courseB = $this->createCourse('cstudio_cache_course_b');
        $teacherA = $this->teacherOf($courseA, 'cstudio_cache_teacher_a');
        $teacherB = $this->teacherOf($courseB, 'cstudio_cache_teacher_b');
        $student = $this->createUser('cstudio_cache_student');
        $courseA->addUserAsStudent($student);
        self::getContainer()->get(CourseRepository::class)->update($courseA);
        $this->project('teachcs-20260101-AbCdE', $courseA);

        $this->loginAs($teacherA);
        $this->assertTrue(oel_can_edit_project_folder('teachcs-20260101-AbCdE'));
        // The export cache uses the folder name in lower case.
        $this->assertTrue(oel_can_edit_project_folder('teachcs-20260101-abcde'));
        $this->assertFalse(oel_can_edit_project_folder('unknown'));
        $this->assertFalse(oel_can_edit_project_folder(''));

        $this->loginAs($teacherB);
        $this->assertFalse(oel_can_edit_project_folder('teachcs-20260101-abcde'));

        $this->loginAs((int) $student->getId());
        $this->assertFalse(oel_can_edit_project_folder('teachcs-20260101-abcde'));
    }

    public function testTheExportDownloadChecksTheProjectBeforeReadingTheFile(): void
    {
        $source = (string) file_get_contents(api_get_path(SYS_PLUGIN_PATH).'CStudio/sco-cache.php');

        $this->assertStringContainsString('!oel_can_edit_project_folder(', $source);
        $this->assertLessThan(
            strpos($source, 'readStream('),
            strpos($source, 'oel_can_edit_project_folder(')
        );
    }

    public function testAssetsAreCopiedFromOwnOrEditableProjectsOnly(): void
    {
        $courseA = $this->createCourse('cstudio_copy_course_a');
        $courseB = $this->createCourse('cstudio_copy_course_b');
        $teacherB = $this->teacherOf($courseB, 'cstudio_copy_teacher_b');
        $this->project('teachcs-a', $courseA);
        $pageB = $this->project('teachcs-b', $courseB);

        $this->loginAs($teacherB);

        $this->assertTrue(oel_can_use_img_cache_file($pageB, 'teachcs-b/photo.png'));
        $this->assertFalse(oel_can_use_img_cache_file($pageB, 'teachcs-a/photo.png'));
        $this->assertFalse(oel_can_use_img_cache_file($pageB, './teachcs-a/photo.png'));
        $this->assertFalse(oel_can_use_img_cache_file($pageB, 'teachcs-b/../teachcs-a/photo.png'));
        $this->assertFalse(oel_can_use_img_cache_file($pageB, 'teachcs-b\..\teachcs-a\photo.png'));
        $this->assertFalse(oel_can_use_img_cache_file($pageB, 'photo.png'));
        $this->assertFalse(oel_can_use_img_cache_file(0, '/photo.png'));
    }

    public function testEveryCopyFromTheImageCacheChecksItsSourceFolder(): void
    {
        $ajax = api_get_path(SYS_PLUGIN_PATH).'CStudio/ajax/';

        foreach (['ajax.upltorender.php', 'teachdoc-render.php', 'inc/teachdoc-render-prepare.php'] as $file) {
            $this->assertStringContainsString(
                'oel_can_use_img_cache_file(',
                (string) file_get_contents($ajax.$file),
                $file
            );
        }
    }

    private function teacherOf(Course $course, string $username): int
    {
        $teacher = $this->createUser($username);
        $course->addUserAsTeacher($teacher);
        self::getContainer()->get(CourseRepository::class)->update($course);

        return (int) $teacher->getId();
    }

    /**
     * A CStudio project (top page, id_parent = 0) whose learning path belongs to $course.
     */
    private function project(string $folder, Course $course): int
    {
        $lp = (new CLp())
            ->setTitle('CStudio LP '.$folder)
            ->setParent($course)
            ->setCreator($this->getAdmin())
            ->setLpType(CLp::LP_TYPE)
            ->addCourseLink($course, null, null, ResourceLink::VISIBILITY_PUBLISHED)
        ;
        self::getContainer()->get(CLpRepository::class)->createLp($lp);

        return (int) $this->vdb->insertRow('plugin_oel_tools_teachdoc', [
            'title' => 'Project '.$folder, 'id_parent' => 0, 'order_lst' => 0, 'type_node' => 2,
            'colors' => '', 'quizztheme' => '', 'lp_id' => $lp->getIid(), 'behavior' => 0, 'leveldoc' => 0,
            'local_folder' => $folder, 'date_create' => '', 'base_html' => '', 'base_css' => '',
            'gpscomps' => '', 'gpsstyle' => '', 'options' => '',
        ]);
    }
}
