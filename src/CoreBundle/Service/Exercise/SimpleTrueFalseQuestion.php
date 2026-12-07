<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Service\Exercise;

use Chamilo\CoreBundle\ApiResource\Exercise\ExerciseQuestionEditor;
use Chamilo\CourseBundle\Entity\CQuizQuestion;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Contracts\Translation\TranslatorInterface;

use const ENT_HTML5;
use const ENT_QUOTES;
use const ENT_SUBSTITUTE;

final class SimpleTrueFalseQuestion
{
    public const MARKER = 'simple_true_false';
    public const LABEL = 'True / False';
    public const ICON = 'simple_true_false.png';

    public static function isMarked(CQuizQuestion $question): bool
    {
        return 1 === (int) $question->getType() && self::MARKER === $question->getExtra();
    }

    public static function labels(TranslatorInterface $translator, string $locale): array
    {
        $locale = '' !== $locale ? $locale : 'en_US';

        return [
            $translator->trans('True', [], 'messages', $locale) ?: 'True',
            $translator->trans('False', [], 'messages', $locale) ?: 'False',
        ];
    }

    public static function defaultAnswers(array $labels): array
    {
        return self::answers($labels, 0, 1.0, ['', '']);
    }

    public static function validate(ExerciseQuestionEditor $data): void
    {
        if (1 !== $data->type || !is_finite($data->score) || $data->score < 0.01 || $data->score > 9999.99 || abs($data->score - round($data->score, 2)) > 0.0000001) {
            throw new BadRequestHttpException('A simple true/false question requires a positive score and the unique answer type.');
        }
        if (!self::hasTwoChoices($data->answers)) {
            throw new BadRequestHttpException('A simple true/false question requires exactly two answers and one correct answer.');
        }
    }

    public static function normalize(ExerciseQuestionEditor $data, array $labels): void
    {
        self::validate($data);
        $answers = array_values($data->answers);
        $correctIndex = true === $answers[0]['correct'] ? 0 : 1;
        $data->answers = self::answers(array_map(self::escape(...), $labels), $correctIndex, $data->score, [
            self::escape((string) ($answers[0]['comment'] ?? '')),
            self::escape((string) ($answers[1]['comment'] ?? '')),
        ]);
        $data->description = self::escape($data->description);
        $data->feedback = self::escape($data->feedback);
    }

    public static function prepareResponse(ExerciseQuestionEditor $response, CQuizQuestion $question): void
    {
        if (!self::isMarked($question) || !self::hasTwoChoices($response->answers)) {
            return;
        }

        foreach ($response->answers as $answer) {
            if ('' === trim((string) $answer['answer']) || abs((float) $answer['score'] - ($answer['correct'] ? $response->score : 0.0)) > 0.0000001) {
                return;
            }
        }
        if ($response->score < 0.01 || $response->score > 9999.99 || abs($response->score - round($response->score, 2)) > 0.0000001) {
            return;
        }

        $response->simpleTrueFalse = true;
        $response->typeLabel = self::LABEL;
        $response->description = html_entity_decode($response->description, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $response->feedback = html_entity_decode($response->feedback, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        foreach ($response->answers as &$answer) {
            $answer['answer'] = html_entity_decode((string) $answer['answer'], ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $answer['comment'] = html_entity_decode((string) $answer['comment'], ENT_QUOTES | ENT_HTML5, 'UTF-8');
        }
        unset($answer);
    }

    private static function hasTwoChoices(array $answers): bool
    {
        if (2 !== \count($answers)) {
            return false;
        }
        $correct = 0;
        foreach (array_values($answers) as $index => $answer) {
            if (!\is_array($answer) || ($answer['isUnknown'] ?? false) || $index + 1 !== ($answer['position'] ?? null) || !\is_bool($answer['correct'] ?? null)) {
                return false;
            }
            $correct += (int) $answer['correct'];
        }

        return 1 === $correct;
    }

    private static function answers(array $labels, int $correctIndex, float $score, array $comments): array
    {
        $answers = [];
        foreach (array_values($labels) as $index => $label) {
            $correct = $correctIndex === $index;
            $answers[] = [
                'id' => null,
                'answer' => $label,
                'correct' => $correct,
                'correctChoice' => null,
                'comment' => $comments[$index],
                'score' => $correct ? $score : 0.0,
                'position' => $index + 1,
                'isUnknown' => false,
            ];
        }

        return $answers;
    }

    private static function escape(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
