<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Service\Reporting;

/** Only expose the fields displayed by the integrity report, never its manifests or digests. */
final class FileIntegrityReportView
{
    /**
     * @param array<string, mixed> $report
     *
     * @return array<string, mixed>
     */
    public static function report(array $report, bool $history = false): array
    {
        $result = [];
        foreach (['at', 'scannedCount', 'addedCount', 'modifiedCount', 'deletedCount', 'permissionsChangedCount'] as $key) {
            $result[$key] = (int) ($report[$key] ?? 0);
        }
        foreach (['establishedBaseline', 'gitConfigChanged', 'scanIncomplete', 'truncated'] as $key) {
            $result[$key] = (bool) ($report[$key] ?? false);
        }
        foreach (['added', 'modified', 'deleted'] as $key) {
            $paths = (array) ($report[$key] ?? []);
            $result[$key] = array_values(array_map('strval', $history ? $paths : array_keys($paths)));
            $result[$key.'Count'] = (int) ($report[$key.'Count'] ?? \count($result[$key]));
        }
        $result['permissionsChanged'] = [];
        foreach ((array) ($report['permissionsChanged'] ?? []) as $path => $permissions) {
            $result['permissionsChanged'][] = ['path' => (string) $path, 'old' => (string) ($permissions['old'] ?? ''), 'new' => (string) ($permissions['new'] ?? '')];
        }
        $result['permissionsChangedCount'] = (int) ($report['permissionsChangedCount'] ?? \count($result['permissionsChanged']));
        $result['unreadableCount'] = \count((array) ($report['unreadable'] ?? []));

        return $result;
    }

    /**
     * @param array<string, mixed>|null $status
     *
     * @return array<string, mixed>|null
     */
    public static function runStatus(?array $status): ?array
    {
        if (null === $status) {
            return null;
        }
        $completed = [];
        foreach ((array) ($status['completed'] ?? []) as $item) {
            $completed[] = ['name' => (string) ($item['name'] ?? ''), 'files' => (int) ($item['files'] ?? 0)];
        }

        return [
            'startedAt' => (int) ($status['startedAt'] ?? 0),
            'alive' => (bool) ($status['alive'] ?? false),
            'status' => (string) ($status['status'] ?? ''),
            'current' => (string) ($status['current'] ?? ''),
            'total' => \count((array) ($status['items'] ?? [])),
            'completed' => $completed,
        ];
    }
}
