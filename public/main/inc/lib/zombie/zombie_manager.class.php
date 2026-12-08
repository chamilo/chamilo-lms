<?php
/* For licensing terms, see /license.txt */

use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CoreBundle\Helpers\AdminPageQueryHelper;

/**
 * ZombieQuery.
 *
 * @copyright (c) 2012 University of Geneva
 * @license GNU General Public License - http://www.gnu.org/copyleft/gpl.html
 * @author Laurent Opprecht <laurent@opprecht.info>
 */
class ZombieManager
{
    public static function last_year()
    {
        $today = time();
        $day = date('j', $today);
        $month = date('n', $today);
        $year = date('Y', $today) - 1;

        return mktime(0, 0, 0, $month, $day, $year);
    }

    /**
     * Returns users whose last login is prior from $ceiling.
     *
     * @param int|string $ceiling     last login date
     * @param bool       $active_only if true returns only active users. Otherwise returns all users.
     *
     * @return array
     */
    public static function listZombies(
        $ceiling,
        $active_only = true,
        $from = 0,
        $count = 10,
        $column = 'user.firstname',
        $direction = 'desc'
    ) {
        // Normalize/validate sorting column (whitelist)
        $column = str_replace('user.', '', (string) $column);
        if ('' === $column) {
            $column = 'firstname';
        }

        $validColumns = [
            'id',
            'official_code',
            'firstname',
            'lastname',
            'username',
            'email',
            'status',
            'created_at',
            'active',
            'login_date',
        ];

        if (!in_array($column, $validColumns, true)) {
            // Fallback to a safe default column.
            $column = 'firstname';
        }

        // Normalize sort direction
        $direction = strtoupper((string) $direction);
        $direction = ('ASC' === $direction) ? 'ASC' : 'DESC';

        // Normalize ceiling to a timestamp
        $ceilingTs = is_numeric($ceiling) ? (int) $ceiling : strtotime((string) $ceiling);
        if (false === $ceilingTs || $ceilingTs <= 0) {
            // If parsing fails, use "last year" as a safe default.
            $ceilingTs = (int) self::last_year();
        }

        $accessUrlUtil = Container::getAccessUrlUtil();
        $accessUrl = $accessUrlUtil->getCurrent();

        $items = AdminPageQueryHelper::getUsersLastLoggedBefore(
            Database::getManager(),
            (new DateTime())->setTimestamp($ceilingTs),
            (bool) $active_only,
            $accessUrlUtil->isMultiple() ? (int) $accessUrl->getId() : null,
            $column,
            $direction,
            null !== $from ? (int) $from : null,
            null !== $count ? (int) $count : null
        );

        if (empty($items)) {
            return [];
        }

        // For the paginated table view, enrich each row with auth sources.
        // For count() calls (from/count passed as null), skip enrichment for performance.
        if (null !== $from && null !== $count) {
            foreach ($items as &$row) {
                $userId = (int) ($row['id'] ?? 0);
                $row['auth_sources'] = '';

                if ($userId <= 0) {
                    // Defensive: missing id should not break the report.
                    continue;
                }

                $userEntity = api_get_user_entity($userId);
                if (!$userEntity) {
                    // Defensive: user entity could not be loaded.
                    continue;
                }

                $authSources = $userEntity->getAuthSourcesAuthentications($accessUrl);

                // Normalize the auth sources to a string for table rendering.
                if (is_array($authSources)) {
                    $authSources = implode(', ', $authSources);
                }

                $row['auth_sources'] = (string) $authSources;
            }
            unset($row);
        }

        return $items;
    }

    /**
     * @param $ceiling
     */
    public static function deactivate_zombies($ceiling)
    {
        $zombies = self::listZombies($ceiling);
        $ids = [];
        foreach ($zombies as $zombie) {
            $ids[] = $zombie['id'];
        }
        UserManager::deactivate_users($ids);
    }
}
