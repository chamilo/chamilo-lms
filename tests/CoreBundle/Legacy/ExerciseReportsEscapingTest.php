<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use Chamilo\CoreBundle\Entity\TrackEExercise;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Framework\Container;
use Chamilo\PluginBundle\ExerciseFocused\Traits\DetailControllerTrait;
use Chamilo\PluginBundle\ExerciseFocused\Traits\ReportingFilterTrait;
use DateTime;
use Exercise;
use ExerciseFocusedPlugin;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * The names of a learner are stored as typed: the teacher reports of the proctoring plugins must print them as text.
 */
final class ExerciseReportsEscapingTest extends KernelTestCase
{
    private const MARKUP = '<img src=x onerror=alert(1)>';

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        Container::setContainer($container);
        Container::setLegacyServices($container);
        $session = new Session(new MockArraySessionStorage());
        Container::setSession($session);
        $request = Request::create('/plugin/ExerciseFocused/pages/reporting.php');
        $request->setSession($session);
        Container::setRequest($request);
    }

    public function testTheAttemptsTableEscapesNamesAndTitles(): void
    {
        $report = new class($this->createStub(ExerciseFocusedPlugin::class)) {
            use ReportingFilterTrait;

            public function __construct(
                protected ExerciseFocusedPlugin $plugin
            ) {}

            public function render(array $results): string
            {
                return $this->createTable($results)->toHtml();
            }
        };

        $html = $report->render([[
            'id' => 1,
            'user_id' => 1,
            'username' => 'u'.self::MARKUP,
            'firstname' => 'f'.self::MARKUP,
            'lastname' => 'l'.self::MARKUP,
            'session_name' => 's'.self::MARKUP,
            'course_title' => 'c'.self::MARKUP,
            'quiz_title' => 'q'.self::MARKUP,
            'start_date' => new DateTime(),
            'end_date' => new DateTime(),
            'count_outfocused' => 0,
            'count_return' => 0,
            'motive' => '<span>motive</span>',
            'class' => 'success',
        ]]);

        $this->assertStringNotContainsString('onerror=alert(1)>', str_replace('&gt;', '', $html));
        $this->assertStringContainsString('f&lt;img', $html);
        $this->assertStringContainsString('<span>motive</span>', $html);
    }

    public function testTheDetailHeaderEscapesTheStudentName(): void
    {
        $header = new class {
            use DetailControllerTrait;

            public function render(Exercise $exercise, User $student, TrackEExercise $attempt): string
            {
                return $this->generateHeader($exercise, $student, $attempt);
            }
        };

        $student = (new User())->setUsername('learner')->setFirstname('Ann'.self::MARKUP)->setLastname('Smith');
        $attempt = (new TrackEExercise())->setExeDate(new DateTime())->setStartDate(new DateTime())->setExeDuration(1);

        $html = $header->render($this->createStub(Exercise::class), $student, $attempt);

        $this->assertStringNotContainsString(self::MARKUP, $html);
        $this->assertStringContainsString('Ann&lt;img', $html);
    }
}
