<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use ExerciseMonitoringPlugin;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * A webcam snapshot is stored and served only when its content, whatever its name, is an image.
 */
final class ExerciseMonitoringAttemptAccessTest extends KernelTestCase
{
    public function testOnlyImagesAreSnapshots(): void
    {
        self::bootKernel();
        require_once __DIR__.'/../../../public/plugin/ExerciseMonitoring/src/ExerciseMonitoringPlugin.php';

        $png = (string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==');

        $this->assertSame('image/png', ExerciseMonitoringPlugin::getSnapshotMimeType($png));
        $this->assertNull(ExerciseMonitoringPlugin::getSnapshotMimeType('<html><body>not a picture</body></html>'));
        $this->assertNull(ExerciseMonitoringPlugin::getSnapshotMimeType('<svg xmlns="http://www.w3.org/2000/svg"/>'));
    }
}
