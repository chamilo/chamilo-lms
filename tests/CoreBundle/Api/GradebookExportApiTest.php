<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Api;

use ApiPlatform\Symfony\Bundle\Test\Client;
use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\GradebookEvaluation;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Repository\Node\CourseRepository;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Gradebook exports hand real learner data out of the platform as files, so the tests pin which
 * scope can be downloaded in which format, who may download it, and that a hostile name cannot turn a
 * CSV cell into a spreadsheet formula.
 */
final class GradebookExportApiTest extends AbstractApiTest
{
    use ChamiloTestTrait;
    use GradebookApiTestTrait;

    /**
     * Course with an evaluation out of 20 where s1 scored 15 and s2 scored 10. s1's last name is a
     * spreadsheet formula.
     *
     * @return array{course: Course, teacher: User, s1: User, s2: User, outsider: User, client: Client, evaluationId: int}
     */
    private function bootstrap(string $suffix): array
    {
        /** @var CourseRepository $courseRepo */
        $courseRepo = self::getContainer()->get(CourseRepository::class);

        $course = $this->createCourse('Gb Exp '.$suffix);
        $course->setVisibility(Course::REGISTERED);
        $otherCourse = $this->createCourse('Gb Exp Other '.$suffix);
        $otherCourse->setVisibility(Course::REGISTERED);

        $teacher = $this->createUser('gb_exp_teacher_'.$suffix);
        $s1 = $this->createUser('gb_exp_s1_'.$suffix);
        $s1->setLastname('=HYPERLINK("http://evil.example")');
        $s2 = $this->createUser('gb_exp_s2_'.$suffix);
        $outsider = $this->createUser('gb_exp_outsider_'.$suffix);
        $course->addUserAsTeacher($teacher);
        $course->addUserAsStudent($s1);
        $course->addUserAsStudent($s2);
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
        $this->gbPost($client, '/api/gradebook/evaluation-results/action', $course, [
            'action' => 'save_scores',
            'evaluationId' => $evaluationId,
            'scores' => [(int) $s1->getId() => 15, (int) $s2->getId() => 10],
            'submittedCsrfToken' => $this->gbGet($client, '/api/gradebook/evaluation-results', $course, ['evaluationId' => $evaluationId])['csrfToken'],
        ]);
        $this->assertResponseIsSuccessful();

        return [
            'course' => $course,
            'teacher' => $teacher,
            's1' => $s1,
            's2' => $s2,
            'outsider' => $outsider,
            'client' => $client,
            'evaluationId' => $evaluationId,
        ];
    }

    /**
     * @param array<string, mixed> $extra
     *
     * @return array{status: int, headers: array<string, list<string>>, body: string}
     */
    private function download(Client $client, Course $course, string $scope, string $format, array $extra = []): array
    {
        $this->gbSelectClient($client);
        $response = $client->request('GET', '/api/gradebook/export/'.$scope.'.'.$format.$this->gbQuery($course, $extra));

        return [
            'status' => $response->getStatusCode(),
            'headers' => $response->getHeaders(false),
            'body' => $response->getContent(false),
        ];
    }

    #[DataProvider('flatFormats')]
    public function testTeacherDownloadsTheListViewInEveryFormat(string $format, string $mime, string $prefix, string $extension): void
    {
        $ctx = $this->bootstrap('flat'.$format);

        $file = $this->download($ctx['client'], $ctx['course'], 'flat', $format);

        $this->assertSame(200, $file['status']);
        $this->assertStringContainsString($mime, $file['headers']['content-type'][0]);
        $this->assertStringContainsString('attachment', $file['headers']['content-disposition'][0]);
        $this->assertStringContainsString($extension, $file['headers']['content-disposition'][0]);
        $this->assertSame('nosniff', $file['headers']['x-content-type-options'][0]);
        $this->assertNotSame('', $file['body']);
        match ($format) {
            'pdf' => $this->assertStringStartsWith('%PDF', $file['body']),
            'docx' => $this->assertStringStartsWith('PK', $file['body'], 'A docx is a zip archive.'),
            default => null,
        };
    }

    /**
     * @return iterable<string, array{0: string, 1: string, 2: string, 3: string}>
     */
    public static function flatFormats(): iterable
    {
        yield 'csv' => ['csv', 'text/csv', 'gradebook-results-', '.csv'];

        yield 'xls' => ['xls', 'application/vnd.ms-excel', 'gradebook-results-', '.xls'];

        yield 'docx' => ['docx', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'gradebook-results-', '.docx'];

        yield 'pdf' => ['pdf', 'application/pdf', 'gradebook-results-', '.pdf'];
    }

    public function testTheCsvCarriesEveryLearnerAndNeutralisesFormulas(): void
    {
        $ctx = $this->bootstrap('csv');

        $file = $this->download($ctx['client'], $ctx['course'], 'flat', 'csv');

        $this->assertStringContainsString($ctx['s2']->getUsername(), $file['body']);
        $this->assertStringContainsString($ctx['s1']->getUsername(), $file['body']);
        $this->assertStringNotContainsString(';=HYPERLINK', $file['body'], 'A formula must not start a cell.');
        $this->assertStringNotContainsString("\n=HYPERLINK", $file['body']);
        $this->assertStringContainsString("'=HYPERLINK", $file['body'], 'It is escaped with a leading quote instead.');
    }

    public function testTheCsvHasTheWeightsAndTheTotalOfThePage(): void
    {
        $ctx = $this->bootstrap('csvtotal');
        $this->gbSetSetting('gradebook.gradebook_score_display_custom', 'true');
        $this->gbPost($ctx['client'], '/api/gradebook/scoring-settings/action', $ctx['course'], [
            'ranges' => [['score' => 60, 'display' => 'Fail'], ['score' => 100, 'display' => 'Pass']],
            'submittedCsrfToken' => $this->gbGet($ctx['client'], '/api/gradebook/scoring-settings', $ctx['course'])['csrfToken'],
        ]);
        $this->assertResponseIsSuccessful();
        $this->gbSetSetting('gradebook.gradebook_report_score_style', '9');
        $row = fn (array $extra = []): string => implode("\n", array_filter(
            explode("\n", $this->download($ctx['client'], $ctx['course'], 'flat', 'csv', $extra)['body']),
            static fn (string $line): bool => str_contains($line, $ctx['s1']->getUsername()) || str_contains($line, 'Midterm'),
        ));

        $this->assertStringContainsString('"Midterm 100 %"', $row());
        $this->assertStringContainsString('"75% (15 / 20) - Pass";"75 % (75 / 100)"', $row());
        $this->assertStringContainsString(';75%;"75 %"', $row(['onlyNumbers' => 1]), 'Without the ranking.');
        $this->assertStringNotContainsString('Midterm', $row(['onlyTotals' => 1]));
        $this->assertStringContainsString('"75 % (75 / 100)"', $row(['onlyTotals' => 1]));
        $this->assertSame(200, $this->download($ctx['client'], $ctx['course'], 'flat', 'pdf', ['orientation' => 'portrait', 'onlyTotals' => 1])['status']);
    }

    public function testEvaluationResultsExportAsCsvAndXmlButNotAsWord(): void
    {
        $ctx = $this->bootstrap('eval');
        $extra = ['evaluationId' => $ctx['evaluationId']];

        $csv = $this->download($ctx['client'], $ctx['course'], 'evaluation', 'csv', $extra);
        $this->assertSame(200, $csv['status']);
        $this->assertStringStartsWith('username;official_code;lastname;firstname;score;date', $csv['body']);
        $this->assertStringContainsString($ctx['s1']->getUsername().';', $csv['body']);
        $this->assertStringContainsString(';15;', $csv['body']);
        $this->assertStringContainsString(';10;', $csv['body']);
        $this->assertStringContainsString("'=HYPERLINK", $csv['body'], 'The hostile last name is escaped in the evaluation export too.');

        $xml = $this->download($ctx['client'], $ctx['course'], 'evaluation', 'xml', $extra);
        $this->assertSame(200, $xml['status']);
        $this->assertStringContainsString('application/xml', $xml['headers']['content-type'][0]);
        $document = simplexml_load_string($xml['body']);
        $this->assertNotFalse($document, 'The XML must be well formed even with a hostile name.');
        $this->assertCount(2, $document->Result);

        $pdf = $this->download($ctx['client'], $ctx['course'], 'evaluation', 'pdf', $extra);
        $this->assertSame(200, $pdf['status']);
        $this->assertStringStartsWith('%PDF', $pdf['body']);

        $this->assertSame(400, $this->download($ctx['client'], $ctx['course'], 'evaluation', 'docx', $extra)['status']);
        $this->assertSame(400, $this->download($ctx['client'], $ctx['course'], 'evaluation', 'xls', $extra)['status']);
    }

    public function testLearnerAndStudentsReportsAreOnlyAvailableAsPdf(): void
    {
        $ctx = $this->bootstrap('pdfonly');
        $learner = ['userId' => (int) $ctx['s2']->getId()];

        $report = $this->download($ctx['client'], $ctx['course'], 'learner', 'pdf', $learner);
        $this->assertSame(200, $report['status']);
        $this->assertStringStartsWith('%PDF', $report['body']);

        $all = $this->download($ctx['client'], $ctx['course'], 'students', 'pdf');
        $this->assertSame(200, $all['status']);
        $this->assertStringStartsWith('%PDF', $all['body']);
        $this->assertStringContainsString('gradebook-all-', $all['headers']['content-disposition'][0]);

        foreach (['csv', 'xls', 'docx', 'xml'] as $format) {
            $this->assertSame(400, $this->download($ctx['client'], $ctx['course'], 'learner', $format, $learner)['status'], 'learner.'.$format);
            $this->assertSame(400, $this->download($ctx['client'], $ctx['course'], 'students', $format)['status'], 'students.'.$format);
        }
        $this->assertSame(400, $this->download($ctx['client'], $ctx['course'], 'flat', 'xml')['status'], 'The list view has no XML export.');
    }

    public function testALearnerCanDownloadTheirOwnReportButNotAnotherLearnersOrTheList(): void
    {
        $ctx = $this->bootstrap('learner');
        $student = $this->gbClient($ctx['s2']);

        $own = $this->download($student, $ctx['course'], 'learner', 'pdf', ['userId' => (int) $ctx['s2']->getId()]);
        $this->assertSame(200, $own['status']);
        $this->assertStringStartsWith('%PDF', $own['body']);

        $other = $this->download($student, $ctx['course'], 'learner', 'pdf', ['userId' => (int) $ctx['s1']->getId()]);
        $this->assertSame(403, $other['status'], 'Another learner\'s grades are private.');

        $this->assertSame(403, $this->download($student, $ctx['course'], 'flat', 'csv')['status'], 'The list of every learner is for teachers.');
        $this->assertSame(403, $this->download($student, $ctx['course'], 'students', 'pdf')['status']);
    }

    private function pdfText(array $file): string
    {
        $this->assertSame(200, $file['status']);
        if (null === shell_exec('command -v pdftotext')) {
            self::markTestSkipped('pdftotext is not installed.');
        }
        $path = (string) tempnam(sys_get_temp_dir(), 'gb_pdf_');
        file_put_contents($path, $file['body']);
        $text = (string) shell_exec('pdftotext -layout '.escapeshellarg($path).' -');
        unlink($path);

        return (string) preg_replace(['/ +/', '~ ?/ ?~'], [' ', '/'], $text);
    }

    public function testTheGradesOfALearnerAreForTheTeacherAndForThatLearner(): void
    {
        $ctx = $this->bootstrap('grades');
        $student = $this->gbClient($ctx['s2']);
        $own = ['userId' => (int) $ctx['s2']->getId()];

        $this->assertSame(200, $this->download($ctx['client'], $ctx['course'], 'grades', 'pdf', $own)['status']);
        $this->assertSame(200, $this->download($student, $ctx['course'], 'grades', 'pdf')['status']);
        $this->assertSame(403, $this->download($student, $ctx['course'], 'grades', 'pdf', ['userId' => (int) $ctx['s1']->getId()])['status']);
        $this->assertSame(403, $this->download($this->gbClient($ctx['outsider']), $ctx['course'], 'grades', 'pdf', $own)['status']);
        $this->assertSame(403, $this->download($ctx['client'], $ctx['course'], 'grades', 'pdf', ['userId' => (int) $ctx['outsider']->getId()])['status']);
        $this->assertSame(400, $this->download($ctx['client'], $ctx['course'], 'grades', 'csv', $own)['status']);

        $this->gbSetSetting('gradebook.gradebook_hide_pdf_report_button', 'true');
        $this->assertSame(403, $this->download($student, $ctx['course'], 'grades', 'pdf')['status']);
        $this->assertSame(200, $this->download($ctx['client'], $ctx['course'], 'grades', 'pdf', $own)['status']);
    }

    public function testTheGradesHaveTheWeightsTheStatisticsAndTheComment(): void
    {
        $ctx = $this->bootstrap('gradestext');
        $own = ['userId' => (int) $ctx['s2']->getId()];
        $this->gbSetSetting('gradebook.gradebook_number_decimals', '0');
        $this->gbSetSetting('gradebook.gradebook_detailed_admin_view', 'false');
        $this->gbSetSetting('gradebook.gradebook_pdf_export_settings', '');
        $this->gbSetSetting('gradebook.hide_gradebook_percentage_user_result', 'true');

        $text = $this->pdfText($this->download($ctx['client'], $ctx['course'], 'grades', 'pdf', $own));
        $this->assertStringContainsString('Midterm 100 10/20 (50%)', $text);
        $this->assertStringContainsString('50/100 (50%)', $text);
        $this->assertStringContainsString('Feedback', $text);
        $this->assertStringNotContainsString('Best score', $text);

        $this->gbSetSetting('gradebook.gradebook_detailed_admin_view', 'true');
        $this->gbSetSetting('gradebook.allow_gradebook_comments', 'true');
        $this->gbSetSetting('gradebook.gradebook_pdf_export_settings', '{"hide_score_weight":true,"hide_feedback_textarea":true}');
        $report = $this->gbGet($ctx['client'], '/api/gradebook/report', $ctx['course']);
        $this->gbPost($ctx['client'], '/api/gradebook/comments/action', $ctx['course'], $own + [
            'comment' => 'Keep going',
            'categoryId' => $report['category']['id'],
            'submittedCsrfToken' => $report['commentCsrfToken'],
        ]);
        $this->assertResponseIsSuccessful();

        $text = $this->pdfText($this->download($this->gbClient($ctx['s2']), $ctx['course'], 'grades', 'pdf'));
        $this->assertStringContainsString('Midterm 10/20 (50%) 2/2 15/20 13/20', $text);
        $this->assertStringContainsString('Keep going', $text, 'The learner reads the comment in the PDF.');
        $this->assertStringNotContainsString('Feedback', $text);
        $this->assertStringNotContainsString($ctx['s1']->getUsername(), $text);

        $all = $this->pdfText($this->download($this->gbClient($ctx['teacher']), $ctx['course'], 'students', 'pdf'));
        $this->assertStringContainsString('Midterm 10/20 (50%) 2/2 15/20 13/20', $all);
        $this->assertStringContainsString('Midterm 15/20 (75%) 1/2 15/20 13/20', $all);
    }

    public function testAHiddenAssessmentIsOnlyInTheGradesOfTheTeacher(): void
    {
        $ctx = $this->bootstrap('gradeshidden');
        $evaluation = $this->getEntityManager()->find(GradebookEvaluation::class, $ctx['evaluationId']);
        $evaluation->setVisible(0);
        $this->getEntityManager()->flush();
        $own = ['userId' => (int) $ctx['s2']->getId()];

        $this->assertStringContainsString('Midterm', $this->pdfText($this->download($ctx['client'], $ctx['course'], 'grades', 'pdf', $own)));
        $this->assertStringNotContainsString('Midterm', $this->pdfText($this->download($this->gbClient($ctx['s2']), $ctx['course'], 'grades', 'pdf')));
    }

    public function testNobodyOutsideTheCourseCanDownloadAnything(): void
    {
        $ctx = $this->bootstrap('outsider');
        $outsider = $this->gbClient($ctx['outsider']);

        foreach (['flat' => 'csv', 'students' => 'pdf', 'evaluation' => 'csv'] as $scope => $format) {
            $file = $this->download($outsider, $ctx['course'], $scope, $format, ['evaluationId' => $ctx['evaluationId']]);
            $this->assertSame(403, $file['status'], $scope);
            $this->assertStringNotContainsString($ctx['s2']->getUsername(), $file['body'], $scope);
        }
    }

    public function testAnonymousRequestsAndBadParametersAreRejected(): void
    {
        $ctx = $this->bootstrap('anon');

        $anonymous = self::createClient();
        $anonymous->request('GET', '/api/gradebook/export/flat.csv?cid='.$ctx['course']->getId());
        $this->assertContains($anonymous->getResponse()->getStatusCode(), [401, 403]);

        $this->gbSelectClient($ctx['client']);
        $ctx['client']->request('GET', '/api/gradebook/export/flat.csv');
        $this->assertResponseStatusCodeSame(400, 'The course id is mandatory.');

        $ctx['client']->request('GET', '/api/gradebook/export/flat.csv?cid=99999999');
        $this->assertResponseStatusCodeSame(404, 'An unknown course is refused before the export runs.');

        $ctx['client']->request('GET', '/api/gradebook/export/nothing.csv'.$this->gbQuery($ctx['course']));
        $this->assertResponseStatusCodeSame(404, 'The route only matches known scopes.');
    }

    public function testThePdfExportCanBeSwitchedOffForLearners(): void
    {
        $ctx = $this->bootstrap('hidepdf');
        $this->gbSetSetting('gradebook.gradebook_hide_pdf_report_button', 'true');
        $student = $this->gbClient($ctx['s2']);
        $own = ['userId' => (int) $ctx['s2']->getId()];

        $this->assertSame(403, $this->download($student, $ctx['course'], 'learner', 'pdf', $own)['status'], 'A learner cannot export when the platform hides the PDF button.');

        $teacher = $this->gbClient($ctx['teacher']);
        $this->assertSame(200, $this->download($teacher, $ctx['course'], 'learner', 'pdf', $own)['status'], 'A teacher still can.');
        $this->assertSame(403, $this->download($teacher, $ctx['course'], 'flat', 'pdf')['status'], 'The list view PDF follows the same setting.');
        $this->assertSame(200, $this->download($teacher, $ctx['course'], 'flat', 'csv')['status'], 'Other formats are not affected.');
    }
}
