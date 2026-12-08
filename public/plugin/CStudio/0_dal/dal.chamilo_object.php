<?php

declare(strict_types=1);

use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CourseBundle\Entity\CLp;

function get_lp_Id($idPageT)
{
    $idPageT = (int) $idPageT;
    $lpid = 0;

    $rows = Database::getManager()->getConnection()->createQueryBuilder()
        ->select('lp_id')
        ->from('plugin_oel_tools_teachdoc')
        ->where('id = :id')
        ->setParameter('id', $idPageT)
        ->executeQuery()
        ->fetchAllAssociative()
    ;
    foreach ($rows as $Part) {
        $lpid = $Part['lp_id'];
    }

    return $lpid;
}

function getCourseIdFromLp($lpId): ?int
{
    $lpRepo = Container::getLpRepository();
    $lp = $lpRepo->find($lpId);

    return $lp?->getFirstResourceLink()?->getCourse()?->getId();
}

function getCourseResourceNodeIdFromLp($lpId): int
{
    $lpRepo = Container::getLpRepository();
    $lp = $lpRepo->find((int) $lpId);
    $course = $lp?->getFirstResourceLink()?->getCourse();

    return (int) ($course?->getResourceNode()?->getId() ?? 0);
}

function get_directory($lpid)
{
    return getCourseDirectoryOfLp((int) $lpid);
}

/**
 * Directory of the course a learning path is linked to (c_lp has no c_id any more: the course is the one of the
 * first resource link of its resource node).
 */
function getCourseDirectoryOfLp(int $lpid): string
{
    $directory = Database::getConnection()->createQueryBuilder()
        ->select('course.directory')
        ->from(Database::get_course_table(TABLE_LP_MAIN), 'lp')
        ->innerJoin('lp', 'resource_link', 'link', 'link.resource_node_id = lp.resource_node_id')
        ->innerJoin('link', Database::get_main_table(TABLE_MAIN_COURSE), 'course', 'course.id = link.c_id')
        ->where('lp.iid = :lp')
        ->orderBy('link.id', 'ASC')
        ->setMaxResults(1)
        ->setParameter('lp', $lpid)
        ->executeQuery()
        ->fetchOne()
    ;

    return false === $directory ? '' : (string) $directory;
}

function update_lp_infos($lp_id, $title, $local_folder): void
{
    $lp_id = (int) $lp_id;
    Database::getManager()->createQueryBuilder()
        ->update(CLp::class, 'lp')
        ->set('lp.path', ':path')
        ->set('lp.defaultViewMod', ':viewMod')
        ->set('lp.title', ':title')
        ->where('lp.iid = :iid')
        ->setParameter('path', (string) $local_folder.'/.')
        ->setParameter('viewMod', 'embedframe')
        ->setParameter('title', (string) $title)
        ->setParameter('iid', $lp_id)
        ->getQuery()
        ->execute()
    ;
}

function getCollectionPages($idPage): array
{
    $idPage = (int) $idPage;
    $result = [];
    $connection = Database::getManager()->getConnection();

    $ip = 0;
    $ipReal = 0;
    $resultOne = $connection->createQueryBuilder()
        ->select('id', 'title', 'type_node', 'behavior', 'colors', 'quizztheme', 'leveldoc')
        ->from('plugin_oel_tools_teachdoc')
        ->where('id = :id')
        ->setParameter('id', $idPage)
        ->executeQuery()
        ->fetchAllAssociative()
    ;

    foreach ($resultOne as $row) {
        if ('' == $row['colors']) {
            $row['colors'] = 'white-chami.css';
        }
        if ('' == $row['quizztheme']) {
            $row['quizztheme'] = 'white-quizz.css';
        }
        if ('' == $row['leveldoc']) {
            $row['leveldoc'] = 2;
        }
        if (0 == $row['leveldoc']) {
            $row['leveldoc'] = 2;
        }

        $result[$ip] = [
            'id' => $row['id'],
            'next_id' => 0,
            'prev_id' => 0,
            'title' => $row['title'],
            'type_node' => $row['type_node'],
            'behavior' => $row['behavior'],
            'leveldoc' => $row['leveldoc'],
            'colors' => $row['colors'],
            'quizztheme' => $row['quizztheme'],
            'index' => $ipReal,
        ];
    }

    ++$ip;
    ++$ipReal;

    $resultSubs = $connection->createQueryBuilder()
        ->select('id', 'title', 'type_node', 'behavior', 'leveldoc', 'colors', 'quizztheme')
        ->from('plugin_oel_tools_teachdoc')
        ->where('type_node <> -1 AND behavior <> 3 AND id_parent = :parent')
        ->setParameter('parent', $idPage)
        ->orderBy('order_lst', 'ASC')
        ->executeQuery()
        ->fetchAllAssociative()
    ;

    foreach ($resultSubs as $rowS) {
        if ('' == $rowS['colors']) {
            $rowS['colors'] = 'white-chami.css';
        }
        if ('' == $rowS['quizztheme']) {
            $rowS['quizztheme'] = 'white-quizz.css';
        }
        if ('' == $rowS['leveldoc']) {
            $rowS['leveldoc'] = 2;
        }
        if (0 == $rowS['leveldoc']) {
            $rowS['leveldoc'] = 2;
        }

        $result[$ip] = [
            'id' => $rowS['id'],
            'title' => $rowS['title'],
            'type_node' => $rowS['type_node'],
            'behavior' => $rowS['behavior'],
            'leveldoc' => $rowS['leveldoc'],
            'colors' => $rowS['colors'],
            'quizztheme' => $rowS['quizztheme'],
            'index' => $ipReal,
        ];
        if (3 != $rowS['type_node']) {
            ++$ipReal;
        }
        ++$ip;
    }

    return $result;
}

function getAlonePages($idPage): array
{
    $idPage = (int) $idPage;
    $result = [];

    $ip = 0;

    $resultSubs = Database::getManager()->getConnection()->createQueryBuilder()
        ->select('id', 'title', 'type_node', 'behavior', 'leveldoc', 'colors', 'quizztheme')
        ->from('plugin_oel_tools_teachdoc')
        ->where('behavior = 3 AND id_parent = :parent')
        ->setParameter('parent', $idPage)
        ->executeQuery()
        ->fetchAllAssociative()
    ;

    foreach ($resultSubs as $rowS) {
        if ('' == $rowS['colors']) {
            $rowS['colors'] = 'white-chami.css';
        }
        if ('' == $rowS['quizztheme']) {
            $rowS['quizztheme'] = 'white-quizz.css';
        }
        if ('' == $rowS['leveldoc']) {
            $rowS['leveldoc'] = 2;
        }
        if (0 == $rowS['leveldoc']) {
            $rowS['leveldoc'] = 2;
        }

        $result[$ip] = [
            'id' => $rowS['id'],
            'title' => $rowS['title'],
            'type_node' => $rowS['type_node'],
            'behavior' => $rowS['behavior'],
            'leveldoc' => $rowS['leveldoc'],
            'colors' => $rowS['colors'],
            'quizztheme' => $rowS['quizztheme'],
            'index' => $ip,
        ];
        ++$ip;
    }

    return $result;
}

function getDirectoryRender($lpid)
{
    return getCourseDirectoryOfLp((int) $lpid);
}
