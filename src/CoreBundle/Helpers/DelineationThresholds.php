<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Helpers;

use Chamilo\CourseBundle\Entity\CQuizRelQuestion;
use InvalidArgumentException;

/**
 * Pass thresholds of a "Hotspot delineation" question: the minimum overlap, the maximum excess and the maximum
 * missing area, each a percentage of the reference polygon.
 *
 * They live in the "thresholds" key of the JSON stored in c_quiz_rel_question.destination (the same format the
 * Vue question editor writes: one entry per answer position, the delineation being position 1), next to the
 * "success"/"failure" scenario, so that a question reused in several quizzes has its own thresholds in each.
 * Thresholds are "not set" until all three values are present and valid.
 */
final readonly class DelineationThresholds
{
    /**
     * Position of the answer that holds the reference delineation.
     */
    public const DELINEATION_POSITION = 1;

    /**
     * What a delineation question starts with, and what is judged when it has no thresholds of its own: the
     * learner's outline has to cover at least 80% of the reference, with at most 20% outside of it and 20% missing.
     */
    public const DEFAULT_MIN_OVERLAP = 80;

    public const DEFAULT_MAX_EXCESS = 20;

    public const DEFAULT_MAX_MISSING = 20;

    private const KEY = 'thresholds';

    public function __construct(
        public int $minOverlap,
        public int $maxExcess,
        public int $maxMissing,
    ) {
        foreach ([$minOverlap, $maxExcess, $maxMissing] as $value) {
            if ($value < 0 || $value > 100) {
                throw new InvalidArgumentException('A delineation threshold is a percentage between 0 and 100.');
            }
        }
    }

    /**
     * Builds thresholds from raw form values; null unless all three are whole numbers between 0 and 100
     * (an empty value means "not set", it is never turned into 0).
     */
    public static function fromValues(mixed $minOverlap, mixed $maxExcess, mixed $maxMissing): ?self
    {
        $values = [];
        foreach ([$minOverlap, $maxExcess, $maxMissing] as $raw) {
            // Form options read "12 %": keep the leading digits only.
            if (\is_string($raw) && 1 === preg_match('/^\s*(\d{1,3})\s*%?\s*$/', $raw, $matches)) {
                $raw = $matches[1];
            }
            if (\is_int($raw)) {
                $number = $raw;
            } elseif (\is_string($raw) && ctype_digit($raw)) {
                $number = (int) $raw;
            } else {
                return null;
            }
            if ($number < 0 || $number > 100) {
                return null;
            }
            $values[] = $number;
        }

        return new self($values[0], $values[1], $values[2]);
    }

    /**
     * Reads the thresholds of the teacher form, which posts threadhold1 (minimum overlap), threadhold2 (maximum
     * excess) and threadhold3 (maximum missing) as arrays indexed by answer position.
     *
     * @param array<string, mixed> $post
     */
    public static function fromPost(array $post, int $position = self::DELINEATION_POSITION): ?self
    {
        $values = [];
        foreach (['threadhold1', 'threadhold2', 'threadhold3'] as $field) {
            $values[] = \is_array($post[$field] ?? null) ? ($post[$field][$position] ?? null) : null;
        }

        return self::fromValues(...$values);
    }

    public static function fromDestination(?string $destination, int $position = self::DELINEATION_POSITION): ?self
    {
        $values = self::decode($destination)[self::KEY][(string) $position] ?? null;
        if (!\is_array($values)) {
            return null;
        }

        return self::fromValues($values['minOverlap'] ?? null, $values['maxExcess'] ?? null, $values['maxMissing'] ?? null);
    }

    public static function fromRelation(?CQuizRelQuestion $relation, int $position = self::DELINEATION_POSITION): ?self
    {
        return $relation instanceof CQuizRelQuestion ? self::fromDestination($relation->getDestination(), $position) : null;
    }

    /**
     * Returns the destination JSON with the thresholds of $position replaced (or removed when null), every other
     * key and every other position being kept. Null when nothing is left to store.
     *
     * @param array<string, mixed> $scenario replaces the "success"/"failure" keys when given
     */
    public static function mergeIntoDestination(
        ?string $destination,
        ?self $thresholds,
        int $position = self::DELINEATION_POSITION,
        array $scenario = [],
    ): ?string {
        $data = self::decode($destination);
        foreach ($scenario as $key => $value) {
            $data[$key] = $value;
        }

        $all = \is_array($data[self::KEY] ?? null) ? $data[self::KEY] : [];
        if ($thresholds instanceof self) {
            $all[(string) $position] = [
                'minOverlap' => $thresholds->minOverlap,
                'maxExcess' => $thresholds->maxExcess,
                'maxMissing' => $thresholds->maxMissing,
            ];
        } else {
            unset($all[(string) $position]);
        }

        if ([] === $all) {
            unset($data[self::KEY]);
        } else {
            $data[self::KEY] = $all;
        }

        if ([] === $data) {
            return null;
        }

        $encoded = json_encode($data);

        return false === $encoded ? null : $encoded;
    }

    /**
     * Stores thresholds (and optionally the scenario) in the relation row; the caller flushes.
     *
     * @param array<string, mixed> $scenario
     */
    public static function saveToRelation(
        CQuizRelQuestion $relation,
        ?self $thresholds,
        array $scenario = [],
        int $position = self::DELINEATION_POSITION,
    ): void {
        $relation->setDestination(self::mergeIntoDestination($relation->getDestination(), $thresholds, $position, $scenario));
    }

    /**
     * @return array<string, mixed>
     */
    private static function decode(?string $destination): array
    {
        if (null === $destination || '' === $destination) {
            return [];
        }

        $decoded = json_decode($destination, true);

        return \is_array($decoded) ? $decoded : [];
    }
}
