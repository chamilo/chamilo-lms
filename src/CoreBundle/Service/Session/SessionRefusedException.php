<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Service\Session;

use RuntimeException;

/**
 * The session cannot be saved or deleted. The message is translated: it says why to the current user.
 */
final class SessionRefusedException extends RuntimeException {}
