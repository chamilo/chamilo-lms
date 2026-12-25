<?php
/* For licensing terms, see /license.txt */

use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Framework\Container;

/**
 * QuickForm rule to check if a username is available.
 */
class HTML_QuickForm_Rule_UsernameAvailable extends HTML_QuickForm_Rule
{
    /**
     * Function to check if a username is available.
     *
     * @see HTML_QuickForm_Rule
     *
     * @param string $username         Wanted username
     * @param string $current_username
     *
     * @return bool True if username is available
     */
    public function validate($username, $current_username = null)
    {
        $queryBuilder = Container::getEntityManager()->createQueryBuilder()
            ->select('COUNT(u.id)')
            ->from(User::class, 'u')
            ->where('u.username = :username')
            ->setParameter('username', (string) $username)
        ;
        // The rule has always excluded "username <> current"; a missing current username is the empty string, written as
        // a literal (a bound '' is NULL on Oracle, and "<> NULL" matches no row).
        if ('' !== (string) $current_username) {
            $queryBuilder
                ->andWhere('u.username <> :currentUsername')
                ->setParameter('currentUsername', (string) $current_username)
            ;
        } else {
            $queryBuilder->andWhere("u.username <> ''");
        }
        $number = (int) $queryBuilder->getQuery()->getSingleScalarResult();

        return 0 == $number;
    }
}
