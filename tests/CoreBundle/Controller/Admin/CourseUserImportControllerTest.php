<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Controller\Admin;

use Chamilo\CoreBundle\Entity\AccessUrl;
use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Repository\Node\AccessUrlRepository;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\CourseBundle\Entity\CGroupRelUser;
use Chamilo\Tests\ChamiloTestTrait;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;

final class CourseUserImportControllerTest extends WebTestCase
{
    use ChamiloTestTrait;

    private const string ENDPOINT = '/admin/course-user-import-data?cid=0&sid=0&gid=0';
    private const string HEADER = "UserName,CourseCode,Status\n";
    private const string SESSION_SETTING = 'catalog.course_subscription_in_user_s_session';
    private const string LIMIT = 'platform.hosting_limit_users_per_course';

    public function testPreviewApplyAndStaleConfirmation(): void
    {
        $client = self::createClient();
        $admin = $this->getAdmin();
        $suffix = bin2hex(random_bytes(4));
        $student = $this->createUser('qa04dstudent_'.$suffix, '', '', 'ROLE_STUDENT');
        $teacher = $this->createUser('qa04dteacher_'.$suffix, '', '', 'ROLE_TEACHER');
        $course = $this->createCourse('QA04DA'.$suffix);
        $old = $this->createCourse('QA04DB'.$suffix);
        $keep = $this->createCourse('QA04DC'.$suffix);
        $studentId = (int) $student->getId();
        $teacherId = (int) $teacher->getId();
        $courseId = (int) $course->getId();
        $oldId = (int) $old->getId();
        $keepId = (int) $keep->getId();
        $studentName = $student->getUsername();
        $teacherName = $teacher->getUsername();
        $this->seed($student, $old, STUDENT);
        $this->seed($student, $keep, COURSEMANAGER);
        $csv = self::HEADER.$studentName.','.$course->getCode().",5\n".$teacherName.','.$course->getCode().",1\n".$studentName.','.$keep->getCode().",5\n";
        $client->loginUser($admin);
        $settings = self::getContainer()->get(SettingsManager::class);
        $original = $settings->getSetting(self::SESSION_SETTING, true);

        try {
            $settings->updateSetting(self::SESSION_SETTING, 'false');
            $preview = $this->upload($client, $csv, true, true);
            self::assertResponseIsSuccessful();
            self::assertTrue($preview['validated']);
            self::assertSame(['add', 'add', 'existing', 'remove'], array_column($preview['results'], 'status'), json_encode($preview));
            self::assertSame(0, $this->countMemberships($studentId, $courseId));
            self::assertSame(1, $this->countMemberships($studentId, $oldId));
            $this->upload($client, $csv, true, true, 'apply', 'invalid');
            self::assertResponseStatusCodeSame(409);
            $this->upload($client, $csv, true, false, 'apply', $preview['token']);
            self::assertResponseStatusCodeSame(409);
            $this->upload($client, $csv."\n", true, true, 'apply', $preview['token']);
            self::assertResponseStatusCodeSame(409);
            self::assertSame(1, $this->countMemberships($studentId, $oldId));
            $result = $this->upload($client, $csv, true, true, 'apply', $preview['token']);
            self::assertResponseIsSuccessful();
            self::assertSame(['enrolled', 'enrolled', 'existing', 'removed'], array_column($result['results'], 'status'), json_encode($result));
            self::assertSame(STUDENT, (int) $this->connection()->fetchOne('SELECT status FROM course_rel_user WHERE user_id = ? AND c_id = ?', [$studentId, $courseId]));
            self::assertSame(COURSEMANAGER, (int) $this->connection()->fetchOne('SELECT status FROM course_rel_user WHERE user_id = ? AND c_id = ?', [$teacherId, $courseId]));
            self::assertSame(COURSEMANAGER, (int) $this->connection()->fetchOne('SELECT status FROM course_rel_user WHERE user_id = ? AND c_id = ?', [$studentId, $keepId]));
            self::assertSame(0, $this->countMemberships($studentId, $oldId));
            $this->upload($client, $csv, true, true, 'apply', $preview['token']);
            self::assertResponseStatusCodeSame(409);
            $again = $this->upload($client, $csv, true, false);
            self::assertResponseIsSuccessful();
            self::assertSame(['existing', 'existing', 'existing'], array_column($again['results'], 'status'));
        } finally {
            self::getContainer()->get(SettingsManager::class)->updateSetting(self::SESSION_SETTING, $original);
        }
    }

    public function testProtectedRelationsAndInvalidInput(): void
    {
        $client = self::createClient();
        $admin = $this->getAdmin();
        $main = $this->getAccessUrl();
        $suffix = bin2hex(random_bytes(4));
        $student = $this->createUser('qa04dprotect_'.$suffix, '', '', 'ROLE_STUDENT');
        $foreign = $this->createUser('qa04dforeign_'.$suffix, '', '', 'ROLE_STUDENT');
        $target = $this->createCourse('QA04DT'.$suffix);
        $shared = $this->createCourse('QA04DS'.$suffix);
        $special = $this->createCourse('QA04DH'.$suffix);
        $grouped = $this->createCourse('QA04DG'.$suffix);
        $sessionCourse = $this->createCourse('QA04DSE'.$suffix);
        $outside = $this->createCourse('QA04DF'.$suffix);
        $plain = $this->createCourse('QA04DP'.$suffix);
        $session = $this->createSession('qa04dsession_'.$suffix);
        $other = (new AccessUrl())->setUrl('https://qa04d-'.$suffix.'.example.org/')->setActive(1)->setCreator($admin)->setSuperior($main);
        self::getContainer()->get(AccessUrlRepository::class)->create($other);
        $shared->addAccessUrl($other);
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->flush();
        $group = $this->createGroup('qa04dgroup_'.$suffix, $grouped);
        $groupRelation = (new CGroupRelUser())->setStatus(1)->setUser($student)->setGroup($group)->setRole('member')->setCId((int) $grouped->getId());
        $em->persist($groupRelation);
        $em->flush();
        foreach ([$shared, $grouped, $sessionCourse, $outside, $plain] as $course) {
            $this->seed($student, $course, STUDENT);
        }
        $this->seed($student, $special, STUDENT, COURSE_RELATION_TYPE_RRHH);
        $connection = $this->connection();
        $connection->executeStatement('INSERT INTO session_rel_course (session_id, c_id, position, nbr_users) VALUES (?, ?, 0, 0)', [$session->getId(), $sessionCourse->getId()]);
        $connection->executeStatement('INSERT INTO session_rel_course_rel_user (session_id, c_id, user_id, status, visibility, legal_agreement, progress) VALUES (?, ?, ?, 0, 1, 0, 0)', [$session->getId(), $sessionCourse->getId(), $student->getId()]);
        $connection->executeStatement('DELETE FROM access_url_rel_course WHERE c_id = ?', [$outside->getId()]);
        $connection->executeStatement('DELETE FROM access_url_rel_user WHERE user_id = ?', [$foreign->getId()]);
        $studentId = (int) $student->getId();
        $targetId = (int) $target->getId();
        $plainId = (int) $plain->getId();
        $protectedIds = array_map(static fn (Course $course): int => (int) $course->getId(), [$shared, $special, $grouped, $sessionCourse, $outside]);
        $targetCode = $target->getCode();
        $outsideCode = $outside->getCode();
        $foreignName = $foreign->getUsername();
        $line = $student->getUsername().','.$targetCode;
        $csv = self::HEADER.$line.",5\n";
        $client->loginUser($admin);
        $settings = self::getContainer()->get(SettingsManager::class);
        $original = $settings->getSetting(self::SESSION_SETTING, true);

        try {
            $settings->updateSetting(self::SESSION_SETTING, 'false');
            $plan = $this->upload($client, $csv, true, true);
            self::assertResponseIsSuccessful();
            self::assertTrue($plan['validated']);
            self::assertCount(4, array_filter($plan['results'], static fn (array $row): bool => 'skipped' === $row['status']), json_encode($plan));
            self::assertSame([$plainId], array_column(array_filter($plan['results'], static fn (array $row): bool => 'remove' === $row['status']), 'courseId'));
            self::assertNotContains($outsideCode, array_column($plan['results'], 'course'));
            self::getContainer()->get(SettingsManager::class)->updateSetting(self::SESSION_SETTING, 'true');
            $this->upload($client, $csv, true, true, 'apply', $plan['token']);
            self::assertResponseStatusCodeSame(409);
            $protected = $this->upload($client, $csv, true, true);
            self::assertResponseIsSuccessful();
            self::assertNotContains('remove', array_column($protected['results'], 'status'));
            self::getContainer()->get(SettingsManager::class)->updateSetting(self::SESSION_SETTING, 'false');
            foreach ([$csv.$line.",1\n", $csv.$foreignName.','.$targetCode.",5\n", $csv.$student->getUsername().','.$outsideCode.",5\n", self::HEADER.$line.",9\n"] as $invalid) {
                $data = $this->upload($client, $invalid, true, true);
                self::assertResponseIsSuccessful();
                self::assertFalse($data['validated']);
                self::assertArrayNotHasKey('token', $data);
            }
            self::assertSame(0, $this->countMemberships($studentId, $targetId));
            self::assertSame(1, $this->countMemberships($studentId, $plainId));
            $fresh = $this->upload($client, $csv, true, true);
            self::assertResponseIsSuccessful();
            $result = $this->upload($client, $csv, true, true, 'apply', $fresh['token']);
            self::assertResponseIsSuccessful();
            self::assertContains('enrolled', array_column($result['results'], 'status'));
            self::assertContains('removed', array_column($result['results'], 'status'));
            self::assertSame(0, $this->countMemberships($studentId, $plainId));
            foreach ($protectedIds as $protectedId) {
                self::assertSame(1, $this->countMemberships($studentId, $protectedId));
            }
            $this->upload($client, $csv, true, true, 'preview', '', 'cross-site');
            self::assertResponseStatusCodeSame(403);
            $client->loginUser(self::getContainer()->get(EntityManagerInterface::class)->find(User::class, $studentId));
            $this->upload($client, $csv, true, true);
            self::assertResponseStatusCodeSame(403);
        } finally {
            self::getContainer()->get(SettingsManager::class)->updateSetting(self::SESSION_SETTING, $original);
        }
    }

    public function testCapacitySkipsOnlyExcessRowsAndProtectsTheirExistingEnrollments(): void
    {
        $client = self::createClient();
        $admin = $this->getAdmin();
        $suffix = bin2hex(random_bytes(4));
        $first = $this->createUser('qa04dlimit1_'.$suffix, '', '', 'ROLE_STUDENT');
        $second = $this->createUser('qa04dlimit2_'.$suffix, '', '', 'ROLE_STUDENT');
        $target = $this->createCourse('QA04DL'.$suffix);
        $old = $this->createCourse('QA04DLO'.$suffix);
        $this->seed($second, $old, STUDENT);
        $csv = self::HEADER.$first->getUsername().','.$target->getCode().",5\n".$second->getUsername().','.$target->getCode().",5\n";
        $settings = self::getContainer()->get(SettingsManager::class);
        $original = $settings->getSetting(self::LIMIT, true);
        $client->loginUser($admin);

        try {
            $settings->updateSetting(self::LIMIT, '1');
            $plan = $this->upload($client, $csv, true, true);
            self::assertResponseIsSuccessful();
            self::assertSame(['add', 'skipped', 'skipped'], array_column($plan['results'], 'status'), json_encode($plan));
            self::assertSame('Course enrollment limit reached.', $plan['results'][1]['message']);
            self::assertSame('Removal skipped because a requested enrollment is blocked.', $plan['results'][2]['message']);
        } finally {
            self::getContainer()->get(SettingsManager::class)->updateSetting(self::LIMIT, $original);
        }
    }

    private function upload(KernelBrowser $client, string $csv, bool $subscribe, bool $unsubscribe, string $mode = 'preview', string $token = '', string $site = 'same-origin'): array
    {
        $path = tempnam(sys_get_temp_dir(), 'qa-course-user-import-');
        self::assertIsString($path);

        try {
            file_put_contents($path, $csv);
            $client->request('POST', rtrim($this->getAccessUrl()->getUrl(), '/').self::ENDPOINT, [
                'subscribe' => $subscribe ? '1' : '0', 'unsubscribe' => $unsubscribe ? '1' : '0', 'mode' => $mode, 'token' => $token,
            ], ['import_file' => new UploadedFile($path, 'enrollment.csv', 'text/csv', null, true)], ['HTTP_SEC_FETCH_SITE' => $site, 'HTTP_ACCEPT' => 'application/json']);

            return json_decode((string) $client->getResponse()->getContent(), true) ?? [];
        } finally {
            unlink($path);
        }
    }

    private function connection(): Connection
    {
        return self::getContainer()->get(EntityManagerInterface::class)->getConnection();
    }

    private function seed(User $user, Course $course, int $status, int $relationType = 0): void
    {
        $this->connection()->executeStatement('INSERT INTO course_rel_user (user_id, c_id, relation_type, status, is_tutor, sort, user_course_cat, legal_agreement, progress) VALUES (?, ?, ?, ?, 0, 0, 0, 0, 0)', [$user->getId(), $course->getId(), $relationType, $status]);
    }

    private function countMemberships(int $userId, int $courseId): int
    {
        return (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM course_rel_user WHERE user_id = ? AND c_id = ?', [$userId, $courseId]);
    }
}
