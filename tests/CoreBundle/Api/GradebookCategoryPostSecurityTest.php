<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Api;

use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;

/**
 * The platform teacher role alone gives no right on the gradebook of a course.
 */
class GradebookCategoryPostSecurityTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    public function testPlatformTeacherCannotPostACategoryInAForeignCourse(): void
    {
        $course = $this->createCourse('Gradebook post');
        $teacher = $this->createUser('gradebook_foreign_teacher', '', '', 'ROLE_TEACHER');

        $this->createClientWithCredentials($this->getUserTokenFromUser($teacher))
            ->request('POST', '/api/gradebook_categories?cid='.$course->getId(), ['json' => []])
        ;

        $this->assertResponseStatusCodeSame(403);
    }
}
