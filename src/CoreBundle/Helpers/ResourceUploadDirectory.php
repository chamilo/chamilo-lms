<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Helpers;

use Chamilo\CoreBundle\Framework\Container;

/**
 * Where the files of the resources are stored on disk: the "resource" filesystem of Flysystem, which is
 * var/upload/resource and which the test environment moves elsewhere (config/packages/test/oneup_flysystem.yaml).
 * The code that reads those files by their absolute path (course copy, exports) must follow it.
 */
final class ResourceUploadDirectory
{
    public const PARAMETER = 'chamilo.resource_upload_dir';

    public static function path(): string
    {
        $container = Container::$container;
        if ($container->hasParameter(self::PARAMETER)) {
            return rtrim((string) $container->getParameter(self::PARAMETER), '/');
        }

        // The compiled container of an installation that has not been rebuilt yet does not know the parameter.
        return rtrim((string) $container->getParameter('kernel.project_dir'), '/').'/var/upload/resource';
    }
}
