<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Api;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Repository\Node\CourseRepository;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\CourseBundle\Entity\CQuiz;
use Chamilo\CourseBundle\Entity\CQuizCategory;
use Chamilo\CourseBundle\Entity\CQuizQuestion;
use Chamilo\CourseBundle\Entity\CQuizQuestionCategory;
use Chamilo\CourseBundle\Repository\CQuizQuestionRepository;
use Chamilo\CourseBundle\Repository\CQuizRepository;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * Categories organise the exercises and the questions of a course. Teachers manage both kinds from the same endpoints, so
 * the tests pin what must hold for each: titles stay unique, nothing outside the course is reachable, deleting a category
 * never deletes the exercises or questions filed under it, and learners never get in.
 */
final class ExerciseCategoryManagementApiTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    public function testTeacherManagesTheLifecycleOfAnExerciseCategory(): void
    {
        [$course, $teacher] = $this->createContext('cat_ex');

        $created = $this->act($teacher, $course, 'exercise', ['action' => 'create', 'categoryTitle' => '  Algebra  ', 'description' => 'Equations'])->toArray();
        $this->assertTrue($created['success']);
        $this->assertSame('Category added', $created['message']);
        $this->act($teacher, $course, 'exercise', ['action' => 'create', 'categoryTitle' => 'Geometry']);

        $items = $this->listCategories($teacher, $course, 'exercise')->toArray()['items'];
        $this->assertSame(['Algebra', 'Geometry'], array_column($items, 'title'), 'Categories keep their creation order and their title is trimmed.');
        $this->assertSame('Equations', $items[0]['description']);

        $id = (int) $items[0]['id'];
        $updated = $this->act($teacher, $course, 'exercise', ['action' => 'update', 'categoryId' => $id, 'categoryTitle' => 'Algebra II', 'description' => 'Harder'])->toArray();
        $this->assertSame('Category updated', $updated['message']);
        $this->assertSame('Algebra II', $this->listCategories($teacher, $course, 'exercise')->toArray()['items'][0]['title']);

        $deleted = $this->act($teacher, $course, 'exercise', ['action' => 'delete', 'categoryId' => $id])->toArray();
        $this->assertSame('Category deleted', $deleted['message']);
        $this->assertSame(['Geometry'], array_column($this->listCategories($teacher, $course, 'exercise')->toArray()['items'], 'title'));
    }

    public function testDeletingAnExerciseCategoryKeepsTheExercisesThatUsedIt(): void
    {
        [$course, $teacher] = $this->createContext('cat_ex_del');
        $category = $this->newExerciseCategory($course, $teacher, 'Doomed');
        $quiz = $this->newQuiz($course, 'Filed under it');
        $quiz->setQuizCategory($category);
        $this->getEntityManager()->flush();
        $usage = $this->listCategories($teacher, $course, 'exercise')->toArray()['items'][0];
        $this->assertSame(1, $usage['usageCount']);

        $this->act($teacher, $course, 'exercise', ['action' => 'delete', 'categoryId' => (int) $category->getId()]);

        $this->assertSame(200, $this->listCategories($teacher, $course, 'exercise')->getStatusCode());
        $em = $this->getEntityManager();
        $em->clear();
        $survivor = $em->find(CQuiz::class, (int) $quiz->getIid());
        $this->assertNotNull($survivor, 'Deleting a category must not delete its exercises.');
        $this->assertNull($survivor->getQuizCategory(), 'The exercise simply becomes uncategorised.');
        $this->assertNull($em->find(CQuizCategory::class, (int) $category->getId()));
    }

    public function testExerciseCategoryTitlesAreUniqueIgnoringCase(): void
    {
        [$course, $teacher] = $this->createContext('cat_ex_dup');
        $this->act($teacher, $course, 'exercise', ['action' => 'create', 'categoryTitle' => 'Physics']);
        $other = $this->newExerciseCategory($course, $teacher, 'Chemistry');

        $this->assertSame(400, $this->act($teacher, $course, 'exercise', ['action' => 'create', 'categoryTitle' => 'PHYSICS'])->getStatusCode());
        $this->assertSame(400, $this->act($teacher, $course, 'exercise', ['action' => 'update', 'categoryId' => (int) $other->getId(), 'categoryTitle' => 'physics'])->getStatusCode());
        $this->assertSame(201, $this->act($teacher, $course, 'exercise', ['action' => 'update', 'categoryId' => (int) $other->getId(), 'categoryTitle' => 'CHEMISTRY'])->getStatusCode(), 'A category may be renamed to a new casing of its own title.');

        $this->assertCount(2, $this->listCategories($teacher, $course, 'exercise')->toArray()['items']);
    }

    public function testExerciseCategoriesCanBeSwitchedOffOnThePlatform(): void
    {
        [$course, $teacher] = $this->createContext('cat_ex_off');
        $this->settings('exercise.allow_exercise_categories', 'false');

        $this->assertSame(403, $this->listCategories($teacher, $course, 'exercise')->getStatusCode());
        $this->assertSame(403, $this->act($teacher, $course, 'exercise', ['action' => 'create', 'categoryTitle' => 'Nope'])->getStatusCode());
        $this->assertSame(200, $this->listCategories($teacher, $course, 'question')->getStatusCode(), 'Question categories do not depend on that setting.');
    }

    public function testTeacherManagesTheLifecycleOfAQuestionCategory(): void
    {
        [$course, $teacher] = $this->createContext('cat_q');

        $this->assertSame('Category added', $this->act($teacher, $course, 'question', ['action' => 'create', 'categoryTitle' => 'Recall', 'description' => 'Facts'])->toArray()['message']);
        $this->act($teacher, $course, 'question', ['action' => 'create', 'categoryTitle' => 'Analysis']);

        $items = $this->listCategories($teacher, $course, 'question')->toArray()['items'];
        $this->assertSame(['Analysis', 'Recall'], array_column($items, 'title'), 'Question categories are listed alphabetically.');
        $recall = (int) $items[1]['id'];
        $this->assertSame('Facts', $items[1]['description']);

        $this->act($teacher, $course, 'question', ['action' => 'update', 'categoryId' => $recall, 'categoryTitle' => 'Remembering', 'description' => '']);
        $this->assertSame(['Analysis', 'Remembering'], array_column($this->listCategories($teacher, $course, 'question')->toArray()['items'], 'title'));

        $this->assertSame('Category deleted', $this->act($teacher, $course, 'question', ['action' => 'delete', 'categoryId' => $recall])->toArray()['message']);
        $this->assertSame(['Analysis'], array_column($this->listCategories($teacher, $course, 'question')->toArray()['items'], 'title'));
    }

    public function testDeletingAQuestionCategoryUnfilesItsQuestionsWithoutDeletingThem(): void
    {
        [$course, $teacher] = $this->createContext('cat_q_del');
        $this->act($teacher, $course, 'question', ['action' => 'create', 'categoryTitle' => 'Temporary']);
        $category = $this->getEntityManager()->getRepository(CQuizQuestionCategory::class)->findOneBy(['title' => 'Temporary']);
        $this->assertNotNull($category);
        $em = $this->getEntityManager();
        $course = $em->find(Course::class, (int) $course->getId());
        $teacher = $em->find(User::class, (int) $teacher->getId());
        $question = (new CQuizQuestion())
            ->setQuestion('Filed question')
            ->setType(1)
            ->setLevel(1)
            ->setPosition(1)
            ->setPonderation(10.0)
            ->setCreator($teacher)
            ->setParent($course)
            ->addCourseLink($course)
        ;
        self::getContainer()->get(CQuizQuestionRepository::class)->create($question);
        $question->addCategory($category);
        $this->getEntityManager()->flush();
        $this->assertSame(1, $this->listCategories($teacher, $course, 'question')->toArray()['items'][0]['usageCount']);

        $this->act($teacher, $course, 'question', ['action' => 'delete', 'categoryId' => (int) $category->getIid()]);

        $em = $this->getEntityManager();
        $em->clear();
        $survivor = $em->find(CQuizQuestion::class, (int) $question->getIid());
        $this->assertNotNull($survivor, 'Deleting a category must not delete its questions.');
        $this->assertCount(0, $survivor->getCategories());
        $this->assertSame([], $this->listCategories($teacher, $course, 'question')->toArray()['items']);
    }

    public function testQuestionCategoryTitlesAreUniqueInTheCourse(): void
    {
        [$course, $teacher] = $this->createContext('cat_q_dup');
        $this->act($teacher, $course, 'question', ['action' => 'create', 'categoryTitle' => 'Unique']);

        $this->assertSame(400, $this->act($teacher, $course, 'question', ['action' => 'create', 'categoryTitle' => 'Unique'])->getStatusCode());

        $this->assertCount(1, $this->listCategories($teacher, $course, 'question')->toArray()['items']);
    }

    public function testQuestionCategoriesCanBeImportedFromACsvFileWithOrWithoutAHeader(): void
    {
        [$course, $teacher] = $this->createContext('cat_csv');
        $this->act($teacher, $course, 'question', ['action' => 'create', 'categoryTitle' => 'Existing']);

        $withHeader = $this->act($teacher, $course, 'question', [
            'action' => 'import_csv',
            'csvContent' => "Title;Description\nSyntax;Grammar rules\nexisting;Already there\n;Nameless\nVocabulary;Words",
        ])->toArray();

        $this->assertSame('Categories imported', $withHeader['message']);
        $this->assertSame(2, $withHeader['importedCount']);
        $this->assertSame(2, $withHeader['skippedCount'], 'A known title (any casing) and a row without title are skipped, not imported twice.');

        $withoutHeader = $this->act($teacher, $course, 'question', ['action' => 'import_csv', 'csvContent' => "Listening,Audio\nSpeaking"])->toArray();
        $this->assertSame(2, $withoutHeader['importedCount']);

        $items = $this->listCategories($teacher, $course, 'question')->toArray()['items'];
        $this->assertSame(['Existing', 'Listening', 'Speaking', 'Syntax', 'Vocabulary'], array_column($items, 'title'));
        $byTitle = array_column($items, 'description', 'title');
        $this->assertSame('Grammar rules', $byTitle['Syntax']);
        $this->assertSame('Audio', $byTitle['Listening']);
        $this->assertSame('', $byTitle['Existing'], 'Importing a duplicate must not overwrite the existing category.');
    }

    public function testInvalidCsvImportsAreRefusedAndImportIsOnlyForQuestionCategories(): void
    {
        [$course, $teacher] = $this->createContext('cat_csv_bad');

        $this->assertSame(400, $this->act($teacher, $course, 'question', ['action' => 'import_csv', 'csvContent' => ''])->getStatusCode(), 'No file');
        $this->assertSame(400, $this->act($teacher, $course, 'question', ['action' => 'import_csv', 'csvContent' => " \n \n"])->getStatusCode(), 'Only blank lines');
        $this->assertSame(400, $this->act($teacher, $course, 'exercise', ['action' => 'import_csv', 'csvContent' => 'Title'])->getStatusCode(), 'Exercise categories have no import');

        $this->assertSame([], $this->listCategories($teacher, $course, 'question')->toArray()['items']);
    }

    public function testMalformedRequestsAreRejectedWithoutChangingAnything(): void
    {
        [$course, $teacher] = $this->createContext('cat_bad');
        $category = $this->newExerciseCategory($course, $teacher, 'Untouched');
        $id = (int) $category->getId();

        $this->assertSame(400, $this->act($teacher, $course, 'exercise', ['action' => 'create', 'categoryTitle' => '   '])->getStatusCode(), 'Blank title');
        $this->assertSame(400, $this->act($teacher, $course, 'exercise', ['action' => 'update', 'categoryId' => $id, 'categoryTitle' => ''])->getStatusCode(), 'Update without title');
        $this->assertSame(400, $this->act($teacher, $course, 'exercise', ['action' => 'update', 'categoryTitle' => 'No id'])->getStatusCode(), 'Update without id');
        $this->assertSame(400, $this->act($teacher, $course, 'exercise', ['action' => 'delete'])->getStatusCode(), 'Delete without id');
        $this->assertSame(400, $this->act($teacher, $course, 'exercise', ['action' => 'rename', 'categoryId' => $id])->getStatusCode(), 'Unknown action');
        $this->assertSame(404, $this->act($teacher, $course, 'books', ['action' => 'create', 'categoryTitle' => 'x'])->getStatusCode(), 'The route only knows exercise and question categories.');
        $this->assertSame(404, $this->listCategories($teacher, $course, 'books')->getStatusCode(), 'The route only knows exercise and question categories.');
        $this->assertSame(404, $this->act($teacher, $course, 'exercise', ['action' => 'delete', 'categoryId' => 987654])->getStatusCode(), 'Unknown exercise category');
        $this->assertSame(404, $this->act($teacher, $course, 'question', ['action' => 'delete', 'categoryId' => 987654])->getStatusCode(), 'Unknown question category');

        $this->assertSame(['Untouched'], array_column($this->listCategories($teacher, $course, 'exercise')->toArray()['items'], 'title'));
    }

    public function testACategoryOfAnotherCourseCannotBeReadChangedOrDeleted(): void
    {
        [$course, $teacher] = $this->createContext('cat_mine');
        [$foreignCourse, $foreignTeacher] = $this->createContext('cat_foreign');
        $foreignExercise = $this->newExerciseCategory($foreignCourse, $foreignTeacher, 'Foreign exercises');
        $this->act($foreignTeacher, $foreignCourse, 'question', ['action' => 'create', 'categoryTitle' => 'Foreign questions']);
        $foreignQuestion = $this->getEntityManager()->getRepository(CQuizQuestionCategory::class)->findOneBy(['title' => 'Foreign questions']);
        $this->assertNotNull($foreignQuestion);

        $this->assertSame(404, $this->act($teacher, $course, 'exercise', ['action' => 'delete', 'categoryId' => (int) $foreignExercise->getId()])->getStatusCode());
        $this->assertSame(404, $this->act($teacher, $course, 'exercise', ['action' => 'update', 'categoryId' => (int) $foreignExercise->getId(), 'categoryTitle' => 'Hijacked'])->getStatusCode());
        $this->assertSame(404, $this->act($teacher, $course, 'question', ['action' => 'delete', 'categoryId' => (int) $foreignQuestion->getIid()])->getStatusCode());
        $this->assertSame(404, $this->act($teacher, $course, 'question', ['action' => 'update', 'categoryId' => (int) $foreignQuestion->getIid(), 'categoryTitle' => 'Hijacked'])->getStatusCode());

        $this->assertSame([], $this->listCategories($teacher, $course, 'exercise')->toArray()['items']);
        $this->assertSame([], $this->listCategories($teacher, $course, 'question')->toArray()['items']);
        $this->assertSame(['Foreign exercises'], array_column($this->listCategories($foreignTeacher, $foreignCourse, 'exercise')->toArray()['items'], 'title'));
        $this->assertSame(['Foreign questions'], array_column($this->listCategories($foreignTeacher, $foreignCourse, 'question')->toArray()['items'], 'title'));
    }

    public function testLearnersCannotReadOrManageCategories(): void
    {
        [$course, $teacher, $learner] = $this->createContext('cat_learner');
        $category = $this->newExerciseCategory($course, $teacher, 'Teachers only');
        $this->act($teacher, $course, 'question', ['action' => 'create', 'categoryTitle' => 'Teachers only too']);

        foreach (['exercise', 'question'] as $type) {
            $this->assertSame(403, $this->listCategories($learner, $course, $type)->getStatusCode(), 'Reading '.$type.' categories');
            $this->assertSame(403, $this->act($learner, $course, $type, ['action' => 'create', 'categoryTitle' => 'Sneaky'])->getStatusCode(), 'Creating a '.$type.' category');
        }
        $this->assertSame(403, $this->act($learner, $course, 'exercise', ['action' => 'delete', 'categoryId' => (int) $category->getId()])->getStatusCode());

        $this->assertSame(['Teachers only'], array_column($this->listCategories($teacher, $course, 'exercise')->toArray()['items'], 'title'));
        $this->assertSame(['Teachers only too'], array_column($this->listCategories($teacher, $course, 'question')->toArray()['items'], 'title'));
    }

    /**
     * @return array{0: Course, 1: User, 2: User}
     */
    private function createContext(string $prefix): array
    {
        $this->settings('exercise.allow_exercise_categories', 'true');

        $course = $this->createCourse('Exercise categories '.$prefix);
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
    private function act(User $user, Course $course, string $type, array $payload): ResponseInterface
    {
        $client = $this->createClientWithCredentials($this->getUserTokenFromUser($user));
        $response = $client->request('POST', '/api/exercise/categories/'.$type.'/action?cid='.$course->getId().'&sid=0', ['json' => $payload]);
        $response->getStatusCode();

        return $response;
    }

    private function listCategories(User $user, Course $course, string $type): ResponseInterface
    {
        $client = $this->createClientWithCredentials($this->getUserTokenFromUser($user));
        $response = $client->request('GET', '/api/exercise/categories/'.$type.'?cid='.$course->getId().'&sid=0');
        $response->getStatusCode();

        return $response;
    }

    private function newExerciseCategory(Course $course, User $teacher, string $title): CQuizCategory
    {
        // Logging in reboots the kernel, so the entities handed over by earlier requests are detached.
        $em = $this->getEntityManager();
        $course = $em->find(Course::class, (int) $course->getId());
        $teacher = $em->find(User::class, (int) $teacher->getId());
        $category = (new CQuizCategory())
            ->setCourse($course)
            ->setTitle($title)
            ->setDescription('')
            ->setPosition(1)
            ->setCreator($teacher)
            ->setParent($course)
            ->addCourseLink($course)
        ;
        $this->getEntityManager()->persist($category);
        $this->getEntityManager()->flush();

        return $category;
    }

    private function newQuiz(Course $course, string $title): CQuiz
    {
        $course = $this->getEntityManager()->find(Course::class, (int) $course->getId());
        $quiz = (new CQuiz())
            ->setTitle($title)
            ->setCreator($this->getAdmin())
            ->setParent($course)
            ->addCourseLink($course)
        ;
        self::getContainer()->get(CQuizRepository::class)->create($quiz);

        return $quiz;
    }
}
