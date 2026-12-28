<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Legacy;

use PHPUnit\Framework\TestCase;

/**
 * The course search plugin lists and subscribes only the courses it offers on the current access URL.
 */
final class PluginQueriesW6Test extends TestCase
{
    public function testSearchCourseOnlyOffersAndSubscribesCoursesOfTheAccessUrlThatItLists(): void
    {
        $dir = __DIR__.'/../../../public/plugin/SearchCourse/lib/';
        $search = (string) file_get_contents($dir.'search_course_widget.class.php');

        $this->assertStringContainsString('WHERE access_url_id = $urlId', $search);
        $this->assertStringContainsString('isCourseOffered((int) $course[', (string) file_get_contents($dir.'register_course_widget.class.php'));
    }
}
