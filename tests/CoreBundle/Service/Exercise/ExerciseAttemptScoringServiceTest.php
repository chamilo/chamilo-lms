<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Service\Exercise;

use Chamilo\CoreBundle\Entity\TrackEAttempt;
use Chamilo\CoreBundle\Service\Exercise\ExerciseAttemptScoringService;
use Chamilo\CourseBundle\Entity\CQuiz;
use Chamilo\CourseBundle\Entity\CQuizAnswer;
use Chamilo\CourseBundle\Entity\CQuizQuestion;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;

final class ExerciseAttemptScoringServiceTest extends TestCase
{
    private ExerciseAttemptScoringService $service;
    private ReflectionMethod $fillBlankMatcher;

    protected function setUp(): void
    {
        $reflection = new ReflectionClass(ExerciseAttemptScoringService::class);
        $this->service = $reflection->newInstanceWithoutConstructor();
        $this->fillBlankMatcher = new ReflectionMethod(
            ExerciseAttemptScoringService::class,
            'isFillBlankStudentAnswerGood',
        );
    }

    /**
     * @dataProvider fillBlankAnswerProvider
     */
    public function testFillBlankAnswerMatching(
        string $studentAnswer,
        string $correctAnswer,
        bool $caseInsensitive,
        bool $expected,
    ): void {
        self::assertSame(
            $expected,
            $this->fillBlankMatcher->invoke(
                $this->service,
                $studentAnswer,
                $correctAnswer,
                $caseInsensitive,
            ),
        );
    }

    /**
     * @return iterable<string, array{string, string, bool, bool}>
     */
    public static function fillBlankAnswerProvider(): iterable
    {
        yield 'plain answer trims persisted whitespace' => [' Lima ', 'Lima', false, true];

        yield 'single-pipe menu accepts first option' => ['Lima', 'Lima|Paris|Bogota', false, true];

        yield 'single-pipe menu rejects distractor' => ['Paris', 'Lima|Paris|Bogota', false, false];

        yield 'double-pipe accepts alternate answer' => ['one', '1||one||un||uno', false, true];

        yield 'plain answer decodes HTML entities from persisted answer' => ['AT&amp;T', 'AT&amp;T', false, true];

        yield 'menu answer decodes HTML entities from persisted answer' => [
            'Tom &amp; Jerry',
            'Tom &amp; Jerry|Batman &amp; Robin',
            false,
            true,
        ];

        yield 'entity answer remains case-insensitive when configured' => ['at&amp;t', 'AT&amp;T', true, true];
    }

    /**
     * A new correction reads the answer that the previous one saved.
     *
     * @dataProvider savedAnswersProvider
     */
    public function testANewCorrectionGivesTheSameScore(string $typed, string $correct): void
    {
        $question = (new CQuizQuestion())->setType(3)->setPonderation(1.0);
        $answer = (new CQuizAnswer())->setAnswer(\sprintf('A [%s].::1:200:0@', $correct));
        $row = (new TrackEAttempt())->setAnswer(\sprintf('A [%s][%s][0].::1:200:0@', $correct, $typed));
        $score = new ReflectionMethod(ExerciseAttemptScoringService::class, 'scoreFillBlanks');

        self::assertSame(1.0, $score->invoke($this->service, new CQuiz(), $question, [$answer], [$row]));
        $saved = $row->getAnswer();
        self::assertSame(1.0, $score->invoke($this->service, new CQuiz(), $question, [$answer], [$row]));
        self::assertSame($saved, $row->getAnswer());
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function savedAnswersProvider(): iterable
    {
        yield 'apostrophe' => ['l&#039;eau', "l'eau"];

        yield 'percentage' => ['50%', '50%'];

        yield 'function call' => ['f(x)', 'f(x)'];
    }
}
