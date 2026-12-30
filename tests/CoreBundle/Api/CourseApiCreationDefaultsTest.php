<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Api;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Repository\Node\CourseRepository;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;

final class CourseApiCreationDefaultsTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    /**
     * An unset show_score is read as 0, which lets learners read each other's assignment submissions.
     */
    public function testACourseCreatedThroughTheApiKeepsSubmissionsPrivate(): void
    {
        $data = $this->createClientWithCredentials()->request('POST', '/api/courses', [
            'json' => ['title' => 'API course '.uniqid(), 'visibility' => Course::REGISTERED],
        ])->toArray();

        $this->assertResponseStatusCodeSame(201);
        $course = self::getContainer()->get(CourseRepository::class)->find($data['id']);
        $this->assertSame(1, $course->getShowScore());
    }
}
