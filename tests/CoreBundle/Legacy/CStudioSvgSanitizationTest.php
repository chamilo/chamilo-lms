<?php

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\ResourceLink;
use Chamilo\CoreBundle\Repository\Node\CourseRepository;
use Chamilo\CourseBundle\Entity\CLp;
use Chamilo\CourseBundle\Repository\CLpRepository;
use Chamilo\Tests\ChamiloTestTrait;
use enshrined\svgSanitize\Sanitizer;
use VirtualDatabase;

/**
 * Two things this test pins down for the "CStudio SVG stored XSS" finding:
 *
 * 1. isFileDirectUpload() (ajax/inc/functions.php) used a substring search (fileIndexOf()), so a
 *    file named e.g. "evil.svg.php" was accepted as a "direct upload" because it CONTAINS ".svg",
 *    even though its real extension is .php. It now matches the actual extension only.
 * 2. img-cache.php served a project's cached assets (including SVG) to ANY logged-in user, with
 *    no check that the caller has any relation to the specific project the image belongs to.
 *    oel_can_view_page_project_by_folder() (dal.save.php) is the read-level check it now calls -
 *    looser than oel_can_edit_page_project() (a student must also be able to view the images of
 *    a published page, not only its teachers), but still requiring SOME relation to the project.
 */
final class CStudioSvgSanitizationTest extends PluginCharacterizationTestCase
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
     * A CStudio project (top page, id_parent = 0) whose learning path belongs to $course, served
     * under $localFolder.
     */
    private function projectPage(string $suffix, Course $course, string $localFolder): int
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
            'local_folder' => $localFolder, 'date_create' => '', 'base_html' => '', 'base_css' => '',
            'gpscomps' => '', 'gpsstyle' => '', 'options' => '',
        ]);
    }

    public function testIsFileDirectUploadRejectsAnExtensionHiddenAsASubstring(): void
    {
        $this->assertFalse(
            isFileDirectUpload('evil.svg.php'),
            'the real extension is .php, which is not in the allowlist, even though the name contains ".svg"'
        );
        $this->assertFalse(isFileDirectUpload('virus.exe'));
        $this->assertTrue(isFileDirectUpload('photo.svg'));
        $this->assertTrue(isFileDirectUpload('document.pdf'));
    }

    public function testAStudentOfTheCourseMayViewTheProjectsCachedImages(): void
    {
        $course = $this->createCourse('cstudio_svg_course_a');
        $student = $this->createUser('cstudio_svg_student_a');
        $course->addUserAsStudent($student);
        self::getContainer()->get(CourseRepository::class)->update($course);

        $this->projectPage('svg-a', $course, 'folder_svg_a');

        $this->loginAs((int) $student->getId());

        $this->assertTrue(oel_can_view_page_project_by_folder('folder_svg_a'));
    }

    public function testATeacherOfAnUnrelatedCourseMayNotViewTheProjectsCachedImages(): void
    {
        $courseA = $this->createCourse('cstudio_svg_course_b');
        $courseB = $this->createCourse('cstudio_svg_course_c');
        $teacherB = $this->createUser('cstudio_svg_teacher_b');
        $courseB->addUserAsTeacher($teacherB);
        self::getContainer()->get(CourseRepository::class)->update($courseB);

        $this->projectPage('svg-b', $courseA, 'folder_svg_b');

        $this->loginAs((int) $teacherB->getId());

        $this->assertFalse(
            oel_can_view_page_project_by_folder('folder_svg_b'),
            'a teacher of an unrelated course must not be able to view this project\'s images, including the admin'
        );
    }

    public function testAPlatformAdminMayViewAnyProjectsCachedImages(): void
    {
        $course = $this->createCourse('cstudio_svg_course_d');
        $this->projectPage('svg-d', $course, 'folder_svg_d');

        $this->loginAs((int) $this->getAdmin()->getId());

        $this->assertTrue(oel_can_view_page_project_by_folder('folder_svg_d'));
    }

    public function testAnUnknownFolderIsRejected(): void
    {
        $student = $this->createUser('cstudio_svg_student_e');
        $this->loginAs((int) $student->getId());

        $this->assertFalse(oel_can_view_page_project_by_folder('folder_does_not_exist'));
    }

    /**
     * A real SVG with an embedded <script> tag must come out of the sanitizer without it: the
     * same library import-copy.php, big-upload.php and img-cache.php all now use.
     */
    public function testTheSvgSanitizerStripsAnEmbeddedScriptTag(): void
    {
        $malicious = '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>';

        $sanitized = (new Sanitizer())->sanitize($malicious);

        $this->assertNotFalse($sanitized);
        $this->assertStringNotContainsString('<script', $sanitized);
    }

    /**
     * import-file.php only trusts a namesrc that big-upload.php itself recorded against the
     * CURRENT user, and strips any path component from it first (basename()) - the same
     * ownership binding import.php already applies to the zip-import flow.
     */
    public function testImportFileChecksUploadOwnershipBeforeReadingIt(): void
    {
        $source = (string) file_get_contents(
            api_get_path(SYS_PLUGIN_PATH).'CStudio/editor/import-project/import-file.php'
        );

        $this->assertStringContainsString("basename((string) \$_GET['namesrc'])", $source);
        $this->assertStringContainsString(
            "cstudio_uploaded_zip_owner'][\$namFile] ?? null) === \$VDB->w_api_get_user_id()",
            $source
        );
        $this->assertStringContainsString('SvgSanitizer', $source);
    }

    /**
     * img-cache.php re-sanitizes an SVG response and sends a strict CSP, in addition to the
     * authorization check above, instead of trusting that nothing upstream ever lets an
     * unsanitized SVG reach storage.
     */
    public function testImgCacheSanitizesAndSandboxesSvgResponses(): void
    {
        $source = (string) file_get_contents(api_get_path(SYS_PLUGIN_PATH).'CStudio/img-cache.php');

        $this->assertStringContainsString('oel_can_view_page_project_by_folder', $source);
        $this->assertStringContainsString('SvgSanitizer', $source);
        $this->assertStringContainsString('Content-Security-Policy: sandbox', $source);
    }
}
