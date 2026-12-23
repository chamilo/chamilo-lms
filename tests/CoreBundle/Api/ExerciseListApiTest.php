<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Api;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\GradebookCategory;
use Chamilo\CoreBundle\Entity\GradebookLink;
use Chamilo\CoreBundle\Entity\ResourceLink;
use Chamilo\CoreBundle\Entity\TrackEExercise;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Repository\Node\CourseRepository;
use Chamilo\CoreBundle\Service\Gradebook\GradebookLinkManager;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\CourseBundle\Entity\CLp;
use Chamilo\CourseBundle\Entity\CLpItem;
use Chamilo\CourseBundle\Entity\CQuiz;
use Chamilo\CourseBundle\Entity\CQuizCategory;
use Chamilo\CourseBundle\Entity\CQuizQuestion;
use Chamilo\CourseBundle\Entity\CQuizRelQuestion;
use Chamilo\CourseBundle\Repository\CLpItemRepository;
use Chamilo\CourseBundle\Repository\CLpRepository;
use Chamilo\CourseBundle\Repository\CQuizQuestionRepository;
use Chamilo\CourseBundle\Repository\CQuizRepository;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;
use DateTime;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * The exercises tool is where a teacher publishes, hides, copies and deletes tests and where learners find the ones they
 * may take. What each role is shown, and which actions are refused (learning path, gradebook lock, administrator-only
 * settings), decides who can sit or destroy an exam, so the list and its actions are pinned together.
 */
final class ExerciseListApiTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    public function testTeacherSeesEveryExerciseWithItsCountsAndManagementFlags(): void
    {
        [$course, $teacher, $learner] = $this->createContext('list_teacher');
        $alpha = $this->newQuiz($course, 'Alpha');
        $beta = $this->newQuiz($course, 'Beta');
        $this->addQuestion($course, $alpha, 'First', 1);
        $this->addQuestion($course, $alpha, 'Second', 2);
        $this->createAttempt($course, $alpha, $learner);
        $this->hide($course, $beta);

        $data = $this->listExercises($teacher, $course)->toArray();

        $this->assertTrue($data['canManage']);
        $this->assertTrue($data['canCreate']);
        $this->assertSame(2, $data['totalItems']);
        $this->assertSame(['Alpha', 'Beta'], array_column($data['items'], 'title'), 'Exercises are listed alphabetically, hidden ones included.');
        $items = array_column($data['items'], null, 'title');
        $this->assertTrue($items['Alpha']['visible']);
        $this->assertSame(2, $items['Alpha']['questionCount']);
        $this->assertSame(1, $items['Alpha']['attemptCount']);
        $this->assertFalse($items['Beta']['visible']);
        $this->assertSame(0, $items['Beta']['questionCount']);
        $this->assertTrue($items['Alpha']['canEdit']);
        $this->assertTrue($items['Alpha']['canDelete']);
        $this->assertTrue($items['Beta']['canOpen'], 'A teacher can still open a hidden exercise to preview it.');
        $this->assertArrayHasKey('allowExerciseCategories', $data['settings']);
    }

    public function testLearnerOnlySeesPublishedExercisesThatAreCurrentlyAvailable(): void
    {
        [$course, , $learner] = $this->createContext('list_learner');
        $open = $this->newQuiz($course, 'Open now');
        $hidden = $this->newQuiz($course, 'Hidden draft');
        $expired = $this->newQuiz($course, 'Already closed');
        $upcoming = $this->newQuiz($course, 'Opens later');
        $this->hide($course, $hidden);
        $expired->setEndTime(new DateTime('-2 days'));
        $upcoming->setStartTime(new DateTime('+2 days'));
        $this->getEntityManager()->flush();
        $this->createAttempt($course, $open, $learner);

        $data = $this->listExercises($learner, $course)->toArray();

        $this->assertFalse($data['canManage']);
        $this->assertFalse($data['canCreate']);
        $this->assertSame(['Open now'], array_column($data['items'], 'title'), 'A draft, a closed and a not yet open exercise must not be offered.');
        $this->assertFalse($data['items'][0]['canEdit']);
        $this->assertFalse($data['items'][0]['canDelete']);
        $this->assertNotNull($data['items'][0]['latestAttempt'], 'The learner sees their own last attempt.');
    }

    public function testSearchMatchesTitleAndDescriptionAndCategoryNarrowsTheList(): void
    {
        [$course, $teacher] = $this->createContext('list_filter');
        $this->settings('exercise.allow_exercise_categories', 'true');
        $algebra = $this->newQuiz($course, 'Algebra basics');
        $this->newQuiz($course, 'History quiz')->setDescription('Mentions algebra in passing');
        $this->newQuiz($course, 'Geography');
        $category = (new CQuizCategory())
            ->setCourse($course)
            ->setTitle('Maths')
            ->setDescription('')
            ->setPosition(1)
            ->setCreator($teacher)
            ->setParent($course)
            ->addCourseLink($course)
        ;
        $this->getEntityManager()->persist($category);
        $algebra->setQuizCategory($category);
        $this->getEntityManager()->flush();
        $base = '/api/exercise/list?cid='.$course->getId().'&sid=0';

        $bySearch = $this->call($teacher, 'GET', $base.'&search=ALGEBRA')->toArray();
        $byCategory = $this->call($teacher, 'GET', $base.'&categoryId='.$category->getId())->toArray();

        $this->assertSame(['Algebra basics', 'History quiz'], array_column($bySearch['items'], 'title'));
        $this->assertSame(['Algebra basics'], array_column($byCategory['items'], 'title'));
        $this->assertSame('Maths', $byCategory['categories'][0]['title']);
        $this->assertSame('Maths', $byCategory['items'][0]['categoryTitle']);
    }

    public function testAnExerciseOfALearningPathIsHiddenFromLearnersButFlaggedForTeachers(): void
    {
        [$course, $teacher, $learner] = $this->createContext('list_lp');
        $standalone = $this->newQuiz($course, 'Standalone');
        $inPath = $this->newQuiz($course, 'Inside a path');
        $this->linkToLearningPath($course, $teacher, $inPath);

        $forLearner = $this->listExercises($learner, $course)->toArray();
        $forTeacher = $this->listExercises($teacher, $course)->toArray();

        $this->assertSame(['Standalone'], array_column($forLearner['items'], 'title'));
        $items = array_column($forTeacher['items'], null, 'title');
        $this->assertTrue($items['Inside a path']['isLinkedToLearningPath']);
        $this->assertSame(1, $items['Inside a path']['learningPathUsageCount']);
        $this->assertNotSame('', $items['Inside a path']['learningPathReadOnlyMessage']);
        $this->assertTrue($items['Inside a path']['canToggleVisibilityDisabled']);
        $this->assertFalse($items['Inside a path']['canToggleVisibility']);
        $this->assertFalse($items['Standalone']['isLinkedToLearningPath']);
        $this->assertTrue($items['Standalone']['canToggleVisibility']);
        $this->assertNotNull($standalone->getIid());
    }

    public function testAUserOutsideTheCourseCannotListItsExercises(): void
    {
        [$course] = $this->createContext('list_outsider');
        $this->newQuiz($course, 'Private exam');
        // A course open to the whole platform is readable by any registered user, so close it to get a real outsider.
        $course->setVisibility(Course::CLOSED);
        self::getContainer()->get(CourseRepository::class)->update($course);
        $outsider = $this->createUser('list_outsider_user');

        $this->assertSame(403, $this->listExercises($outsider, $course)->getStatusCode());
    }

    public function testToggleVisibilityHidesAndRepublishesTheExerciseForLearners(): void
    {
        [$course, $teacher, $learner] = $this->createContext('act_visibility');
        $quiz = $this->newQuiz($course, 'Toggled');

        $hidden = $this->act($teacher, $course, 'toggle_visibility', $quiz)->toArray();
        $this->assertTrue($hidden['success']);
        $this->assertSame('Exercise hidden', $hidden['message']);
        $this->assertSame([], $this->listExercises($learner, $course)->toArray()['items']);

        $shown = $this->act($teacher, $course, 'toggle_visibility', $quiz)->toArray();
        $this->assertSame('Exercise visible', $shown['message']);
        $this->assertSame(['Toggled'], array_column($this->listExercises($learner, $course)->toArray()['items'], 'title'));
    }

    public function testVisibilityOfAnExerciseUsedInALearningPathCannotBeToggled(): void
    {
        [$course, $teacher] = $this->createContext('act_lp_visibility');
        $quiz = $this->newQuiz($course, 'Managed by the path');
        $this->linkToLearningPath($course, $teacher, $quiz);

        $this->assertSame(403, $this->act($teacher, $course, 'toggle_visibility', $quiz)->getStatusCode());

        $this->assertTrue($this->isVisible($course, $quiz), 'The refused toggle must leave the exercise published.');
    }

    public function testLearnerCannotRunAnyListAction(): void
    {
        [$course, , $learner] = $this->createContext('act_learner');
        $quiz = $this->newQuiz($course, 'Not for learners');
        $this->createAttempt($course, $quiz, $learner);

        foreach (['toggle_visibility', 'toggle_auto_launch', 'copy', 'delete', 'clean_results'] as $action) {
            $this->assertSame(403, $this->act($learner, $course, $action, $quiz)->getStatusCode(), $action.' must be refused.');
        }
        $this->assertSame(403, $this->call($learner, 'POST', $this->actionUrl($course), ['action' => 'clean_all_results'])->getStatusCode());

        $this->assertTrue($this->isVisible($course, $quiz));
        $this->assertFalse($this->reloadQuiz($quiz)->isAutoLaunch());
        $this->assertSame(1, $this->countAttempts($quiz));
        $this->assertCount(1, $this->quizzesTitled('Not for learners'));
    }

    public function testRestrictedActionsAreLeftToAdministratorsWhenTheSettingLimitsTeacherAccess(): void
    {
        [$course, $teacher] = $this->createContext('act_limited');
        $admin = $this->createUser('act_limited_admin', '', '', 'ROLE_ADMIN');
        $quiz = $this->newQuiz($course, 'Restricted');
        $this->settings('exercise.limit_exercise_teacher_access', 'true');

        $this->assertSame(403, $this->act($teacher, $course, 'toggle_visibility', $quiz)->getStatusCode());
        $this->assertSame(403, $this->act($teacher, $course, 'delete', $quiz)->getStatusCode());
        $this->assertTrue($this->isVisible($course, $quiz));
        $this->assertCount(1, $this->quizzesTitled('Restricted'));

        $this->assertSame(201, $this->act($admin, $course, 'toggle_visibility', $quiz)->getStatusCode());
        $this->assertFalse($this->isVisible($course, $quiz));
    }

    public function testAutoLaunchCanBelongToOnlyOneExerciseAtATime(): void
    {
        [$course, $teacher] = $this->createContext('act_autolaunch');
        $first = $this->newQuiz($course, 'First launcher');
        $second = $this->newQuiz($course, 'Second launcher');

        $this->assertSame('Autolaunch enabled', $this->act($teacher, $course, 'toggle_auto_launch', $first)->toArray()['message']);
        $this->assertTrue($this->reloadQuiz($first)->isAutoLaunch());

        $this->act($teacher, $course, 'toggle_auto_launch', $second);
        $this->assertFalse($this->reloadQuiz($first)->isAutoLaunch(), 'Launching another exercise must switch the first one off.');
        $this->assertTrue($this->reloadQuiz($second)->isAutoLaunch());

        $this->assertSame('Autolaunch disabled', $this->act($teacher, $course, 'toggle_auto_launch', $second)->toArray()['message']);
        $this->assertFalse($this->reloadQuiz($second)->isAutoLaunch());
    }

    public function testCopyDuplicatesTheExerciseWithQuestionsOfItsOwn(): void
    {
        [$course, $teacher] = $this->createContext('act_copy');
        $source = $this->newQuiz($course, 'Original exam');
        $source->setMaxAttempt(3)->setPassPercentage(70);
        $this->getEntityManager()->flush();
        $first = $this->addQuestion($course, $source, 'Q one', 1);
        $second = $this->addQuestion($course, $source, 'Q two', 2);

        $response = $this->act($teacher, $course, 'copy', $source)->toArray();

        $this->assertSame('Exercise copied', $response['message']);
        $copy = $this->quizzesTitled('Original exam - Copy')[0];
        $this->assertSame(3, $copy->getMaxAttempt());
        $this->assertSame(70, $copy->getPassPercentage());
        $copiedIds = array_map(
            static fn (CQuizRelQuestion $relation): int => (int) $relation->getQuestion()->getIid(),
            $this->getEntityManager()->getRepository(CQuizRelQuestion::class)->findBy(['quiz' => $copy], ['questionOrder' => 'ASC']),
        );
        $this->assertCount(2, $copiedIds);
        $this->assertNotContains((int) $first->getIid(), $copiedIds, 'A plain copy must not share its questions with the source.');
        $this->assertNotContains((int) $second->getIid(), $copiedIds);
        $this->assertCount(1, $this->quizzesTitled('Original exam'), 'The source stays untouched.');
    }

    public function testDeleteRemovesTheExerciseFromTheCourseAndFromTheGradebook(): void
    {
        [$course, $teacher] = $this->createContext('act_delete');
        $quiz = $this->newQuiz($course, 'Short lived');
        $this->linkToGradebook($course, $quiz, false);
        $this->assertNotEmpty($this->gradebookLinks($course, $quiz));

        $this->assertSame('Exercise deleted', $this->act($teacher, $course, 'delete', $quiz)->toArray()['message']);

        $this->assertSame([], array_column($this->listExercises($teacher, $course)->toArray()['items'], 'title'));
        $this->assertSame([], $this->gradebookLinks($course, $quiz), 'A deleted exercise must not keep feeding the gradebook.');
    }

    public function testAGradebookLockedExerciseCannotBeDeletedOrHaveItsResultsCleaned(): void
    {
        [$course, $teacher, $learner] = $this->createContext('act_locked');
        $this->settings('gradebook.gradebook_locking_enabled', 'true');
        $quiz = $this->newQuiz($course, 'Published grades');
        $this->linkToGradebook($course, $quiz, true);
        $this->createAttempt($course, $quiz, $learner);

        $this->assertSame(403, $this->act($teacher, $course, 'delete', $quiz)->getStatusCode());
        $this->assertSame(403, $this->act($teacher, $course, 'clean_results', $quiz)->getStatusCode());

        $this->assertCount(1, $this->quizzesTitled('Published grades'));
        $this->assertSame(1, $this->countAttempts($quiz));
        $listed = $this->listExercises($teacher, $course)->toArray()['items'][0];
        $this->assertTrue($listed['isGradebookLocked']);
        $this->assertFalse($listed['canDelete']);
        $this->assertTrue($listed['canDeleteDisabled']);
    }

    public function testCleanResultsRemovesOnlyTheAttemptsOfThatExercise(): void
    {
        [$course, $teacher, $learner] = $this->createContext('act_clean');
        $target = $this->newQuiz($course, 'Cleaned');
        $other = $this->newQuiz($course, 'Kept');
        $this->createAttempt($course, $target, $learner);
        $this->createAttempt($course, $target, $learner);
        $this->createAttempt($course, $other, $learner);

        $response = $this->act($teacher, $course, 'clean_results', $target)->toArray();

        $this->assertSame('Cleaned: 2 results cleaned', $response['message']);
        $this->assertSame(0, $this->countAttempts($target));
        $this->assertSame(1, $this->countAttempts($other));
    }

    public function testTeachersCannotCleanResultsWhenThePlatformReservesItToAdministrators(): void
    {
        [$course, $teacher, $learner] = $this->createContext('act_clean_denied');
        $admin = $this->createUser('act_clean_denied_admin', '', '', 'ROLE_ADMIN');
        $quiz = $this->newQuiz($course, 'Protected results');
        $this->createAttempt($course, $quiz, $learner);
        $this->settings('exercise.disable_clean_exercise_results_for_teachers', 'true');

        $this->assertSame(403, $this->act($teacher, $course, 'clean_results', $quiz)->getStatusCode());
        $this->assertSame(403, $this->call($teacher, 'POST', $this->actionUrl($course), ['action' => 'clean_all_results'])->getStatusCode());
        $this->assertSame(1, $this->countAttempts($quiz));

        $this->assertSame(201, $this->act($admin, $course, 'clean_results', $quiz)->getStatusCode());
        $this->assertSame(0, $this->countAttempts($quiz));
        $settings = $this->listExercises($teacher, $course)->toArray()['settings'];
        $this->assertFalse($settings['canCleanAllResults']);
    }

    public function testCleanAllResultsSkipsTheExercisesLockedByTheGradebook(): void
    {
        [$course, $teacher, $learner] = $this->createContext('act_clean_all');
        $this->settings('gradebook.gradebook_locking_enabled', 'true');
        $free = $this->newQuiz($course, 'Free');
        $locked = $this->newQuiz($course, 'Locked');
        $this->linkToGradebook($course, $locked, true);
        $this->createAttempt($course, $free, $learner);
        $this->createAttempt($course, $free, $learner);
        $this->createAttempt($course, $locked, $learner);

        $response = $this->call($teacher, 'POST', $this->actionUrl($course), ['action' => 'clean_all_results'])->toArray();

        $this->assertSame('2 results cleaned', $response['message']);
        $this->assertSame(0, $this->countAttempts($free));
        $this->assertSame(1, $this->countAttempts($locked), 'Grades already published must survive a bulk clean.');
    }

    public function testBulkActionsReportWhatWasProcessedAndWhatWasSkipped(): void
    {
        [$course, $teacher, $learner] = $this->createContext('act_bulk');
        $one = $this->newQuiz($course, 'Bulk one');
        $two = $this->newQuiz($course, 'Bulk two');
        $inPath = $this->newQuiz($course, 'Bulk in a path');
        $this->linkToLearningPath($course, $teacher, $inPath);
        $ids = [(int) $one->getIid(), (int) $two->getIid(), (int) $inPath->getIid(), 999999, 0, (int) $one->getIid()];

        $off = $this->call($teacher, 'POST', $this->actionUrl($course), ['action' => 'bulk_deactivate', 'exerciseIds' => $ids])->toArray();

        $this->assertSame(2, $off['processedCount']);
        $this->assertSame(2, $off['skippedCount'], 'The learning path exercise and the unknown id are skipped, the duplicate and 0 are ignored.');
        $this->assertSame('2 exercises updated (2 skipped)', $off['message']);
        $this->assertFalse($this->isVisible($course, $one));
        $this->assertFalse($this->isVisible($course, $two));
        $this->assertTrue($this->isVisible($course, $inPath));
        $this->assertSame([], $this->listExercises($learner, $course)->toArray()['items']);

        $on = $this->call($teacher, 'POST', $this->actionUrl($course), ['action' => 'bulk_activate', 'exerciseIds' => [(int) $one->getIid(), (int) $two->getIid()]])->toArray();
        $this->assertSame(2, $on['processedCount']);
        $this->assertTrue($this->isVisible($course, $one));

        $deleted = $this->call($teacher, 'POST', $this->actionUrl($course), ['action' => 'bulk_delete', 'exerciseIds' => [(int) $one->getIid(), (int) $two->getIid()]])->toArray();
        $this->assertSame('2 exercises deleted (0 skipped)', $deleted['message']);
        $this->assertSame(['Bulk in a path'], array_column($this->listExercises($teacher, $course)->toArray()['items'], 'title'));
    }

    public function testMalformedActionRequestsAreRejectedWithoutChangingAnything(): void
    {
        [$course, $teacher] = $this->createContext('act_invalid');
        $other = $this->createCourse('Exercise list foreign');
        $foreign = $this->newQuiz($other, 'Foreign exam');
        $quiz = $this->newQuiz($course, 'Stays as it is');
        $url = $this->actionUrl($course);

        $this->assertSame(400, $this->call($teacher, 'POST', $url, ['action' => 'explode', 'exerciseId' => (int) $quiz->getIid()])->getStatusCode(), 'Unknown action');
        $this->assertSame(400, $this->call($teacher, 'POST', $url, ['action' => 'delete'])->getStatusCode(), 'Missing exercise id');
        $this->assertSame(400, $this->call($teacher, 'POST', $url, ['action' => 'bulk_delete', 'exerciseIds' => []])->getStatusCode(), 'Empty selection');
        $this->assertSame(404, $this->call($teacher, 'POST', $url, ['action' => 'delete', 'exerciseId' => 987654])->getStatusCode(), 'Unknown exercise');
        $this->assertSame(404, $this->call($teacher, 'POST', $url, ['action' => 'delete', 'exerciseId' => (int) $foreign->getIid()])->getStatusCode(), 'An exercise of another course must not be reachable');

        $this->assertCount(1, $this->quizzesTitled('Stays as it is'));
        $this->assertCount(1, $this->quizzesTitled('Foreign exam'));
    }

    /**
     * @return array{0: Course, 1: User, 2: User}
     */
    private function createContext(string $prefix): array
    {
        $this->settings('exercise.limit_exercise_teacher_access', 'false');
        $this->settings('exercise.disable_clean_exercise_results_for_teachers', 'false');

        $course = $this->createCourse('Exercise list '.$prefix);
        $teacher = $this->createUser($prefix.'_teacher', '', '', 'ROLE_TEACHER');
        $learner = $this->createUser($prefix.'_learner');
        $course->addUserAsTeacher($teacher);
        $course->addUserAsStudent($learner);
        self::getContainer()->get(CourseRepository::class)->update($course);

        return [$course, $teacher, $learner];
    }

    private function settings(string $name, string $value): void
    {
        self::getContainer()->get(SettingsManager::class)->updateSetting($name, $value);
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

    private function listExercises(User $user, Course $course): ResponseInterface
    {
        return $this->call($user, 'GET', '/api/exercise/list?cid='.$course->getId().'&sid=0');
    }

    private function actionUrl(Course $course): string
    {
        return '/api/exercise/list/action?cid='.$course->getId().'&sid=0';
    }

    private function act(User $user, Course $course, string $action, CQuiz $quiz): ResponseInterface
    {
        return $this->call($user, 'POST', $this->actionUrl($course), ['action' => $action, 'exerciseId' => (int) $quiz->getIid()]);
    }

    private function newQuiz(Course $course, string $title): CQuiz
    {
        $quiz = (new CQuiz())
            ->setTitle($title)
            ->setCreator($this->getAdmin())
            ->setParent($course)
            ->addCourseLink($course)
        ;
        self::getContainer()->get(CQuizRepository::class)->create($quiz);

        return $quiz;
    }

    private function addQuestion(Course $course, CQuiz $quiz, string $title, int $order): CQuizQuestion
    {
        $question = (new CQuizQuestion())
            ->setQuestion($title)
            ->setType(1)
            ->setLevel(1)
            ->setPosition($order)
            ->setPonderation(10.0)
            ->setCreator($this->getAdmin())
            ->setParent($course)
            ->addCourseLink($course)
        ;
        self::getContainer()->get(CQuizQuestionRepository::class)->create($question);

        $relation = (new CQuizRelQuestion())
            ->setQuiz($quiz)
            ->setQuestion($question)
            ->setQuestionOrder($order)
        ;
        $this->getEntityManager()->persist($relation);
        $this->getEntityManager()->flush();

        return $question;
    }

    private function createAttempt(Course $course, CQuiz $quiz, User $learner): void
    {
        $attempt = (new TrackEExercise())
            ->setQuiz($quiz)
            ->setCourse($course)
            ->setSession(null)
            ->setUser($learner)
            ->setUserIp('203.0.113.7')
            ->setScore(5.0)
            ->setMaxScore(10.0)
            ->setStatus('')
            ->setDataTracking('')
            ->setStartDate(new DateTime('-2 hours'))
            ->setExeDate(new DateTime('-1 hour'))
            ->setExeDuration(3600)
            ->setStepsCounter(1)
            ->setOrigLpId(0)
            ->setOrigLpItemId(0)
            ->setOrigLpItemViewId(0)
            ->setQuestionsToCheck('')
        ;
        $em = $this->getEntityManager();
        $em->persist($attempt);
        $em->flush();
    }

    private function hide(Course $course, CQuiz $quiz): void
    {
        self::getContainer()->get(CQuizRepository::class)->setVisibilityDraft($quiz, $course, null);
        $this->getEntityManager()->flush();
    }

    private function linkToLearningPath(Course $course, User $teacher, CQuiz $quiz): void
    {
        $container = self::getContainer();
        $lp = (new CLp())
            ->setTitle('Path of '.$quiz->getTitle())
            ->setParent($course)
            ->setCreator($teacher)
            ->setLpType(CLp::LP_TYPE)
            ->setPreventReinit(false)
            ->setMaxAttempts(0)
            ->addCourseLink($course, null, null, ResourceLink::VISIBILITY_PUBLISHED)
        ;
        $container->get(CLpRepository::class)->createLp($lp);
        $itemRepository = $container->get(CLpItemRepository::class);
        $root = $itemRepository->getRootItem((int) $lp->getIid());
        $item = (new CLpItem())
            ->setLp($lp)
            ->setRoot($root)
            ->setParent($root)
            ->setTitle('Quiz step')
            ->setItemType('quiz')
            ->setPath((string) $quiz->getIid())
            ->setRef('')
            ->setDisplayOrder(1)
            ->setPrerequisite('')
        ;
        $itemRepository->create($item);
    }

    private function linkToGradebook(Course $course, CQuiz $quiz, bool $locked): void
    {
        $em = $this->getEntityManager();
        $category = (new GradebookCategory())
            ->setTitle('Category of '.$quiz->getTitle())
            ->setCourse($course)
            ->setWeight(100)
            ->setVisible(true)
            ->setLocked(0)
        ;
        $em->persist($category);
        $em->persist((new GradebookLink())
            ->setType(1)
            ->setResourceNode($quiz->getResourceNode())
            ->setCourse($course)
            ->setCategory($category)
            ->setWeight(10)
            ->setVisible(1)
            ->setLocked($locked ? 1 : 0)
            ->setCreatedAt(new DateTime()));
        $em->flush();
    }

    /**
     * @return list<GradebookLink>
     */
    private function gradebookLinks(Course $course, CQuiz $quiz): array
    {
        $this->getEntityManager()->clear();

        return array_values(self::getContainer()->get(GradebookLinkManager::class)->findLinks(
            $this->getEntityManager()->find(Course::class, (int) $course->getId()),
            null,
            1,
            (int) $quiz->getIid(),
        ));
    }

    private function reloadQuiz(CQuiz $quiz): CQuiz
    {
        $em = $this->getEntityManager();
        $em->clear();
        $reloaded = $em->find(CQuiz::class, (int) $quiz->getIid());
        $this->assertNotNull($reloaded);

        return $reloaded;
    }

    /**
     * @return list<CQuiz>
     */
    private function quizzesTitled(string $title): array
    {
        $em = $this->getEntityManager();
        $em->clear();

        return array_values(array_filter(
            $em->getRepository(CQuiz::class)->findBy(['title' => $title]),
            static fn (CQuiz $quiz): bool => null !== $quiz->getResourceNode() && !$quiz->getResourceNode()->getResourceLinks()->isEmpty(),
        ));
    }

    private function countAttempts(CQuiz $quiz): int
    {
        $em = $this->getEntityManager();
        $em->clear();

        return (int) $em->createQuery('SELECT COUNT(a.exeId) FROM '.TrackEExercise::class.' a WHERE a.quiz = :quiz')
            ->setParameter('quiz', (int) $quiz->getIid())
            ->getSingleScalarResult()
        ;
    }

    private function isVisible(Course $course, CQuiz $quiz): bool
    {
        $em = $this->getEntityManager();
        $em->clear();
        $row = self::getContainer()->get(CQuizRepository::class)->findInCourseContextWithVisibility(
            (int) $quiz->getIid(),
            $em->find(Course::class, (int) $course->getId()),
            null,
        );
        $this->assertNotNull($row);

        return ResourceLink::VISIBILITY_PUBLISHED === (int) $row['visibility'];
    }
}
