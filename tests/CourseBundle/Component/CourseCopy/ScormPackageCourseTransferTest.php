<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CourseBundle\Component\CourseCopy;

use Chamilo\CoreBundle\Entity\Asset;
use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CoreBundle\Repository\AssetRepository;
use Chamilo\CoreBundle\Service\LearningPath\ScormPackageImporter;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\CourseBundle\Component\CourseCopy\Course as LegacyCourse;
use Chamilo\CourseBundle\Component\CourseCopy\CourseRestorer;
use Chamilo\CourseBundle\Component\CourseCopy\Moodle\Activities\LearnpathMetaExport;
use Chamilo\CourseBundle\Entity\CLp;
use Chamilo\Tests\ChamiloTestTrait;
use Database;
use ReflectionProperty;
use stdClass;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use ZipArchive;

/**
 * A SCORM learning path only runs from its package, which Chamilo 2 keeps as an asset of the learning
 * path. A course export must carry that package, and a course import or copy must attach it again:
 * a learning path restored without it fails with "The SCORM package asset is missing" as soon as a
 * learner opens it, so the import leaves such a learning path out and reports it instead.
 */
final class ScormPackageCourseTransferTest extends KernelTestCase
{
    use ChamiloTestTrait;

    /**
     * No learning path of the test database has this id, so no lookup falls back to a local one.
     */
    private const int SOURCE_LP_ID = 987654;

    private string $workDir;

    protected function setUp(): void
    {
        self::bootKernel();
        Container::setContainer(self::getContainer());
        Database::setManager($this->getEntityManager());
        $request = Request::create('/');
        $request->setSession(new Session(new MockArraySessionStorage()));
        self::getContainer()->get('request_stack')->push($request);
        $admin = $this->getAdmin();
        self::getContainer()->get(TokenStorageInterface::class)->setToken(
            new UsernamePasswordToken($admin, 'main', $admin->getRoles())
        );

        $this->workDir = sys_get_temp_dir().'/scorm_transfer_'.uniqid('', true);
        mkdir($this->workDir, 0777, true);
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->workDir);
        parent::tearDown();
    }

    /**
     * Learning paths migrated from 1.11, or uploaded before the document copy existed, have no zip
     * among the course documents: the export takes the package from the learning path itself.
     */
    public function testTheMoodleExportCarriesThePackageOfTheLearningPath(): void
    {
        $course = $this->createCourse('SCORM export source');
        $package = $this->buildPackage();
        $lp = $this->importScormLearningPath($course, $package);

        $backup = new LegacyCourse();
        $backup->code = $course->getCode();
        $backup->resources = [RESOURCE_LEARNPATH => [(int) $lp->getIid() => $this->learningPathPayload($lp)]];
        $exportDir = $this->workDir.'/export';
        mkdir($exportDir);

        (new LearnpathMetaExport($backup))->exportAll($exportDir);

        $index = json_decode((string) file_get_contents($exportDir.'/chamilo/learnpath/scorm_index.json'), true);
        $zip = $index['scorm'][0]['zip'] ?? '';
        $this->assertSame('chamilo/learnpath/scorm/lp_'.$lp->getIid().'.zip', $zip);
        $this->assertSame(sha1_file($package), sha1_file($exportDir.'/'.$zip));
    }

    public function testAnImportedScormLearningPathPlaysFromThePackageInTheBackup(): void
    {
        $this->allowScormPackagesInCourseImports(true);
        $course = $this->createCourse('SCORM import destination');
        $restorer = $this->restorerWithPackageInBackup($course);

        $restorer->restore_learnpaths(0, false, $course->getCode());
        $restorer->restore_scorm_documents();

        $lp = $this->findLearningPath($course, 'Imported SCORM');
        $this->assertNotNull($lp);
        $asset = $lp->getAsset();
        $this->assertInstanceOf(Asset::class, $asset);
        $this->assertSame(Asset::SCORM, $asset->getCategory());
        $this->assertTrue($this->packageFileExists($asset, $lp, 'index.html'));
        $this->assertSame([], $restorer->getFailedTools());
    }

    /**
     * Backups made before the export carried the package (e.g. the first exports of a migrated
     * platform) restore the rest of the course and say that the learning paths are missing.
     */
    public function testAScormLearningPathWithoutItsPackageIsLeftOutAndReported(): void
    {
        $this->allowScormPackagesInCourseImports(true);
        $course = $this->createCourse('SCORM import without package');
        $backup = $this->backupWithScormLearningPath($course, '');
        $backup->backup_path = $this->workDir;
        $restorer = $this->restorerFor($backup, $course);

        $restorer->restore_learnpaths(0, false, $course->getCode());
        $restorer->restore_scorm_documents();

        $this->assertNull($this->findLearningPath($course, 'Imported SCORM'));
        $this->assertContains('learnpaths', $restorer->getFailedTools());
    }

    /**
     * The administrator setting that allows SCORM packages in course imports keeps deciding: when it
     * is off, the package is not attached, so the learning path is not created either. The import
     * reports the setting rather than a failure, so that the administrator knows what to change.
     */
    public function testScormLearningPathsAreLeftOutWhenTheAdministratorDisallowsTheirPackages(): void
    {
        $this->allowScormPackagesInCourseImports(false);
        $course = $this->createCourse('SCORM import disallowed');
        $restorer = $this->restorerWithPackageInBackup($course);

        $restorer->restore_learnpaths(0, false, $course->getCode());
        $restorer->restore_scorm_documents();

        $this->assertNull($this->findLearningPath($course, 'Imported SCORM'));
        $this->assertTrue($restorer->isScormImportDisabled());
        $this->assertNotContains('learnpaths', $restorer->getFailedTools());
    }

    /**
     * Attaching a package can still fail once the learning path is created (a damaged zip, a storage
     * folder the web server cannot write). That package must not stop the following ones, and its
     * learning path is removed and reported instead of being left to fail when a learner opens it.
     */
    public function testAPackageThatCannotBeAttachedDoesNotStopTheNextOnes(): void
    {
        $this->allowScormPackagesInCourseImports(true);
        $course = $this->createCourse('SCORM import with a damaged package');
        $brokenZip = 'chamilo/learnpath/scorm/lp_'.self::SOURCE_LP_ID.'.zip';
        $goodZip = 'chamilo/learnpath/scorm/lp_'.(self::SOURCE_LP_ID + 1).'.zip';
        mkdir(\dirname($this->workDir.'/'.$brokenZip), 0777, true);
        file_put_contents($this->workDir.'/'.$brokenZip, 'not a zip archive');
        copy($this->buildPackage(), $this->workDir.'/'.$goodZip);

        $backup = $this->backupWithScormLearningPath($course, $brokenZip);
        $backup->resources[RESOURCE_LEARNPATH][self::SOURCE_LP_ID]->title = 'Damaged SCORM';
        $next = $this->backupWithScormLearningPath($course, $goodZip, self::SOURCE_LP_ID + 1);
        $backup->resources[RESOURCE_LEARNPATH][self::SOURCE_LP_ID + 1] = $next->resources[RESOURCE_LEARNPATH][self::SOURCE_LP_ID + 1];
        $backup->resources['scorm'][2] = $next->resources['scorm'][1];
        $backup->backup_path = $this->workDir;
        $restorer = $this->restorerFor($backup, $course);

        $restorer->restore_learnpaths(0, false, $course->getCode());
        $restorer->restore_scorm_documents();

        $this->assertNull($this->findLearningPath($course, 'Damaged SCORM'));
        $lp = $this->findLearningPath($course, 'Imported SCORM');
        $this->assertNotNull($lp);
        $this->assertInstanceOf(Asset::class, $lp->getAsset());
        $this->assertTrue($this->packageFileExists($lp->getAsset(), $lp, 'index.html'));
        $this->assertContains('learnpaths', $restorer->getFailedTools());
    }

    /**
     * The learning path ids of an imported backup were given by another platform. A backup without
     * the package must not take the one of the learning path that has the same id here: it belongs to
     * another course, which the importing teacher may not be allowed to see.
     */
    public function testAnImportedBackupDoesNotTakeThePackageOfALearningPathOfThisPlatform(): void
    {
        $this->allowScormPackagesInCourseImports(true);
        $otherCourse = $this->createCourse('SCORM of another course');
        $otherLp = $this->importScormLearningPath($otherCourse, $this->buildPackage());
        $course = $this->createCourse('SCORM import with a known id');
        $backup = $this->backupWithScormLearningPath($course, '', (int) $otherLp->getIid());
        $backup->backup_path = $this->workDir;
        $restorer = $this->restorerFor($backup, $course);

        $restorer->restore_learnpaths(0, false, $course->getCode());

        $this->assertNull($this->findLearningPath($course, 'Imported SCORM'));
        $this->assertContains('learnpaths', $restorer->getFailedTools());
        $this->assertFalse($restorer->isScormImportDisabled());
    }

    /**
     * A course copy has no backup folder: the copy takes the package of the source learning path.
     */
    public function testACourseCopyGivesTheScormLearningPathItsPackage(): void
    {
        $this->allowScormPackagesInCourseImports(true);
        $source = $this->createCourse('SCORM copy source');
        $sourceLp = $this->importScormLearningPath($source, $this->buildPackage());
        $destination = $this->createCourse('SCORM copy destination');

        $backup = new LegacyCourse();
        $backup->code = $destination->getCode();
        $payload = $this->learningPathPayload($sourceLp);
        $payload->title = 'Copied SCORM';
        $backup->resources = [RESOURCE_LEARNPATH => [(int) $sourceLp->getIid() => $payload]];
        $restorer = $this->restorerFor($backup, $destination);

        $restorer->restore_learnpaths(0, false, $destination->getCode());
        $restorer->restore_scorm_documents();

        $copy = $this->findLearningPath($destination, 'Copied SCORM');
        $this->assertNotNull($copy);
        $this->assertInstanceOf(Asset::class, $copy->getAsset());
        $this->assertNotSame($sourceLp->getAsset()?->getId(), $copy->getAsset()->getId());
        $this->assertTrue($this->packageFileExists($copy->getAsset(), $copy, 'index.html'));
    }

    private function restorerWithPackageInBackup(Course $course): CourseRestorer
    {
        $relativeZip = 'chamilo/learnpath/scorm/lp_'.self::SOURCE_LP_ID.'.zip';
        mkdir(\dirname($this->workDir.'/'.$relativeZip), 0777, true);
        copy($this->buildPackage(), $this->workDir.'/'.$relativeZip);

        $backup = $this->backupWithScormLearningPath($course, $relativeZip);
        $backup->backup_path = $this->workDir;

        return $this->restorerFor($backup, $course);
    }

    /**
     * The shape MoodleImport gives a SCORM learning path read from the Chamilo sidecars.
     */
    private function backupWithScormLearningPath(Course $course, string $zip, int $sourceLpId = self::SOURCE_LP_ID): LegacyCourse
    {
        $learningPath = new stdClass();
        $learningPath->title = 'Imported SCORM';
        $learningPath->lp_type = CLp::SCORM_TYPE;
        $learningPath->path = 'scorm-package';
        $learningPath->items = [];
        $learningPath->linked_resources = [];

        $scorm = new stdClass();
        $scorm->source_lp_id = $sourceLpId;
        $scorm->lp_id_dest = 0;
        $scorm->name = 'Imported SCORM';
        $scorm->path = 'scorm-package';
        $scorm->zip = $zip;

        $backup = new LegacyCourse();
        $backup->code = $course->getCode();
        $backup->resources = [
            RESOURCE_LEARNPATH => [$sourceLpId => $learningPath],
            'scorm' => [1 => $scorm],
        ];

        return $backup;
    }

    private function restorerFor(LegacyCourse $backup, Course $course): CourseRestorer
    {
        $restorer = new CourseRestorer($backup);
        $restorer->destination_course_info = api_get_course_info_by_id((int) $course->getId());
        (new ReflectionProperty(CourseRestorer::class, 'destination_course_id'))->setValue($restorer, $course->getId());

        return $restorer;
    }

    private function learningPathPayload(CLp $lp): stdClass
    {
        $payload = new stdClass();
        $payload->id = (int) $lp->getIid();
        $payload->title = $lp->getTitle();
        $payload->lp_type = CLp::SCORM_TYPE;
        $payload->path = $lp->getPath();
        $payload->items = [];
        $payload->linked_resources = [];

        return $payload;
    }

    private function importScormLearningPath(Course $course, string $package): CLp
    {
        $created = self::getContainer()->get(ScormPackageImporter::class)->import(
            new UploadedFile($package, 'package.zip', 'application/zip', null, true),
            $course,
            null,
            null,
            false,
            'local',
            '',
            false,
            false,
        );

        $lp = $this->getEntityManager()->getRepository(CLp::class)->find($created[0]['id']);
        $this->assertInstanceOf(CLp::class, $lp);
        $this->assertInstanceOf(Asset::class, $lp->getAsset());

        return $lp;
    }

    private function buildPackage(): string
    {
        $path = $this->workDir.'/package_'.uniqid().'.zip';
        $zip = new ZipArchive();
        $zip->open($path, ZipArchive::CREATE);
        $zip->addFromString('imsmanifest.xml', <<<'XML'
            <?xml version="1.0" encoding="UTF-8"?>
            <manifest identifier="transfer" version="1.0" xmlns="http://www.imsproject.org/xsd/imscp_rootv1p1p2" xmlns:adlcp="http://www.adlnet.org/xsd/adlcp_rootv1p2">
              <metadata><schema>ADL SCORM</schema><schemaversion>1.2</schemaversion></metadata>
              <organizations default="org">
                <organization identifier="org">
                  <title>Transfer test</title>
                  <item identifier="item1" identifierref="res1"><title>Lesson</title></item>
                </organization>
              </organizations>
              <resources>
                <resource identifier="res1" type="webcontent" adlcp:scormtype="sco" href="index.html">
                  <file href="index.html"/>
                </resource>
              </resources>
            </manifest>
            XML);
        $zip->addFromString('index.html', '<html><body>Lesson</body></html>');
        $zip->close();

        return $path;
    }

    private function allowScormPackagesInCourseImports(bool $allowed): void
    {
        self::getContainer()->get(SettingsManager::class)->updateSetting(
            'lp.allow_import_scorm_package_in_course_builder',
            $allowed ? 'true' : 'false'
        );
    }

    private function findLearningPath(Course $course, string $title): ?CLp
    {
        $this->getEntityManager()->clear();

        return Container::getLpRepository()
            ->getResourcesByCourseIgnoreVisibility($course)
            ->andWhere('resource.title = :title')
            ->setParameter('title', $title)
            ->getQuery()
            ->getOneOrNullResult()
        ;
    }

    private function packageFileExists(Asset $asset, CLp $lp, string $file): bool
    {
        $assetRepository = self::getContainer()->get(AssetRepository::class);
        $folder = rtrim((string) $assetRepository->getFolder($asset), '/');
        $path = trim(preg_replace('#/\.?$#', '', (string) $lp->getPath()) ?? '', '/');

        return $assetRepository->getFileSystem()->fileExists($folder.('' !== $path ? '/'.$path : '').'/'.$file);
    }
}
