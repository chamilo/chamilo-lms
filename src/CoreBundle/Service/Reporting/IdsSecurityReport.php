<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Service\Reporting;

use DateTimeImmutable;
use Generator;
use RuntimeException;
use Symfony\Component\HttpKernel\KernelInterface;

use const FILTER_VALIDATE_IP;

/** Read the existing IDS logs without modifying the writer or exposing request payloads. */
final readonly class IdsSecurityReport
{
    private const int CHUNK_SIZE = 65536;
    private const int MAX_LINE_SIZE = 4096;
    private const int ROTATED_LOGS = 90;

    public function __construct(
        private KernelInterface $kernel
    ) {}

    public function page(int $page, int $pageSize, array $filters, bool $hideIp, ?DateTimeImmutable $today = null): array
    {
        $today ??= new DateTimeImmutable('today');
        $cutoffDay = $today->modify('-7 days')->format('Y-m-d');
        $cutoffMonth = $today->modify('-30 days')->format('Y-m-d');
        $offset = ($page - 1) * $pageSize;
        $items = $types = $byDay = $byType = $ips = [];
        $total = 0;
        $path = $this->kernel->getLogDir().'/ids/ids_events.log';

        for ($index = 0; $index <= self::ROTATED_LOGS; ++$index) {
            $file = 0 === $index ? $path : $path.'.'.$index;
            if (!is_file($file)) {
                continue;
            }
            foreach ($this->reverseLines($file) as $line) {
                // Only the fixed header is needed. URI, parameter and payload can contain credentials.
                if (!preg_match('/^\[(\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2})\] \[([A-Z_]{1,40})\] \[IP ([^\]]{1,64})\] \[URI /', $line, $match)) {
                    continue;
                }
                $date = $match[1];
                $type = $match[2];
                $day = substr($date, 0, 10);
                $ip = !$hideIp && false !== filter_var($match[3], FILTER_VALIDATE_IP) ? $match[3] : null;
                $types[$type] = true;
                if ($day >= $cutoffDay) {
                    $byDay[$day] = ($byDay[$day] ?? 0) + 1;
                }
                if ($day >= $cutoffMonth) {
                    $byType[$type] = ($byType[$type] ?? 0) + 1;
                    if (null !== $ip) {
                        $ips[$ip] = ($ips[$ip] ?? 0) + 1;
                    }
                }
                if ((!$hideIp && '' !== ($filters['ip'] ?? '') && (null === $ip || !str_contains($ip, $filters['ip'])))
                    || ('' !== ($filters['type'] ?? '') && $type !== strtoupper($filters['type']))
                    || ('' !== ($filters['from'] ?? '') && $day < $filters['from'])
                    || ('' !== ($filters['to'] ?? '') && $day > $filters['to'])) {
                    continue;
                }
                if ($total >= $offset && \count($items) < $pageSize) {
                    $items[] = ['date' => $date, 'type' => $type, 'ip' => $ip];
                }
                ++$total;
            }
        }
        ksort($byDay);
        arsort($byType);
        arsort($ips);
        $knownTypes = array_keys($types);
        sort($knownTypes);
        $topIps = [];
        foreach (\array_slice($ips, 0, 5, true) as $ip => $count) {
            $topIps[] = ['ip' => (string) $ip, 'count' => $count];
        }

        return [
            'items' => $items,
            'total' => $total,
            'page' => $page,
            'pageSize' => $pageSize,
            'knownTypes' => $knownTypes,
            'stats' => ['byDay' => $byDay, 'byType' => $byType, 'topIps' => $topIps],
        ];
    }

    /**
     * @return Generator<int, string>
     */
    private function reverseLines(string $file): Generator
    {
        $handle = @fopen($file, 'rb');
        if (false === $handle) {
            throw new RuntimeException('Unable to read IDS report.');
        }

        try {
            $stat = fstat($handle);
            if (false === $stat) {
                throw new RuntimeException('Unable to read IDS report.');
            }
            $position = $stat['size'];
            $carry = '';
            $discard = false;
            while ($position > 0) {
                $size = min(self::CHUNK_SIZE, $position);
                $position -= $size;
                if (0 !== fseek($handle, $position)) {
                    throw new RuntimeException('Unable to read IDS report.');
                }
                $chunk = fread($handle, $size);
                if (false === $chunk || \strlen($chunk) !== $size) {
                    throw new RuntimeException('Unable to read IDS report.');
                }
                $parts = explode("\n", $chunk);
                if (1 === \count($parts)) {
                    if (!$discard && \strlen($chunk) + \strlen($carry) <= self::MAX_LINE_SIZE) {
                        $carry = $chunk.$carry;
                    } else {
                        $discard = true;
                        $carry = '';
                    }

                    continue;
                }
                $last = array_pop($parts);
                if (!$discard && \strlen($last) + \strlen($carry) <= self::MAX_LINE_SIZE) {
                    yield rtrim($last.$carry, "\r");
                }
                for ($i = \count($parts) - 1; $i > 0; --$i) {
                    if (\strlen($parts[$i]) <= self::MAX_LINE_SIZE) {
                        yield rtrim($parts[$i], "\r");
                    }
                }
                $discard = \strlen($parts[0]) > self::MAX_LINE_SIZE;
                $carry = $discard ? '' : $parts[0];
            }
            if (!$discard && '' !== $carry) {
                yield rtrim($carry, "\r");
            }
        } finally {
            fclose($handle);
        }
    }
}
