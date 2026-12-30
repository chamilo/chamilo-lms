<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Service\Reporting;

use DateTimeImmutable;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

final class SecurityReportFilters
{
    public static function fromRequest(Request $request, bool $hideIp, bool $ids): array
    {
        $filters = [
            'ip' => $hideIp ? '' : trim($request->query->getString('ip')),
            'from' => $request->query->getString('from'),
            'to' => $request->query->getString('to'),
        ];
        $key = $ids ? 'type' : 'username';
        $filters[$key] = trim($request->query->getString($key));
        if (\strlen($filters['ip']) > 64 || mb_strlen($filters[$key]) > 255) {
            throw new BadRequestHttpException('Invalid report filter.');
        }
        foreach (['from', 'to'] as $dateKey) {
            $value = $filters[$dateKey];
            if ('' !== $value) {
                if (1 !== preg_match('/^\d{4}-\d{2}-\d{2}$/D', $value)) {
                    throw new BadRequestHttpException('Invalid report date.');
                }
                $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
                if (false === $date || $date->format('Y-m-d') !== $value) {
                    throw new BadRequestHttpException('Invalid report date.');
                }
            }
        }
        if ('' !== $filters['from'] && '' !== $filters['to'] && $filters['from'] > $filters['to']) {
            throw new BadRequestHttpException('Invalid report date range.');
        }

        return $filters;
    }
}
