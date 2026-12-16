<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Service\Exercise;

use Chamilo\CoreBundle\ApiResource\Exercise\ExerciseQuestionEditor;
use Chamilo\CoreBundle\Entity\TrackEAttempt;
use Chamilo\CoreBundle\Service\Exercise\ExerciseAttemptScoringService;
use Chamilo\CoreBundle\Service\Exercise\SimpleTrueFalseQuestion;
use Chamilo\CourseBundle\Entity\CQuiz;
use Chamilo\CourseBundle\Entity\CQuizAnswer;
use Chamilo\CourseBundle\Entity\CQuizQuestion;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Contracts\Translation\TranslatorInterface;

final class SimpleTrueFalseQuestionTest extends TestCase
{
    public function testCourseLocaleAndDefaultAnswers(): void
    {
        $translator = $this->createMock(TranslatorInterface::class);
        $translator->expects(self::exactly(2))->method('trans')->willReturnMap([
            ['True', [], 'messages', 'fr_FR', 'Vrai'],
            ['False', [], 'messages', 'fr_FR', 'Faux'],
        ]);
        $answers = SimpleTrueFalseQuestion::defaultAnswers(SimpleTrueFalseQuestion::labels($translator, 'fr_FR'));
        self::assertSame(['Vrai', 'Faux'], array_column($answers, 'answer'));
        self::assertSame([true, false], array_column($answers, 'correct'));
        self::assertSame([1.0, 0.0], array_column($answers, 'score'));
        self::assertSame([1, 2], array_column($answers, 'position'));
    }

    public function testNormalizationDoesNotTrustClientLabelsOrScoresAndEscapesPlainText(): void
    {
        $data = $this->payload();
        $data->score = 3.5;
        $data->answers[0]['answer'] = 'Injected answer';
        $data->answers[0]['correct'] = false;
        $data->answers[0]['score'] = 100.0;
        $data->answers[1]['correct'] = true;
        $data->answers[1]['score'] = -10.0;
        $data->answers[1]['comment'] = '<script>bad()</script> & text';
        $data->description = 'A < B';
        SimpleTrueFalseQuestion::normalize($data, ['Verdadero', 'Falso']);
        self::assertSame(['Verdadero', 'Falso'], array_column($data->answers, 'answer'));
        self::assertSame([0.0, 3.5], array_column($data->answers, 'score'));
        self::assertSame('A &lt; B', $data->description);
        self::assertSame('&lt;script&gt;bad()&lt;/script&gt; &amp; text', $data->answers[1]['comment']);
        $question = (new CQuizQuestion())->setType(1)->setExtra(SimpleTrueFalseQuestion::MARKER);
        SimpleTrueFalseQuestion::prepareResponse($data, $question);
        self::assertTrue($data->simpleTrueFalse);
        self::assertSame('A < B', $data->description);
        self::assertSame('<script>bad()</script> & text', $data->answers[1]['comment']);
    }

    public function testOrdinaryUniqueAnswerDoesNotOpenInSimpleMode(): void
    {
        $data = $this->payload();
        $data->simpleTrueFalse = false;
        $question = (new CQuizQuestion())->setType(1);
        SimpleTrueFalseQuestion::prepareResponse($data, $question);
        self::assertFalse($data->simpleTrueFalse);
        $question->setExtra(SimpleTrueFalseQuestion::MARKER);
        $data->answers[] = $data->answers[0];
        SimpleTrueFalseQuestion::prepareResponse($data, $question);
        self::assertFalse($data->simpleTrueFalse);
    }

    public function testInvalidPayloadsAreRejected(): void
    {
        foreach (['type', 'zero', 'negative', 'precision', 'both', 'none', 'extra', 'unknown', 'position'] as $case) {
            $data = $this->payload();

            switch ($case) {
                case 'type':
                    $data->type = 2;

                    break;

                case 'zero':
                    $data->score = 0.0;

                    break;

                case 'negative':
                    $data->score = -1.0;

                    break;

                case 'precision':
                    $data->score = 1.001;

                    break;

                case 'both':
                    $data->answers[1]['correct'] = true;

                    break;

                case 'none':
                    $data->answers[0]['correct'] = false;

                    break;

                case 'extra':
                    $data->answers[] = $data->answers[0];

                    break;

                case 'unknown':
                    $data->answers[1]['isUnknown'] = true;

                    break;

                case 'position':
                    $data->answers[1]['position'] = 1;

                    break;
            }

            try {
                SimpleTrueFalseQuestion::validate($data);
                self::fail('Accepted invalid case: '.$case);
            } catch (BadRequestHttpException $exception) {
                self::assertSame(400, $exception->getStatusCode());
            }
        }
    }

    public function testExistingUniqueAnswerScorerHandlesBothChoices(): void
    {
        $data = $this->payload();
        $data->score = 3.5;
        $data->answers[0]['correct'] = false;
        $data->answers[1]['correct'] = true;
        SimpleTrueFalseQuestion::normalize($data, ['True', 'False']);
        $question = (new CQuizQuestion())->setType(1)->setExtra(SimpleTrueFalseQuestion::MARKER)->setPonderation(3.5);
        $answers = [];
        foreach ($data->answers as $index => $item) {
            $answers[101 + $index] = (new CQuizAnswer())->setQuestion($question)
                ->setAnswer($item['answer'])->setCorrect((int) $item['correct'])
                ->setPonderation($item['score'])->setPosition($item['position'])
            ;
        }
        $scorer = (new ReflectionClass(ExerciseAttemptScoringService::class))->newInstanceWithoutConstructor();
        self::assertSame(0.0, $scorer->scoreQuestion(new CQuiz(), $question, $answers, [], [(new TrackEAttempt())->setAnswer('101')]));
        self::assertSame(3.5, $scorer->scoreQuestion(new CQuiz(), $question, $answers, [], [(new TrackEAttempt())->setAnswer('102')]));
        self::assertSame(0.0, $scorer->scoreQuestion(new CQuiz(), $question, $answers, [], []));
    }

    private function payload(): ExerciseQuestionEditor
    {
        $data = new ExerciseQuestionEditor();
        $data->type = 1;
        $data->simpleTrueFalse = true;
        $data->score = 1.0;
        $data->answers = SimpleTrueFalseQuestion::defaultAnswers(['True', 'False']);

        return $data;
    }
}
