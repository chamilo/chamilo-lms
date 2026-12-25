<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Service\User;

use RuntimeException;

/**
 * The account cannot be saved. The message is translated: it says why to the current user.
 */
final class UserRefusedException extends RuntimeException {}
