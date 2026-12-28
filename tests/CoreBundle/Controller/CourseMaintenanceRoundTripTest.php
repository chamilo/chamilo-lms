<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Controller;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\ResourceLink;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CoreBundle\Repository\Node\CourseRepository;
use Chamilo\CourseBundle\Entity\CAnnouncement;
use Chamilo\CourseBundle\Entity\CDocument;
use Chamilo\CourseBundle\Entity\CForum;
use Chamilo\CourseBundle\Entity\CForumCategory;
use Chamilo\CourseBundle\Entity\CLp;
use Chamilo\CourseBundle\Repository\CDocumentRepository;
use Chamilo\Tests\ChamiloTestTrait;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\File\UploadedFile;

use const JSON_THROW_ON_ERROR;

/**
 * What a teacher does with a whole course: copy it, export it, bring a backup back, empty it and delete it.
 */
class CourseMaintenanceRoundTripTest extends WebTestCase
{
    use ChamiloTestTrait;

    private const string TITLE = 'round-trip-notes.txt';

    private KernelBrowser $client;
    private User $teacher;
    private Course $source;
    private Course $target;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();
        Container::setContainer(self::getContainer());
        $courses = self::getContainer()->get(CourseRepository::class);

        $this->teacher = $this->createUser('cm_trip_teacher');
        $this->source = $this->createCourse('CM trip source');
        $this->source->addUserAsTeacher($this->teacher);
        $courses->update($this->source);
        $this->target = $this->createCourse('CM trip target');
        $this->target->addUserAsTeacher($this->teacher);
        $courses->update($this->target);

        $documents = self::getContainer()->get(CDocumentRepository::class);
        $document = (new CDocument())
            ->setFiletype('file')
            ->setTitle(self::TITLE)
            ->setTemplate(false)
            ->setReadonly(false)
            ->setParent($this->source)
            ->setCreator($this->teacher)
            ->addCourseLink($this->source, null, null, ResourceLink::VISIBILITY_PUBLISHED)
        ;
        $documents->create($document);
        $documents->addFileFromString($document, self::TITLE, 'text/plain', 'take these along', true);

        $this->client->loginUser($this->teacher);
    }

    public function testOnlyATeacherOfTheCourseReachesItsMaintenance(): void
    {
        $this->client->loginUser($this->createUser('cm_trip_stranger'));

        foreach (['/import/options', '/copy/options', '/recycle/resources', '/moodle/export/options', '/cc13/export/options'] as $path) {
            $this->send('GET', $this->source, $path);
            $this->assertResponseStatusCodeSame(403, $path);
        }
        $this->send('POST', $this->source, '/delete', ['confirm' => $this->source->getCode()]);
        $this->assertResponseStatusCodeSame(403);
    }

    public function testTheFormsOfferTheirChoices(): void
    {
        $this->assertSame(['local', 'server'], $this->json('GET', $this->source, '/import/options')['sources']);
        $this->assertSame('select_items', $this->json('GET', $this->source, '/recycle/options')['defaults']['recycleOption']);
        $this->assertContains('documents', $this->json('GET', $this->source, '/moodle/export/options')['defaults']['tools']);
        $this->assertContains('document', $this->json('GET', $this->source, '/cc13/export/options')['supportedTypes']);
        $this->assertSame([$this->target->getCode()], array_column($this->json('GET', $this->source, '/copy/options')['courses'], 'code'), 'Not the course itself.');
    }

    public function testADocumentIsCopiedThenRecycled(): void
    {
        $this->assertSame([], $this->titlesIn($this->target));
        $code = $this->source->getCode();

        $this->assertStringContainsString(self::TITLE, json_encode($this->json('GET', $this->target, '/copy/resources?sourceCourseId='.$code), JSON_THROW_ON_ERROR));
        $this->send('POST', $this->target, '/copy/execute', []);
        $this->assertResponseStatusCodeSame(400);
        $this->assertTrue($this->json('POST', $this->target, '/copy/execute', ['sourceCourseId' => $code, 'copyOption' => 'full_copy'])['ok']);
        $this->assertSame([self::TITLE], $this->titlesIn($this->target));

        $this->assertStringContainsString(self::TITLE, json_encode($this->json('GET', $this->target, '/recycle/resources'), JSON_THROW_ON_ERROR));
        $this->send('POST', $this->target, '/recycle/execute', ['recycleOption' => 'select_items']);
        $this->assertResponseStatusCodeSame(400);
        $this->send('POST', $this->target, '/recycle/execute', ['recycleOption' => 'full_recycle', 'confirm' => 'wrong']);
        $this->assertResponseStatusCodeSame(400);
        $this->assertSame([self::TITLE], $this->titlesIn($this->target));

        $this->assertTrue($this->json('POST', $this->target, '/recycle/execute', ['recycleOption' => 'full_recycle', 'confirm' => $this->target->getCode()])['ok']);
        $this->assertSame([], $this->titlesIn($this->target));
        $this->assertSame([self::TITLE], $this->titlesIn($this->source), 'The source keeps its own.');
    }

    /**
     * The students of the copy cannot open the files of the source course.
     */
    public function testTheTextsOfACopyUseTheCopiedDocuments(): void
    {
        $em = $this->getEntityManager();
        $documents = self::getContainer()->get(CDocumentRepository::class);
        $folder = $this->addDocument('My photos & más', null, ResourceLink::VISIBILITY_PUBLISHED);
        $url = $documents->getResourceFileUrl($this->addDocument('my photo.png', 'png', ResourceLink::VISIBILITY_PUBLISHED, $folder));
        $text = '<p>Look</p><img src="'.$url.'" alt="p" /><a href="https://example.org/document/a.png">out</a>';

        $category = (new CForumCategory())->setTitle('Cat')->setParent($this->source)->addCourseLink($this->source);
        $em->persist($category);
        $em->persist((new CForum())->setTitle('Forum')->setForumComment($text)->setForumCategory($category)->setParent($category)->addCourseLink($this->source));
        $em->persist((new CAnnouncement())->setTitle('News')->setContent($text)->setParent($this->source)->addCourseLink($this->source));
        $em->persist((new CLp())->setLpType(CLp::LP_TYPE)->setTitle('Path')->setDescription($text)->setParent($this->source)->addCourseLink($this->source));
        $em->flush();

        $this->send('POST', $this->target, '/copy/execute', ['sourceCourseId' => $this->source->getCode(), 'copyOption' => 'full_copy']);
        $this->assertResponseIsSuccessful();

        $db = $em->getConnection();
        $copy = $db->fetchOne("SELECT d.iid FROM c_document d INNER JOIN resource_link l ON l.resource_node_id = d.resource_node_id WHERE l.c_id = ? AND d.title = 'my photo.png'", [$this->target->getId()]);
        $newUrl = $documents->getResourceFileUrl($documents->find((int) $copy));
        $this->assertNotSame($url, $newUrl);
        foreach (['c_forum_forum' => 'forum_comment', 'c_announcement' => 'content', 'c_lp' => 'description'] as $table => $column) {
            $this->assertSame(
                [str_replace($url, $newUrl, $text)],
                $db->fetchFirstColumn("SELECT t.$column FROM $table t INNER JOIN resource_link l ON l.resource_node_id = t.resource_node_id WHERE l.c_id = ?", [$this->target->getId()]),
                $table,
            );
            $this->assertSame(
                [$text],
                $db->fetchFirstColumn("SELECT t.$column FROM $table t INNER JOIN resource_link l ON l.resource_node_id = t.resource_node_id WHERE l.c_id = ?", [$this->source->getId()]),
                'The source course does not change.',
            );
        }
    }

    public function testAMoodleBackupGoesOutAndComesBack(): void
    {
        $tree = json_encode($this->json('GET', $this->source, '/moodle/export/resources?tools[]=documents'), JSON_THROW_ON_ERROR);
        $this->assertStringContainsString(self::TITLE, $tree);
        $this->send('POST', $this->source, '/moodle/export/execute', ['moodleVersion' => '2']);
        $this->assertResponseStatusCodeSame(400);
        $this->send('POST', $this->source, '/moodle/export/execute', ['scope' => 'selected']);
        $this->assertResponseStatusCodeSame(400);

        $this->send('POST', $this->source, '/moodle/export/execute', ['moodleVersion' => '4', 'scope' => 'full']);
        $this->assertResponseIsSuccessful();
        $response = $this->client->getResponse();
        $this->assertInstanceOf(BinaryFileResponse::class, $response);
        $backup = sys_get_temp_dir().'/cm_trip_'.bin2hex(random_bytes(4)).'.mbz';
        copy($response->getFile()->getPathname(), $backup);

        $uploaded = $this->upload($this->target, '/import/upload', $backup, 'course.mbz');
        $this->assertResponseIsSuccessful();
        $id = $uploaded['backupId'];

        $found = json_encode($this->json('GET', $this->target, '/import/'.$id.'/resources'), JSON_THROW_ON_ERROR);
        $this->assertStringContainsString('round-trip-notes', $found);
        $restored = $this->json('POST', $this->target, '/import/'.$id.'/restore', ['importOption' => 'full_backup', 'sameFileNameOption' => 2]);
        $this->assertTrue($restored['ok']);
        $this->assertSame([self::TITLE], $this->titlesIn($this->target));
    }

    /**
     * A name such as "report.pdf" was taken for the name of a host, and its document was lost without a word.
     */
    public function testAMoodleBackupBringsBackEveryDocument(): void
    {
        $folder = $this->addDocument('Unit 1', null, ResourceLink::VISIBILITY_PUBLISHED);
        $this->addDocument('report.pdf', 'root report', ResourceLink::VISIBILITY_PUBLISHED);
        $this->addDocument('my report.pdf', 'my report', ResourceLink::VISIBILITY_PUBLISHED);
        $this->addDocument('hidden.pdf', 'not yet', ResourceLink::VISIBILITY_DRAFT);
        $this->addDocument($this->source->getCode().'-guide.pdf', 'guide', ResourceLink::VISIBILITY_PUBLISHED);
        $this->addDocument('report.pdf', 'report of the unit', ResourceLink::VISIBILITY_PUBLISHED, $folder);

        $this->send('POST', $this->source, '/moodle/export/execute', ['moodleVersion' => '4', 'scope' => 'full']);
        $this->assertResponseIsSuccessful();
        $response = $this->client->getResponse();
        $this->assertInstanceOf(BinaryFileResponse::class, $response);
        $backup = sys_get_temp_dir().'/cm_trip_'.bin2hex(random_bytes(4)).'.mbz';
        copy($response->getFile()->getPathname(), $backup);

        $id = $this->upload($this->target, '/import/upload', $backup, 'course.mbz')['backupId'];
        $this->json('POST', $this->target, '/import/'.$id.'/restore', ['importOption' => 'full_backup', 'sameFileNameOption' => 2]);

        $this->assertSame($this->filesOf($this->source), $this->filesOf($this->target));
    }

    public function testACommonCartridgeIsExportedAndOnlyItsCourseDownloadsIt(): void
    {
        $listed = $this->json('GET', $this->source, '/cc13/export/resources');
        $this->assertSame(1, $listed['preview']['counts']['total']);
        $this->assertSame([self::TITLE], array_column($listed['tree'][0]['items'], 'label'), 'The page lists the items of each group.');
        $picked = ['documents' => [$listed['tree'][0]['items'][0]['id'] => true]];
        $this->assertTrue($this->json('POST', $this->source, '/cc13/export/execute', ['scope' => 'selected', 'resources' => $picked])['ok']);

        $export = $this->json('POST', $this->source, '/cc13/export/execute', ['scope' => 'full']);
        $this->assertStringStartsWith($this->source->getCode().'_cc13_', $export['file']);
        $this->send('GET', $this->source, '/cc13/export/download?file='.$export['file']);
        $this->assertResponseIsSuccessful();
        $this->send('GET', $this->target, '/cc13/export/download?file='.$export['file']);
        $this->assertResponseStatusCodeSame(404);
        $this->send('GET', $this->source, '/cc13/export/download?file=../../etc/passwd');
        $this->assertResponseStatusCodeSame(400);
        $this->send('POST', $this->source, '/cc13/export/execute', ['scope' => 'selected', 'resources' => []]);
        $this->assertResponseStatusCodeSame(400);
    }

    public function testFilesThatAreNotBackupsAreRefused(): void
    {
        $text = sys_get_temp_dir().'/cm_trip_'.bin2hex(random_bytes(4)).'.txt';
        file_put_contents($text, 'not a backup');

        $this->upload($this->source, '/import/upload', $text, 'notes.txt');
        $this->assertResponseStatusCodeSame(415);
        $this->upload($this->source, '/cc13/import', $text, 'notes.txt');
        $this->assertResponseStatusCodeSame(415);
        $this->send('POST', $this->source, '/import/server', ['filename' => '']);
        $this->assertResponseStatusCodeSame(400);
        $this->send('POST', $this->source, '/import/server', ['filename' => '../../etc/passwd']);
        $this->assertResponseStatusCodeSame(404);
    }

    public function testACourseIsDeletedOnlyWithItsCodeTyped(): void
    {
        $id = $this->target->getId();

        $this->send('POST', $this->target, '/delete', []);
        $this->assertResponseStatusCodeSame(400);
        $this->send('POST', $this->target, '/delete', ['confirm' => 'something else']);
        $this->assertResponseStatusCodeSame(400);
        $this->assertTrue($this->json('POST', $this->target, '/delete', ['confirm' => $this->target->getCode()])['ok']);
        // The row stays so that its id is never reused.
        $this->assertNotNull($this->getEntityManager()->getConnection()->fetchOne('SELECT deleted_at FROM course WHERE id = ?', [$id]));
    }

    private function addDocument(string $title, ?string $content, int $visibility, ?CDocument $folder = null): CDocument
    {
        $documents = self::getContainer()->get(CDocumentRepository::class);
        $document = (new CDocument())
            ->setFiletype(null === $content ? 'folder' : 'file')
            ->setTitle($title)
            ->setParent($folder ?? $this->source)
            ->setCreator($this->teacher)
            ->addCourseLink($this->source, null, null, $visibility)
        ;
        $documents->create($document);
        if (null !== $content) {
            $documents->addFileFromString($document, $title, 'text/plain', $content, true);
        }

        return $document;
    }

    /**
     * @return list<array{0: string, 1: int, 2: string}> title, visibility and content
     */
    private function filesOf(Course $course): array
    {
        $documents = self::getContainer()->get(CDocumentRepository::class);
        $rows = $this->getEntityManager()->getConnection()->fetchAllAssociative(
            "SELECT d.iid, d.title, l.visibility FROM c_document d INNER JOIN resource_link l ON l.resource_node_id = d.resource_node_id WHERE l.c_id = ? AND l.deleted_at IS NULL AND d.filetype = 'file'",
            [$course->getId()],
        );
        $files = array_map(
            static fn (array $row): array => [(string) $row['title'], (int) $row['visibility'], $documents->getResourceFileContent($documents->find((int) $row['iid']))],
            $rows,
        );
        sort($files);

        return $files;
    }

    /**
     * @return list<string>
     */
    private function titlesIn(Course $course): array
    {
        return $this->getEntityManager()->getConnection()->fetchFirstColumn(
            "SELECT d.title FROM c_document d INNER JOIN resource_link l ON l.resource_node_id = d.resource_node_id WHERE l.c_id = ? AND l.deleted_at IS NULL AND d.filetype = 'file' ORDER BY d.title",
            [$course->getId()],
        );
    }

    private function send(string $method, Course $course, string $path, array $payload = []): void
    {
        $this->client->request(
            $method,
            $this->url($course, $path),
            [],
            [],
            ['CONTENT_TYPE' => 'application/json', 'HTTP_SEC_FETCH_SITE' => 'same-origin'],
            'GET' === $method ? null : json_encode($payload, JSON_THROW_ON_ERROR)
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function json(string $method, Course $course, string $path, array $payload = []): array
    {
        $this->send($method, $course, $path, $payload);
        $body = (string) $this->client->getResponse()->getContent();
        $this->assertSame(200, $this->client->getResponse()->getStatusCode(), $path.' '.substr($body, 0, 500));

        return json_decode($body, true, 512, JSON_THROW_ON_ERROR);
    }

    /**
     * @return array<string, mixed>
     */
    private function upload(Course $course, string $path, string $file, string $name): array
    {
        $this->client->request(
            'POST',
            $this->url($course, $path),
            [],
            ['file' => new UploadedFile($file, $name, null, null, true)],
            ['HTTP_SEC_FETCH_SITE' => 'same-origin'],
        );

        return (array) json_decode((string) $this->client->getResponse()->getContent(), true);
    }

    private function url(Course $course, string $path): string
    {
        $separator = str_contains($path, '?') ? '&' : '?';

        return '/course_maintenance/'.$course->getResourceNode()->getId().$path.$separator.'cid='.$course->getId().'&sid=0&gid=0';
    }
}
