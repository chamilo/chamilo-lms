<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Helpers;

use Chamilo\CoreBundle\Helpers\DelineationThresholds;
use Chamilo\CoreBundle\Service\Exercise\ExerciseAttemptScoringService;
use Chamilo\CoreBundle\State\Exercise\ExerciseRuntimeAnswerProcessor;
use Chamilo\CourseBundle\Entity\CQuiz;
use Chamilo\CourseBundle\Entity\CQuizQuestion;
use Chamilo\CourseBundle\Entity\CQuizRelQuestion;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * A delineation question that has no thresholds is judged with the defaults, and a new one starts with them.
 *
 * With the old 1/100/100 any outline covering 1% of the reference was "Acceptable", so a teacher who never touched
 * the three fields got no check at all, without noticing. The defaults ask for an outline that covers at least 80% of
 * the reference, with at most 20% outside of it and 20% missing.
 */
final class DelineationThresholdDefaultsTest extends TestCase
{
    public function testTheDefaultsRequireAnOutlineThatCoversTheReference(): void
    {
        $this->assertSame(
            [80, 20, 20],
            [
                DelineationThresholds::DEFAULT_MIN_OVERLAP,
                DelineationThresholds::DEFAULT_MAX_EXCESS,
                DelineationThresholds::DEFAULT_MAX_MISSING,
            ],
        );
        // The defaults have to be valid thresholds themselves
        $defaults = new DelineationThresholds(
            DelineationThresholds::DEFAULT_MIN_OVERLAP,
            DelineationThresholds::DEFAULT_MAX_EXCESS,
            DelineationThresholds::DEFAULT_MAX_MISSING,
        );
        $this->assertSame(80, $defaults->minOverlap);
    }

    /**
     * @param class-string $class
     */
    #[DataProvider('judgesProvider')]
    public function testAQuestionWithoutThresholdsIsJudgedWithTheDefaults(string $class, string $property): void
    {
        $this->assertSame($this->defaults(), $this->thresholdsOf($class, $property, null));
    }

    /**
     * @param class-string $class
     */
    #[DataProvider('judgesProvider')]
    public function testAThresholdTheQuestionDoesNotHaveFallsBackToItsDefault(string $class, string $property): void
    {
        $relation = (new CQuizRelQuestion())->setDestination('{"thresholds":{"1":{"minOverlap":60}}}');

        $this->assertSame(
            ['minOverlap' => 60.0, 'maxExcess' => 20.0, 'maxMissing' => 20.0],
            $this->thresholdsOf($class, $property, $relation),
            'Only the value that is set is kept: the two others are the defaults, not 100',
        );
    }

    /**
     * @param class-string $class
     */
    #[DataProvider('judgesProvider')]
    public function testThresholdsOfTheQuestionAreKeptAsTheyAre(string $class, string $property): void
    {
        $relation = (new CQuizRelQuestion())
            ->setDestination('{"thresholds":{"1":{"minOverlap":1,"maxExcess":100,"maxMissing":100}}}')
        ;

        $this->assertSame(
            ['minOverlap' => 1.0, 'maxExcess' => 100.0, 'maxMissing' => 100.0],
            $this->thresholdsOf($class, $property, $relation),
            'A teacher who chose the lenient values keeps them',
        );
    }

    /**
     * @return iterable<string, array{class-string, string}>
     */
    public static function judgesProvider(): iterable
    {
        yield 'the scoring of an attempt' => [ExerciseAttemptScoringService::class, 'entityManager'];

        yield 'the answer being given' => [ExerciseRuntimeAnswerProcessor::class, 'entityManager'];
    }

    public function testTheEditorsStartANewDelineationWithTheDefaults(): void
    {
        $root = \dirname(__DIR__, 3);
        $sources = [
            $root.'/src/CoreBundle/State/Exercise/ExerciseQuestionEditorProvider.php',
            $root.'/src/CoreBundle/State/Exercise/ExerciseQuestionEditorProcessor.php',
            $root.'/assets/vue/views/exercise/ExerciseQuestionEditorView.vue',
        ];

        foreach ($sources as $file) {
            $source = (string) file_get_contents($file);
            $this->assertDoesNotMatchRegularExpression(
                '/(minOverlap|maxExcess|maxMissing)[^\n]{0,40}\?\? ?(1|100)\b/',
                $source,
                basename($file).' still falls back to the old 1/100/100',
            );
            $this->assertDoesNotMatchRegularExpression(
                '/(minOverlap|maxExcess|maxMissing): ?(1|100),/',
                $source,
                basename($file).' still starts a new delineation with the old 1/100/100',
            );
        }
        $this->assertStringContainsString(
            'DEFAULT_MIN_OVERLAP = 80',
            (string) file_get_contents($sources[2]),
            'The Vue editor repeats the PHP defaults: they have to be the same',
        );
    }

    /**
     * @return array{minOverlap: float, maxExcess: float, maxMissing: float}
     */
    private function defaults(): array
    {
        return ['minOverlap' => 80.0, 'maxExcess' => 20.0, 'maxMissing' => 20.0];
    }

    /**
     * @param class-string $class
     *
     * @return array{minOverlap: float, maxExcess: float, maxMissing: float}
     */
    private function thresholdsOf(string $class, string $property, ?CQuizRelQuestion $relation): array
    {
        $repository = $this->createStub(EntityRepository::class);
        $repository->method('findOneBy')->willReturn($relation);
        $entityManager = $this->createStub(EntityManagerInterface::class);
        $entityManager->method('getRepository')->willReturn($repository);

        $reflection = new ReflectionClass($class);
        $judge = $reflection->newInstanceWithoutConstructor();
        $reflection->getProperty($property)->setValue($judge, $entityManager);

        return $reflection->getMethod('getDelineationThresholds')->invoke($judge, new CQuiz(), new CQuizQuestion(), 1);
    }
}
