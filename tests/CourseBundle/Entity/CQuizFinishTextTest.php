<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CourseBundle\Entity;

use Chamilo\CourseBundle\Entity\CQuiz;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

/**
 * Import paths persist a new CQuiz without always calling the finish-text setters.
 * A NULL finish text later TypeErrors in Exercise::getTextWhenFinished(), which the
 * legacy edit form calls while building its defaults.
 */
final class CQuizFinishTextTest extends TestCase
{
    public function testNewQuizStoresEmptyFinishTextsRatherThanNull(): void
    {
        $quiz = new CQuiz();

        self::assertSame('', $quiz->getTextWhenFinished());
        self::assertSame('', $quiz->getTextWhenFinishedFailure());
    }

    public function testHydratedNullFinishTextIsReadAsEmptyString(): void
    {
        $quiz = new CQuiz();
        $finished = new ReflectionProperty(CQuiz::class, 'textWhenFinished');
        $failed = new ReflectionProperty(CQuiz::class, 'textWhenFinishedFailure');
        $finished->setValue($quiz, null);
        $failed->setValue($quiz, null);

        self::assertSame('', $quiz->getTextWhenFinished());
        self::assertSame('', $quiz->getTextWhenFinishedFailure());
    }
}
