<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use Chamilo\CourseBundle\Component\CourseCopy\CourseArchiver;
use PHPUnit\Framework\TestCase;

/**
 * The legacy backup import page restores a file into the current course, so it must not restore another user's
 * server backup, nor trust the ids of restored items that a backup claims.
 */
final class ImportBackupPageGuardsTest extends TestCase
{
    public function testThePageChecksServerBackupsAndForgetsDestinationIds(): void
    {
        $source = (string) file_get_contents(__DIR__.'/../../../public/main/course_copy/import_backup.php');

        // Both the full and the partial import read a server backup.
        self::assertSame(2, substr_count($source, '$assertServerBackup($filename);'));
        self::assertMatchesRegularExpression(
            '/CourseArchiver::forgetDestinationIds\(\$course\);\s*\$cr = new CourseRestorer\(\$course\);/',
            $source
        );
    }

    public function testDestinationIdsAreForgottenAtAnyDepth(): void
    {
        $resource = (object) ['destination_id' => 12, 'obj' => (object) ['destination_iid' => 34]];
        $course = (object) ['resources' => ['document' => [1 => $resource, 2 => ['destination_id' => 56]]]];

        CourseArchiver::forgetDestinationIds($course);

        self::assertNull($resource->destination_id);
        self::assertNull($resource->obj->destination_iid);
        self::assertNull($course->resources['document'][2]['destination_id']);
    }
}
