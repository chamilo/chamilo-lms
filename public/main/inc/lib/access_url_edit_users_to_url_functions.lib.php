<?php

/* For licensing terms, see /license.txt */

use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Framework\Container;

/**
 * AccessUrlEditUsersToUrl class definition
 * Contains several functions dealing with displaying,
 * editing,... of a Access_url_edit_users_to_url_functions.
 *
 * @version 1.0
 *
 * @author Toon Keppens <toon@vi-host.net>
 * @author Julio Montoya - Cleaning code
 * @author Ricardo Rodriguez - Separated the function and code
 */
class AccessUrlEditUsersToUrl
{
    /**
     * Search users by username, firstname or lastname, based on the given
     * search string.
     *
     * @param string Search string
     * @param int Deprecated param
     *
     * @return xajaxResponse Xajax response block
     * @assert () === false
     */
    public static function search_users($needle, $id)
    {
        $xajax_response = new xajaxResponse();
        $return = '';
        if (!empty($needle)) {
            // xajax send utf8 datas... datas in db can be non-utf8 datas
            $charset = api_get_system_encoding();
            $needle = api_convert_encoding($needle, $charset, 'utf-8');
            // search users where username or firstname or lastname begins like $needle
            $qb = Container::getEntityManager()->createQueryBuilder()
                ->select('u.id AS user_id', 'u.username AS username', 'u.lastname AS lastname', 'u.firstname AS firstname')
                ->from(User::class, 'u')
                ->where('u.active <> :softDeleted')
                ->andWhere('(LOWER(u.username) LIKE :prefix OR LOWER(u.firstname) LIKE :prefix OR LOWER(u.lastname) LIKE :prefix)')
                ->setMaxResults(11)
                ->setParameter('softDeleted', USER_SOFT_DELETED)
                ->setParameter('prefix', addcslashes(mb_strtolower($needle), '%_\\').'%')
            ;
            if (api_sort_by_first_name()) {
                $qb->orderBy('u.firstname', 'ASC')->addOrderBy('u.lastname', 'ASC')->addOrderBy('u.username', 'ASC');
            } else {
                $qb->orderBy('u.lastname', 'ASC')->addOrderBy('u.firstname', 'ASC')->addOrderBy('u.username', 'ASC');
            }
            $rs = $qb->getQuery()->getArrayResult();
            $i = 0;

            foreach ($rs as $user) {
                $i++;
                if ($i <= 10) {
                    $return .= '<a href="javascript: void(0);" onclick="javascript: add_user_to_url(\''.addslashes($user['user_id']).'\',\''.api_get_person_name(addslashes($user['firstname']), addslashes($user['lastname'])).' ('.addslashes($user['username']).')'.'\')">'.api_get_person_name($user['firstname'], $user['lastname']).' ('.$user['username'].')</a><br />';
                } else {
                    $return .= '...<br />';
                }
            }
        }
        $xajax_response->addAssign(
            'ajax_list_users',
            'innerHTML',
            api_utf8_encode($return)
        );

        return $xajax_response;
    }
}
