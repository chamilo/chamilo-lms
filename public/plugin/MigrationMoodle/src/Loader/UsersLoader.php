<?php
/* For licensing terms, see /license.txt */

namespace Chamilo\PluginBundle\MigrationMoodle\Loader;

use Chamilo\PluginBundle\MigrationMoodle\Interfaces\LoaderInterface;
use Chamilo\CoreBundle\Entity\User;

/**
 * Class UsersLoader.
 *
 * Loader to create a Chamilo user coming from a Moodle user.
 *
 * @package Chamilo\PluginBundle\MigrationMoodle\Loader
 */
class UsersLoader implements LoaderInterface
{
    public const LOAD_MODE_REUSE = 'reuse';
    public const LOAD_MODE_DUPLICATE = 'duplicate';

    /** The migration runs as the platform admin. */
    private const CREATOR_ID = 1;

    /**
     * @var string Load mode: "reuse" or "duplicate". Default is "duplicate".
     */
    private $loadMode = self::LOAD_MODE_DUPLICATE;

    /**
     * @throws \Exception
     *
     * @return int
     */
    public function load(array $incomingData)
    {
        $tblUser = \Database::get_main_table(TABLE_MAIN_USER);

        $userInfo = \Database::getConnection()->fetchAssociative(
            "SELECT id FROM $tblUser WHERE username = ?",
            [(string) $incomingData['username']]
        );

        if (false !== $userInfo) {
            if ($this->loadMode == self::LOAD_MODE_REUSE) {
                return $userInfo['id'];
            }

            if ($this->loadMode === self::LOAD_MODE_DUPLICATE) {
                $incomingData['username'] .= substr(md5(uniqid(rand())), 0, 10);
            }
        }

        $userId = \UserManager::create_user(
            $incomingData['firstname'],
            $incomingData['lastname'],
            $incomingData['status'],
            $incomingData['email'],
            $incomingData['username'],
            // Placeholder that nobody knows: the user gets access through a password reset.
            bin2hex(random_bytes(32)),
            '',
            $incomingData['language'],
            $incomingData['phone'],
            null,
            [$incomingData['auth_source']],
            null,
            $incomingData['active'],
            0,
            [],
            '',
            false,
            false,
            $incomingData['address'],
            false,
            null,
            self::CREATOR_ID,
            []
        );

        if (empty($userId)) {
            throw new \Exception('User was not created');
        }

        if ($incomingData['created_at']) {
            $incomingData['created_at'] = $incomingData['created_at']->format('Y-m-d H:i:s');

            \Database::getConnection()->update($tblUser, ['created_at' => $incomingData['created_at']], ['id' => (int) $userId]);
        }

        \UserManager::update_extra_field_value($userId, 'moodle_password', $incomingData['plain_password']);

        $urlId = \MigrationMoodlePlugin::create()->getAccessUrlId();

        if ($urlId) {
            \Database::getConnection()->update('access_url_rel_user', ['access_url_id' => (int) $urlId], ['user_id' => (int) $userId]);
        }

        return $userId;
    }
}
