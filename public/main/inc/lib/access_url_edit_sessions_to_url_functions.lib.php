<?php
/* For licensing terms, see /license.txt */

use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Framework\Container;
/**
 * Definition of the Accessurleditsessiontourl class.
 */
require_once 'xajax/xajax.inc.php';

/**
 * Accessurleditsessiontourl class
 * Contains several functions dealing with displaying,
 * editing,... of a Access_url_edit_session_to_url_functions.
 *
 * @version 1.0
 *
 * @author Toon Keppens <toon@vi-host.net>
 * @author Julio Montoya - Cleaning code
 * @author Ricardo Rodriguez - Separated the function and code
 */
class Accessurleditsessionstourl
{
    /**
     * Search sessions by title, based on a search string.
     *
     * @param string Search string
     * @param int Deprecated param
     *
     * @return string Xajax response block
     * @assert () === false
     */
    public function search_sessions($needle, $id)
    {
        $xajax_response = new xajaxResponse();
        $return = '';

        if (!empty($needle)) {
            // xajax send utf8 data. Data in db can be non-utf8
            $charset = api_get_system_encoding();
            $needle = api_convert_encoding($needle, $charset, 'utf-8');
            // search sessions where title begins like $needle
            $rs = Container::getEntityManager()->createQueryBuilder()
                ->select('s.id AS id', 's.title AS title')
                ->from(Session::class, 's')
                ->where('LOWER(s.title) LIKE :prefix')
                ->orderBy('s.title', 'ASC')
                ->addOrderBy('s.id', 'ASC')
                ->setMaxResults(11)
                ->setParameter('prefix', addcslashes(mb_strtolower($needle), '%_\\').'%')
                ->getQuery()
                ->getArrayResult()
            ;
            $i = 0;
            foreach ($rs as $session) {
                $i++;
                if ($i <= 10) {
                    $return .= '<a href="#" onclick="add_user_to_url(\''.addslashes($session['id']).'\',\''.addslashes($session['title']).' ('.addslashes($session['id']).')'.'\')">'.$session['title'].' </a><br />';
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
