<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Controller;

use Chamilo\CoreBundle\Helpers\AccessUrlHelper;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

use const PHP_URL_HOST;

#[IsGranted('ROLE_ADMIN')]
final class StudentSuccessLearnerUsageController extends AbstractController
{
    public function __construct(
        private readonly Connection $db,
        private readonly AccessUrlHelper $urls
    ) {}

    #[Route('/ai/admin/student-success/learner-usage', name: 'chamilo_core_learner_coach_usage', methods: ['GET'])]
    public function usage(Request $request): JsonResponse
    {
        $url = $this->urls->getCurrent();
        if (null === $url || ($this->urls->isMultiple() && strtolower((string) parse_url($url->getUrl(), PHP_URL_HOST)) !== strtolower($request->getHost()))) {
            throw $this->createAccessDeniedException();
        }
        $zone = new DateTimeZone('UTC');
        $now = new DateTimeImmutable('today', $zone);
        $from = $this->parseDate($request->query->getString('from', $now->modify('-29 days')->format('Y-m-d')), $zone);
        $to = $this->parseDate($request->query->getString('to', $now->format('Y-m-d')), $zone);
        $courseId = $request->query->getInt('courseId', 0);
        if (null === $from || null === $to || $from > $to || $from->diff($to)->days > 365 || $courseId < 0) {
            return $this->json(['code' => 'invalid_request'], 400);
        }
        $params = ['url' => $url->getId(), 'from' => $from->format('Y-m-d H:i:s'), 'until' => $to->modify('+1 day')->format('Y-m-d H:i:s'), 'estimated' => true];
        $filter = '';
        if ($courseId > 0) {
            $filter = ' AND a.course_id = :course';
            $params['course'] = $courseId;
        }
        $rows = $this->db->fetchAllAssociative("SELECT DATE(a.created_at) AS day, a.course_id AS courseId, c.title AS courseTitle, COUNT(*) AS requests, SUM(CASE WHEN a.status IN ('completed','deleted_by_user') THEN 1 ELSE 0 END) AS completed, SUM(CASE WHEN a.status = 'failed' THEN 1 ELSE 0 END) AS failed, SUM(CASE WHEN a.status = 'rejected' THEN 1 ELSE 0 END) AS rejected, SUM(CASE WHEN a.status = 'pending' THEN 1 ELSE 0 END) AS pending, COALESCE(SUM(a.total_tokens), 0) AS tokens, SUM(CASE WHEN a.usage_estimated = :estimated THEN 1 ELSE 0 END) AS estimated, COUNT(DISTINCT a.user_id) AS learners FROM student_success_learner_analysis a INNER JOIN course c ON c.id = a.course_id WHERE a.access_url_id = :url AND a.created_at >= :from AND a.created_at < :until".$filter.' GROUP BY DATE(a.created_at), a.course_id, c.title ORDER BY day DESC, a.course_id LIMIT 1001', $params, ['estimated' => ParameterType::BOOLEAN]);

        return $this->json(['items' => \array_slice($rows, 0, 1000), 'truncated' => \count($rows) > 1000], 200, ['Cache-Control' => 'private, no-store']);
    }

    private function parseDate(string $raw, DateTimeZone $zone): ?DateTimeImmutable
    {
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $raw, $zone);

        return false === $date || $date->format('Y-m-d') !== $raw ? null : $date;
    }
}
