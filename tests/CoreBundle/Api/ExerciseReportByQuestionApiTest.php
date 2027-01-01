<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Api;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\ResourceLink;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\TrackEAttempt;
use Chamilo\CoreBundle\Entity\TrackEExercise;
use Chamilo\CoreBundle\Entity\TrackEHotspot;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Repository\Node\CourseRepository;
use Chamilo\CoreBundle\Repository\SessionRepository;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\CourseBundle\Entity\CGroup;
use Chamilo\CourseBundle\Entity\CGroupRelUser;
use Chamilo\CourseBundle\Entity\CQuiz;
use Chamilo\CourseBundle\Entity\CQuizAnswer;
use Chamilo\CourseBundle\Entity\CQuizQuestion;
use Chamilo\CourseBundle\Entity\CQuizRelQuestion;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;
use DateTime;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * The report by question tells a teacher how often each answer was picked. It has to count finished attempts of the
 * requested course and session only, follow the counting rule of each question type, and stay closed to everybody but
 * the teachers of that course.
 */
final class ExerciseReportByQuestionApiTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    private const UNIQUE = 1;
    private const MULTIPLE = 2;
    private const FILL_BLANKS = 3;
    private const MATCHING = 4;
    private const HOTSPOT = 6;
    private const FILL_BLANKS_COMBINATION = 27;
    private const PAGE_BREAK = 31;

    public function testTheReportCountsEachAnswerPickedInFinishedAttemptsOfTheRequestedContextOnly(): void
    {
        $f = $this->createContext('rbq_regular');
        $quiz = $this->createQuiz($f['course'], 'Regular exercise');
        $single = $this->createQuestion($f['course'], $quiz, 1, self::UNIQUE, 'Capital of Peru?', 10.0);
        $a = $this->createAnswer($single, 'Lima', 1, 10.0, 1);
        $b = $this->createAnswer($single, 'Cusco', 0, 0.0, 2);
        $c = $this->createAnswer($single, 'Iquitos', 0, 0.0, 3);
        $multiple = $this->createQuestion($f['course'], $quiz, 2, self::MULTIPLE, 'Pick the primes', 4.0);
        $x = $this->createAnswer($multiple, '2', 1, 2.0, 1);
        $y = $this->createAnswer($multiple, '3', 1, 2.0, 2);
        $z = $this->createAnswer($multiple, '4', 0, -2.0, 3);
        $this->createQuestion($f['course'], $quiz, 3, self::PAGE_BREAK, 'Page break', 0.0);
        $session = $this->createSession('Report session '.bin2hex(random_bytes(3)));
        $session->addCourse($f['course'])->addGeneralCoach($f['teacher']);
        self::getContainer()->get(SessionRepository::class)->update($session);
        $this->getEntityManager()->flush();

        $this->createAttempt($f['learners'][0], $quiz, $f['course'], '', [[$single, (string) $a->getIid()], [$multiple, (string) $x->getIid()], [$multiple, (string) $y->getIid()]]);
        $this->createAttempt($f['learners'][1], $quiz, $f['course'], '', [[$single, (string) $a->getIid()], [$multiple, (string) $z->getIid()]]);
        $this->createAttempt($f['learners'][2], $quiz, $f['course'], '', [[$single, (string) $b->getIid()]]);
        $this->createAttempt($f['learners'][0], $quiz, $f['course'], 'incomplete', [[$single, (string) $c->getIid()]]);
        $this->createAttempt($f['learners'][1], $quiz, $f['course'], '', [[$single, (string) $c->getIid()]], $session);

        $data = $this->report($f['teacher'], $quiz, $f['course'])->toArray();

        $this->assertSame((int) $quiz->getIid(), $data['exerciseId']);
        $this->assertSame('Regular exercise', $data['title']);
        $this->assertCount(2, $data['questions'], 'The page break is not a question.');
        [$first, $second] = $data['questions'];
        $this->assertSame('Capital of Peru?', $first['title']);
        $this->assertSame('Unique answer', $first['typeLabel']);
        $this->assertEquals(10, $first['maxScore']);
        $this->assertSame(3, $first['totalSelections'], 'Unfinished attempts and attempts of a session are not counted in the course report.');
        $this->assertSame(['Lima', 'Cusco', 'Iquitos'], array_column($first['answers'], 'answer'));
        $this->assertSame([2, 1, 0], array_column($first['answers'], 'selectedCount'));
        $this->assertEquals([66.67, 33.33, 0], array_column($first['answers'], 'selectedPercentage'));
        $this->assertSame([true, false, false], array_column($first['answers'], 'correct'));
        $this->assertFalse($first['usesSpecialCounting']);
        $this->assertSame([1, 1, 1], array_column($second['answers'], 'selectedCount'), 'A multiple answer attempt counts each ticked box.');
        $this->assertSame([33.33, 33.33, 33.33], array_column($second['answers'], 'selectedPercentage'));
        $this->assertSame(['totalQuestions' => 2, 'totalAnswers' => 6, 'totalSelections' => 6, 'specialCountingQuestions' => 0], $data['summary']);
        $this->assertStringStartsWith('/api/exercise/runtime/'.$quiz->getIid().'/report-by-question.pdf?', $data['actionUrls']['reportByQuestionPdf']);
        $this->assertStringContainsString('cid='.$f['course']->getId(), $data['actionUrls']['reportByQuestionPdf']);

        $inSession = $this->report($f['teacher'], $quiz, $f['course'], (int) $session->getId())->toArray();
        $this->assertSame([0, 0, 1], array_column($inSession['questions'][0]['answers'], 'selectedCount'), 'The session report counts the session attempt only.');
        $this->assertStringContainsString('sid='.$session->getId(), $inSession['actionUrls']['reportByQuestionPdf']);
    }

    public function testFillInTheBlanksAreCountedBlankByBlankWithTheCaseAndAlternativeRulesOfTheQuestion(): void
    {
        $f = $this->createContext('rbq_blanks');
        $quiz = $this->createQuiz($f['course'], 'Blanks exercise');
        $scored = $this->createQuestion($f['course'], $quiz, 1, self::FILL_BLANKS, 'Colours', 10.0, 'case:false');
        $this->createAnswer($scored, 'Sky is [blue] and grass is [green]::5,5:200,200:0@', 0, 10.0, 1);
        $insensitive = $this->createQuestion($f['course'], $quiz, 2, self::FILL_BLANKS, 'Lowercase red', 5.0, 'case:false');
        $this->createAnswer($insensitive, 'Pick [Red]::5:200:0@', 0, 5.0, 1);
        $sensitive = $this->createQuestion($f['course'], $quiz, 3, self::FILL_BLANKS_COMBINATION, 'Exact Red', 5.0);
        $this->createAnswer($sensitive, 'Pick [Red]::5:200:0@', 0, 5.0, 1);
        $alternatives = $this->createQuestion($f['course'], $quiz, 4, self::FILL_BLANKS, 'Either colour', 5.0, 'case:false');
        $this->createAnswer($alternatives, 'Pick [Red||Pink]::5:200:0@', 0, 5.0, 1);
        $menu = $this->createQuestion($f['course'], $quiz, 5, self::FILL_BLANKS, 'Menu', 5.0, 'case:false');
        $this->createAnswer($menu, 'Pick [Red|Pink]::5:200:0@', 0, 5.0, 1);
        $hashed = $this->createQuestion($f['course'], $quiz, 9, self::FILL_BLANKS, 'Hashed menu', 5.0, 'case:false');
        $this->createAnswer($hashed, 'Pick [Red|Pink]::5:200:0@', 0, 5.0, 1);
        $separator = $this->createQuestion($f['course'], $quiz, 6, self::FILL_BLANKS, 'Other separators', 5.0);
        $this->createAnswer($separator, 'Pick {Mars} or {Venus}::2,3:200,200:1@', 0, 5.0, 1);
        $empty = $this->createQuestion($f['course'], $quiz, 7, self::FILL_BLANKS, 'No blank', 0.0);
        $this->createAnswer($empty, 'A text without any blank::0:200:0@', 0, 0.0, 1);
        $this->createQuestion($f['course'], $quiz, 8, self::FILL_BLANKS, 'No answer row', 0.0);
        $this->getEntityManager()->flush();

        $scoreless = static fn (string $student): string => 'Pick [x]['.$student.']::5:200:0@';
        $this->createAttempt($f['learners'][0], $quiz, $f['course'], '', [
            [$scored, 'Sky is [blue][blue][1] and grass is [green][green][1]::5,5:200,200:0@'],
            [$insensitive, $scoreless('red')],
            [$sensitive, $scoreless('red')],
            [$alternatives, $scoreless('pink')],
            [$menu, $scoreless('red')],
            [$separator, 'Pick {Mars}{Mars}{1} or {Venus}{Mars}{0}::2,3:200,200:1@'],
        ]);
        $this->createAttempt($f['learners'][1], $quiz, $f['course'], '', [
            [$scored, 'Sky is [blue][blue][1] and grass is [green][red][0]::5,5:200,200:0@'],
            [$insensitive, $scoreless('green')],
            [$sensitive, $scoreless('Red')],
            [$alternatives, $scoreless('blue')],
            [$menu, $scoreless('pink')],
        ]);
        $this->createAttempt($f['learners'][2], $quiz, $f['course'], '', [
            [$scored, 'Sky is [blue][][0] and grass is [green][][0]::5,5:200,200:0@'],
            [$menu, $scoreless('red')],
        ]);
        $this->createAttempt($f['learners'][0], $quiz, $f['course'], '', [[$hashed, $scoreless(sha1('red'))]]);
        $this->createAttempt($f['learners'][1], $quiz, $f['course'], '', [[$hashed, $scoreless(sha1('pink'))]]);

        $questions = $this->report($f['teacher'], $quiz, $f['course'])->toArray()['questions'];
        $byTitle = [];
        foreach ($questions as $question) {
            $byTitle[$question['title']] = $question;
        }

        $colours = $byTitle['Colours'];
        $this->assertTrue($colours['usesSpecialCounting']);
        $this->assertTrue($colours['countingAvailable']);
        $this->assertSame(['blue', 'green'], array_column($colours['answers'], 'answer'), 'Blanks are labelled with their expected word, without the brackets.');
        $this->assertEquals([5, 5], array_column($colours['answers'], 'score'));
        $this->assertSame([2, 1], array_column($colours['answers'], 'selectedCount'), 'Right answers per blank; an empty or wrong blank is not counted.');
        $this->assertSame([66.67, 33.33], array_column($colours['answers'], 'selectedPercentage'));
        $this->assertSame(3, $colours['totalSelections']);
        $this->assertSame([1], array_column($byTitle['Lowercase red']['answers'], 'selectedCount'), 'Without case sensitivity "red" matches "Red".');
        $this->assertSame([1], array_column($byTitle['Exact Red']['answers'], 'selectedCount'), 'The combination type is case sensitive: only "Red" matches.');
        $this->assertSame([1], array_column($byTitle['Either colour']['answers'], 'selectedCount'), 'An alternative of Red||Pink matches.');
        $this->assertSame([2], array_column($byTitle['Menu']['answers'], 'selectedCount'), 'A menu only accepts its first option.');
        $this->assertSame([1], array_column($byTitle['Hashed menu']['answers'], 'selectedCount'), 'The browser may send the first option hashed; another hashed option is wrong.');
        $this->assertSame(['Mars', 'Venus'], array_column($byTitle['Other separators']['answers'], 'answer'), 'The blank separator of the question is honoured.');
        $this->assertSame([1, 0], array_column($byTitle['Other separators']['answers'], 'selectedCount'));
        $this->assertSame([], $byTitle['No blank']['answers']);
        $this->assertTrue($byTitle['No blank']['countingAvailable']);
        $this->assertSame([], $byTitle['No answer row']['answers'], 'A question without any answer row has nothing to count.');
    }

    public function testMatchingAndHotspotQuestionsAreCountedByTheirOwnRules(): void
    {
        $f = $this->createContext('rbq_special');
        $quiz = $this->createQuiz($f['course'], 'Special exercise');
        $matching = $this->createQuestion($f['course'], $quiz, 1, self::MATCHING, 'Match', 6.0);
        $animal = $this->createAnswer($matching, 'Animal', 0, 0.0, 1);
        $plant = $this->createAnswer($matching, 'Plant', 0, 0.0, 2);
        $this->createAnswer($matching, 'Cat', 1, 3.0, 3);
        $this->createAnswer($matching, '<b>Rose</b>', 2, 3.0, 4);
        $hotspot = $this->createQuestion($f['course'], $quiz, 2, self::HOTSPOT, 'Click on the zones', 6.0);
        $zoneA = $this->createAnswer($hotspot, 'Zone A', 1, 3.0, 1);
        $zoneB = $this->createAnswer($hotspot, 'Zone B', 1, 3.0, 2);
        $noZone = $this->createQuestion($f['course'], $quiz, 3, self::HOTSPOT, 'Hotspot without zones', 0.0);
        $this->getEntityManager()->flush();

        $one = $this->createAttempt($f['learners'][0], $quiz, $f['course'], '', [[$matching, (string) $animal->getIid()]]);
        $two = $this->createAttempt($f['learners'][1], $quiz, $f['course'], '', [[$matching, (string) $animal->getIid()]]);
        $this->createAttempt($f['learners'][2], $quiz, $f['course'], '', [[$matching, (string) $plant->getIid()], [$matching, '']]);
        $unfinished = $this->createAttempt($f['learners'][2], $quiz, $f['course'], 'incomplete', []);
        foreach ([[$one, $f['learners'][0], $zoneA, true], [$one, $f['learners'][0], $zoneB, true], [$two, $f['learners'][1], $zoneA, true], [$two, $f['learners'][1], $zoneB, false], [$unfinished, $f['learners'][2], $zoneA, true]] as [$attempt, $user, $zone, $correct]) {
            $this->getEntityManager()->persist(
                (new TrackEHotspot())
                    ->setHotspotUserId((int) $user->getId())
                    ->setHotspotExeId((int) $attempt->getExeId())
                    ->setHotspotQuestionId((int) $hotspot->getIid())
                    ->setHotspotAnswerId((int) $zone->getIid())
                    ->setHotspotCorrect($correct)
                    ->setHotspotCoordinate('0;0|10;10')
            );
        }
        $this->getEntityManager()->flush();

        $data = $this->report($f['teacher'], $quiz, $f['course'])->toArray();
        $byTitle = [];
        foreach ($data['questions'] as $question) {
            $byTitle[$question['title']] = $question;
        }

        $match = $byTitle['Match'];
        $this->assertSame(['Cat → Animal', 'Rose → Plant'], array_column($match['answers'], 'answer'), 'Each target is labelled with the item that belongs to it, without markup.');
        $this->assertSame([2, 1], array_column($match['answers'], 'selectedCount'));
        $this->assertSame([66.67, 33.33], array_column($match['answers'], 'selectedPercentage'));
        $this->assertEquals([3, 3], array_column($match['answers'], 'score'));
        $this->assertTrue($match['countingAvailable']);
        $zones = $byTitle['Click on the zones'];
        $this->assertSame(['Zone A', 'Zone B'], array_column($zones['answers'], 'answer'));
        $this->assertSame([2, 1], array_column($zones['answers'], 'selectedCount'), 'A zone counts once per learner who hit it, from finished attempts only.');
        $this->assertSame([66.67, 33.33], array_column($zones['answers'], 'selectedPercentage'));
        $this->assertSame([], $byTitle['Hotspot without zones']['answers']);
        $this->assertSame(['totalQuestions' => 3, 'totalAnswers' => 4, 'totalSelections' => 6, 'specialCountingQuestions' => 0], $data['summary']);
        $this->assertSame((int) $noZone->getIid(), $byTitle['Hotspot without zones']['questionId']);
    }

    public function testOnlyTheTeachersOfTheCourseCanOpenTheReportOfItsExercise(): void
    {
        $f = $this->createContext('rbq_access');
        $quiz = $this->createQuiz($f['course'], 'Private exercise');
        $question = $this->createQuestion($f['course'], $quiz, 1, self::UNIQUE, 'Secret question text', 1.0);
        $this->createAnswer($question, 'Secret answer text', 1, 1.0, 1);
        $this->getEntityManager()->flush();
        $outsider = $this->createUser('rbq_access_outsider');
        $foreignCourse = $this->createCourse('Foreign course rbq');
        $foreignTeacher = $this->createUser('rbq_access_foreign_teacher', '', '', 'ROLE_TEACHER');
        $foreignCourse->addUserAsTeacher($foreignTeacher);
        $f['course']->setVisibility(Course::CLOSED);
        $courseRepository = self::getContainer()->get(CourseRepository::class);
        $courseRepository->update($f['course']);
        $courseRepository->update($foreignCourse);

        foreach ([$f['learners'][0], $outsider] as $user) {
            $response = $this->report($user, $quiz, $f['course']);
            $this->assertSame(403, $response->getStatusCode());
            $this->assertStringNotContainsString('Secret', $response->getContent(false));
        }
        $this->assertSame(403, $this->report($foreignTeacher, $quiz, $foreignCourse)->getStatusCode(), 'A teacher cannot read the exercise of another course through their own course id.');
        $this->assertSame(404, $this->report($f['teacher'], null, $f['course'], 0, 987654)->getStatusCode(), 'An unknown exercise is not found.');
        $this->assertSame(400, $this->report($f['teacher'], null, $f['course'], 0, 0)->getStatusCode(), 'The exercise id must be positive.');
        $this->assertSame(200, $this->report($f['teacher'], $quiz, $f['course'])->getStatusCode());
    }

    public function testATeacherInStudentViewCannotOpenTheReport(): void
    {
        $f = $this->createContext('rbq_student_view');
        $quiz = $this->createQuiz($f['course'], 'Student view exercise');
        $question = $this->createQuestion($f['course'], $quiz, 1, self::UNIQUE, 'Question', 1.0);
        $this->createAnswer($question, 'Answer', 1, 1.0, 1);
        $this->getEntityManager()->flush();
        self::getContainer()->get(SettingsManager::class)->updateSetting('course.student_view_enabled', 'true');
        $client = $this->createClientWithCredentials($this->getUserTokenFromUser($f['teacher']));
        $url = '/api/exercise/runtime/'.$quiz->getIid().'/report-by-question?cid='.$f['course']->getId().'&sid=0';
        $toggle = '/toggle_student_view?cid='.$f['course']->getId().'&sid=0';

        $this->assertSame(200, $client->request('GET', $url)->getStatusCode());
        $client->request('GET', $toggle)->getStatusCode();
        $this->assertSame(403, $client->request('GET', $url)->getStatusCode(), 'In the student view the teacher sees what a learner sees: no report.');
        $client->request('GET', $toggle)->getStatusCode();
        $this->assertSame(200, $client->request('GET', $url)->getStatusCode());
    }

    public function testTheReportAndTheQuestionStatisticsCanBeDownloadedAsPdfByATeacherOnly(): void
    {
        $f = $this->createContext('rbq_pdf');
        $quiz = $this->createQuiz($f['course'], 'Exported exercise');
        $question = $this->createQuestion($f['course'], $quiz, 1, self::UNIQUE, 'Exported question', 2.0);
        $answer = $this->createAnswer($question, 'Exported answer', 1, 2.0, 1);
        $this->getEntityManager()->flush();
        $this->createAttempt($f['learners'][0], $quiz, $f['course'], '', [[$question, (string) $answer->getIid()]]);

        foreach (['report-by-question.pdf', 'question-stats.pdf'] as $document) {
            $url = '/api/exercise/runtime/'.$quiz->getIid().'/'.$document.'?cid='.$f['course']->getId().'&sid=0';
            $teacher = $this->request($f['teacher'], $url);
            $this->assertSame(200, $teacher->getStatusCode(), $document);
            $this->assertStringContainsString('application/pdf', $teacher->getHeaders(false)['content-type'][0], $document);
            $this->assertStringStartsWith('%PDF', $teacher->getContent(false), $document);
            $this->assertGreaterThanOrEqual(400, $this->request($f['learners'][0], $url)->getStatusCode(), 'A learner must not download '.$document);
        }
    }

    public function testTheQuestionStatisticsAreFilteredByUsersAndGroups(): void
    {
        $f = $this->createContext('rbq_filter');
        $quiz = $this->createQuiz($f['course'], 'Filtered exercise');
        $question = $this->createQuestion($f['course'], $quiz, 1, self::UNIQUE, 'Filtered question', 2.0);
        $answer = $this->createAnswer($question, 'Right', 1, 2.0, 1);
        $groups = [];
        foreach (['Full group', 'Empty group'] as $title) {
            $group = (new CGroup())->setTitle($title)->setParent($f['course'])->setCreator($f['teacher'])->setMaxStudent(100)->addCourseLink($f['course']);
            $this->getEntityManager()->persist($group);
            $groups[] = $group;
        }
        $this->getEntityManager()->persist((new CGroupRelUser())->setGroup($groups[0])->setUser($f['learners'][1])->setCId((int) $f['course']->getId())->setStatus(1)->setRole(''));
        $this->getEntityManager()->flush();
        foreach ($f['learners'] as $learner) {
            $this->createAttempt($learner, $quiz, $f['course'], '', [[$question, (string) $answer->getIid()]]);
        }

        $url = '/api/exercise/runtime/'.$quiz->getIid().'/question-stats?cid='.$f['course']->getId().'&sid=0';
        $answered = fn (string $filter): int => $this->request($f['teacher'], $url.$filter)->toArray()['questions'][0]['answeredAttempts'];
        [$first, $second] = [(int) $f['learners'][0]->getId(), (int) $f['learners'][1]->getId()];
        [$full, $empty] = [(int) $groups[0]->getIid(), (int) $groups[1]->getIid()];

        $this->assertSame(3, $answered(''));
        $this->assertSame(1, $answered('&users='.$first));
        $this->assertSame(1, $answered('&groups='.$full));
        $this->assertSame(2, $answered('&users='.$first.'&groups='.$full), 'The chosen users and the members of the groups.');
        $this->assertSame(1, $answered('&users='.$second.'&groups='.$full), 'Nobody counts twice.');
        $this->assertSame(0, $answered('&groups='.$empty), 'A group without members has no attempts, instead of those of everybody.');

        $data = $this->request($f['teacher'], $url.'&users='.$first)->toArray();
        $this->assertContains($second, array_column($data['userOptions'], 'value'));
        $this->assertSame(['Empty group', 'Full group'], (static function (array $titles): array {
            sort($titles);

            return $titles;
        })(array_column($data['groupOptions'], 'label')));
        $this->assertStringContainsString('users='.$first, $data['actionUrls']['questionStatsPdf']);
    }

    /**
     * @return array{course: Course, teacher: User, learners: list<User>}
     */
    private function createContext(string $prefix): array
    {
        $course = $this->createCourse('Report by question '.$prefix);
        $teacher = $this->createUser($prefix.'_teacher', '', '', 'ROLE_TEACHER');
        $course->addUserAsTeacher($teacher);
        $learners = [];
        foreach ([1, 2, 3] as $number) {
            $learner = $this->createUser($prefix.'_learner_'.$number);
            $course->addUserAsStudent($learner);
            $learners[] = $learner;
        }
        self::getContainer()->get(CourseRepository::class)->update($course);

        return ['course' => $course, 'teacher' => $teacher, 'learners' => $learners];
    }

    private function createQuiz(Course $course, string $title): CQuiz
    {
        $em = $this->getEntityManager();
        $quiz = (new CQuiz())
            ->setTitle($title)
            ->setCreator($this->getAdmin())
            ->setParent($course)
            ->setMaxAttempt(0)
            ->addCourseLink($course, null, null, ResourceLink::VISIBILITY_PUBLISHED)
        ;
        $em->getRepository(CQuiz::class)->create($quiz);

        return $quiz;
    }

    private function createQuestion(Course $course, CQuiz $quiz, int $order, int $type, string $title, float $weight, string $extra = ''): CQuizQuestion
    {
        $em = $this->getEntityManager();
        $question = (new CQuizQuestion())
            ->setQuestion($title)
            ->setDescription('')
            ->setType($type)
            ->setLevel(1)
            ->setPosition($order)
            ->setPonderation($weight)
            ->setExtra($extra)
            ->setCreator($this->getAdmin())
            ->setParent($course)
            ->addCourseLink($course, null, null, ResourceLink::VISIBILITY_PUBLISHED)
        ;
        $em->getRepository(CQuizQuestion::class)->create($question);
        $em->persist((new CQuizRelQuestion())->setQuiz($quiz)->setQuestion($question)->setQuestionOrder($order));

        return $question;
    }

    private function createAnswer(CQuizQuestion $question, string $text, int $correct, float $score, int $position): CQuizAnswer
    {
        $answer = (new CQuizAnswer())->setQuestion($question)->setAnswer($text)->setCorrect($correct)->setComment('')->setPonderation($score)->setPosition($position);
        $this->getEntityManager()->persist($answer);
        $this->getEntityManager()->flush();

        return $answer;
    }

    /**
     * @param list<array{0: CQuizQuestion, 1: string}> $rows
     */
    private function createAttempt(User $user, CQuiz $quiz, Course $course, string $status, array $rows, ?Session $session = null): TrackEExercise
    {
        $em = $this->getEntityManager();
        $attempt = (new TrackEExercise())
            ->setUser($user)
            ->setCourse($course)
            ->setSession($session)
            ->setQuiz($quiz)
            ->setStatus($status)
            ->setScore(0.0)
            ->setMaxScore(10.0)
            ->setDataTracking('')
            ->setUserIp('127.0.0.1')
            ->setOrigLpId(0)
            ->setOrigLpItemId(0)
            ->setOrigLpItemViewId(0)
        ;
        $em->persist($attempt);
        foreach ($rows as $position => [$question, $answer]) {
            $em->persist(
                (new TrackEAttempt())
                    ->setTrackEExercise($attempt)
                    ->setUser($user)
                    ->setQuestionId((int) $question->getIid())
                    ->setAnswer($answer)
                    ->setPosition($position + 1)
                    ->setMarks(0.0)
                    ->setTeacherComment('')
                    ->setTms(new DateTime())
                    ->setSecondsSpent(5)
            );
        }
        $em->flush();

        return $attempt;
    }

    private function report(User $user, ?CQuiz $quiz, Course $course, int $sessionId = 0, ?int $exerciseId = null): ResponseInterface
    {
        $id = $exerciseId ?? (int) $quiz?->getIid();

        return $this->request($user, '/api/exercise/runtime/'.$id.'/report-by-question?cid='.$course->getId().'&sid='.$sessionId);
    }

    private function request(User $user, string $url): ResponseInterface
    {
        $client = $this->createClientWithCredentials($this->getUserTokenFromUser($user));
        $response = $client->request('GET', $url);
        $response->getStatusCode();

        return $response;
    }
}
