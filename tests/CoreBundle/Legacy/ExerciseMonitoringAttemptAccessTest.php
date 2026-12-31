<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\TrackEExercise;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CourseBundle\Entity\CQuiz;
use Chamilo\CourseBundle\Repository\CQuizRepository;
use Chamilo\PluginBundle\ExerciseFocused\Controller\DetailController as FocusedDetailController;
use Chamilo\PluginBundle\ExerciseFocused\Repository\LogRepository as FocusedLogRepository;
use Chamilo\PluginBundle\ExerciseMonitoring\Controller\DetailController as MonitoringDetailController;
use Chamilo\PluginBundle\ExerciseMonitoring\Controller\SnapshotController;
use Chamilo\PluginBundle\ExerciseMonitoring\Entity\Log;
use Chamilo\PluginBundle\ExerciseMonitoring\Repository\LogRepository;
use Chamilo\Tests\ChamiloTestTrait;
use Doctrine\ORM\EntityManager;
use ExerciseFocusedPlugin;
use ExerciseMonitoringPlugin;
use ExerciseSubmitController;
use League\Flysystem\FilesystemOperator;
use StartController;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

/**
 * The proctoring pages of the ExerciseMonitoring and ExerciseFocused plugins show the identity-document photo,
 * the portrait and the webcam snapshots of a learner, and the focus log of their attempt. Those belong to one
 * attempt of one course: only the users who may act on that attempt (TrackEExerciseVoter::MANAGE, e.g. its
 * course teachers) may see them. Being a teacher somewhere else, or any other file of the shared plugins
 * storage, gives nothing.
 *
 * The plugin tables are created by the plugin installer, so the log rows come from a stubbed repository; the
 * attempt, its course and the users are real and rolled back by DAMA. Files are written to the real plugins
 * storage under a folder of their own and removed afterwards.
 */
final class ExerciseMonitoringAttemptAccessTest extends KernelTestCase
{
    use ChamiloTestTrait;

    private FilesystemOperator $pluginsFilesystem;

    private string $dir;

    /**
     * @var array<string, Log>
     */
    private array $logs = [];

    protected function setUp(): void
    {
        self::bootKernel();
        Container::setContainer(self::getContainer());

        $this->pluginsFilesystem = self::getContainer()->get('oneup_flysystem.plugins_filesystem');
        $this->dir = 'ExerciseMonitoring/attempt_access_'.getmypid();
        $this->logs = [];

        $request = Request::create('/plugin/ExerciseMonitoring/pages/snapshot.php');
        $request->setSession(new Session(new MockArraySessionStorage()));
        self::getContainer()->get(RequestStack::class)->push($request);
    }

    protected function tearDown(): void
    {
        $this->pluginsFilesystem->deleteDirectory($this->dir);
        self::getContainer()->get('security.token_storage')->setToken(null);

        parent::tearDown();
    }

    public function testTheCourseTeacherGetsTheSnapshotOfTheAttempt(): void
    {
        $ctx = $this->bootstrapScenario();
        $path = $this->snapshot('iddoc.jpg', 'id-document', $ctx['attempt']);

        $response = $this->serveSnapshot($ctx['teacher'], $path);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(self::jpeg('id-document'), $response->getContent());
        $this->assertSame('image/jpeg', $response->headers->get('Content-Type'));
        $this->assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
    }

    /**
     * A stored file that is not an image is not served: a browser would run an HTML one in the teacher's session.
     */
    public function testASnapshotThatIsNotAnImageIsNotServed(): void
    {
        $ctx = $this->bootstrapScenario();
        $path = $this->snapshot('page.jpg', 'id-document', $ctx['attempt']);
        $this->pluginsFilesystem->write($path, '<html><body>not a picture</body></html>');

        $this->expectException(NotFoundHttpException::class);

        $this->serveSnapshot($ctx['teacher'], $path);
    }

    public function testOnlyImagesAreStoredAsSnapshots(): void
    {
        require_once api_get_path(SYS_PLUGIN_PATH).'ExerciseMonitoring/src/Controller/StartController.php';

        require_once api_get_path(SYS_PLUGIN_PATH).'ExerciseMonitoring/src/Controller/ExerciseSubmitController.php';

        $this->assertSame(415, $this->upload(StartController::class, 'iddoc', '<html></html>', true, 0));
        $this->assertSame(415, $this->upload(StartController::class, 'learner', '<svg xmlns="http://www.w3.org/2000/svg"/>', true, 0));
        $this->assertSame(415, $this->upload(ExerciseSubmitController::class, 'snapshot', '<html></html>', true, 0));
        $this->assertSame(200, $this->upload(StartController::class, 'iddoc', self::jpeg('id'), true, 1));
    }

    public function testNothingIsStoredWhileThePluginIsDisabled(): void
    {
        require_once api_get_path(SYS_PLUGIN_PATH).'ExerciseMonitoring/src/Controller/StartController.php';

        require_once api_get_path(SYS_PLUGIN_PATH).'ExerciseMonitoring/src/Controller/ExerciseSubmitController.php';

        $this->assertSame(403, $this->upload(StartController::class, 'iddoc', self::jpeg('id'), false, 0));
        $this->assertSame(403, $this->upload(ExerciseSubmitController::class, 'snapshot', self::jpeg('id'), false, 0));
    }

    /**
     * Teaching a course gives no access to the attempts of another course.
     */
    public function testATeacherOfAnotherCourseDoesNotGetTheSnapshot(): void
    {
        $ctx = $this->bootstrapScenario();
        $path = $this->snapshot('iddoc.jpg', 'id-document', $ctx['attempt']);

        $this->expectException(AccessDeniedHttpException::class);

        $this->serveSnapshot($ctx['otherTeacher'], $path);
    }

    /**
     * A snapshot taken before the attempt is saved belongs to no attempt yet, so nobody can vouch for it.
     */
    public function testASnapshotWithoutAttemptIsNotServed(): void
    {
        $ctx = $this->bootstrapScenario();
        $path = $this->snapshot('orphan_iddoc.jpg', 'orphan', null);

        $this->expectException(NotFoundHttpException::class);

        $this->serveSnapshot($ctx['teacher'], $path);
    }

    /**
     * The plugins storage is shared by every plugin: a file that is not a recorded snapshot is never served,
     * not even to the teacher of a monitored attempt.
     */
    public function testAFileThatIsNotASnapshotIsNotServed(): void
    {
        $ctx = $this->bootstrapScenario();
        $path = $this->dir.'/other_plugin.txt';
        $this->pluginsFilesystem->write($path, 'other plugin data');

        $this->expectException(NotFoundHttpException::class);

        $this->serveSnapshot($ctx['teacher'], $path);
    }

    /**
     * A removed snapshot is gone for everybody, even if its file was left behind.
     */
    public function testARemovedSnapshotIsNotServed(): void
    {
        $ctx = $this->bootstrapScenario();
        $path = $this->snapshot('removed.jpg', 'removed', $ctx['attempt']);
        $this->logs[$path]->setRemoved(true);

        $this->expectException(NotFoundHttpException::class);

        $this->serveSnapshot($ctx['teacher'], $path);
    }

    /**
     * The lookup ignores case, the storage does not: a case variant of an authorised snapshot path must still
     * read that snapshot, never another file stored under the variant path.
     */
    public function testACaseVariantOfASnapshotPathServesTheStoredSnapshot(): void
    {
        $ctx = $this->bootstrapScenario();
        $path = $this->snapshot('iddoc.jpg', 'id-document', $ctx['attempt']);
        $variant = $this->dir.'/IDDOC.jpg';
        $this->pluginsFilesystem->write($variant, 'another file');

        $response = $this->serveSnapshot($ctx['teacher'], $variant);

        $this->assertSame(self::jpeg('id-document'), $response->getContent());
    }

    /**
     * The monitoring detail lists the snapshot paths of the attempt: a teacher of another course must not reach it.
     */
    public function testATeacherOfAnotherCourseDoesNotGetTheMonitoringDetail(): void
    {
        $ctx = $this->bootstrapScenario();
        $this->login($ctx['otherTeacher']);

        $plugin = $this->createStub(ExerciseMonitoringPlugin::class);
        $plugin->method('isEnabled')->willReturn(true);

        $controller = new MonitoringDetailController(
            $plugin,
            Request::create('/', 'GET', ['id' => $ctx['attempt']->getExeId()]),
            $this->getEntityManager(),
            $this->createStub(LogRepository::class),
            self::getContainer()->get(AuthorizationCheckerInterface::class),
        );

        $this->expectException(AccessDeniedHttpException::class);

        $controller();
    }

    /**
     * The focus detail shows the learner and the focus log of the attempt: same rule.
     */
    public function testATeacherOfAnotherCourseDoesNotGetTheFocusDetail(): void
    {
        $ctx = $this->bootstrapScenario();
        $this->login($ctx['otherTeacher']);

        $plugin = $this->createStub(ExerciseFocusedPlugin::class);
        $plugin->method('isEnabled')->willReturn(true);

        $controller = new FocusedDetailController(
            $plugin,
            Request::create('/', 'GET', ['id' => $ctx['attempt']->getExeId()]),
            $this->getEntityManager(),
            $this->createStub(FocusedLogRepository::class),
            self::getContainer()->get(AuthorizationCheckerInterface::class),
        );

        $this->expectException(AccessDeniedHttpException::class);

        $controller();
    }

    /**
     * Runs an upload controller on one file and returns the HTTP status.
     *
     * @param class-string<ExerciseSubmitController|StartController> $controllerClass
     */
    private function upload(string $controllerClass, string $field, string $content, bool $enabled, int $writes): int
    {
        $source = tempnam(sys_get_temp_dir(), 'snapshot');
        file_put_contents($source, $content);

        $plugin = $this->createStub(ExerciseMonitoringPlugin::class);
        $plugin->method('isEnabled')->willReturn($enabled);
        $plugin->method('get_name')->willReturn('ExerciseMonitoring');

        $em = $this->createStub(EntityManager::class);
        $em->method('find')->willReturn(new CQuiz());

        $filesystem = $this->createMock(FilesystemOperator::class);
        $filesystem->expects($this->exactly($writes))->method('write');

        $request = Request::create(
            '/',
            'POST',
            ['exercise_id' => 1],
            [],
            [$field => new UploadedFile($source, 'snapshot.jpg', 'image/jpeg', null, true)],
        );

        try {
            return (new $controllerClass($plugin, $request, $em, $filesystem))()->getStatusCode();
        } finally {
            unlink($source);
        }
    }

    private static function jpeg(string $marker): string
    {
        return "\xFF\xD8\xFF\xE0\x00\x10JFIF\x00\x01\x01\x00\x00\x01\x00\x01\x00\x00".$marker;
    }

    private function serveSnapshot(User $user, string $path): Response
    {
        $this->login($user);

        $plugin = $this->createStub(ExerciseMonitoringPlugin::class);
        $plugin->method('isEnabled')->willReturn(true);

        // Only the Doctrine lookup is replaced: it answers the same criteria the real table would, with the
        // case-insensitive comparison of the default MySQL collation.
        $repository = self::getStubBuilder(LogRepository::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['findOneBy'])
            ->getStub()
        ;
        $repository->method('findOneBy')->willReturnCallback(function (array $criteria): ?Log {
            $log = null;

            foreach ($this->logs as $path => $candidate) {
                if (0 === strcasecmp($path, (string) ($criteria['imageFilename'] ?? ''))) {
                    $log = $candidate;
                }
            }

            if (null === $log || (isset($criteria['removed']) && $log->isRemoved() !== $criteria['removed'])) {
                return null;
            }

            return $log;
        });

        $controller = new SnapshotController(
            $plugin,
            Request::create('/', 'GET', ['f' => $path]),
            $repository,
            $this->pluginsFilesystem,
            self::getContainer()->get(AuthorizationCheckerInterface::class),
        );

        return $controller();
    }

    private function snapshot(string $name, string $content, ?TrackEExercise $attempt): string
    {
        $path = $this->dir.'/'.$name;
        $this->pluginsFilesystem->write($path, self::jpeg($content));

        $log = (new Log())
            ->setExe($attempt)
            ->setLevel(-1)
            ->setImageFilename($path)
        ;
        $this->logs[$path] = $log;

        return $path;
    }

    private function login(User $user): void
    {
        self::getContainer()->get('security.token_storage')->setToken(
            new UsernamePasswordToken($user, 'main', $user->getRoles())
        );
    }

    /**
     * @return array{teacher: User, otherTeacher: User, attempt: TrackEExercise}
     */
    private function bootstrapScenario(): array
    {
        $em = $this->getEntityManager();

        $course = $this->createCourse('Monitored exercise');
        $course->setVisibility(Course::REGISTERED);
        $learner = $this->createUser('monitoring_learner');
        $teacher = $this->createUser('monitoring_teacher');
        $course->addUserAsStudent($learner);
        $course->addUserAsTeacher($teacher);

        $otherCourse = $this->createCourse('Another course');
        $otherTeacher = $this->createUser('monitoring_other_teacher');
        $otherCourse->addUserAsTeacher($otherTeacher);
        $em->flush();

        $quiz = (new CQuiz())
            ->setTitle('Monitored exercise')
            ->setCreator($this->getAdmin())
            ->setParent($course)
            ->addCourseLink($course)
        ;
        self::getContainer()->get(CQuizRepository::class)->create($quiz);

        $attempt = (new TrackEExercise())
            ->setUser($learner)
            ->setCourse($course)
            ->setQuiz($quiz)
            ->setStatus('')
            ->setScore(0)
            ->setMaxScore(10)
            ->setDataTracking('')
            ->setUserIp('127.0.0.1')
            ->setOrigLpId(0)
            ->setOrigLpItemId(0)
            ->setOrigLpItemViewId(0)
        ;
        $em->persist($attempt);
        $em->flush();

        return ['teacher' => $teacher, 'otherTeacher' => $otherTeacher, 'attempt' => $attempt];
    }
}
