<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CourseBundle\Component\CourseCopy;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CourseBundle\Component\CourseCopy\CourseSelectForm;
use Chamilo\CourseBundle\Entity\CDocument;
use Chamilo\CourseBundle\Repository\CDocumentRepository;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;
use Database;
use ReflectionMethod;

/**
 * A course backup (also one made by Chamilo 1.x) names its documents by path ("/folder/file.ext"). When the
 * selection of the restore form is posted by path, CourseSelectForm turns every path into the id of the document of
 * THIS course: the documents are resource nodes now, the path is the chain of node titles. The old query read the
 * columns c_document.c_id/path/id, which do not exist any more.
 */
class CourseSelectFormDocumentPathTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    protected function setUp(): void
    {
        parent::setUp();
        Container::setContainer(self::getContainer());
        Database::setManager($this->getEntityManager());
    }

    public function testAPathResolvesToTheDocumentOfThatCourseOnly(): void
    {
        $course = $this->createCourse('csf_path_a');
        $other = $this->createCourse('csf_path_b');
        $folder = $this->document($course, 'Folder', 'folder', $course);
        $file = $this->document($course, 'file.txt', 'file', $folder);
        $rootFile = $this->document($course, 'top.txt', 'file', $course);
        $foreignFolder = $this->document($other, 'Folder', 'folder', $other);
        $foreign = $this->document($other, 'file.txt', 'file', $foreignFolder);

        $this->assertSame((int) $file->getIid(), $this->resolve($course, '/Folder/file.txt'));
        $this->assertSame((int) $rootFile->getIid(), $this->resolve($course, '/top.txt'));
        $this->assertSame((int) $foreign->getIid(), $this->resolve($other, '/Folder/file.txt'), 'the same path in another course is another document');
        $this->assertNotSame($file->getIid(), $foreign->getIid());
    }

    public function testNoMatchGivesNull(): void
    {
        $course = $this->createCourse('csf_path_c');
        $other = $this->createCourse('csf_path_d');
        $folder = $this->document($course, 'Folder', 'folder', $course);
        $this->document($course, 'file.txt', 'file', $folder);
        $this->document($other, 'only-elsewhere.txt', 'file', $other);

        $this->assertNull($this->resolve($course, '/Folder/missing.txt'));
        $this->assertNull($this->resolve($course, '/file.txt'), 'the file is in a folder: the folder is part of the path');
        $this->assertNull($this->resolve($course, '/Other/file.txt'), 'wrong folder');
        $this->assertNull($this->resolve($course, '/only-elsewhere.txt'), 'a document of another course never matches');
        $this->assertNull($this->resolve($course, '/'));
        $this->assertNull($this->resolve($course, ''));
        $this->assertNull(CourseSelectFormDocumentPathProbe::call(0, '/Folder/file.txt'));
        $this->assertNull(CourseSelectFormDocumentPathProbe::call(999999999, '/Folder/file.txt'));
    }

    public function testSeveralMatchesGiveTheOldestDocument(): void
    {
        $course = $this->createCourse('csf_path_e');
        $folder = $this->document($course, 'Folder', 'folder', $course);
        $first = $this->document($course, 'dup.txt', 'file', $folder);
        $this->document($course, 'dup.txt', 'file', $folder);

        $this->assertSame((int) $first->getIid(), $this->resolve($course, '/Folder/dup.txt'));
    }

    private function resolve(Course $course, string $path): ?int
    {
        return CourseSelectFormDocumentPathProbe::call((int) $course->getId(), $path);
    }

    private function document(Course $course, string $title, string $type, object $parent): CDocument
    {
        $document = (new CDocument())
            ->setFiletype($type)
            ->setTitle($title)
            ->setParent($parent)
            ->setCreator($this->getUser('admin'))
            ->addCourseLink($course)
        ;
        self::getContainer()->get(CDocumentRepository::class)->create($document);

        return $document;
    }
}

/**
 * @internal the method under test is private
 */
final class CourseSelectFormDocumentPathProbe
{
    public static function call(int $courseId, string $path): ?int
    {
        $method = new ReflectionMethod(CourseSelectForm::class, 'resolveDocumentIdByPath');

        return $method->invoke(null, $courseId, $path);
    }
}
