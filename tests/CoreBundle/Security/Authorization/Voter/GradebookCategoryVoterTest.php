<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Security\Authorization\Voter;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\CourseRelUser;
use Chamilo\CoreBundle\Entity\GradebookCategory;
use Chamilo\Tests\ChamiloTestTrait;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

class GradebookCategoryVoterTest extends WebTestCase
{
    use ChamiloTestTrait;

    public function testOnlyAdministratorsReadTheGradebookOfAHiddenCourse(): void
    {
        $client = static::createClient();
        $em = $this->getEntityManager();
        $suffix = bin2hex(random_bytes(4));

        $teacher = $this->createUser('gradebook_teacher_'.$suffix, '', '', 'ROLE_TEACHER');
        $course = $this->createCourse('gradebook hidden '.$suffix);
        $course->setVisibility(Course::HIDDEN);
        $course->addSubscriptionForUser($teacher, 0, null, CourseRelUser::TEACHER);
        $em->persist($course);
        $em->flush();

        $category = (new GradebookCategory())
            ->setTitle('category')
            ->setCourse($course)
            ->setUser($teacher)
            ->setWeight(100.0)
            ->setVisible(true)
        ;
        $em->persist($category);
        $em->flush();

        foreach ([[$teacher, false], [$this->getAdmin(), true]] as [$user, $expected]) {
            $client->loginUser($user);
            $this->assertSame(
                $expected,
                self::getContainer()->get('security.authorization_checker')->isGranted('VIEW', $category),
                $user->getUsername()
            );
        }
    }
}
