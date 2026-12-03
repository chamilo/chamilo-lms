<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Controller;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Repository\Node\CourseRepository;
use Chamilo\CourseBundle\Entity\CDocument;
use Chamilo\CourseBundle\Repository\CDocumentRepository;
use Chamilo\Tests\ChamiloTestTrait;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;

use const JSON_THROW_ON_ERROR;

final class DocumentFormatControllerTest extends WebTestCase
{
    use ChamiloTestTrait;

    private const string PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+a3ZsAAAAASUVORK5CYII=';

    public function testTeacherManagesFormatsAndLearnerCanOnlyReadThem(): void
    {
        $client = self::createClient();
        $admin = $this->getUser('admin');
        $client->loginUser($admin);
        $course = $this->createCourse('Document formats 2664');
        $course->setVisibility(Course::REGISTERED);
        $course->setDiskQuota(50);
        $teacher = $this->createUser('format_teacher_2664');
        $learner = $this->createUser('format_learner_2664');
        $course->addUserAsTeacher($teacher);
        $course->addUserAsStudent($learner);
        self::getContainer()->get(CourseRepository::class)->update($course);
        $repository = self::getContainer()->get(CDocumentRepository::class);
        $document = (new CDocument())
            ->setTitle('Original media')
            ->setFiletype('file')
            ->setParent($course)
            ->setCreator($admin)
            ->addCourseLink($course)
        ;
        $repository->create($document);
        $source = $repository->addFileFromString($document, 'original.png', 'image/png', base64_decode(self::PNG, true));
        $other = (new CDocument())
            ->setTitle('Other media')
            ->setFiletype('file')
            ->setParent($course)
            ->setCreator($admin)
            ->addCourseLink($course)
        ;
        $repository->create($other);
        $repository->addFileFromString($other, 'other.png', 'image/png', base64_decode(self::PNG, true));
        $courseId = (int) $course->getId();
        $sourceId = (int) $source->getId();
        $path = '/r/documents/'.$document->getIid().'/formats';
        $query = '?cid='.$courseId;
        $otherUuid = $other->getResourceNode()->getUuid()->toRfc4122();
        $headers = ['HTTP_SEC_FETCH_SITE' => 'same-origin', 'HTTP_ACCEPT' => 'application/json'];

        $client->loginUser($teacher);
        $client->request('GET', $path.$query);
        self::assertResponseIsSuccessful();
        $data = json_decode((string) $client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertTrue($data['canManage']);
        self::assertSame($sourceId, $data['source']['id']);
        self::assertSame([], $data['formats']);

        $invalid = $this->uploadFile('<html>Not an image</html>', 'fake.png');

        try {
            $client->request('POST', $path.$query, ['label' => 'Invalid'], ['file' => $invalid], $headers);
            self::assertResponseStatusCodeSame(400);
        } finally {
            if (is_file($invalid->getPathname())) {
                unlink($invalid->getPathname());
            }
        }

        $uploaded = $this->uploadFile(base64_decode(self::PNG, true), 'small.png');

        try {
            $client->request('POST', $path.$query, ['label' => 'Low resolution'], ['file' => $uploaded], $headers);
            self::assertResponseStatusCodeSame(201);
        } finally {
            if (is_file($uploaded->getPathname())) {
                unlink($uploaded->getPathname());
            }
        }
        $format = json_decode((string) $client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertNotSame($sourceId, $format['id']);
        self::assertSame('Low resolution', $format['label']);
        $formatPath = $path.'/'.$format['id'].$query;

        $client->request('GET', $path.$query);
        self::assertResponseIsSuccessful();
        $data = json_decode((string) $client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame($sourceId, $data['source']['id']);
        self::assertCount(1, $data['formats']);
        self::assertSame($format['id'], $data['formats'][0]['id']);

        // A format ID must never be an oracle for a different resource node.
        $client->request('GET', '/r/document/files/'.$otherUuid.'/view'.$query.'&documentFormatId='.$format['id']);
        self::assertResponseStatusCodeSame(404);
        $client->request('DELETE', $path.'/'.$sourceId.$query, [], [], $headers);
        self::assertResponseStatusCodeSame(404);

        $client->loginUser($this->getUser('format_learner_2664'));
        $client->request('GET', $path.$query);
        self::assertResponseIsSuccessful();
        $data = json_decode((string) $client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertFalse($data['canManage']);
        self::assertSame($format['id'], $data['formats'][0]['id']);
        $client->request('GET', $format['downloadUrl']);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('attachment', (string) $client->getResponse()->headers->get('Content-Disposition'));
        $client->request('DELETE', $formatPath, [], [], $headers);
        self::assertResponseStatusCodeSame(403);
        $client->request('POST', $path.$query, [], [], $headers);
        self::assertResponseStatusCodeSame(403);

        $client->loginUser($this->getUser('format_teacher_2664'));
        $client->request('DELETE', $formatPath, [], [], $headers);
        self::assertResponseIsSuccessful();
        $client->request('GET', $path.$query);
        self::assertResponseIsSuccessful();
        $data = json_decode((string) $client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame($sourceId, $data['source']['id']);
        self::assertSame([], $data['formats']);
        $client->request('GET', $format['downloadUrl']);
        self::assertResponseStatusCodeSame(404);
    }

    private function uploadFile(string $bytes, string $name): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'format2664-');
        file_put_contents($path, $bytes);

        return new UploadedFile($path, $name, null, null, true);
    }
}
