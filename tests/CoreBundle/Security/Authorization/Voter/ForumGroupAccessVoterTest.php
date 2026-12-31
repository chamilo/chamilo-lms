<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Security\Authorization\Voter;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\CourseRelUser;
use Chamilo\CourseBundle\Entity\CForum;
use Chamilo\CourseBundle\Entity\CForumPost;
use Chamilo\CourseBundle\Entity\CForumThread;
use Chamilo\CourseBundle\Entity\CGroup;
use Chamilo\CourseBundle\Entity\CGroupRelUser;
use Chamilo\CourseBundle\Repository\CForumPostRepository;
use Chamilo\CourseBundle\Repository\CForumRepository;
use Chamilo\CourseBundle\Repository\CForumThreadRepository;
use Chamilo\Tests\ChamiloTestTrait;
use DateTime;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

class ForumGroupAccessVoterTest extends WebTestCase
{
    use ChamiloTestTrait;

    public function testForumOfAPrivateGroupIsClosedToOtherLearners(): void
    {
        $client = static::createClient();
        $em = $this->getEntityManager();
        $suffix = bin2hex(random_bytes(4));

        $teacher = $this->createUser('forum_teacher_'.$suffix, '', '', 'ROLE_TEACHER');
        $member = $this->createUser('forum_member_'.$suffix);
        $outsider = $this->createUser('forum_outsider_'.$suffix);

        $course = $this->createCourse('forum group '.$suffix);
        $course->setVisibility(Course::OPEN_PLATFORM);
        $course->addSubscriptionForUser($teacher, 0, null, CourseRelUser::TEACHER);
        $course->addSubscriptionForUser($member, 0, null, CourseRelUser::STUDENT);
        $course->addSubscriptionForUser($outsider, 0, null, CourseRelUser::STUDENT);
        $em->persist($course);
        $em->flush();

        $group = $this->createGroup('Private forum group', $course);
        $group->setForumState(CGroup::TOOL_PRIVATE);
        $em->persist((new CGroupRelUser())->setUser($member)->setGroup($group)->setStatus(1)->setRole('')->setCId($course->getId()));
        $em->persist($group);
        $em->flush();

        $em->refresh($group);

        $forum = (new CForum())
            ->setTitle('group forum')
            ->setForumOfGroup((string) $group->getIid())
            ->setParent($course)
            ->setCreator($teacher)
            ->addCourseLink($course)
        ;
        self::getContainer()->get(CForumRepository::class)->create($forum);
        // A public node is read by everybody, so only the group rule can refuse it here.
        $node = $forum->getResourceNode();
        $node->setPublic(true);
        $em->flush();

        foreach ([[$teacher, true], [$member, true], [$outsider, false]] as [$user, $expected]) {
            $client->loginUser($user);
            $this->assertSame(
                $expected,
                self::getContainer()->get('security.authorization_checker')->isGranted('VIEW', $node),
                $user->getUsername()
            );
        }
    }

    public function testHiddenPostIsReadByItsAuthorAndTheTeachersOnly(): void
    {
        $client = static::createClient();
        $em = $this->getEntityManager();
        $suffix = bin2hex(random_bytes(4));

        $teacher = $this->createUser('post_teacher_'.$suffix, '', '', 'ROLE_TEACHER');
        $author = $this->createUser('post_author_'.$suffix);
        $other = $this->createUser('post_other_'.$suffix);

        $course = $this->createCourse('forum post '.$suffix);
        $course->addSubscriptionForUser($teacher, 0, null, CourseRelUser::TEACHER);
        $course->addSubscriptionForUser($author, 0, null, CourseRelUser::STUDENT);
        $course->addSubscriptionForUser($other, 0, null, CourseRelUser::STUDENT);
        $em->persist($course);
        $em->flush();

        $forum = (new CForum())
            ->setTitle('forum')
            ->setParent($course)
            ->setCreator($teacher)
            ->addCourseLink($course)
        ;
        self::getContainer()->get(CForumRepository::class)->create($forum);

        $thread = (new CForumThread())
            ->setTitle('thread')
            ->setForum($forum)
            ->setUser($teacher)
            ->setParent($forum)
            ->setCreator($teacher)
            ->addCourseLink($course)
        ;
        self::getContainer()->get(CForumThreadRepository::class)->create($thread);

        $post = (new CForumPost())
            ->setTitle('hidden post')
            ->setPostText('text')
            ->setForum($forum)
            ->setThread($thread)
            ->setUser($author)
            ->setVisible(false)
            ->setPostDate(new DateTime())
            ->setParent($thread)
            ->setCreator($author)
            ->addCourseLink($course)
        ;
        self::getContainer()->get(CForumPostRepository::class)->create($post);
        $node = $post->getResourceNode();
        $node->setPublic(true);
        $em->flush();

        foreach ([[$teacher, true], [$author, true], [$other, false]] as [$user, $expected]) {
            $client->loginUser($user);
            $this->assertSame(
                $expected,
                self::getContainer()->get('security.authorization_checker')->isGranted('VIEW', $node),
                $user->getUsername()
            );
        }
    }

    private function createGroup(string $title, Course $course): CGroup
    {
        $group = (new CGroup())
            ->setTitle($title)
            ->setParent($course)
            ->setCreator($this->getUser('admin'))
            ->setMaxStudent(100)
            ->addCourseLink($course)
        ;
        self::getContainer()->get('doctrine')->getRepository(CGroup::class)->create($group);

        return $group;
    }
}
