<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Api;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Entity\UserRelCourseVote;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;

/**
 * A course vote belongs to the user who cast it: nobody else may read, list or write it.
 */
class UserRelCourseVoteSecurityTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    public function testVotesOfAnotherUserAreNotAccessible(): void
    {
        $course = $this->createCourse('Vote scope');
        $owner = $this->createUser('vote_owner');
        $other = $this->createUser('vote_other');
        $vote = $this->createVote($course, $owner);
        $iri = '/api/user_rel_course_votes/'.$vote->getId();

        $token = $this->getUserTokenFromUser($other);

        $this->createClientWithCredentials($token)->request('GET', $iri);
        $this->assertResponseStatusCodeSame(403);

        $response = $this->createClientWithCredentials($token)->request('GET', '/api/user_rel_course_votes');
        $this->assertResponseIsSuccessful();
        $this->assertSame([], $response->toArray()['hydra:member']);

        $this->createClientWithCredentials($token)->request('PUT', $iri, ['json' => ['vote' => 1]]);
        $this->assertResponseStatusCodeSame(403);

        $this->createClientWithCredentials($token)->request('DELETE', $iri);
        $this->assertResponseStatusCodeSame(403);

        $this->createClientWithCredentials($token)->request('POST', '/api/user_rel_course_votes', [
            'json' => [
                'user' => '/api/users/'.$owner->getId(),
                'course' => '/api/courses/'.$course->getId(),
                'url' => '/api/access_urls/'.$this->getAccessUrl()->getId(),
                'vote' => 5,
            ],
        ]);
        $this->assertResponseStatusCodeSame(403);
    }

    public function testOwnerCanRemoveTheirVote(): void
    {
        $course = $this->createCourse('Vote removal');
        $owner = $this->createUser('vote_remover');
        $vote = $this->createVote($course, $owner);

        $this->createClientWithCredentials($this->getUserTokenFromUser($owner))
            ->request('DELETE', '/api/user_rel_course_votes/'.$vote->getId())
        ;

        $this->assertResponseStatusCodeSame(204);
    }

    private function createVote(Course $course, User $user): UserRelCourseVote
    {
        $vote = (new UserRelCourseVote())
            ->setCourse($course)
            ->setUser($user)
            ->setUrl($this->getAccessUrl())
            ->setVote(3)
        ;
        $em = $this->getEntityManager();
        $em->persist($vote);
        $em->flush();

        return $vote;
    }
}
