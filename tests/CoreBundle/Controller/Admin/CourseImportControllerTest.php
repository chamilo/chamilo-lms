<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Controller\Admin;

use Chamilo\CoreBundle\Entity\CourseCategory;
use Chamilo\CoreBundle\Entity\CourseRelUser;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\Tests\ChamiloTestTrait;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;

use const JSON_THROW_ON_ERROR;

final class CourseImportControllerTest extends WebTestCase
{
    use ChamiloTestTrait;

    private const string HEADER = "Code,Title,CourseCategory,CourseCategoryName,Teacher,Language,Users,OtherTeachers\n";
    private const string ENDPOINT = '/admin/course-import-data';

    public function testImportsCategoryTeachersAndAnUncategorizedCourse(): void
    {
        $client = self::createClient();
        $admin = $this->getAdmin();
        $suffix = strtoupper(bin2hex(random_bytes(4)));
        $teacher = $this->createUser('qa_import_a_'.strtolower($suffix), '', '', 'ROLE_TEACHER');
        $second = $this->createUser('qa_import_b_'.strtolower($suffix), '', '', 'ROLE_TEACHER');
        self::assertInstanceOf(User::class, $teacher);
        self::assertInstanceOf(User::class, $second);
        $teacherId = (int) $teacher->getId();
        $secondId = (int) $second->getId();
        $adminId = (int) $admin->getId();
        $category = 'QA04BCT'.$suffix;
        $firstCode = 'QA04BA'.$suffix;
        $secondCode = 'QA04BB'.$suffix;
        $client->loginUser($admin);
        $csv = self::HEADER.$firstCode.',QA first,'.$category.',QA import category,'.$teacher->getUsername().'|'.$second->getUsername().',en_US,ignored_student,ignored_teacher'."\n"
            .$secondCode.',QA second,,,,en_US,,'."\n";
        $data = $this->upload($client, $csv, true);
        self::assertResponseIsSuccessful();
        self::assertTrue($data['validated']);
        self::assertSame(['created', 'created'], array_column($data['results'], 'status'), json_encode($data, JSON_THROW_ON_ERROR));
        $firstId = (int) $data['results'][0]['courseId'];
        $secondCourseId = (int) $data['results'][1]['courseId'];
        self::assertGreaterThan(0, $firstId);
        self::assertGreaterThan(0, $secondCourseId);
        $conn = $this->connection();
        self::assertSame($firstCode, $conn->fetchOne('SELECT code FROM course WHERE id = ?', [$firstId]));
        self::assertSame($secondCode, $conn->fetchOne('SELECT code FROM course WHERE id = ?', [$secondCourseId]));
        self::assertSame($category, $conn->fetchOne('SELECT cc.code FROM course_rel_category r JOIN course_category cc ON cc.id = r.course_category_id WHERE r.course_id = ?', [$firstId]));
        self::assertSame(0, (int) $conn->fetchOne('SELECT COUNT(*) FROM course_rel_category WHERE course_id = ?', [$secondCourseId]));
        foreach ([$adminId, $teacherId, $secondId] as $userId) {
            self::assertSame(CourseRelUser::TEACHER, (int) $conn->fetchOne('SELECT status FROM course_rel_user WHERE c_id = ? AND user_id = ?', [$firstId, $userId]));
        }
        self::assertSame(CourseRelUser::TEACHER, (int) $conn->fetchOne('SELECT status FROM course_rel_user WHERE c_id = ? AND user_id = ?', [$secondCourseId, $adminId]));
        $replay = $this->upload($client, $csv, true);
        self::assertResponseIsSuccessful();
        self::assertFalse($replay['validated']);
        self::assertSame(2, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM course WHERE code IN (?, ?)', [$firstCode, $secondCode]));
    }

    public function testInvalidRowsCannotCreateAnyCoursesOrCategories(): void
    {
        $client = self::createClient();
        $admin = $this->getAdmin();
        $suffix = strtoupper(bin2hex(random_bytes(4)));
        $validCode = 'QA04BV'.$suffix;
        $newCategory = 'QA04BNEW'.$suffix;
        $foreignCategory = (new CourseCategory())->setCode('QA04BFOREIGN'.$suffix)->setTitle('QA out of scope');
        $foreign = $this->createUser('qa_import_foreign_'.strtolower($suffix), '', '', 'ROLE_TEACHER');
        self::assertInstanceOf(User::class, $foreign);
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->persist($foreignCategory);
        $em->flush();
        // Simulate a user not assigned to the current portal; never import them.
        $this->connection()->executeStatement('DELETE FROM access_url_rel_user WHERE user_id = ?', [$foreign->getId()]);
        $foreignUsername = $foreign->getUsername();
        $client->loginUser($admin);
        $data = $this->upload($client, self::HEADER.$validCode.',Valid,'.$newCategory.",QA new category,,en_US,,\n"
            .'QA04BINVALID'.$suffix.',Invalid,'.$foreignCategory->getCode().',,'.$foreign->getUsername().",en_US,,\n");
        self::assertResponseIsSuccessful();
        self::assertFalse($data['validated']);
        self::assertSame([3], array_column($data['results'], 'line'));
        self::assertContains('Invalid course category.', $data['results'][0]['messages']);
        self::assertContains('Unknown trainer: '.$foreignUsername, $data['results'][0]['messages']);
        self::assertFalse($this->connection()->fetchOne('SELECT id FROM course WHERE code = ?', [$validCode]));
        self::assertFalse($this->connection()->fetchOne('SELECT id FROM course_category WHERE code = ?', [$newCategory]));
        // Two different raw codes normalize to the same course code. Validate the whole file first.
        $duplicate = $this->upload($client, self::HEADER.$validCode.",First,,,,en_US,,\n"
            .'QA-04BV'.$suffix.",Second,,,,en_US,,\n");
        self::assertResponseIsSuccessful();
        self::assertFalse($duplicate['validated']);
        self::assertSame([3], array_column($duplicate['results'], 'line'));
        self::assertFalse($this->connection()->fetchOne('SELECT id FROM course WHERE code = ?', [$validCode]));
        $this->upload($client, self::HEADER.$validCode.",Valid,,,,en_US,,\n", false, 'cross-site');
        self::assertResponseStatusCodeSame(403);
        $student = $this->createUser('qa_import_student_'.strtolower($suffix), '', '', 'ROLE_STUDENT');
        self::assertInstanceOf(User::class, $student);
        $client->loginUser($student);
        $this->upload($client, self::HEADER.$validCode.",Valid,,,,en_US,,\n");
        self::assertResponseStatusCodeSame(403);
    }

    private function upload(KernelBrowser $client, string $csv, bool $addMe = false, string $site = 'same-origin'): array
    {
        $path = tempnam(sys_get_temp_dir(), 'qa-course-import-');
        self::assertIsString($path);

        try {
            file_put_contents($path, $csv);
            // Use the configured main URL, so the request matches the controller's strict MultiURL check.
            $url = $this->getAccessUrl();
            self::assertNotNull($url);
            $base = rtrim($url->getUrl(), '/');
            $client->request('POST', $base.self::ENDPOINT.'?cid=0&sid=0&gid=0', ['add_me_as_teacher' => $addMe ? '1' : '0'], ['import_file' => new UploadedFile($path, 'courses.csv', 'text/csv', null, true)], ['HTTP_SEC_FETCH_SITE' => $site, 'HTTP_ACCEPT' => 'application/json']);

            return json_decode((string) $client->getResponse()->getContent(), true) ?? [];
        } finally {
            unlink($path);
        }
    }

    private function connection(): Connection
    {
        return self::getContainer()->get(EntityManagerInterface::class)->getConnection();
    }
}
