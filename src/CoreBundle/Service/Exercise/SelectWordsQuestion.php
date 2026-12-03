<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Service\Exercise;

use Chamilo\CoreBundle\ApiResource\Exercise\ExerciseQuestionEditor;
use Chamilo\CourseBundle\Entity\CQuizAnswer;
use Chamilo\CourseBundle\Entity\CQuizQuestion;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

use const ENT_HTML5;
use const ENT_QUOTES;
use const ENT_SUBSTITUTE;
use const PREG_SPLIT_NO_EMPTY;

/**
 * Select words is a presentation and scoring variant of Matching. Each token
 * is a separate prompt, even if its text repeats. The first option represents
 * an unmarked word; the other options are the teacher's groups.
 */
final class SelectWordsQuestion
{
    public const MARKER = 'select_words';
    public const LABEL = 'Select words';
    public const ICON = 'select_words.png';
    public const TYPE = 4;
    public const UNMARKED = 'Not marked';

    public static function isMarked(CQuizQuestion $question): bool
    {
        return self::TYPE === (int) $question->getType() && self::MARKER === $question->getExtra();
    }

    public static function initialize(ExerciseQuestionEditor $data): void
    {
        $data->selectWords = true;
        $data->typeLabel = self::LABEL;
        $data->score = 10.0;
        $data->matchingOptions = [];
        $data->matchingPairs = [];
        $data->answers = [];
    }

    /**
     * Rebuild matching data on the server, never trusting client answer weights or IDs.
     */
    public static function normalize(ExerciseQuestionEditor $data): void
    {
        if (self::TYPE !== $data->type || $data->simpleTrueFalse || !is_finite($data->score)
            || $data->score < 0.01 || $data->score > 9999.99 || abs($data->score - round($data->score, 2)) > 0.0000001
        ) {
            throw new BadRequestHttpException('Select words requires the matching type and a positive score.');
        }
        if (mb_strlen($data->wordText) > 5000 || !array_is_list($data->wordGroups) || !array_is_list($data->wordAssignments)) {
            throw new BadRequestHttpException('Invalid word selection definition.');
        }
        $words = preg_split('/\s+/u', $data->wordText, -1, PREG_SPLIT_NO_EMPTY);
        if (false === $words || \count($words) < 2 || \count($words) > 300 || \count($words) !== \count($data->wordAssignments)) {
            throw new BadRequestHttpException('Select words requires between 2 and 300 words with one assignment per word.');
        }
        if (\count($data->wordGroups) < 1 || \count($data->wordGroups) > 8) {
            throw new BadRequestHttpException('Define between 1 and 8 word groups.');
        }
        $groups = [self::UNMARKED];
        $seen = [mb_strtolower(self::UNMARKED) => true];
        foreach ($data->wordGroups as $group) {
            if (!\is_string($group)) {
                throw new BadRequestHttpException('Invalid word group.');
            }
            $group = trim($group);
            $key = mb_strtolower($group);
            if ('' === $group || mb_strlen($group) > 80 || isset($seen[$key])) {
                throw new BadRequestHttpException('Word group names must be nonempty and unique.');
            }
            $seen[$key] = true;
            $groups[] = $group;
        }
        $marked = 0;
        foreach ($data->wordAssignments as $group) {
            if (!\is_int($group) || !isset($groups[$group])) {
                throw new BadRequestHttpException('Each word must refer to a valid group.');
            }
            $marked += $group > 0 ? 1 : 0;
        }
        if (0 === $marked) {
            throw new BadRequestHttpException('Mark at least one word.');
        }

        $data->matchingOptions = [];
        foreach ($groups as $index => $group) {
            $data->matchingOptions[] = ['localId' => 'group-'.$index, 'answer' => self::escape($group)];
        }
        $data->matchingPairs = [];
        // Retain conventional matching weights for reports and the legacy display.
        // The actual scorer uses the count and the question's maximum score.
        $weight = $data->score / $marked;
        foreach ($words as $index => $word) {
            $group = $data->wordAssignments[$index];
            $data->matchingPairs[] = [
                'answer' => self::escape($word),
                'optionLocalId' => 'group-'.$group,
                'comment' => '',
                'score' => $group > 0 ? $weight : 0.0,
            ];
        }
    }

    /**
     * Restore the authoring form from the regular matching editor response.
     */
    public static function prepareResponse(ExerciseQuestionEditor $data, CQuizQuestion $question): void
    {
        if (!self::isMarked($question)) {
            return;
        }
        $data->selectWords = true;
        $data->typeLabel = self::LABEL;
        $data->wordGroups = [];
        $data->wordAssignments = [];
        $options = [];
        foreach (array_values($data->matchingOptions) as $index => $option) {
            $options[(string) $option['localId']] = $index;
            if ($index > 0) {
                $data->wordGroups[] = self::decode((string) $option['answer']);
            }
        }
        $words = [];
        foreach ($data->matchingPairs as $pair) {
            $words[] = self::decode((string) $pair['answer']);
            $data->wordAssignments[] = $options[(string) $pair['optionLocalId']] ?? 0;
        }
        $data->wordText = implode(' ', $words);
    }

    /**
     * @param array<int, CQuizAnswer> $answers
     */
    public static function scoreEntities(CQuizQuestion $question, array $answers, array $choices): float
    {
        $rows = [];
        foreach ($answers as $answer) {
            $rows[] = [
                'iid' => (int) $answer->getIid(),
                'correct' => (int) $answer->getCorrect(),
                'position' => (int) $answer->getPosition(),
            ];
        }

        return self::score($rows, $choices, (float) $question->getPonderation());
    }

    /**
     * Count correct marked tokens, subtract one for each incorrectly marked
     * distractor, and clamp at zero. Missing or misclassified targets get no
     * credit. Choosing the neutral option is equivalent to leaving it blank.
     *
     * @param array<int, array{iid: int, correct: int, position: int}> $rows
     * @param array<int, int|string>                                   $choices
     */
    public static function score(array $rows, array $choices, float $maximum): float
    {
        $neutral = 0;
        $options = [];
        foreach ($rows as $row) {
            if (0 === (int) $row['correct']) {
                $options[(int) $row['iid']] = true;
                if (1 === (int) $row['position']) {
                    $neutral = (int) $row['iid'];
                }
            }
        }
        if ($neutral <= 0 || $maximum <= 0.0) {
            return 0.0;
        }
        $marked = 0;
        $correct = 0;
        $falsePositive = 0;
        foreach ($rows as $row) {
            $expected = (int) $row['correct'];
            if ($expected <= 0) {
                continue;
            }
            if (!isset($options[$expected])) {
                return 0.0;
            }
            $selected = (int) ($choices[(int) $row['iid']] ?? 0);
            if ($expected === $neutral) {
                $falsePositive += $selected > 0 && $selected !== $neutral ? 1 : 0;
            } else {
                ++$marked;
                $correct += $expected === $selected ? 1 : 0;
            }
        }

        if (0 === $marked) {
            return 0.0;
        }
        $net = max(0, $correct - $falsePositive);
        if ($net === $marked) {
            return $maximum;
        }

        return min(max(0.0, round($maximum - 0.01, 2)), round($maximum * $net / $marked, 2));
    }

    private static function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    private static function decode(string $value): string
    {
        return html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }
}
