<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Api;

use ApiPlatform\Symfony\Bundle\Test\Client;
use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\GradebookCategory;
use Chamilo\CoreBundle\Entity\GradebookCertificate;
use Chamilo\CoreBundle\Entity\GradebookEvaluation;
use Chamilo\CoreBundle\Entity\GradebookResult;
use Chamilo\CoreBundle\Entity\GradebookScoreLog;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Repository\Node\CourseRepository;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * Two ways a score gets into the gradebook without the teacher typing it: a learner asking the
 * platform to register their achievement, and a teacher importing a CSV of results.
 *
 * Both write grades, so the tests pin who may call them, that the whole CSV is validated before any
 * row is stored, and that a learner can only ever register their own score.
 */
final class GradebookAchievementImportApiTest extends AbstractApiTest
{
    use ChamiloTestTrait;
    use GradebookApiTestTrait;

    /**
     * Course with an evaluation out of 20 (worth 100) where s1 scored 15 (75%) and s2 scored 10 (50%).
     *
     * @return array{course: Course, teacher: User, s1: User, s2: User, s3: User, outsider: User, client: Client, rootId: int, evaluationId: int}
     */
    private function bootstrap(string $suffix, bool $withScores = true): array
    {
        /** @var CourseRepository $courseRepo */
        $courseRepo = self::getContainer()->get(CourseRepository::class);

        $course = $this->createCourse('Gb Imp '.$suffix);
        $course->setVisibility(Course::REGISTERED);
        $otherCourse = $this->createCourse('Gb Imp Other '.$suffix);
        $otherCourse->setVisibility(Course::REGISTERED);

        $teacher = $this->createUser('gb_imp_teacher_'.$suffix);
        $s1 = $this->createUser('gb_imp_s1_'.$suffix);
        $s2 = $this->createUser('gb_imp_s2_'.$suffix);
        $s3 = $this->createUser('gb_imp_s3_'.$suffix);
        $outsider = $this->createUser('gb_imp_outsider_'.$suffix);
        $course->addUserAsTeacher($teacher);
        foreach ([$s1, $s2, $s3] as $student) {
            $course->addUserAsStudent($student);
        }
        $otherCourse->addUserAsStudent($outsider);
        $courseRepo->update($course);
        $courseRepo->update($otherCourse);

        $client = $this->gbClient($teacher);
        $rootId = $this->gbInitialize($client, $course);
        $evaluationId = $this->gbPost($client, '/api/gradebook/evaluations/action', $course, [
            'action' => 'create',
            'categoryId' => $rootId,
            'title' => 'Midterm',
            'weight' => 100,
            'maxScore' => 20,
            'submittedCsrfToken' => $this->gbGet($client, '/api/gradebook/overview', $course)['evaluationCsrfToken'],
        ])['evaluationId'];
        if ($withScores) {
            $this->gbPost($client, '/api/gradebook/evaluation-results/action', $course, [
                'action' => 'save_scores',
                'evaluationId' => $evaluationId,
                'scores' => [(int) $s1->getId() => 15, (int) $s2->getId() => 10],
                'submittedCsrfToken' => $this->gbGet($client, '/api/gradebook/evaluation-results', $course, ['evaluationId' => $evaluationId])['csrfToken'],
            ]);
            $this->assertResponseIsSuccessful();
        }

        // A new gradebook starts hidden from learners; they can only register an achievement in a visible one.
        $em = $this->getEntityManager();
        $em->getRepository(GradebookCategory::class)->find($rootId)->setVisible(true);
        $em->flush();

        return [
            'course' => $course,
            'teacher' => $teacher,
            's1' => $s1,
            's2' => $s2,
            's3' => $s3,
            'outsider' => $outsider,
            'client' => $client,
            'rootId' => $rootId,
            'evaluationId' => $evaluationId,
        ];
    }

    private function setCategory(array $ctx, callable $change): void
    {
        $em = $this->getEntityManager();
        $change($em->getRepository(GradebookCategory::class)->find($ctx['rootId']));
        $em->flush();
    }

    // ---------------------------------------------------------------- achievements/sync

    /**
     * @param array<string, mixed> $payload
     *
     * @return array<string, mixed>
     */
    private function sync(array $ctx, Client $client, array $payload = [], ?string $token = null): array
    {
        $token ??= $this->gbGet($client, '/api/gradebook/overview', $ctx['course'])['achievementCsrfToken'];

        return $this->gbPost($client, '/api/gradebook/achievements/sync', $ctx['course'], $payload + ['submittedCsrfToken' => $token]);
    }

    public function testLearnerRegistersTheirCurrentScoreWhenNoCertificateIsAtStake(): void
    {
        $ctx = $this->bootstrap('sync');
        $this->setCategory($ctx, static fn (GradebookCategory $c) => $c->setGenerateCertificates(false));

        $data = $this->sync($ctx, $this->gbClient($ctx['s1']));

        $this->assertResponseIsSuccessful();
        $this->assertTrue($data['scoreRegistered']);
        $this->assertFalse($data['certificateGenerated']);
        $logs = $this->getEntityManager()->getRepository(GradebookScoreLog::class)->findBy(['user' => $this->getUser($ctx['s1']->getUsername())]);
        $this->assertCount(1, $logs);
        $this->assertEquals(75, $logs[0]->getScore());
    }

    public function testLearnerBelowTheMinimumScoreGetsTheReasonAndNoCertificate(): void
    {
        $ctx = $this->bootstrap('sync_below');
        $this->setCategory($ctx, static fn (GradebookCategory $c) => $c->setGenerateCertificates(true)->setCertifMinScore(90));

        $data = $this->sync($ctx, $this->gbClient($ctx['s1']));

        $this->assertResponseIsSuccessful();
        $this->assertFalse($data['eligible']);
        $this->assertTrue($data['scoreRegistered']);
        $this->assertFalse($data['certificateGenerated']);
        $this->assertNotSame('', $data['message']);
        $this->assertSame(0, $this->getEntityManager()->getRepository(GradebookCertificate::class)->count([]));
    }

    public function testLearnerWithACertificateAlreadyIssuedGetsItBackWithoutANewOne(): void
    {
        $ctx = $this->bootstrap('sync_existing');
        $this->setCategory($ctx, static fn (GradebookCategory $c) => $c->setGenerateCertificates(true)->setCertifMinScore(50));
        $em = $this->getEntityManager();
        $em->persist(
            (new GradebookCertificate())
                ->setCategory($em->getRepository(GradebookCategory::class)->find($ctx['rootId']))
                ->setUser($this->getUser($ctx['s1']->getUsername()))
                ->setScoreCertificate(75)
                ->setCreator($this->getUser($ctx['s1']->getUsername()))
        );
        $em->flush();

        $data = $this->sync($ctx, $this->gbClient($ctx['s1']));

        $this->assertResponseIsSuccessful();
        $this->assertTrue($data['eligible']);
        $this->assertFalse($data['certificateGenerated'], 'A certificate that exists is not issued again.');
        $this->assertSame(1, $em->getRepository(GradebookCertificate::class)->count([]));
    }

    public function testOnlyLearnersCanRegisterAnAchievement(): void
    {
        $ctx = $this->bootstrap('sync_roles');
        $learnerToken = $this->gbGet($this->gbClient($ctx['s1']), '/api/gradebook/overview', $ctx['course'])['achievementCsrfToken'];

        $this->sync($ctx, $ctx['client'], [], $learnerToken);
        $this->assertResponseStatusCodeSame(403, 'A teacher has no achievement to register.');

        $this->sync($ctx, $this->gbClient($ctx['outsider']), [], $learnerToken);
        $this->assertResponseStatusCodeSame(403);

        $this->assertSame(0, $this->getEntityManager()->getRepository(GradebookScoreLog::class)->count([]));
    }

    public function testAchievementWithAnInvalidTokenOrAHiddenCategoryIsRejected(): void
    {
        $ctx = $this->bootstrap('sync_invalid');
        $learner = $this->gbClient($ctx['s1']);

        $this->sync($ctx, $learner, [], 'forged');
        $this->assertResponseStatusCodeSame(403);

        $unit = $this->gbPost($ctx['client'], '/api/gradebook/categories/action', $ctx['course'], [
            'action' => 'create',
            'title' => 'Unit',
            'weight' => 10,
            'visible' => false,
            'submittedCsrfToken' => $this->gbGet($ctx['client'], '/api/gradebook/overview', $ctx['course'])['csrfToken'],
        ]);
        $this->assertResponseIsSuccessful();
        $this->sync($ctx, $learner, ['categoryId' => $unit['categoryId']]);
        $this->assertResponseStatusCodeSame(404, 'A hidden category is not disclosed to learners.');

        $this->assertSame(0, $this->getEntityManager()->getRepository(GradebookScoreLog::class)->count([]));
    }

    /**
     * A new Gradebook is stored as not visible, and nothing in the page can change that.
     */
    public function testAchievementIsRegisteredInAGradebookAsItIsCreated(): void
    {
        $ctx = $this->bootstrap('sync_root');
        $this->setCategory($ctx, static fn (GradebookCategory $c) => $c->setVisible(false));

        $data = $this->sync($ctx, $this->gbClient($ctx['s1']));

        $this->assertResponseIsSuccessful();
        $this->assertTrue($data['scoreRegistered']);
    }

    // ---------------------------------------------------------------- evaluation-results/import

    private function csv(string $content, string $extension = 'csv'): UploadedFile
    {
        $path = sys_get_temp_dir().'/gb_import_'.uniqid().'.'.$extension;
        file_put_contents($path, $content);

        return new UploadedFile($path, basename($path), 'text/csv', null, true);
    }

    /**
     * @param array<string, string> $parameters
     *
     * @return array<string, mixed>
     */
    private function import(array $ctx, ?UploadedFile $file, array $parameters = [], ?string $token = null, ?Client $client = null): array
    {
        $client ??= $ctx['client'];
        $token ??= $this->gbGet($client, '/api/gradebook/evaluation-results', $ctx['course'], ['evaluationId' => $ctx['evaluationId']])['importCsrfToken'];

        $this->gbSelectClient($client);

        return $client->request('POST', '/api/gradebook/evaluation-results/import'.$this->gbQuery($ctx['course']), [
            'headers' => ['Accept' => 'application/json', 'Content-Type' => 'multipart/form-data'],
            'extra' => [
                'parameters' => $parameters + ['evaluationId' => (string) $ctx['evaluationId'], 'submittedCsrfToken' => $token],
                'files' => null === $file ? [] : ['file' => $file],
            ],
        ])->toArray(false);
    }

    private function line(User $user, string $score): string
    {
        return $user->getUsername().';'.$user->getLastname().';'.$user->getFirstname().';;'.$score;
    }

    private function header(): string
    {
        return "username;lastname;firstname;official_code;score\n";
    }

    /**
     * @return array<string, float|null> username => score
     */
    private function storedScores(array $ctx): array
    {
        $em = $this->getEntityManager();
        $em->clear();
        $scores = [];
        foreach ($em->getRepository(GradebookResult::class)->findBy(['evaluation' => $ctx['evaluationId']]) as $result) {
            $scores[$result->getUser()->getUsername()] = $result->getScore();
        }

        return $scores;
    }

    public function testTeacherImportsScoresForLearnersWithoutAResultYet(): void
    {
        $ctx = $this->bootstrap('import', false);

        $data = $this->import($ctx, $this->csv($this->header().$this->line($ctx['s1'], '12')."\n".$this->line($ctx['s2'], '7')."\n"));

        $this->assertResponseIsSuccessful();
        $this->assertSame(2, $data['addedCount']);
        $this->assertSame(0, $data['overwrittenCount']);
        $this->assertEquals([$ctx['s1']->getUsername() => 12.0, $ctx['s2']->getUsername() => 7.0], $this->storedScores($ctx));
    }

    public function testExistingScoresAreOnlyReplacedWhenOverwriteIsRequested(): void
    {
        $ctx = $this->bootstrap('import_overwrite');
        $csv = $this->header().$this->line($ctx['s1'], '18')."\n".$this->line($ctx['s2'], '10')."\n";

        $this->import($ctx, $this->csv($csv));
        $this->assertResponseStatusCodeSame(400);
        $this->assertEquals(15.0, $this->storedScores($ctx)[$ctx['s1']->getUsername()], 'Nothing changes without overwrite.');

        $data = $this->import($ctx, $this->csv($csv), ['overwrite' => '1']);
        $this->assertResponseIsSuccessful();
        $this->assertSame(1, $data['overwrittenCount']);
        $this->assertSame(1, $data['unchangedCount'], 'The score that already matches is left alone.');
        $this->assertEquals(18.0, $this->storedScores($ctx)[$ctx['s1']->getUsername()]);
    }

    public function testImportCanSkipTheIdentityColumnsWhenIgnoringErrors(): void
    {
        $ctx = $this->bootstrap('import_lenient', false);

        $this->import($ctx, $this->csv("username;score\n".$ctx['s1']->getUsername().";9\n"));
        $this->assertResponseStatusCodeSame(400, 'Without ignoreErrors the identity columns are mandatory.');

        $this->import($ctx, $this->csv("username;score\n".$ctx['s1']->getUsername().";9\n"), ['ignoreErrors' => '1']);
        $this->assertResponseIsSuccessful();
        $this->assertEquals([$ctx['s1']->getUsername() => 9.0], $this->storedScores($ctx));
    }

    /**
     * @param callable(array<string, mixed>, GradebookAchievementImportApiTest): string $csv
     */
    #[DataProvider('invalidCsvFiles')]
    public function testAFaultyCsvIsRejectedAsAWholeAndStoresNothing(callable $csv): void
    {
        $ctx = $this->bootstrap('badcsv'.dechex(crc32(uniqid())), false);

        $this->import($ctx, $this->csv($csv($ctx, $this)));

        $this->assertResponseStatusCodeSame(400);
        $this->assertSame([], $this->storedScores($ctx), 'A valid first row must not survive an invalid second one.');
    }

    /**
     * @return iterable<string, array{0: callable}>
     */
    public static function invalidCsvFiles(): iterable
    {
        yield 'score above the maximum' => [static fn (array $c, self $t): string => $t->header().$t->line($c['s1'], '12')."\n".$t->line($c['s2'], '21')."\n"];

        yield 'negative score' => [static fn (array $c, self $t): string => $t->header().$t->line($c['s1'], '-1')."\n"];

        yield 'non numeric score' => [static fn (array $c, self $t): string => $t->header().$t->line($c['s1'], 'lots')."\n"];

        yield 'learner listed twice' => [static fn (array $c, self $t): string => $t->header().$t->line($c['s1'], '5')."\n".$t->line($c['s1'], '6')."\n"];

        yield 'learner outside the course' => [static fn (array $c, self $t): string => $t->header().$c['outsider']->getUsername().";x;x;;5\n"];

        yield 'identity does not match' => [static fn (array $c, self $t): string => $t->header().$c['s1']->getUsername().";Wrong;Name;;5\n"];

        yield 'no username column' => [static fn (array $c, self $t): string => "lastname;score\nx;5\n"];

        yield 'header only' => [static fn (array $c, self $t): string => $t->header()];

        yield 'more values than the header' => [static fn (array $c, self $t): string => $t->header().$t->line($c['s1'], '5').";extra;more\n"];
    }

    public function testOnlyCsvOrTextFilesAreAccepted(): void
    {
        $ctx = $this->bootstrap('import_ext', false);

        $this->import($ctx, $this->csv($this->header().$this->line($ctx['s1'], '5')."\n", 'php'));
        $this->assertResponseStatusCodeSame(400);

        $this->import($ctx, null);
        $this->assertResponseStatusCodeSame(400, 'The file is required.');

        $this->assertSame([], $this->storedScores($ctx));
    }

    public function testImportIsClosedToLearnersForgedTokensAndLockedEvaluations(): void
    {
        $ctx = $this->bootstrap('import_denied', false);
        $file = fn (): UploadedFile => $this->csv($this->header().$this->line($ctx['s1'], '5')."\n");

        $this->import($ctx, $file(), [], 'x', $this->gbClient($ctx['s1']));
        $this->assertResponseStatusCodeSame(403, 'A learner cannot import results.');

        $this->import($ctx, $file(), [], 'forged');
        $this->assertResponseStatusCodeSame(403);

        $token = $this->gbGet($ctx['client'], '/api/gradebook/evaluation-results', $ctx['course'], ['evaluationId' => $ctx['evaluationId']])['importCsrfToken'];
        $em = $this->getEntityManager();
        $em->getRepository(GradebookEvaluation::class)->find($ctx['evaluationId'])->setLocked(1);
        $em->flush();
        $this->import($ctx, $file(), [], $token);
        $this->assertResponseStatusCodeSame(403, 'A locked evaluation cannot be imported into.');

        $this->assertSame([], $this->storedScores($ctx));
    }
}
