<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Helpers;

use DateTime;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;

/**
 * Writes an entry of the activities audit without the legacy bootstrap, which is not ready yet when
 * the firewall or a Doctrine listener runs.
 */
class AuditTrailHelper
{
    public const string USER_LOGIN_AS = 'user_login_as';
    public const string USER_LOGIN_AS_EXIT = 'user_login_as_exit';
    public const string USER_ROLES_UPDATE = 'user_roles_updated';

    public function __construct(
        private readonly Connection $connection,
    ) {}

    public function record(string $eventType, string $valueType, int|string $value, int $actorId): void
    {
        $this->connection->insert(
            'track_e_default',
            [
                'default_user_id' => $actorId,
                'default_date' => new DateTime('now', new DateTimeZone('UTC')),
                'default_event_type' => $eventType,
                'default_value_type' => $valueType,
                'default_value' => (string) $value,
            ],
            ['default_date' => Types::DATETIME_MUTABLE]
        );
    }
}
