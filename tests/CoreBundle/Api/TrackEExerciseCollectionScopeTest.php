<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Api;

use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Repository\Node\CourseRepository;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;

/**
 * Exercise attempts are listed to their author, the teachers of the course and admins, to nobody else.
 */
final class TrackEExerciseCollectionScopeTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    public function testOnlyTheAuthorAndTheCourseTeacherListAnAttempt(): void
    {
        $course = $this->createCourse('Attempt Scope Course');
        $teacher = $this->createUser('attempt_scope_teacher', '', '', 'ROLE_TEACHER');
        $learner = $this->createUser('attempt_scope_learner', '', '', 'ROLE_STUDENT');
        $outsider = $this->createUser('attempt_scope_outsider', '', '', 'ROLE_TEACHER');
        $course->addUserAsTeacher($teacher);
        $course->addUserAsStudent($learner);
        self::getContainer()->get(CourseRepository::class)->update($course);

        $connection = $this->getEntityManager()->getConnection();
        $connection->insert('track_e_exercises', [
            'exe_user_id' => $learner->getId(),
            'c_id' => $course->getId(),
            'exe_date' => '2020-01-01 10:00:00',
            'score' => 0,
            'max_score' => 0,
            'user_ip' => '10.0.0.1',
            'status' => '',
            'data_tracking' => '',
            'start_date' => '2020-01-01 09:00:00',
            'steps_counter' => 0,
            'orig_lp_id' => 0,
            'orig_lp_item_id' => 0,
            'exe_duration' => 0,
            'orig_lp_item_view_id' => 0,
            'questions_to_check' => '',
        ]);

        $this->assertSame(1, $this->countListed($learner));
        $this->assertSame(1, $this->countListed($teacher));
        $this->assertSame(0, $this->countListed($outsider));
    }

    private function countListed(User $user): int
    {
        $response = $this->createClientWithCredentials($this->getUserTokenFromUser($user))->request(
            'GET',
            '/api/track_e_exercises'
        );
        $this->assertResponseIsSuccessful();

        return \count($response->toArray()['hydra:member']);
    }
}
