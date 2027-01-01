<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Api;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\ResourceLink;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Repository\Node\CourseRepository;
use Chamilo\CourseBundle\Entity\CLp;
use Chamilo\CourseBundle\Entity\CLpItem;
use Chamilo\CourseBundle\Entity\CQuiz;
use Chamilo\CourseBundle\Entity\CQuizAnswer;
use Chamilo\CourseBundle\Entity\CQuizQuestion;
use Chamilo\CourseBundle\Entity\CQuizQuestionCategory;
use Chamilo\CourseBundle\Entity\CQuizRelQuestion;
use Chamilo\CourseBundle\Repository\CLpItemRepository;
use Chamilo\CourseBundle\Repository\CLpRepository;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Contracts\HttpClient\ResponseInterface;
use ZipArchive;

/**
 * Teachers build whole exams by uploading a file, so a malformed upload must never leave a half-built exercise behind and
 * a well-formed one must turn into exactly the questions, answers and scores the file describes. The tests pin both, for
 * the Aiken and Excel formats and for the learning path the exercise can be attached to.
 */
final class ExerciseQuestionImportApiTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    /**
     * @var list<string>
     */
    private array $tempFiles = [];

    protected function tearDown(): void
    {
        foreach ($this->tempFiles as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
        $this->tempFiles = [];

        parent::tearDown();
    }

    public function testTheImportFormExplainsEachFormatAndKnowsTheLearningPathContext(): void
    {
        [$course, $teacher] = $this->createContext('imp_form');
        $base = '/api/exercise/import/';
        $query = '?cid='.$course->getId().'&sid=0';

        $aiken = $this->call($teacher, 'GET', $base.'aiken'.$query)->toArray();
        $this->assertSame('Import Aiken quiz', $aiken['title']);
        $this->assertStringContainsString('ANSWER:', $aiken['sample']);
        $this->assertTrue($aiken['canManage']);
        $this->assertFalse($aiken['learningPathContext']);
        $this->assertStringStartsWith('/api/exercise/import/excel/template.xlsx?', $aiken['actionUrls']['excelTemplate']);
        $this->assertStringContainsString('cid='.$course->getId(), $aiken['actionUrls']['excelTemplate']);

        $this->assertSame('Import quiz from Excel', $this->call($teacher, 'GET', $base.'excel'.$query)->toArray()['title']);
        $this->assertNotSame('', $this->call($teacher, 'GET', $base.'excel'.$query)->toArray()['sample']);
        $qti = $this->call($teacher, 'GET', $base.'qti2'.$query)->toArray();
        $this->assertSame('Import exercises QTI2', $qti['title']);
        $this->assertStringContainsString('QTI 2', $qti['sample']);

        $fromPath = $this->call($teacher, 'GET', $base.'aiken'.$query.'&lp_id=7&lp_parent_id=3')->toArray();
        $this->assertTrue($fromPath['learningPathContext']);
        $this->assertStringContainsString('lp_id=7', $fromPath['actionUrls']['excelTemplate'], 'The learning path context must survive the template link.');
        $this->assertTrue($this->call($teacher, 'GET', $base.'aiken'.$query.'&origin=learnpath')->toArray()['learningPathContext']);
        $this->assertSame(404, $this->call($teacher, 'GET', $base.'moodle'.$query)->getStatusCode(), 'Only aiken, excel and qti2 are routed.');
    }

    public function testLearnersAndOutsidersCannotOpenOrUseTheImport(): void
    {
        [$course, , $learner] = $this->createContext('imp_denied');
        $outsider = $this->createUser('imp_denied_outsider');
        $course->setVisibility(Course::CLOSED);
        self::getContainer()->get(CourseRepository::class)->update($course);
        $before = $this->countQuizzes($course);
        $file = $this->aikenFile("Question?\nA. Yes\nB. No\nANSWER: A\n");

        foreach ([$learner, $outsider] as $user) {
            $this->assertSame(403, $this->call($user, 'GET', '/api/exercise/import/aiken?cid='.$course->getId().'&sid=0')->getStatusCode());
            $this->assertSame(403, $this->upload($user, $course, 'aiken', $file)->getStatusCode());
        }

        $this->assertSame($before, $this->countQuizzes($course));
    }

    public function testAnAikenFileBecomesAnExerciseWithItsQuestionsAnswersAndScores(): void
    {
        [$course, $teacher] = $this->createContext('imp_aiken');
        $text = "\xEF\xBB\xBF1. What is 2+2?\r\nA. 3\r\nB. 4\r\nC. 5\r\nANSWER: B\r\nANSWER_EXPLANATION: Basic arithmetic.\r\n\r\n2) Capital of Spain?\r\nA. Madrid\r\nB. Lisbon\r\nANSWER: A\r\nSCORE: 12,5\r\n";

        $data = $this->upload($teacher, $course, 'aiken', $this->aikenFile($text, 'Maths quiz.txt'))->toArray();

        $this->assertTrue($data['success']);
        $this->assertSame('Aiken quiz imported', $data['message']);
        $this->assertSame('Maths quiz', $data['exerciseTitle'], 'The exercise is named after the file.');
        $this->assertSame(2, $data['importedQuestionCount']);
        $this->assertSame(0, $data['skippedQuestionCount']);
        $this->assertFalse($data['learningPathContext']);
        $quiz = $this->quiz((int) $data['exerciseId']);
        $this->assertSame(CQuiz::ONE_PER_PAGE, $quiz->getType());
        $questions = $this->questionsOf($quiz);
        $this->assertSame(['What is 2+2?', 'Capital of Spain?'], array_map(static fn (CQuizQuestion $q): string => $q->getQuestion(), $questions), 'The leading question numbers are dropped and the order is kept.');
        $this->assertSame(10.0, $questions[0]->getPonderation(), 'Without a SCORE line the default weight (20) is shared between the questions.');
        $this->assertSame(12.5, $questions[1]->getPonderation(), 'A SCORE line wins, with a decimal comma.');
        $this->assertSame(1, $questions[0]->getType());
        $first = $this->answersOf($questions[0]);
        $this->assertSame(['3', '4', '5'], array_map(static fn (CQuizAnswer $a): string => $a->getAnswer(), $first));
        $this->assertSame([0, 1, 0], array_map(static fn (CQuizAnswer $a): int => $a->getCorrect(), $first));
        $this->assertSame([0.0, 10.0, 0.0], array_map(static fn (CQuizAnswer $a): float => $a->getPonderation(), $first));
        $this->assertSame(['', 'Basic arithmetic.', ''], array_map(static fn (CQuizAnswer $a): string => (string) $a->getComment(), $first), 'The explanation is shown on the correct answer only.');
    }

    public function testAikenTotalWeightAndTitleCanBeChosenByTheTeacher(): void
    {
        [$course, $teacher] = $this->createContext('imp_weight');
        $file = $this->aikenFile("Only question?\nA. Yes\nB. No\nANSWER: A\n", 'upload.txt');

        $custom = $this->upload($teacher, $course, 'aiken', $file, ['totalWeight' => '7,5', 'exerciseTitle' => '  Chosen title  '])->toArray();
        $negative = $this->upload($teacher, $course, 'aiken', $file, ['totalWeight' => '-3'])->toArray();
        $junk = $this->upload($teacher, $course, 'aiken', $file, ['totalWeight' => 'lots', 'quiz_name' => 'From the legacy field'])->toArray();

        $this->assertSame('Chosen title', $custom['exerciseTitle']);
        $this->assertSame(7.5, $this->questionsOf($this->quiz((int) $custom['exerciseId']))[0]->getPonderation());
        $this->assertSame(20.0, $this->questionsOf($this->quiz((int) $negative['exerciseId']))[0]->getPonderation(), 'A non-positive weight falls back to the default.');
        $this->assertSame(20.0, $this->questionsOf($this->quiz((int) $junk['exerciseId']))[0]->getPonderation(), 'A non-numeric weight falls back to the default.');
        $this->assertSame('From the legacy field', $junk['exerciseTitle']);
        $this->assertSame('upload', $negative['exerciseTitle']);
    }

    public function testInvalidAikenQuestionsAreSkippedAndReportedWhileTheValidOnesAreKept(): void
    {
        [$course, $teacher] = $this->createContext('imp_partial');
        $text = "A. orphan option\n```\nValid question?\nA. Yes\nB. No\nANSWER: A\nANSWER: Z\nQuestion without answer key\nA. one\nB. two\nAnother broken one\nA. only one\nANSWER: A\n";

        $data = $this->upload($teacher, $course, 'aiken', $this->aikenFile($text))->toArray();

        $this->assertSame(1, $data['importedQuestionCount']);
        $this->assertSame(2, $data['skippedQuestionCount']);
        $this->assertContains('Line 1: ignored content before the first question.', $data['errors']);
        $this->assertContains('Line 7: ANSWER references an unknown option.', $data['errors']);
        $this->assertCount(2, array_filter($data['errors'], static fn (string $error): bool => str_contains($error, 'skipped invalid Aiken question')));
        $questions = $this->questionsOf($this->quiz((int) $data['exerciseId']));
        $this->assertCount(1, $questions);
        $this->assertSame('Valid question?', $questions[0]->getQuestion());
        $this->assertEqualsWithDelta(20 / 3, $questions[0]->getPonderation(), 0.001, 'The weight is shared between every parsed question, including the skipped ones.');
    }

    public function testAikenQuestionsCanBeUploadedInAZipOfTextFiles(): void
    {
        [$course, $teacher] = $this->createContext('imp_zip');
        $zip = $this->zipFile([
            'first.txt' => "Zip question one?\nA. Yes\nB. No\nANSWER: A\n",
            'readme.md' => 'Not an Aiken file',
            'nested/second.txt' => "Zip question two?\nA. Red\nB. Blue\nANSWER: B\n",
            'empty.txt' => '   ',
        ], 'bundle.zip');

        $data = $this->upload($teacher, $course, 'aiken', $zip)->toArray();

        $this->assertSame('bundle', $data['exerciseTitle']);
        $this->assertSame(2, $data['importedQuestionCount']);
        $this->assertSame(['Zip question one?', 'Zip question two?'], array_map(static fn (CQuizQuestion $q): string => $q->getQuestion(), $this->questionsOf($this->quiz((int) $data['exerciseId']))));
    }

    public function testUnusableAikenUploadsAreRefusedWithoutCreatingAnExercise(): void
    {
        [$course, $teacher] = $this->createContext('imp_bad_aiken');
        $before = $this->countQuizzes($course);
        $cases = [
            'no valid question' => $this->aikenFile("Broken?\nA. only\n"),
            'wrong extension' => $this->tempFile('questions.csv', "Question?\nA. Yes\nB. No\nANSWER: A\n"),
            'zip without text files' => $this->zipFile(['image.png' => 'binary'], 'nothing.zip'),
            'zip that is not a zip' => $this->tempFile('fake.zip', 'this is not an archive'),
            'empty file' => $this->aikenFile(''),
        ];

        foreach ($cases as $label => $file) {
            $this->assertSame(400, $this->upload($teacher, $course, 'aiken', $file)->getStatusCode(), $label);
        }
        $this->assertSame(400, $this->call($teacher, 'POST', '/api/exercise/import/aiken?cid='.$course->getId().'&sid=0', ['title' => 'no file'])->getStatusCode(), 'No file at all');

        $this->assertSame($before, $this->countQuizzes($course), 'A refused upload must not leave an empty exercise behind.');
    }

    public function testAnExcelSheetBecomesQuestionsOfEveryKindWithTheirCategoriesAndFeedback(): void
    {
        [$course, $teacher] = $this->createContext('imp_excel');
        $data = $this->upload($teacher, $course, 'excel', $this->excelFile([
            ['Quiz', 'Imported from Excel'],
            ['Question', 'Capital of France?'],
            ['EnrichQuestion', 'Think geography'],
            ['Answer', 'Paris', 'x'],
            ['Answer', 'Lyon'],
            ['Answer', 'Nice'],
            ['Score', '', 5],
            ['Category', 'Geography'],
            ['FeedbackTrue', 'Well done'],
            ['FeedbackFalse', 'Not quite'],
            ['Question', 'Pick the primes'],
            ['Answer', '2', 'x'],
            ['Answer', '3', 'x'],
            ['Answer', '4'],
            ['Score', '', 4],
            ['Question', 'Explain gravity'],
            ['Score', '', 7],
            ['Question', 'Fill the gaps'],
            ['EnrichQuestion', 'The [sky] is [blue]'],
            ['Answer', 'sky', 1],
            ['Answer', 'blue', 2],
            ['QuestionType', '', 3],
            ['Question', 'Match the pairs'],
            ['Answer', 'Cat', 'Animal'],
            ['Answer', 'Rose', 'Plant'],
            ['Score', '', 6],
            ['QuestionType', '', 4],
            ['Question', ''],
        ]))->toArray();

        $this->assertSame('File imported', $data['message']);
        $this->assertSame('Imported from Excel', $data['exerciseTitle']);
        $this->assertSame(5, $data['importedQuestionCount']);
        $this->assertSame(1, $data['skippedQuestionCount']);
        $this->assertSame(['Row 28: skipped question without title.'], $data['errors']);
        $questions = $this->questionsOf($this->quiz((int) $data['exerciseId']));
        $this->assertSame(
            [1, 14, 5, 3, 4],
            array_map(static fn (CQuizQuestion $q): int => $q->getType(), $questions),
            'Unique, multiple (all or nothing), free, fill in the blanks and matching are detected or read from QuestionType.'
        );

        [$unique, $multiple, $free, $blanks, $matching] = $questions;
        $this->assertSame('<p>Think geography</p>', $unique->getDescription());
        $this->assertSame(5.0, $unique->getPonderation());
        $answers = $this->answersOf($unique);
        $this->assertSame(['Paris', 'Lyon', 'Nice'], array_map(static fn (CQuizAnswer $a): string => $a->getAnswer(), $answers));
        $this->assertSame([5.0, 0.0, 0.0], array_map(static fn (CQuizAnswer $a): float => $a->getPonderation(), $answers));
        $this->assertSame(['Well done', 'Not quite', 'Not quite'], array_map(static fn (CQuizAnswer $a): string => (string) $a->getComment(), $answers));
        $categories = array_map(static fn (CQuizQuestionCategory $c): string => $c->getTitle(), $unique->getCategories()->toArray());
        $this->assertSame(['Geography'], $categories);

        $this->assertSame(4.0, $multiple->getPonderation());
        $this->assertSame([2.0, 2.0, -2.0], array_map(static fn (CQuizAnswer $a): float => $a->getPonderation(), $this->answersOf($multiple)), 'Ticking a wrong box costs as much as a right one earns, split over the right answers.');
        $this->assertSame(7.0, $free->getPonderation());
        $this->assertCount(0, $this->answersOf($free));
        $this->assertSame(3.0, $blanks->getPonderation());
        $this->assertSame('', (string) $blanks->getDescription());
        $this->assertSame('The [sky] is [blue]::1,2:200,200:0@', $this->answersOf($blanks)[0]->getAnswer());
        $this->assertSame(6.0, $matching->getPonderation());
        $this->assertCount(4, $this->answersOf($matching), 'A matching question stores its options, then its pairs.');
    }

    /**
     * Excel stores what is typed as a value: "True" as a boolean, "25%" as 0.25 and a date as a number of days. Learners
     * must read the text that the teacher sees in the sheet, and the scores must stay the exact numbers.
     */
    public function testExcelAnswersKeepTheTextThatTheSheetShows(): void
    {
        [$course, $teacher] = $this->createContext('imp_excel_text');
        $file = $this->excelFile(
            [
                ['Quiz', 'Typed values'],
                ['Question', 'PHP is a language'],
                ['Answer', true, 'x'],
                ['Answer', false],
                ['Score', '', 2],
                ['Question', 'A quarter is'],
                ['Answer', 0.25, 'x'],
                ['Answer', 0.5, -0.25],
                ['Answer', 1984],
                ['Score', '', 1.5],
                ['Question', 'Match the events'],
                ['Answer', 'Armistice', 6890],
                ['Answer', 'Lunch', 0.5],
                ['Answer', 'The earth is flat', false],
                ['Score', '', 3],
                ['QuestionType', '', 4],
            ],
            ['B7' => '0%', 'B8' => '0%', 'C8' => '0', 'C10' => '0', 'C12' => 'dd/mm/yyyy', 'C13' => 'hh:mm'],
        );
        $data = $this->upload($teacher, $course, 'excel', $file)->toArray();

        [$trueFalse, $percent, $matching] = $this->questionsOf($this->quiz((int) $data['exerciseId']));
        $texts = static fn (array $answers): array => array_map(static fn (CQuizAnswer $a): string => $a->getAnswer(), $answers);
        $this->assertSame(['True', 'False'], $texts($this->answersOf($trueFalse)));
        $this->assertSame(['25%', '50%', '1984'], $texts($this->answersOf($percent)));
        $this->assertSame(
            [1.5, -0.25, 0.0],
            array_map(static fn (CQuizAnswer $a): float => $a->getPonderation(), $this->answersOf($percent)),
            'A score is not rounded to the decimals that its cell shows.'
        );
        $this->assertSame(
            ['11/11/1918', '12:00', 'False', 'Armistice', 'Lunch', 'The earth is flat'],
            $texts($this->answersOf($matching))
        );
    }

    public function testExcelCustomScoresReplaceTheScoresOfTheSheetAndRecordNegativeMarking(): void
    {
        [$course, $teacher] = $this->createContext('imp_excel_custom');
        $rows = [
            ['Quiz', 'Custom scoring'],
            ['Question', 'Pick one'],
            ['Answer', 'Right', 'x'],
            ['Answer', 'Wrong'],
            ['Score', '', 9],
        ];

        $custom = $this->upload($teacher, $course, 'excel', $this->excelFile($rows), ['useCustomScore' => 'on', 'correctScore' => '3', 'incorrectScore' => '-1'])->toArray();
        $plain = $this->upload($teacher, $course, 'excel', $this->excelFile($rows))->toArray();

        $customQuiz = $this->quiz((int) $custom['exerciseId']);
        $this->assertSame(1, (int) $customQuiz->getPropagateNeg(), 'A negative score for wrong answers switches negative marking on.');
        $answers = $this->answersOf($this->questionsOf($customQuiz)[0]);
        $this->assertSame([3.0, -1.0], array_map(static fn (CQuizAnswer $a): float => $a->getPonderation(), $answers));
        $this->assertSame(3.0, $this->questionsOf($customQuiz)[0]->getPonderation());
        $plainQuiz = $this->quiz((int) $plain['exerciseId']);
        $this->assertSame(0, (int) $plainQuiz->getPropagateNeg());
        $this->assertSame([9.0, 0.0], array_map(static fn (CQuizAnswer $a): float => $a->getPonderation(), $this->answersOf($this->questionsOf($plainQuiz)[0])));
    }

    public function testUnusableExcelUploadsAreRefusedWithoutCreatingAnExercise(): void
    {
        [$course, $teacher] = $this->createContext('imp_bad_excel');
        $before = $this->countQuizzes($course);
        $cases = [
            'no Quiz title' => $this->excelFile([['Question', 'Orphan'], ['Answer', 'A', 'x']]),
            'only untitled questions' => $this->excelFile([['Quiz', 'Empty'], ['Question', '']]),
            'not a spreadsheet' => $this->tempFile('broken.xlsx', 'definitely not a workbook'),
            'wrong extension' => $this->tempFile('sheet.csv', "Quiz,Title\n"),
        ];

        foreach ($cases as $label => $file) {
            $this->assertSame(400, $this->upload($teacher, $course, 'excel', $file)->getStatusCode(), $label);
        }

        $this->assertSame($before, $this->countQuizzes($course));
    }

    public function testAnImportedExerciseCanBeAttachedToALearningPathInASpecificFolder(): void
    {
        [$course, $teacher] = $this->createContext('imp_lp');
        [$lp, $root, $folder] = $this->createLearningPath($course, $teacher);
        $file = $this->aikenFile("Path question?\nA. Yes\nB. No\nANSWER: A\nSCORE: 8\n", 'Path quiz.txt');
        $base = '&lp_id='.$lp->getIid();

        $atRoot = $this->upload($teacher, $course, 'aiken', $file, [], $base)->toArray();
        $inFolder = $this->upload($teacher, $course, 'aiken', $file, [], $base.'&lp_parent_id='.$folder->getIid())->toArray();

        $this->assertTrue($atRoot['learningPathContext']);
        $this->assertSame('Exercise added to learning path.', $atRoot['learningPathMessage']);
        $em = $this->getEntityManager();
        $em->clear();
        $rootItem = $em->find(CLpItem::class, (int) $atRoot['learningPathItemId']);
        $this->assertNotNull($rootItem);
        $this->assertSame('quiz', $rootItem->getItemType());
        $this->assertSame((string) $atRoot['exerciseId'], $rootItem->getPath());
        $this->assertSame((int) $root->getIid(), (int) $rootItem->getParent()->getIid());
        $this->assertSame(8.0, (float) $rootItem->getMaxScore(), 'The learning path item carries the exercise maximum score.');
        $folderItem = $em->find(CLpItem::class, (int) $inFolder['learningPathItemId']);
        $this->assertSame((int) $folder->getIid(), (int) $folderItem->getParent()->getIid());
        $this->assertSame(1, $folderItem->getDisplayOrder(), 'The folder was empty.');
        $this->assertSame(2, $rootItem->getDisplayOrder(), 'The root already held the folder, so the exercise goes after it.');
    }

    public function testALearningPathOfAnotherCourseOrWithoutAnIdIsRefused(): void
    {
        [$course, $teacher] = $this->createContext('imp_lp_bad');
        [$foreignCourse, $foreignTeacher] = $this->createContext('imp_lp_foreign');
        [$foreignLp] = $this->createLearningPath($foreignCourse, $foreignTeacher);
        $before = $this->countQuizzes($course);
        $file = $this->aikenFile("Question?\nA. Yes\nB. No\nANSWER: A\n");

        $this->assertSame(403, $this->upload($teacher, $course, 'aiken', $file, [], '&lp_id='.$foreignLp->getIid())->getStatusCode(), 'A learning path of another course must not receive the exercise.');
        $this->assertSame(400, $this->upload($teacher, $course, 'aiken', $file, [], '&origin=learnpath')->getStatusCode(), 'The learning path context needs an id.');
        $this->assertSame(403, $this->upload($teacher, $course, 'aiken', $file, [], '&lp_id=987654')->getStatusCode(), 'An unknown learning path is refused too.');

        $this->assertSame($before, $this->countQuizzes($course), 'A refused attach must not leave the exercise in the course either.');
    }

    /**
     * @return array{0: Course, 1: User, 2: User}
     */
    private function createContext(string $prefix): array
    {
        $course = $this->createCourse('Question import '.$prefix);
        $teacher = $this->createUser($prefix.'_teacher', '', '', 'ROLE_TEACHER');
        $learner = $this->createUser($prefix.'_learner');
        $course->addUserAsTeacher($teacher);
        $course->addUserAsStudent($learner);
        self::getContainer()->get(CourseRepository::class)->update($course);

        return [$course, $teacher, $learner];
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function call(User $user, string $method, string $url, array $payload = []): ResponseInterface
    {
        $client = $this->createClientWithCredentials($this->getUserTokenFromUser($user));
        $response = $client->request($method, $url, [] === $payload ? [] : ['json' => $payload]);
        $response->getStatusCode();

        return $response;
    }

    /**
     * @param array<string, string> $fields
     */
    private function upload(User $user, Course $course, string $type, UploadedFile $file, array $fields = [], string $extraQuery = ''): ResponseInterface
    {
        $client = $this->createClientWithCredentials($this->getUserTokenFromUser($user));
        $response = $client->request('POST', '/api/exercise/import/'.$type.'?cid='.$course->getId().'&sid=0'.$extraQuery, [
            'headers' => ['Content-Type' => 'multipart/form-data'],
            'extra' => ['files' => ['file' => $file], 'parameters' => $fields],
        ]);
        $response->getStatusCode();

        return $response;
    }

    private function tempFile(string $name, string $content): UploadedFile
    {
        $directory = sys_get_temp_dir().'/'.uniqid('import_', true);
        mkdir($directory);
        $path = $directory.'/'.$name;
        file_put_contents($path, $content);
        $this->tempFiles[] = $path;

        return new UploadedFile($path, $name, null, null, true);
    }

    private function aikenFile(string $content, string $name = 'questions.txt'): UploadedFile
    {
        return $this->tempFile($name, $content);
    }

    /**
     * @param array<string, string> $entries
     */
    private function zipFile(array $entries, string $name): UploadedFile
    {
        $directory = sys_get_temp_dir().'/'.uniqid('import_', true);
        mkdir($directory);
        $path = $directory.'/'.$name;
        $zip = new ZipArchive();
        $zip->open($path, ZipArchive::CREATE);
        foreach ($entries as $entry => $content) {
            $zip->addFromString($entry, $content);
        }
        $zip->close();
        $this->tempFiles[] = $path;

        return new UploadedFile($path, $name, null, null, true);
    }

    /**
     * @param list<list<bool|float|int|string>> $rows
     * @param array<string, string>             $formats number formats by cell
     */
    private function excelFile(array $rows, array $formats = []): UploadedFile
    {
        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        foreach ($rows as $rowIndex => $row) {
            foreach ($row as $columnIndex => $value) {
                if ('' !== $value) {
                    $sheet->setCellValue([$columnIndex + 1, $rowIndex + 1], $value);
                }
            }
        }
        foreach ($formats as $coordinate => $format) {
            $sheet->getStyle($coordinate)->getNumberFormat()->setFormatCode($format);
        }
        $directory = sys_get_temp_dir().'/'.uniqid('import_', true);
        mkdir($directory);
        $path = $directory.'/quiz.xlsx';
        (new Xlsx($spreadsheet))->save($path);
        $this->tempFiles[] = $path;

        return new UploadedFile($path, 'quiz.xlsx', null, null, true);
    }

    /**
     * @return array{0: CLp, 1: CLpItem, 2: CLpItem}
     */
    private function createLearningPath(Course $course, User $teacher): array
    {
        $container = self::getContainer();
        $lp = (new CLp())
            ->setTitle('Path of '.$course->getTitle())
            ->setParent($course)
            ->setCreator($teacher)
            ->setLpType(CLp::LP_TYPE)
            ->setPreventReinit(false)
            ->setMaxAttempts(0)
            ->addCourseLink($course, null, null, ResourceLink::VISIBILITY_PUBLISHED)
        ;
        $container->get(CLpRepository::class)->createLp($lp);
        $items = $container->get(CLpItemRepository::class);
        $root = $items->getRootItem((int) $lp->getIid());
        $folder = (new CLpItem())
            ->setLp($lp)
            ->setRoot($root)
            ->setParent($root)
            ->setTitle('Folder')
            ->setItemType('dir')
            ->setPath('')
            ->setRef('')
            ->setDisplayOrder(1)
            ->setPrerequisite('')
        ;
        $items->create($folder);

        return [$lp, $root, $folder];
    }

    private function quiz(int $id): CQuiz
    {
        $em = $this->getEntityManager();
        $em->clear();
        $quiz = $em->find(CQuiz::class, $id);
        $this->assertNotNull($quiz);

        return $quiz;
    }

    /**
     * @return list<CQuizQuestion>
     */
    private function questionsOf(CQuiz $quiz): array
    {
        $relations = $this->getEntityManager()->getRepository(CQuizRelQuestion::class)->findBy(['quiz' => $quiz], ['questionOrder' => 'ASC']);

        return array_map(static fn (CQuizRelQuestion $relation): CQuizQuestion => $relation->getQuestion(), $relations);
    }

    /**
     * @return list<CQuizAnswer>
     */
    private function answersOf(CQuizQuestion $question): array
    {
        return $this->getEntityManager()->getRepository(CQuizAnswer::class)->findBy(['question' => $question], ['position' => 'ASC']);
    }

    private function countQuizzes(Course $course): int
    {
        $em = $this->getEntityManager();
        $em->clear();

        return (int) $em->createQuery('SELECT COUNT(q.iid) FROM '.CQuiz::class.' q JOIN q.resourceNode n JOIN n.resourceLinks l WHERE l.course = :c')
            ->setParameter('c', (int) $course->getId())
            ->getSingleScalarResult()
        ;
    }
}
