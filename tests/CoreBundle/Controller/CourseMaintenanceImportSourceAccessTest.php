<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Controller;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CoreBundle\Repository\Node\CourseRepository;
use Chamilo\CourseBundle\Component\CourseCopy\Course as BackupCourse;
use Chamilo\CourseBundle\Component\CourseCopy\CourseArchiver;
use Chamilo\CourseBundle\Component\CourseCopy\Resources\Document;
use Chamilo\CourseBundle\Entity\CStudentPublication;
use Chamilo\CourseBundle\Entity\CStudentPublicationRelDocument;
use Chamilo\CourseBundle\Entity\CDocument;
use Chamilo\Tests\ChamiloTestTrait;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Response;
use ZipArchive;

use const JSON_THROW_ON_ERROR;

/**
 * Importing a backup copies another course's content into the destination course, so a backup
 * picked from the shared server directory may only be used by someone allowed to copy the
 * content of the course it was made from, exactly as the course copy flow requires for its
 * source course.
 * A backup the user uploaded is their own content and needs no such check.
 */
class CourseMaintenanceImportSourceAccessTest extends WebTestCase
{
    use ChamiloTestTrait;

    private const SECRET_TITLE = 'source-course-secret.txt';

    /**
     * @var string[]
     */
    private array $backupFiles = [];

    protected function tearDown(): void
    {
        foreach ($this->backupFiles as $file) {
            @unlink($file);
        }

        parent::tearDown();
    }

    public function testServerBackupOfAnotherCourseCannotBePicked(): void
    {
        [$client, $teacher, $destination, $backupId] = $this->setUpForeignBackup();

        $client->loginUser($teacher);
        $this->request($client, 'POST', $destination, '/import/server', ['filename' => $backupId]);

        // Same answer as for a file that does not exist, so the picker cannot be used to probe for backups.
        $this->assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
    }

    public function testServerBackupOfAnotherCourseDoesNotListItsResources(): void
    {
        [$client, $teacher, $destination, $backupId] = $this->setUpForeignBackup();

        $client->loginUser($teacher);
        $this->request($client, 'GET', $destination, '/import/'.$backupId.'/resources');

        $this->assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        $this->assertStringNotContainsString(self::SECRET_TITLE, (string) $client->getResponse()->getContent());
    }

    public function testServerBackupOfAnotherCourseCannotBeRestored(): void
    {
        [$client, $teacher, $destination, $backupId] = $this->setUpForeignBackup();

        $client->loginUser($teacher);
        $this->request($client, 'POST', $destination, '/import/'.$backupId.'/restore', [
            'importOption' => 'full_backup',
            'sameFileNameOption' => 2,
        ]);

        $this->assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
    }

    public function testServerBackupOfACourseOpenToThePlatformCannotBeUsed(): void
    {
        [$client, $teacher, $destination, $backupId, $source] = $this->setUpForeignBackup();

        // Viewing the course is not enough: the backup holds its unpublished items too.
        $source->setVisibility(Course::OPEN_PLATFORM);
        self::getContainer()->get(CourseRepository::class)->update($source);

        $client->loginUser($teacher);
        $this->request($client, 'GET', $destination, '/import/'.$backupId.'/resources');

        $this->assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        $this->assertStringNotContainsString(self::SECRET_TITLE, (string) $client->getResponse()->getContent());
    }

    public function testServerBackupIsUsableByATeacherOfItsSourceCourse(): void
    {
        [$client, $teacher, $destination, $backupId, $source] = $this->setUpForeignBackup();

        $source->addUserAsTeacher($teacher);
        self::getContainer()->get(CourseRepository::class)->update($source);

        $client->loginUser($teacher);
        $this->request($client, 'POST', $destination, '/import/server', ['filename' => $backupId]);
        $this->assertResponseIsSuccessful();

        $this->request($client, 'GET', $destination, '/import/'.$backupId.'/resources');
        $this->assertResponseIsSuccessful();
        $this->assertStringContainsString(self::SECRET_TITLE, (string) $client->getResponse()->getContent());
    }

    public function testServerBackupIsUsableByAnAdmin(): void
    {
        [$client, , $destination, $backupId] = $this->setUpForeignBackup();

        $client->loginUser($this->getAdmin());
        $this->request($client, 'GET', $destination, '/import/'.$backupId.'/resources');

        $this->assertResponseIsSuccessful();
    }

    public function testServerBackupOfADeletedCourseIsOnlyUsableByAnAdmin(): void
    {
        [$client, $teacher, $destination] = $this->setUpForeignBackup();
        $backupId = $this->writeBackup('NOLONGEREXISTS');

        $client->loginUser($teacher);
        $this->request($client, 'GET', $destination, '/import/'.$backupId.'/resources');
        $this->assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
        $this->assertStringNotContainsString(self::SECRET_TITLE, (string) $client->getResponse()->getContent());

        $client->loginUser($this->getAdmin());
        $this->request($client, 'GET', $destination, '/import/'.$backupId.'/resources');
        $this->assertResponseIsSuccessful();
    }

    public function testUploadedBackupIsUsableByItsUploader(): void
    {
        [$client, $teacher, $destination, $backupId] = $this->setUpForeignBackup();

        $colleague = $this->createUser('cm_import_colleague');
        $destination->addUserAsTeacher($colleague);
        self::getContainer()->get(CourseRepository::class)->update($destination);

        $upload = tempnam(sys_get_temp_dir(), 'cm_upload_');
        copy(CourseArchiver::getBackupDir().$backupId, $upload);

        $client->loginUser($teacher);
        $client->request(
            'POST',
            $this->url($destination, '/import/upload'),
            [],
            ['file' => new UploadedFile($upload, 'my-backup.zip', 'application/zip', null, true)],
            ['HTTP_SEC_FETCH_SITE' => 'same-origin']
        );
        $this->assertResponseIsSuccessful();

        $uploadedId = (string) json_decode((string) $client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR)['backupId'];
        $this->backupFiles[] = CourseArchiver::getBackupDir().$uploadedId;

        $this->request($client, 'GET', $destination, '/import/'.$uploadedId.'/resources');
        $this->assertResponseIsSuccessful();

        // Another teacher of the same course did not upload it, so it is a foreign backup for them.
        $client->loginUser($colleague);
        $this->request($client, 'GET', $destination, '/import/'.$uploadedId.'/resources');
        $this->assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
    }

    public function testRestoreIgnoresTheDestinationIdsOfTheBackup(): void
    {
        [$client, $teacher, $destination, , $source] = $this->setUpForeignBackup();

        $em = self::getContainer()->get(EntityManagerInterface::class);
        $secret = (new CDocument())->setFiletype('file')->setTitle(self::SECRET_TITLE)
            ->setParent($source)->setCreator($this->getAdmin())->addCourseLink($source)
        ;
        $em->persist($secret);
        $em->flush();
        $secretId = (int) $secret->getIid();

        // A backup of the teacher's own course, saying that its document was already restored as that one.
        $document = new Document(26, '/note.txt', '', 'note.txt', 'file', 4);
        $document->destination_id = $secretId;
        $backup = new BackupCourse();
        $backup->code = $destination->getCode();
        $backup->resources[RESOURCE_DOCUMENT][26] = $document;
        $backup->resources[RESOURCE_WORK][1] = (object) [
            'params' => ['id' => 1, 'title' => 'Restored task', 'documents' => [26]],
        ];
        $backupId = $this->storeBackup($destination->getCode(), $backup, ['document/note.txt' => 'note']);

        $client->loginUser($teacher);
        $this->request($client, 'POST', $destination, '/import/'.$backupId.'/restore', [
            'importOption' => 'full_backup',
            'sameFileNameOption' => 2,
        ]);
        $this->assertResponseIsSuccessful();

        $em = self::getContainer()->get(EntityManagerInterface::class);
        $task = $em->getRepository(CStudentPublication::class)->findOneBy(['title' => 'Restored task']);
        $this->assertInstanceOf(CStudentPublication::class, $task);
        $linked = array_map(
            static fn (CStudentPublicationRelDocument $link): string => $link->getDocument()->getTitle(),
            $em->getRepository(CStudentPublicationRelDocument::class)->findBy(['publication' => $task])
        );
        $this->assertSame(['note.txt'], $linked);
        $this->assertNull($em->getRepository(CStudentPublicationRelDocument::class)->findOneBy(['document' => $secretId]));
    }

    public function testAMoodleBackupIsStillRestored(): void
    {
        [$client, , $destination, , $source] = $this->setUpForeignBackup();
        $admin = $this->getAdmin();

        $em = self::getContainer()->get(EntityManagerInterface::class);
        $folder = (new CStudentPublication())->setTitle('Moodle task')->setDescription('Do it')->setFiletype('folder')
            ->setContainsFile(0)->setUser($admin)->setParent($source)->setCreator($admin)->addCourseLink($source)
        ;
        $em->persist($folder);
        $em->flush();

        $client->loginUser($admin);
        $this->request($client, 'POST', $source, '/moodle/export/execute', ['moodleVersion' => '4', 'scope' => 'full']);
        $this->assertResponseIsSuccessful();
        $response = $client->getResponse();
        $this->assertInstanceOf(BinaryFileResponse::class, $response);
        $upload = tempnam(sys_get_temp_dir(), 'cm_mbz_');
        copy($response->getFile()->getPathname(), $upload);

        $client->request(
            'POST',
            $this->url($destination, '/import/upload'),
            [],
            ['file' => new UploadedFile($upload, 'course.mbz', 'application/gzip', null, true)],
            ['HTTP_SEC_FETCH_SITE' => 'same-origin']
        );
        $this->assertResponseIsSuccessful();
        $backupId = (string) json_decode((string) $client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR)['backupId'];
        $this->backupFiles[] = CourseArchiver::getBackupDir().$backupId;

        $this->request($client, 'POST', $destination, '/import/'.$backupId.'/restore', [
            'importOption' => 'full_backup',
            'sameFileNameOption' => 2,
        ]);
        $this->assertResponseIsSuccessful();

        $em = self::getContainer()->get(EntityManagerInterface::class);
        $this->assertCount(2, $em->getRepository(CStudentPublication::class)->findBy(['title' => 'Moodle task']));
    }

    /**
     * A teacher of their own course and a closed course they have no role in, plus a backup
     * of that closed course sitting in the shared backup directory.
     *
     * @return array{0: KernelBrowser, 1: User, 2: Course, 3: string, 4: Course}
     */
    private function setUpForeignBackup(): array
    {
        $client = static::createClient();
        Container::setContainer(self::getContainer());
        $courseRepo = self::getContainer()->get(CourseRepository::class);

        $teacher = $this->createUser('cm_import_teacher');

        $destination = $this->createCourse('CM import destination');
        $destination->addUserAsTeacher($teacher);
        $courseRepo->update($destination);

        $source = $this->createCourse('CM import source');
        $source->setVisibility(Course::CLOSED);
        $courseRepo->update($source);

        return [$client, $teacher, $destination, $this->writeBackup($source->getCode()), $source];
    }

    private function writeBackup(string $courseCode): string
    {
        $course = new BackupCourse();
        $course->code = $courseCode;
        $course->resources[RESOURCE_DOCUMENT][26] = new Document(26, '/'.self::SECRET_TITLE, '', self::SECRET_TITLE, 'file', 10);

        return $this->storeBackup($courseCode, $course, ['document/'.self::SECRET_TITLE => 'secret']);
    }

    /**
     * @param array<string, string> $files
     */
    private function storeBackup(string $courseCode, BackupCourse $course, array $files): string
    {
        CourseArchiver::createBackupDir();
        $backupId = '1_'.$courseCode.'_'.date('Ymd-His').'_'.bin2hex(random_bytes(3)).'.zip';
        $path = CourseArchiver::getBackupDir().$backupId;

        $zip = new ZipArchive();
        $zip->open($path, ZipArchive::CREATE);
        $zip->addFromString('course_info.dat', base64_encode(serialize($course)));
        foreach ($files as $name => $content) {
            $zip->addFromString($name, $content);
        }
        $zip->close();

        $this->backupFiles[] = $path;

        return $backupId;
    }

    private function request(KernelBrowser $client, string $method, Course $destination, string $path, array $payload = []): void
    {
        $client->request(
            $method,
            $this->url($destination, $path),
            [],
            [],
            ['CONTENT_TYPE' => 'application/json', 'HTTP_SEC_FETCH_SITE' => 'same-origin'],
            'GET' === $method ? null : json_encode($payload, JSON_THROW_ON_ERROR)
        );
    }

    private function url(Course $destination, string $path): string
    {
        return '/course_maintenance/'.$destination->getResourceNode()->getId().$path.'?cid='.$destination->getId().'&sid=0&gid=0';
    }
}
