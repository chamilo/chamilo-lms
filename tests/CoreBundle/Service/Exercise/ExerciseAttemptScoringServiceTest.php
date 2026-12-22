<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Service\Exercise;

use Chamilo\CoreBundle\Entity\TrackEAttempt;
use Chamilo\CoreBundle\Service\Exercise\ExerciseAttemptScoringService;
use Chamilo\CourseBundle\Entity\CQuiz;
use Chamilo\CourseBundle\Entity\CQuizAnswer;
use Chamilo\CourseBundle\Entity\CQuizQuestion;
use PHPUnit\Framework\Attributes\DataProvider;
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

    #[DataProvider('fillBlankAnswerProvider')]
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
     * @param array<int, string> $typed
     * @param array<int, string> $expectedScores
     */
    #[DataProvider('switchableBlanksProvider')]
    public function testSwitchableBlanks(
        string $words,
        string $switchable,
        int $type,
        array $typed,
        array $expectedScores,
        float $expectedScore,
    ): void {
        $words = explode(',', $words);
        $system = '::1,2:200,200:0@'.$switchable;
        $question = (new CQuizQuestion())->setType($type)->setPonderation(3.0);
        $answer = (new CQuizAnswer())->setAnswer(\sprintf('A [%s] and [%s].', ...$words).$system);
        $row = (new TrackEAttempt())->setAnswer(
            \sprintf('A [%s][%s][] and [%s][%s][].', $words[0], $typed[0], $words[1], $typed[1]).$system
        );

        $score = (new ReflectionMethod(ExerciseAttemptScoringService::class, 'scoreFillBlanks'))
            ->invoke($this->service, new CQuiz(), $question, [$answer], [$row])
        ;

        self::assertSame($expectedScore, $score);
        self::assertStringContainsString(
            \sprintf('[%s][%s] and [%s][%s][%s].', $typed[0], $expectedScores[0], $words[1], $typed[1], $expectedScores[1]),
            $row->getAnswer(),
        );
    }

    /**
     * @return iterable<string, array{string, string, int, array<int, string>, array<int, string>, float}>
     */
    public static function switchableBlanksProvider(): iterable
    {
        yield 'words in another order are accepted' => ['Lima,Paris', '1', 3, ['Paris', 'Lima'], ['1', '1'], 3.0];

        yield 'words in the original order are accepted' => ['Lima,Paris', '1', 3, ['Lima', 'Paris'], ['1', '1'], 3.0];

        yield 'a repeated word counts once' => ['Lima,Paris', '1', 3, ['Lima', 'Lima'], ['1', '0'], 1.0];

        yield 'a blank left empty does not stop the correction' => ['Lima,Paris', '1', 3, ['', 'Lima'], ['0', '1'], 2.0];

        yield 'the order matters without the option' => ['Lima,Paris', '', 3, ['Paris', 'Lima'], ['0', '0'], 0.0];

        yield 'the order matters with the option at zero' => ['Lima,Paris', '0', 3, ['Paris', 'Lima'], ['0', '0'], 0.0];

        yield 'combination accepts another order' => ['Lima,Paris', '1', 27, ['Paris', 'Lima'], ['1', '1'], 3.0];

        yield 'combination still needs every word' => ['Lima,Paris', '1', 27, ['Paris', 'Rome'], ['1', '0'], 0.0];
    }
}
