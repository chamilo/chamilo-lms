<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Service\Gradebook;

use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

final class AdminGradebookRules
{
    public static function validate(array $data): array
    {
        $title = $data['title'] ?? null;
        $weight = $data['weight'] ?? null;
        $ids = $data['depends'] ?? null;
        if (!\is_string($title) || '' === trim($title) || !is_numeric($weight)
            || !is_finite((float) $weight) || (float) $weight < 0
            || !\is_array($ids) || !array_is_list($ids)
            || !\is_int($data['courseId'] ?? null) || $data['courseId'] <= 0
            || !\array_key_exists('id', $data)
            || (null !== $data['id'] && (!\is_int($data['id']) || $data['id'] <= 0))
        ) {
            throw new BadRequestHttpException('Invalid data');
        }

        $seen = [];
        foreach ($ids as $id) {
            if (!\is_int($id) || $id <= 0 || isset($seen[$id])) {
                throw new BadRequestHttpException('Invalid data');
            }
            $seen[$id] = true;
        }

        foreach (['minimum', 'required'] as $key) {
            if (!\array_key_exists($key, $data)
                || (null !== $data[$key] && (!\is_int($data[$key]) || $data[$key] < 0 || $data[$key] > 2147483647))) {
                throw new BadRequestHttpException('Invalid data');
            }
            $data[$key] = $data[$key] ?: null;
        }
        if ($data['required'] > \count($ids)) {
            throw new BadRequestHttpException('Invalid data');
        }

        $data['title'] = trim($title);
        $data['weight'] = (float) $weight;

        return $data;
    }

    /**
     * Only decode the historical list of course IDs, never PHP objects.
     */
    public static function dependencies(?string $raw): array
    {
        if (null === $raw || '' === $raw) {
            return [];
        }

        $values = @unserialize($raw, ['allowed_classes' => false, 'max_depth' => 2]);
        if (!\is_array($values) || serialize($values) !== $raw) {
            throw new ConflictHttpException('Invalid dependency data.');
        }

        $ids = [];
        foreach ($values as $value) {
            if (!(\is_int($value) || (\is_string($value) && ctype_digit($value))) || (int) $value < 1) {
                throw new ConflictHttpException('Invalid dependency data.');
            }
            $ids[(int) $value] = (int) $value;
        }

        return array_values($ids);
    }

    /**
     * Both arguments map course IDs to pass/fail results.
     */
    public static function progress(array $inside, array $outside, array $mandatory, int $minimum, int $required): array
    {
        $passed = array_filter($inside + $outside);
        $mandatoryPassed = \count(array_intersect_key($passed, array_flip($mandatory)));

        return [
            'results' => $inside,
            'outsidePassed' => \count(array_filter($outside)),
            'outsideTotal' => \count($outside),
            'mandatoryPoints' => min(20, 10 * $mandatoryPassed),
            'otherPoints' => min(80, 10 * (\count($passed) - $mandatoryPassed)),
            'passed' => \count($passed) >= $minimum && \count(array_filter($inside)) >= $required,
        ];
    }
}
