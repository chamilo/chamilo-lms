<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Helpers;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\ResourceLink;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\SessionRelCourse;
use Chamilo\CoreBundle\Helpers\SpecialDocumentExportHelper;
use Chamilo\CoreBundle\Repository\Node\CourseRepository;
use Chamilo\CourseBundle\Entity\CDocument;
use Chamilo\CourseBundle\Repository\CDocumentRepository;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;
use DateTime;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use ZipArchive;

/**
 * The "special exports" admin tool zips the document files of courses. These tests encode why the
 * rules matter: the zip must hold what a person sees (folder titles and the ORIGINAL file name, never
 * the stored hashed name), only base content in the course folder and only session content in the
 * session folder, never deleted or group documents, and an entry name can never escape the archive.
 */
final class SpecialDocumentExportHelperTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    /**
     * @var list<string>
     */
    private array $temporaryFiles = [];

    protected function tearDown(): void
    {
        foreach ($this->temporaryFiles as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
        parent::tearDown();
    }

    public function testPathIsFolderTitlesThenOriginalFileName(): void
    {
        $course = $this->createCourse('Export paths');
        $reports = $this->folder($course, 'Reports', $course);
        $q1 = $this->folder($course, 'Q1', $reports);
        $this->file($course, 'Display title', 'real-name.txt', 'nested', $q1);
        $this->file($course, 'Root title', 'root.txt', 'root');

        $paths = $this->paths($course);

        $this->assertSame(['Reports/Q1/real-name.txt', 'root.txt'], $paths);
    }

    public function testBaseContentAndSessionContentAreSeparated(): void
    {
        $course = $this->createCourse('Export sessions');
        $session = $this->createSession('Autumn');
        $this->file($course, 'base', 'base.txt', 'b');
        $this->file($course, 'in session', 'session.txt', 's', null, $session);

        $this->assertSame(['base.txt'], $this->paths($course));
        $this->assertSame(['session.txt'], $this->paths($course, $session));
    }

    public function testDeletedGroupAndLearningPathContentIsLeftOut(): void
    {
        $course = $this->createCourse('Export filters');
        $this->file($course, 'published', 'published.txt', 'p', null, null, ResourceLink::VISIBILITY_PUBLISHED);
        $this->file($course, 'draft', 'draft.txt', 'd', null, null, ResourceLink::VISIBILITY_DRAFT);
        $deleted = $this->file($course, 'deleted', 'deleted.txt', 'x');
        foreach ($deleted->getResourceNode()->getResourceLinks() as $link) {
            $link->setDeletedAt(new DateTime());
        }
        $this->getEntityManager()->flush();
        $group = $this->createGroup('Team', $course);
        $this->file($course, 'group doc', 'group.txt', 'g', null, null, ResourceLink::VISIBILITY_PUBLISHED, $group);
        $lp = $this->folder($course, 'learning_path', $course);
        $this->file($course, 'lp doc', 'lp.html', 'l', $lp);

        $this->assertSame(['draft.txt', 'published.txt'], $this->paths($course));
    }

    public function testCoursesWithSessionsAreScopedByTheSessionList(): void
    {
        $repo = $this->courseRepository();
        $courseA = $this->createCourse('Scope A');
        $courseB = $this->createCourse('Scope B');
        $courseC = $this->createCourse('Scope C');
        $session1 = $this->createSession('S1');
        $session2 = $this->createSession('S2');
        $em = $this->getEntityManager();
        foreach ([[$session1, $courseA], [$session2, $courseB]] as [$session, $course]) {
            $em->persist((new SessionRelCourse())->setSession($session)->setCourse($course));
        }
        $em->flush();

        $all = $repo->getCoursesWithSessionsForExport();
        $this->assertSame([(int) $session1->getId() => 'S1'], $all[(int) $courseA->getId()]['sessions']);
        $this->assertSame([], $all[(int) $courseC->getId()]['sessions']);

        $scoped = $repo->getCoursesWithSessionsForExport([(int) $session1->getId()]);
        $this->assertSame([(int) $courseA->getId()], array_keys($scoped));
        $this->assertSame([], $repo->getCoursesWithSessionsForExport([]));
    }

    public function testZipHoldsBaseAndSessionFilesWithTheirContentAndUniqueNames(): void
    {
        $course = $this->createCourse('Export zip');
        $session = $this->createSession('Spring ../x');
        $this->file($course, 'one', 'same.txt', 'first');
        $this->file($course, 'two', 'same.txt', 'second');
        $dots = $this->folder($course, '..', $course);
        $this->file($course, 'evil', 'evil.txt', 'evil', $dots);
        $this->file($course, 'sess', 'only.txt', 'in-session', null, $session);
        $em = $this->getEntityManager();
        $em->persist((new SessionRelCourse())->setSession($session)->setCourse($course));
        $em->flush();

        $helper = self::getContainer()->get(SpecialDocumentExportHelper::class);
        $courses = $this->courseRepository()->getCoursesWithSessionsForExport([(int) $session->getId()]);
        $entries = $helper->collectEntries($courses, [(int) $course->getId() => [(int) $session->getId()]]);

        $target = $this->tmp();
        $stream = fopen($target, 'w');
        $this->assertSame(4, $helper->writeZip($stream, $entries));
        fclose($stream);

        $zip = new ZipArchive();
        $this->assertTrue($zip->open($target));
        $dir = (string) ($course->getDirectory() ?: $course->getCode());
        $names = [];
        for ($i = 0; $i < $zip->numFiles; ++$i) {
            $names[] = $zip->getNameIndex($i);
        }
        sort($names);

        $this->assertSame('first', $zip->getFromName($dir.'/same.txt'));
        $this->assertSame('second', $zip->getFromName($dir.'/same (2).txt'));
        $this->assertSame('in-session', $zip->getFromName($dir.'/Spring .._x/only.txt'));
        foreach ($names as $name) {
            $this->assertStringNotContainsString('../', $name);
            $this->assertStringStartsNotWith('/', $name);
        }
        $this->assertContains($dir.'/_/evil.txt', $names);
    }

    public function testSessionFilesAreExportedOnlyForTheSelectedSessions(): void
    {
        $course = $this->createCourse('Export selection');
        $session = $this->createSession('Winter');
        $this->file($course, 'base', 'base.txt', 'b');
        $this->file($course, 'sess', 'only.txt', 's', null, $session);
        $em = $this->getEntityManager();
        $em->persist((new SessionRelCourse())->setSession($session)->setCourse($course));
        $em->flush();

        $helper = self::getContainer()->get(SpecialDocumentExportHelper::class);
        $courses = $this->courseRepository()->getCoursesWithSessionsForExport([(int) $session->getId()]);

        $withoutSession = $helper->collectEntries($courses, [(int) $course->getId() => []]);
        $this->assertCount(1, $withoutSession);
        $this->assertStringEndsWith('/base.txt', $withoutSession[0]['zipPath']);
        $this->assertSame([], $helper->collectEntries($courses, []));
        $this->assertCount(2, $helper->collectEntries($courses, null));
    }

    public function testDraftAndPendingFilesGetTheMarkerBeforeTheExtensionAndPublishedOnesDoNot(): void
    {
        $course = $this->createCourse('Export drafts');
        $this->file($course, 'a', 'a.pdf', '1', null, null, ResourceLink::VISIBILITY_PUBLISHED);
        $this->file($course, 'a draft', 'a.pdf', '2', null, null, ResourceLink::VISIBILITY_DRAFT);
        $this->file($course, 'pending', 'wait.txt', '3', null, null, ResourceLink::VISIBILITY_PENDING);
        $this->file($course, 'bare', 'README', '4', null, null, ResourceLink::VISIBILITY_DRAFT);
        $this->file($course, 'hidden', '.htaccess', '5', null, null, ResourceLink::VISIBILITY_DRAFT);
        $this->file($course, 'multi', 'a.tar.gz', '6', null, null, ResourceLink::VISIBILITY_DRAFT);

        $names = $this->zipNames($course);

        $this->assertSame(
            ['.htaccess (#)', 'README (#)', 'a (#).pdf', 'a.pdf', 'a.tar (#).gz', 'wait (#).txt'],
            $names,
            'Drafts and pending files carry " (#)" before the extension; the published a.pdf stays unmarked and distinct.'
        );
    }

    public function testMarkerIsOnTheLeafOnlyNotOnFilesInADraftFolder(): void
    {
        $course = $this->createCourse('Export draft folder');
        $draftFolder = (new CDocument())
            ->setTitle('Hidden folder')
            ->setFiletype('folder')
            ->setParent($course)
            ->setCreator($this->getAdmin())
            ->addCourseLink($course, null, null, ResourceLink::VISIBILITY_DRAFT)
        ;
        self::getContainer()->get(CDocumentRepository::class)->create($draftFolder);
        $this->file($course, 'in draft folder', 'in.txt', 'x', $draftFolder, null, ResourceLink::VISIBILITY_PUBLISHED);
        $this->file($course, 'draft in draft folder', 'both.txt', 'y', $draftFolder, null, ResourceLink::VISIBILITY_DRAFT);

        $this->assertSame(['Hidden folder/both (#).txt', 'Hidden folder/in.txt'], $this->zipNames($course));
    }

    public function testMarkerFollowsTheLinkOfTheExportedContext(): void
    {
        $course = $this->createCourse('Export draft contexts');
        $session = $this->createSession('Ctx');
        $document = $this->file($course, 'shared', 'shared.txt', 's', null, null, ResourceLink::VISIBILITY_PUBLISHED);
        $document->addCourseLink($course, $session, null, ResourceLink::VISIBILITY_DRAFT);
        $this->getEntityManager()->flush();

        $this->assertSame(['shared.txt'], $this->zipNames($course));
        $this->assertSame(['shared (#).txt'], $this->zipNames($course, $session));
    }

    public function testMarkerComesBeforeTheDuplicateSuffixAndSurvivesSanitising(): void
    {
        $course = $this->createCourse('Export draft dupes');
        $this->file($course, 'one', 'same.txt', '1', null, null, ResourceLink::VISIBILITY_DRAFT);
        $this->file($course, 'two', 'same.txt', '2', null, null, ResourceLink::VISIBILITY_DRAFT);
        $this->file($course, 'three', 'same.txt', '3', null, null, ResourceLink::VISIBILITY_PUBLISHED);
        $dots = $this->folder($course, '..', $course);
        $this->file($course, 'evil', 'evil.txt', '4', $dots, null, ResourceLink::VISIBILITY_DRAFT);

        $this->assertSame(
            ['_/evil (#).txt', 'same (#) (2).txt', 'same (#).txt', 'same.txt'],
            $this->zipNames($course)
        );
    }

    public function testMarkDraftIsAPureLeafTransformation(): void
    {
        $this->assertSame('d.e/f (#).txt', SpecialDocumentExportHelper::markDraft('d.e/f.txt'));
        $this->assertSame('d.e/f (#)', SpecialDocumentExportHelper::markDraft('d.e/f'));
        $this->assertSame('f (#)', SpecialDocumentExportHelper::markDraft('f'));
        $this->assertSame('_ (#)', SpecialDocumentExportHelper::markDraft(SpecialDocumentExportHelper::sanitizeSegment('..')));
    }

    public function testEntryNameSanitisation(): void
    {
        $this->assertSame('_', SpecialDocumentExportHelper::sanitizeSegment('..'));
        $this->assertSame('_', SpecialDocumentExportHelper::sanitizeSegment(''));
        $this->assertSame('a_b', SpecialDocumentExportHelper::sanitizeSegment("a/\x01b"));
        $this->assertSame('a/_/b', SpecialDocumentExportHelper::sanitizePath('/a/../b'));

        $used = [];
        $this->assertSame('d/f.txt', SpecialDocumentExportHelper::uniquePath('d/f.txt', $used));
        $this->assertSame('d/f (2).txt', SpecialDocumentExportHelper::uniquePath('d/f.txt', $used));
        $this->assertSame('d/f (3).txt', SpecialDocumentExportHelper::uniquePath('d/f.txt', $used));
        $this->assertSame('noext', SpecialDocumentExportHelper::uniquePath('noext', $used));
        $this->assertSame('noext (2)', SpecialDocumentExportHelper::uniquePath('noext', $used));
    }

    /**
     * Zip entry names of the course (or session) with the course folder removed, sorted.
     *
     * @return list<string>
     */
    private function zipNames(Course $course, ?Session $session = null): array
    {
        $helper = self::getContainer()->get(SpecialDocumentExportHelper::class);
        $sessions = [];
        if ($session instanceof Session) {
            $sessions[(int) $session->getId()] = (string) $session->getTitle();
        }
        $courses = [(int) $course->getId() => [
            'id' => (int) $course->getId(),
            'title' => (string) $course->getTitle(),
            'code' => (string) $course->getCode(),
            'directory' => '',
            'sessions' => $sessions,
        ]];
        $selection = [(int) $course->getId() => array_keys($sessions)];

        $names = [];
        foreach ($helper->collectEntries($courses, $selection) as $entry) {
            $parts = explode('/', $entry['zipPath']);
            array_shift($parts);
            if ($session instanceof Session) {
                // Session entries live below the session folder; base entries are skipped here.
                if (\count($parts) < 2) {
                    continue;
                }
                array_shift($parts);
            } elseif ([] !== $sessions) {
                continue;
            }
            $names[] = implode('/', $parts);
        }
        sort($names);

        return $names;
    }

    /**
     * @return list<string>
     */
    private function paths(Course $course, ?Session $session = null): array
    {
        $repo = self::getContainer()->get(CDocumentRepository::class);
        $paths = array_column($repo->findCourseFilesForExport($course, $session), 'path');
        sort($paths);

        return $paths;
    }

    private function courseRepository(): CourseRepository
    {
        return self::getContainer()->get(CourseRepository::class);
    }

    private function folder(Course $course, string $title, object $parent): CDocument
    {
        $folder = (new CDocument())
            ->setTitle($title)
            ->setFiletype('folder')
            ->setParent($parent)
            ->setCreator($this->getAdmin())
            ->addCourseLink($course, null, null, ResourceLink::VISIBILITY_PUBLISHED)
        ;
        self::getContainer()->get(CDocumentRepository::class)->create($folder);

        return $folder;
    }

    private function file(
        Course $course,
        string $title,
        string $originalName,
        string $content,
        ?object $parent = null,
        ?Session $session = null,
        int $visibility = ResourceLink::VISIBILITY_PUBLISHED,
        ?object $group = null,
    ): CDocument {
        $path = $this->tmp();
        file_put_contents($path, $content);
        $document = (new CDocument())
            ->setTitle($title)
            ->setFiletype('file')
            ->setParent($parent ?? $course)
            ->setCreator($this->getAdmin())
            ->setUploadFile(new UploadedFile($path, $originalName, 'text/plain', null, true))
            ->addCourseLink($course, $session, $group, $visibility)
        ;
        self::getContainer()->get(CDocumentRepository::class)->create($document);

        return $document;
    }

    private function tmp(): string
    {
        $path = tempnam(sys_get_temp_dir(), 'special-export-');
        $this->assertNotFalse($path);
        $this->temporaryFiles[] = $path;

        return $path;
    }
}
