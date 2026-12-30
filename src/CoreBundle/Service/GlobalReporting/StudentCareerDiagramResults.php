<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Service\GlobalReporting;

use Throwable;

use const ENT_HTML5;
use const ENT_QUOTES;

/** Project the CSV-imported academic history onto the existing diagram nodes. */
final class StudentCareerDiagramResults
{
    public static function attach(array $diagram, ?string $serialized): array
    {
        $diagram['resultsUnavailable'] = false;
        if (null === $serialized || '' === $serialized || [] === $diagram['nodes']) {
            return $diagram;
        }

        // The importer stores arrays, never PHP objects. Keep the original data unchanged.
        try {
            $history = \strlen($serialized) <= 5000000
                ? @unserialize($serialized, ['allowed_classes' => false, 'max_depth' => 16])
                : false;
        } catch (Throwable) {
            $history = false;
        }
        if (!\is_array($history)) {
            $diagram['resultsUnavailable'] = true;

            return $diagram;
        }

        foreach ($diagram['nodes'] as &$node) {
            $node['results'] = [];
            $items = $history[$node['id']] ?? [];
            if (!\is_array($items)) {
                $diagram['resultsUnavailable'] = true;

                continue;
            }
            $last = [];
            foreach ($items as $id => $item) {
                if (!\is_array($item)) {
                    $diagram['resultsUnavailable'] = true;

                    continue;
                }
                $last = $item;
                $icon = $item['Icon'] ?? null;
                if (!\in_array($icon, [0, 1, 2, '0', '1', '2'], true)) {
                    continue;
                }
                $id = (string) $id;
                $teacher = self::text($item['TeacherUsername'] ?? '');
                $node['results'][] = [
                    'id' => $id,
                    'icon' => (int) $icon,
                    'iconColor' => self::color($item['IconColor'] ?? null),
                    'description' => str_starts_with($id, '2') ? 'Result Id = '.$id : self::text($item['Description'] ?? ''),
                    'period' => self::text($item['Period'] ?? ''),
                    'teacherText' => self::text($item['TeacherText'] ?? ''),
                    'teacher' => 'Joe Anonymous' === $teacher ? '' : $teacher,
                    'scoreText' => self::text($item['ScoreText'] ?? ''),
                    'score' => self::text($item['ScoreValue'] ?? ''),
                    'info' => self::text($item['Info'] ?? ''),
                    'backgroundColor' => self::color($item['BgColor'] ?? null),
                    'textColor' => self::color($item['Color'] ?? null),
                    'borderColor' => self::color($item['BorderColor'] ?? null),
                ];
            }
            // Match the legacy rule: the last imported entry sets the course panel colour.
            $background = self::color($last['BgColor'] ?? null);
            if (null !== $background) {
                $node['backgroundColor'] = $background;
                $node['textColor'] = self::color($last['Color'] ?? null);
                $node['borderColor'] = self::color($last['BorderColor'] ?? null);
            }
        }
        unset($node);

        return $diagram;
    }

    private static function text(mixed $value): string
    {
        return \is_scalar($value) ? mb_substr(html_entity_decode(strip_tags((string) $value), ENT_QUOTES | ENT_HTML5, 'UTF-8'), 0, 16000) : '';
    }

    private static function color(mixed $value): ?string
    {
        // Allow the same named and hex colours as the existing diagram reader, not CSS declarations.
        if (!\is_string($value)) {
            return null;
        }
        $value = trim($value);

        return preg_match('/^(?:#[0-9a-f]{3}(?:[0-9a-f]{3})?|[a-z]{1,20})$/iD', $value) ? $value : null;
    }
}
