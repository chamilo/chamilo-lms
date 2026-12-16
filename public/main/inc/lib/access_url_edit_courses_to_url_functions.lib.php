<?php
/* For licensing terms, see /license.txt */

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Framework\Container;
/**
 * Definition of the Accessurleditcoursestourl class.
 */

/**
 * Access_url_edit_courses_to_url class
 * Contains several functions dealing with displaying,
 * editing,... of a Access_url_edit_courses_to_url_functions.
 *
 * @version 1.0
 *
 * @author Toon Keppens <toon@vi-host.net>
 * @author Julio Montoya - Cleaning code
 * @author Ricardo Rodriguez - Separated the function and code
 */
class Accessurleditcoursestourl
{
    /**
     * Search for a list of available courses by title or code, based on
     * a given string.
     *
     * @param string String to search for
     * @param int Deprecated param
     *
     * @return xajaxResponse A formatted, xajax answer block
     * @assert () === false
     */
    public function search_courses($needle, $id)
    {
        $xajax_response = new xajaxResponse();
        $return = '';

        if (!empty($needle)) {
            // xajax send utf8 datas... datas in db can be non-utf8 datas
            $charset = api_get_system_encoding();
            $needle = api_convert_encoding($needle, $charset, 'utf-8');
            // search courses where title or code begins like $needle
            $prefix = addcslashes(mb_strtolower($needle), '%_\\').'%';
            $rs = Container::getEntityManager()->createQueryBuilder()
                ->select('c.code AS code', 'c.title AS title')
                ->from(Course::class, 'c')
                ->where('(LOWER(c.title) LIKE :prefix OR LOWER(c.code) LIKE :prefix)')
                ->andWhere('c.deletedAt IS NULL')
                ->orderBy('c.title', 'ASC')
                ->addOrderBy('c.code', 'ASC')
                ->setMaxResults(11)
                ->setParameter('prefix', $prefix)
                ->getQuery()
                ->getArrayResult()
            ;
            $i = 0;
            foreach ($rs as $course) {
                $i++;
                if ($i <= 10) {
                    $return .= '<a href="javascript: void(0);" onclick="javascript: add_user_to_url(\''.addslashes($course['code']).'\',\''.addslashes($course['title']).' ('.addslashes($course['code']).')'.'\')">'.$course['title'].' ('.$course['code'].')</a><br />';
                } else {
                    $return .= '...<br />';
                }
            }
        }
        $xajax_response->addAssign(
            'ajax_list_courses',
            'innerHTML',
            api_utf8_encode($return)
        );

        return $xajax_response;
    }
}
