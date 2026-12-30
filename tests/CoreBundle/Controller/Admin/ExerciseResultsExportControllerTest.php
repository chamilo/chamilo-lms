<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Controller\Admin;

use Chamilo\CoreBundle\Entity\AccessUrl;
use Chamilo\CoreBundle\Entity\ResourceLink;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\TrackEAttempt;
use Chamilo\CoreBundle\Entity\TrackEExercise;
use Chamilo\CoreBundle\Repository\Node\AccessUrlRepository;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\CourseBundle\Entity\CQuiz;
use Chamilo\CourseBundle\Entity\CQuizQuestion;
use Chamilo\CourseBundle\Entity\CQuizRelQuestion;
use Chamilo\CourseBundle\Repository\CQuizQuestionRepository;
use Chamilo\CourseBundle\Repository\CQuizRepository;
use Chamilo\Tests\ChamiloTestTrait;
use DateTime;
use DateTimeZone;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use ZipArchive;

use const JSON_THROW_ON_ERROR;
use const PHP_URL_HOST;
use const PHP_URL_SCHEME;

final class ExerciseResultsExportControllerTest extends WebTestCase
{
    use ChamiloTestTrait;

    public function testExportIsFilteredByContextAndDateAndDoesNotChangeAttempts(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $em = $this->getEntityManager();
        $db = $em->getConnection();
        $portal = $this->getAccessUrl();
        $settings = self::getContainer()->get(SettingsManager::class);
        $careerSetting = 'session.allow_session_admin_read_careers';
        $allSessionsSetting = 'session.allow_session_admins_to_manage_all_sessions';
        $originalCareer = $settings->getSetting($careerSetting, true);
        $originalAllSessions = $settings->getSetting($allSessionsSetting, true);
        $server = ['HTTP_ACCEPT' => 'application/json', 'HTTP_SEC_FETCH_SITE' => 'same-origin', 'CONTENT_TYPE' => 'application/json'];
        if (parse_url($portal->getUrl(), PHP_URL_HOST)) {
            $server['HTTP_HOST'] = parse_url($portal->getUrl(), PHP_URL_HOST);
            if ('https' === parse_url($portal->getUrl(), PHP_URL_SCHEME)) {
                $server['HTTPS'] = 'on';
            }
        }
        $base = '/admin/exercise-results-export-data';
        $suffix = bin2hex(random_bytes(4));
        $request = static function (string $method, string $path, ?array $payload = null, array $headers = []) use ($client, $base, $server): array {
            $client->request($method, $base.$path.(str_contains($path, '?') ? '&' : '?').'cid=0&sid=0&gid=0', [], [], array_replace($server, $headers), null === $payload ? null : json_encode($payload, JSON_THROW_ON_ERROR));
            $content = $client->getInternalResponse()->getContent();

            return json_decode($content, true) ?? [];
        };
        $db->beginTransaction();

        try {
            $settings->updateSetting($careerSetting, 'true');
            $settings->updateSetting($allSessionsSetting, 'false');
            $admin = $this->getAdmin();
            $learner = $this->createUser('qa05exportlearner'.$suffix, '', '', 'ROLE_STUDENT');
            $manager = $this->createUser('qa05exportmanager'.$suffix, '', '', 'ROLE_SESSION_MANAGER');
            $course = $this->createCourse('QA05 export '.$suffix);
            $otherCourse = $this->createCourse('QA05 other course '.$suffix);
            $course->addUserAsStudent($learner);
            $session = $this->createSession('QA05 export session '.$suffix);
            $session->addCourse($course)->addSessionAdmin($manager);
            $other = $this->createSession('QA05 other session '.$suffix);
            $other->addCourse($course);
            $foreignPortal = (new AccessUrl())->setUrl('https://qa05-export-'.$suffix.'.example.org/')->setActive(1)->setCreator($admin)->setSuperior($portal);
            self::getContainer()->get(AccessUrlRepository::class)->create($foreignPortal);
            $foreignSession = (new Session())->setTitle('QA05 foreign session '.$suffix)->addAccessUrl($foreignPortal)->addCourse($course);
            $em->persist($foreignSession);
            $em->persist($session);
            $em->persist($other);
            $em->flush();

            $quiz = (new CQuiz())->setTitle('QA05 export test '.$suffix)->setDescription('Administrative export fixture')->setCreator($admin)->setParent($course)->addCourseLink($course, null, null, ResourceLink::VISIBILITY_PUBLISHED);
            self::getContainer()->get(CQuizRepository::class)->create($quiz);
            $question = (new CQuizQuestion())->setQuestion('Explain how a database works.')->setType(5)->setLevel(1)->setPosition(1)->setExtra('')->setPonderation(10.0)->setCreator($admin)->setParent($course)->addCourseLink($course);
            self::getContainer()->get(CQuizQuestionRepository::class)->create($question);
            $em->persist((new CQuizRelQuestion())->setQuiz($quiz)->setQuestion($question)->setQuestionOrder(1));
            $quizId = (int) $quiz->getIid();
            $courseId = (int) $course->getId();
            $sessionId = (int) $session->getId();
            $attempts = [];
            foreach ([[null, 'completed', '2025-01-01 09:00:00'], [null, 'incomplete', '2025-01-02 09:00:00'], [$session, 'completed', '2025-01-03 09:00:00'], [$other, 'completed', '2025-01-04 09:00:00']] as [$attemptSession, $status, $date]) {
                $attempt = (new TrackEExercise())->setUser($learner)->setCourse($course)->setQuiz($quiz)->setSession($attemptSession)
                    ->setDataTracking((string) $question->getIid())->setStatus($status)->setScore(3.0)->setMaxScore(10.0)->setUserIp('127.0.0.1')->setOrigLpId(0)->setOrigLpItemId(0)->setOrigLpItemViewId(0)
                    ->setStartDate(new DateTime($date, new DateTimeZone('UTC')))->setExeDate(new DateTime($date, new DateTimeZone('UTC')))
                ;
                $em->persist($attempt);
                $em->persist((new TrackEAttempt())->setTrackEExercise($attempt)->setUser($learner)->setQuestionId((int) $question->getIid())->setAnswer('A database stores structured data.')->setPosition(0)->setMarks(3.0)->setTeacherComment('QA feedback')->setTms(new DateTime($date, new DateTimeZone('UTC')))->setSecondsSpent(0));
                $attempts[] = $attempt;
            }
            $em->flush();
            $ids = array_map(static fn (TrackEExercise $attempt): int => $attempt->getExeId(), $attempts);
            $before = $db->fetchAllAssociative('SELECT * FROM track_e_exercises WHERE exe_exo_id = ? ORDER BY exe_id', [$quizId]);
            $answerBefore = $db->fetchAllAssociative('SELECT * FROM track_e_attempt WHERE exe_id = ? ORDER BY id', [$ids[0]]);
            $payload = ['sessionId' => 0, 'courseId' => $courseId, 'exerciseId' => $quizId, 'startDate' => '', 'endDate' => ''];

            $client->loginUser($admin);
            $data = $request('GET', '/sessions');
            self::assertResponseIsSuccessful();
            self::assertContains($sessionId, array_column($data['items'], 'value'));
            self::assertNotContains((int) $foreignSession->getId(), array_column($data['items'], 'value'));
            $data = $request('GET', '/courses?sessionId='.$sessionId);
            self::assertResponseIsSuccessful();
            self::assertSame([$courseId], array_column($data['items'], 'value'));
            $data = $request('GET', '/exercises?sessionId=0&courseId='.$courseId);
            self::assertResponseIsSuccessful();
            self::assertContains($quizId, array_column($data['items'], 'value'));
            $request('POST', '/download', $payload, ['HTTP_SEC_FETCH_SITE' => 'cross-site', 'HTTP_ORIGIN' => 'https://untrusted.example']);
            self::assertResponseStatusCodeSame(403);
            $request('POST', '/download', array_replace($payload, ['courseId' => (int) $otherCourse->getId()]));
            self::assertResponseStatusCodeSame(403);
            $request('POST', '/download', array_replace($payload, ['sessionId' => (int) $foreignSession->getId()]));
            self::assertResponseStatusCodeSame(403);
            $request('POST', '/download', array_replace($payload, ['startDate' => '2025-02-31T00:00']));
            self::assertResponseStatusCodeSame(422);
            $request('POST', '/download', array_replace($payload, ['startDate' => '2025-01-03T00:00', 'endDate' => '2025-01-01T00:00']));
            self::assertResponseStatusCodeSame(422);
            $none = $request('POST', '/download', array_replace($payload, ['startDate' => '2025-01-05T00:00']));
            self::assertResponseStatusCodeSame(422);
            self::assertSame('No result found for export in this test.', $none['error']);
            $request('POST', '/download', $payload);
            $this->assertArchive($client, [$ids[0], $ids[1]]);
            $request('POST', '/download', array_replace($payload, ['startDate' => '2025-01-01T00:00', 'endDate' => '2025-01-01T23:59:59']));
            $this->assertArchive($client, [$ids[0]]);
            $request('POST', '/download', array_replace($payload, ['sessionId' => $sessionId]));
            $this->assertArchive($client, [$ids[2]]);

            $client->loginUser($manager);
            $data = $request('GET', '/sessions');
            self::assertResponseIsSuccessful();
            self::assertContains($sessionId, array_column($data['items'], 'value'));
            self::assertNotContains((int) $other->getId(), array_column($data['items'], 'value'));
            $request('POST', '/download', $payload);
            self::assertResponseStatusCodeSame(403);
            $request('POST', '/download', array_replace($payload, ['sessionId' => (int) $other->getId()]));
            self::assertResponseStatusCodeSame(403);
            $request('POST', '/download', array_replace($payload, ['sessionId' => $sessionId]));
            $this->assertArchive($client, [$ids[2]]);
            $settings->updateSetting($careerSetting, 'false');
            $request('GET', '/sessions');
            self::assertResponseStatusCodeSame(403);

            $client->loginUser($learner);
            $request('GET', '/sessions');
            self::assertResponseStatusCodeSame(403);
            $request('POST', '/download', $payload);
            self::assertResponseStatusCodeSame(403);
            self::assertSame($before, $db->fetchAllAssociative('SELECT * FROM track_e_exercises WHERE exe_exo_id = ? ORDER BY exe_id', [$quizId]));
            self::assertSame($answerBefore, $db->fetchAllAssociative('SELECT * FROM track_e_attempt WHERE exe_id = ? ORDER BY id', [$ids[0]]));
        } finally {
            $settings->updateSetting($careerSetting, $originalCareer);
            $settings->updateSetting($allSessionsSetting, $originalAllSessions);
            if ($db->isTransactionActive()) {
                $db->rollBack();
            }
        }
    }

    private function assertArchive(KernelBrowser $client, array $expectedIds): void
    {
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Content-Type', 'application/zip');
        $path = tempnam(sys_get_temp_dir(), 'qa-exercise-zip-');
        self::assertNotFalse($path);
        $zip = new ZipArchive();

        try {
            file_put_contents($path, $client->getInternalResponse()->getContent());
            self::assertTrue(true === $zip->open($path));
            $ids = [];
            for ($index = 0; $index < $zip->numFiles; ++$index) {
                $name = (string) $zip->getNameIndex($index);
                self::assertSame(1, preg_match('/^attempt-(\d+)-[^\/]+\.pdf$/D', $name, $match));
                $ids[] = (int) $match[1];
                self::assertStringStartsWith('%PDF-', (string) $zip->getFromIndex($index));
            }
            $zip->close();
            sort($ids);
            sort($expectedIds);
            self::assertSame($expectedIds, $ids);
        } finally {
            unlink($path);
        }
    }
}
