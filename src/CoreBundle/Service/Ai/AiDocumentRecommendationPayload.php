<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Service\Ai;

use InvalidArgumentException;

/** Validate the AI response independently of its presentation. */
final class AiDocumentRecommendationPayload
{
    public const int MAX_RECOMMENDATIONS = 8;
    public const int MAX_DOCUMENTS = 20;
    public const int MAX_HTML_BYTES = 48_000;

    /**
     * @return array<string, mixed>|null
     */
    public static function decode(string $response): ?array
    {
        $response = trim($response);
        if (\strlen($response) > 300_000) {
            return null;
        }
        if (preg_match('/\A```(?:json)?\s*\R(.*)\R```\z/is', $response, $matches)) {
            $response = trim($matches[1]);
        }
        $decoded = json_decode($response, true, 32);

        return \is_array($decoded) && !array_is_list($decoded) ? $decoded : null;
    }

    /**
     * @return list<string>
     */
    public static function recommendations(mixed $value): array
    {
        if (!\is_array($value) || !array_is_list($value) || \count($value) > self::MAX_RECOMMENDATIONS) {
            return [];
        }
        $result = [];
        foreach ($value as $instruction) {
            if (!\is_string($instruction) || 1 !== preg_match('/\A.{1,1000}\z/us', trim($instruction))) {
                return [];
            }
            $result[] = trim($instruction);
        }

        return array_values(array_unique($result));
    }

    /** @param array<int, array<string, mixed>> $snapshots
     * @return array<int, list<string>>
     */
    public static function forCourse(mixed $value, array $snapshots): array
    {
        if (!\is_array($value) || !array_is_list($value) || \count($value) > self::MAX_DOCUMENTS) {
            return [];
        }
        $result = [];
        $seen = [];
        foreach ($value as $entry) {
            if (!\is_array($entry) || !\is_int($entry['documentId'] ?? null)) {
                continue;
            }
            $id = $entry['documentId'];
            if (!isset($snapshots[$id])) {
                continue;
            }
            // An ambiguous duplicate must not become an executable recommendation.
            if (isset($seen[$id])) {
                unset($result[$id]);

                continue;
            }
            $seen[$id] = true;
            $instructions = self::recommendations($entry['recommendations'] ?? null);
            if ([] !== $instructions) {
                $result[$id] = $instructions;
            }
        }

        return $result;
    }

    /** @param list<string> $recommendations
     * @return list<string>
     */
    public static function select(array $recommendations, array $indices): array
    {
        if ([] === $indices || \count($indices) > self::MAX_RECOMMENDATIONS) {
            throw new InvalidArgumentException('Select at least one recommendation.');
        }
        $selected = [];
        foreach ($indices as $index) {
            if (!\is_string($index) || !ctype_digit($index) || !isset($recommendations[(int) $index])) {
                throw new InvalidArgumentException('Invalid recommendation selection.');
            }
            $selected[(int) $index] = $recommendations[(int) $index];
        }

        return array_values($selected);
    }
}
