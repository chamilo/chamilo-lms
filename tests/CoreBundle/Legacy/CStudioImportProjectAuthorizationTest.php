<?php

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
 * oel_can_edit_page_project($idPage) (dal.save.php) resolves the project of a CStudio page up to
 * its learning path, then checks whether the CURRENT user teaches (or coaches) the course that
 * learning path belongs to. import.php's create2 action, import-copy.php's three copy actions and
 * import-file.php's upload-into-project action all took their target project id straight from the
 * request without ever calling it, so a teacher of course B could inject pages into (or overwrite
 * files inside) a project that belongs to course A, just by supplying its page id. This test
 * exercises the function itself against a real project/course/teacher fixture, the same one all
 * three entry points now gate on.
 */
final class CStudioImportProjectAuthorizationTest extends PluginCharacterizationTestCase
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

    /**
     * A CStudio project (top page, id_parent = 0) whose learning path belongs to $course.
     */
    private function projectPage(string $suffix, Course $course): int
    {
        $lp = (new CLp())
            ->setTitle('CStudio LP '.$suffix)
            ->setParent($course)
            ->setCreator($this->getAdmin())
            ->setLpType(CLp::LP_TYPE)
            ->addCourseLink($course, null, null, ResourceLink::VISIBILITY_PUBLISHED)
        ;
        self::getContainer()->get(CLpRepository::class)->createLp($lp);

        return (int) $this->vdb->insertRow('plugin_oel_tools_teachdoc', [
            'title' => 'Project '.$suffix, 'id_parent' => 0, 'order_lst' => 0, 'type_node' => 2,
            'colors' => '', 'quizztheme' => '', 'lp_id' => $lp->getIid(), 'behavior' => 0, 'leveldoc' => 0,
            'local_folder' => 'folder_'.$suffix, 'date_create' => '', 'base_html' => '', 'base_css' => '',
            'gpscomps' => '', 'gpsstyle' => '', 'options' => '',
        ]);
    }

    public function testATeacherOfAnotherCourseMayNotEditTheProject(): void
    {
        $courseA = $this->createCourse('cstudio_import_course_a');
        $courseB = $this->createCourse('cstudio_import_course_b');
        $teacherA = $this->createUser('cstudio_import_teacher_a');
        $teacherB = $this->createUser('cstudio_import_teacher_b');
        $courseA->addUserAsTeacher($teacherA);
        $courseB->addUserAsTeacher($teacherB);
        self::getContainer()->get(CourseRepository::class)->update($courseA);
        self::getContainer()->get(CourseRepository::class)->update($courseB);

        $projectId = $this->projectPage('a', $courseA);

        $this->loginAs((int) $teacherB->getId());

        $this->assertFalse(
            oel_can_edit_page_project($projectId),
            'a teacher of course B must not be allowed to edit a project that belongs to course A'
        );
    }

    public function testTheTeacherOfTheCourseMayEditTheProject(): void
    {
        $courseA = $this->createCourse('cstudio_import_course_c');
        $teacherA = $this->createUser('cstudio_import_teacher_c');
        $courseA->addUserAsTeacher($teacherA);
        self::getContainer()->get(CourseRepository::class)->update($courseA);

        $projectId = $this->projectPage('c', $courseA);

        $this->loginAs((int) $teacherA->getId());

        $this->assertTrue(oel_can_edit_page_project($projectId));
    }

    public function testAPlatformAdminMayEditAnyProject(): void
    {
        $courseA = $this->createCourse('cstudio_import_course_d');
        $projectId = $this->projectPage('d', $courseA);

        $this->loginAs((int) $this->getAdmin()->getId());

        $this->assertTrue(oel_can_edit_page_project($projectId));
    }

    public function testASubPageResolvesToItsTopProject(): void
    {
        $courseA = $this->createCourse('cstudio_import_course_e');
        $courseB = $this->createCourse('cstudio_import_course_f');
        $teacherB2 = $this->createUser('cstudio_import_teacher_f');
        $courseB->addUserAsTeacher($teacherB2);
        self::getContainer()->get(CourseRepository::class)->update($courseB);

        $projectId = $this->projectPage('e', $courseA);
        $subPageId = (int) $this->vdb->insertRow('plugin_oel_tools_teachdoc', [
            'title' => 'Sub page', 'id_parent' => $projectId, 'order_lst' => 1, 'type_node' => 1,
            'colors' => '', 'quizztheme' => '', 'lp_id' => 0, 'behavior' => 0, 'leveldoc' => 0,
            'local_folder' => '', 'date_create' => '', 'base_html' => '', 'base_css' => '',
            'gpscomps' => '', 'gpsstyle' => '', 'options' => '',
        ]);

        $this->loginAs((int) $teacherB2->getId());

        $this->assertFalse(
            oel_can_edit_page_project($subPageId),
            'a sub page must resolve to its TOP project for the ownership check, not grant access by having lp_id = 0 itself'
        );
    }

    /**
     * import-copy.php no longer trusts a client-supplied path (tmpImgCache) as the source
     * directory to copy from: it derives it itself from a fold value checked against the
     * session entry import.php's 'present' action records for the uploading user.
     */
    public function testImportCopyNoLongerReadsAClientSuppliedSourcePath(): void
    {
        $source = (string) file_get_contents(
            api_get_path(SYS_PLUGIN_PATH).'CStudio/editor/import-project/import-copy.php'
        );

        $this->assertStringNotContainsString("_GET['tmpImgCache']", $source);
        $this->assertStringContainsString('cstudio_import_tmp_folders', $source);
    }

    /**
     * import.php's 'create' and 'create2' actions reject a fold value that was not recorded in
     * the current user's own session by the 'present' action that extracted it, so one teacher
     * cannot use another teacher's in-progress import as a source.
     */
    public function testImportChecksTheFoldSessionOwnershipBeforeReadingIt(): void
    {
        $source = (string) file_get_contents(
            api_get_path(SYS_PLUGIN_PATH).'CStudio/editor/import-project/import.php'
        );

        $occurrences = substr_count($source, "cstudio_import_tmp_folders'][\$tmpFolderW] ?? null) !== \$iduser");
        $this->assertSame(2, $occurrences, "expected the session ownership check in both 'create' and 'create2'");
        $this->assertStringNotContainsString("rawurldecode(\$_GET['tmpFolderWork'])", $source);
    }

    /**
     * The extraction folder name must have an unpredictable component: idPage + a timestamp
     * alone is guessable and can collide between two imports happening in the same second,
     * which would let the ownership binding above record the wrong user (or get overwritten).
     */
    public function testTheExtractionFolderNameHasARandomComponent(): void
    {
        $source = (string) file_get_contents(
            api_get_path(SYS_PLUGIN_PATH).'CStudio/editor/import-project/import.php'
        );

        $this->assertStringContainsString('bin2hex(random_bytes(', $source);
        $this->assertStringNotContainsString(
            "\$idPage.'-'.date('Y')",
            $source,
            'the old idPage+timestamp folder name must be gone, not just supplemented'
        );
    }

    /**
     * The uploaded zip is only trusted as an extraction source for the user big-upload.php
     * recorded as having uploaded it, in both of its upload-completion code paths.
     */
    public function testTheUploadedZipOwnerIsRecordedOnBothUploadPaths(): void
    {
        $source = (string) file_get_contents(
            api_get_path(SYS_PLUGIN_PATH).'CStudio/editor/import-project/inc/big-upload.php'
        );

        $occurrences = substr_count($source, "cstudio_uploaded_zip_owner'][");
        $this->assertSame(2, $occurrences, 'expected one record site in finishUpload() and one in postUnsupported()');

        $presentAction = (string) file_get_contents(
            api_get_path(SYS_PLUGIN_PATH).'CStudio/editor/import-project/import.php'
        );
        $this->assertStringContainsString(
            "cstudio_uploaded_zip_owner'][\$namFileZip] ?? null) === \$iduser",
            $presentAction,
            "'present' must check zip ownership before extracting"
        );
    }

    /**
     * The import's temp extraction folder is removed once the last of the three copy steps
     * completes, instead of lingering as a guessable (even if session-bound) resource forever.
     */
    public function testTheTempFolderIsDeletedAfterTheLastCopyStep(): void
    {
        $source = (string) file_get_contents(
            api_get_path(SYS_PLUGIN_PATH).'CStudio/editor/import-project/import-copy.php'
        );

        $this->assertStringContainsString('deleteDirectory(api_get_folder_importmp().$fold)', $source);
    }

    /**
     * The file big-upload.php stores an upload under must itself be unguessable: ownership is
     * recorded by stored name, so two different users uploading a file with the same original
     * name must not collide on the same storage path (which would let one overwrite the other's
     * ownership record).
     */
    public function testUploadedFilesAreStoredUnderARandomGeneratedName(): void
    {
        $source = (string) file_get_contents(
            api_get_path(SYS_PLUGIN_PATH).'CStudio/editor/import-project/inc/big-upload.php'
        );

        $occurrences = substr_count($source, 'bin2hex(random_bytes(16))');
        $this->assertSame(2, $occurrences, 'expected one generated name in finishUpload() and one in postUnsupported()');
    }

    /**
     * The zip is extracted from an unpredictable temporary path (tempnam()), not a name derived
     * from the uploaded file's own (user-controlled) filename, which a concurrent request could
     * have raced or collided with.
     */
    public function testTheZipIsExtractedFromAnUnpredictableTemporaryPath(): void
    {
        $source = (string) file_get_contents(
            api_get_path(SYS_PLUGIN_PATH).'CStudio/editor/import-project/import.php'
        );

        $this->assertStringContainsString('tempnam(Container::getCacheDir()', $source);
        $this->assertStringNotContainsString(
            "'/cstudio_import_'.basename(\$namFileZip)",
            $source
        );
    }
}
