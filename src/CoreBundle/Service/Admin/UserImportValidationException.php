<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Service\Admin;

use InvalidArgumentException;

/** Fixed, translatable validation messages safe to display to administrators. */
final class UserImportValidationException extends InvalidArgumentException {}
