<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Controller;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Repository\Node\CourseRepository;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;

/**
 * A Dropbox upload may name the parent node of the new file, which must belong to the current course.
 */
final class DropboxParentNodeTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    public function testParentNodeMustBelongToTheCurrentCourse(): void
    {
        $course = $this->createCourse('Dropbox parent '.uniqid());
        $otherCourse = $this->createCourse('Dropbox foreign '.uniqid());
        $teacher = $this->createUser('dropbox_parent_teacher');
        $course->addUserAsTeacher($teacher);
        self::getContainer()->get(CourseRepository::class)->update($course);

        $this->upload($teacher, $course, $otherCourse);
        $this->assertResponseStatusCodeSame(403);

        $this->upload($teacher, $course, $course);
        $this->assertResponseStatusCodeSame(201);
    }

    private function upload(object $user, Course $course, Course $parent): void
    {
        $token = $this->getUserTokenFromUser($user);
        $this->createClientWithCredentials($token)->request(
            'POST',
            '/api/c_dropbox_files/upload?cid='.$course->getId(),
            [
                'headers' => ['Content-Type' => 'multipart/form-data'],
                'extra' => [
                    'files' => ['uploadFile' => $this->getUploadedFile()],
                    'parameters' => ['parentResourceNodeId' => $parent->getResourceNode()->getId()],
                ],
            ]
        );
    }
}
