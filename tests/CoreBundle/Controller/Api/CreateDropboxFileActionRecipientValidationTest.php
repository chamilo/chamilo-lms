<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Controller\Api;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Repository\Node\CourseRepository;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\CourseBundle\Entity\CGroup;
use Chamilo\CourseBundle\Repository\CGroupRepository;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;

/**
 * CreateDropboxFileAction::buildLinks()/extractUserIdsFromTokens() used to accept any numeric
 * user or group id as a recipient token, without checking that it belonged to the current
 * course/session roster. Any course member could deliver a file to an arbitrary account
 * (including one with no relation whatsoever to the course), and the dropbox_allow_group /
 * dropbox_allow_student_to_student settings were never applied.
 */
final class CreateDropboxFileActionRecipientValidationTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    /**
     * @return array{course: Course, student: User, classmate: User, outsider: User}
     */
    private function bootstrapScenario(string $suffix): array
    {
        /** @var CourseRepository $courseRepo */
        $courseRepo = self::getContainer()->get(CourseRepository::class);

        $course = $this->createCourse('DBXVal '.$suffix);
        $student = $this->createUser('dbx_student_'.$suffix);
        $classmate = $this->createUser('dbx_classmate_'.$suffix);
        $outsider = $this->createUser('dbx_outsider_'.$suffix);

        $course->addUserAsStudent($student);
        $course->addUserAsStudent($classmate);
        $courseRepo->update($course);

        return ['course' => $course, 'student' => $student, 'classmate' => $classmate, 'outsider' => $outsider];
    }

    private function upload(Course $course, User $sender, array $recipients): int
    {
        $response = $this->createClientWithCredentials($this->getUserTokenFromUser($sender))->request(
            'POST',
            '/api/c_dropbox_files/upload?cid='.$course->getId(),
            [
                'headers' => ['Content-Type' => 'multipart/form-data'],
                'extra' => [
                    'parameters' => [
                        'filetype' => 'file',
                        'description' => 'validation',
                        'recipients' => $recipients,
                    ],
                    'files' => ['uploadFile' => $this->getUploadedFile()],
                ],
            ],
        );

        return $response->getStatusCode();
    }

    public function testRecipientWithNoRelationToTheCourseIsRejected(): void
    {
        $ctx = $this->bootstrapScenario('outsider');

        $status = $this->upload($ctx['course'], $ctx['student'], ['user_'.$ctx['outsider']->getId()]);

        $this->assertSame(403, $status);
    }

    public function testRecipientWhoIsACourseMemberIsAccepted(): void
    {
        $ctx = $this->bootstrapScenario('member');

        $status = $this->upload($ctx['course'], $ctx['student'], ['user_'.$ctx['classmate']->getId()]);

        $this->assertSame(201, $status);
    }

    public function testGroupWithNoRelationToTheCourseIsRejected(): void
    {
        $ctx = $this->bootstrapScenario('foreigngroup');
        $otherCourse = $this->createCourse('DBXVal other');
        $group = (new CGroup())
            ->setTitle('Foreign group')
            ->setParent($otherCourse)
            ->setCreator($ctx['student'])
            ->setMaxStudent(100)
            ->addCourseLink($otherCourse)
        ;
        self::getContainer()->get(CGroupRepository::class)->create($group);

        $status = $this->upload($ctx['course'], $ctx['student'], ['GROUP:'.$group->getIid()]);

        $this->assertSame(403, $status);
    }

    public function testGroupOfTheCourseIsAccepted(): void
    {
        $ctx = $this->bootstrapScenario('owngroup');
        $group = (new CGroup())
            ->setTitle('Own group')
            ->setParent($ctx['course'])
            ->setCreator($ctx['student'])
            ->setMaxStudent(100)
            ->addCourseLink($ctx['course'])
        ;
        self::getContainer()->get(CGroupRepository::class)->create($group);

        $status = $this->upload($ctx['course'], $ctx['student'], ['GROUP:'.$group->getIid()]);

        $this->assertSame(201, $status);
    }

    public function testStudentToStudentDeliveryIsRejectedWhenDisabledBySetting(): void
    {
        $ctx = $this->bootstrapScenario('s2sdisabled');

        /** @var SettingsManager $settingsManager */
        $settingsManager = self::getContainer()->get(SettingsManager::class);
        $settingsManager->updateSetting('dropbox.dropbox_allow_student_to_student', 'false');

        try {
            $status = $this->upload($ctx['course'], $ctx['student'], ['user_'.$ctx['classmate']->getId()]);

            $this->assertSame(403, $status);
        } finally {
            $settingsManager->updateSetting('dropbox.dropbox_allow_student_to_student', 'true');
        }
    }
}
