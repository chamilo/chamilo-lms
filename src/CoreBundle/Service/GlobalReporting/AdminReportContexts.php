<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Service\GlobalReporting;

use Chamilo\CoreBundle\Entity\AccessUrlRelCourse;
use Chamilo\CoreBundle\Entity\AccessUrlRelSession;
use Chamilo\CoreBundle\Entity\SessionRelCourse;
use Doctrine\ORM\EntityManagerInterface;

final class AdminReportContexts
{
    /**
     * @return array<string, array{course_id: int, session_id: int, resource_node_id: int, title: string, session_name: string}>
     */
    public static function load(EntityManagerInterface $em, int $urlId): array
    {
        if ($urlId <= 0) {
            return [];
        }

        $courses = $em->createQueryBuilder()
            ->select('c.id AS cid, c.title AS title, c.code AS code, IDENTITY(c.resourceNode) AS nodeId')
            ->from(AccessUrlRelCourse::class, 'ac')
            ->innerJoin('ac.course', 'c')
            ->where('ac.url = :url')
            ->setParameter('url', $urlId)
            ->orderBy('c.title', 'ASC')
            ->addOrderBy('c.id', 'ASC')
            ->getQuery()->getArrayResult()
        ;

        $sessions = $em->createQueryBuilder()
            ->select('IDENTITY(sc.course) AS cid, s.id AS sid, s.title AS sessionTitle')
            ->from(SessionRelCourse::class, 'sc')
            ->innerJoin('sc.session', 's')
            ->innerJoin(AccessUrlRelSession::class, 'aus', 'WITH', 'aus.session = s.id')
            ->innerJoin(AccessUrlRelCourse::class, 'ac', 'WITH', 'ac.course = sc.course')
            ->where('aus.url = :url AND ac.url = :url')
            ->setParameter('url', $urlId)
            ->orderBy('s.title', 'ASC')
            ->getQuery()->getArrayResult()
        ;

        $byCourse = [];
        foreach ($sessions as $row) {
            $byCourse[(int) $row['cid']][(int) $row['sid']] = (string) $row['sessionTitle'];
        }

        $contexts = [];
        foreach ($courses as $course) {
            $cid = (int) $course['cid'];
            foreach ([0 => ''] + ($byCourse[$cid] ?? []) as $sid => $name) {
                $contexts[$cid.':'.$sid] = [
                    'course_id' => $cid,
                    'session_id' => $sid,
                    'resource_node_id' => (int) $course['nodeId'],
                    'title' => (string) ($course['title'] ?: $course['code']),
                    'session_name' => $name,
                ];
            }
        }

        return $contexts;
    }
}
