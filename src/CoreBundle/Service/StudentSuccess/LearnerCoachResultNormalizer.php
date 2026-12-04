<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Service\StudentSuccess;

use UnexpectedValueException;

use const ENT_HTML5;
use const ENT_QUOTES;

/**
 * Conservative initial output filter. This is not a guarantee of semantic safety.
 * Resource and evidence links are not supported until authorization is implemented.
 */
final class LearnerCoachResultNormalizer
{
    /**
     * @param array<string, mixed> $raw
     *
     * @return array<string, mixed>
     */
    public static function normalize(array $raw, bool $youngLearner): array
    {
        $limit = $youngLearner ? 3 : 5;
        $summary = self::text($raw['summary'] ?? null, $youngLearner ? 500 : 1200);
        if (null === $summary) {
            throw new UnexpectedValueException('unsafe_or_empty_output');
        }
        $strengths = self::items($raw['strengths'] ?? null, $limit, static fn (mixed $item): ?string => self::text($item, 500));
        $topics = self::items($raw['topicsToReinforce'] ?? null, $limit, static function (mixed $item): ?array {
            if (!\is_array($item)) {
                return null;
            }
            $topic = self::text($item['topic'] ?? null, 500);
            $why = self::text($item['why'] ?? null, 500);
            $priority = $item['priority'] ?? null;
            if (null === $topic || null === $why || !\in_array($priority, ['high', 'medium', 'low'], true)) {
                return null;
            }

            return ['topic' => $topic, 'why' => $why, 'priority' => $priority];
        });
        $steps = self::items($raw['nextSteps'] ?? null, $limit, static fn (mixed $item): ?array => self::namedText($item, 'action'));
        $tips = self::items($raw['studyTips'] ?? null, 3, static fn (mixed $item): ?array => self::namedText($item, 'tip'));
        if ([] === $strengths && [] === $topics && [] === $steps) {
            throw new UnexpectedValueException('unsafe_or_empty_output');
        }

        return [
            'summary' => $summary,
            'strengths' => $strengths,
            'topicsToReinforce' => $topics,
            'nextSteps' => $steps,
            'studyTips' => $tips,
            'encouragement' => self::text($raw['encouragement'] ?? null, 500) ?? '',
        ];
    }

    /**
     * @return list<mixed>
     */
    private static function items(mixed $items, int $limit, callable $convert): array
    {
        if (!\is_array($items) || !array_is_list($items)) {
            return [];
        }
        $result = [];
        foreach (\array_slice($items, 0, 100) as $item) {
            $value = $convert($item);
            if (null !== $value) {
                $result[] = $value;
            }
            if (\count($result) >= $limit) {
                break;
            }
        }

        return $result;
    }

    /**
     * @return array<string, string>|null
     */
    private static function namedText(mixed $item, string $key): ?array
    {
        if (!\is_array($item)) {
            return null;
        }
        $value = self::text($item[$key] ?? null, 500);

        return null === $value ? null : [$key => $value];
    }

    private static function text(mixed $value, int $maxLength): ?string
    {
        if (!\is_string($value) || \strlen($value) > 40_000 || 1 !== preg_match('//u', $value)) {
            return null;
        }
        $decoded = html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        // Reject active markup and link attributes even if strip_tags would hide them.
        if (1 === preg_match('/<\s*\/?\s*(?:script|style|iframe|object|embed|a|img|svg|form)\b|\b(?:href|src|on\w+)\s*=/iu', $decoded)) {
            return null;
        }
        $text = strip_tags($decoded);
        $text = trim((string) preg_replace('/[\p{C}\s]+/u', ' ', $text));
        if ('' === $text) {
            return null;
        }
        // Inspect the entire string before truncation. Drop rather than disclose suspicious items.
        $patterns = [
            '/\[redacted\]|@|(?:https?|ftp|javascript|data):|www\.|\b[\p{L}\p{N}-]+\.(?:com|org|net|edu|gov|io|fr|es|pe|uk|pt|de)\b/iu',
            '/(?:\+?\d[\s().-]*){7,}/u',
            '/\b(?:class average|other (?:students|learners)|classmates|percentile|rank(?:ed|ing)?|you will (?:pass|fail)|correct answer|diagnos(?:is|ed|tic))\b/iu',
            '/\b(?:promedio (?:de la clase|del grupo)|otros (?:estudiantes|alumnos)|compañeros|percentil|clasificaci[oó]n|vas a (?:aprobar|reprobar|suspender)|respuesta correcta|diagn[oó]stico)\b/iu',
            '/\b(?:moyenne de la classe|autres (?:élèves|étudiants)|camarades|centile|classement|bonne réponse|diagnostic)\b/iu',
        ];
        foreach ($patterns as $pattern) {
            if (0 !== preg_match($pattern, $text)) {
                return null;
            }
        }
        // Unicode code points, independent of mbstring availability.
        if (1 !== preg_match('/\A.{1,'.$maxLength.'}/us', $text, $matches)) {
            return null;
        }

        return trim($matches[0]);
    }
}
