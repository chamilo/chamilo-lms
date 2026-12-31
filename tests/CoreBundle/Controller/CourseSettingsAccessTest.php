<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Controller;

use Chamilo\CoreBundle\Entity\AccessUrl;
use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CourseBundle\Entity\CCourseSetting;
use Chamilo\Tests\ChamiloTestTrait;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Response;

/**
 * The course settings form is for the teachers of the course of the route, not of the course named in cid.
 */
class CourseSettingsAccessTest extends WebTestCase
{
    use ChamiloTestTrait;

    public function testOnlyTeachersOfTheCourseReachItsSettings(): void
    {
        $client = self::createClient();
        $course = $this->createCourse('Settings access');
        $other = $this->createCourse('Settings other course');
        $student = $this->createUser('settings_student');
        $course->addUserAsStudent($student);
        $otherTeacher = $this->createUser('settings_other_teacher');
        $other->addUserAsTeacher($otherTeacher);
        $this->getEntityManager()->flush();
        $url = '/course/'.$course->getId().'/settings/forum';

        $client->loginUser($student);
        $client->request('GET', $url.'?cid='.$course->getId());
        $this->assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        $client->loginUser($otherTeacher);
        $client->request('GET', $url.'?cid='.$other->getId());
        $this->assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        $teacher = $this->createUser('settings_teacher');
        $course = $this->getEntityManager()->find(Course::class, $course->getId());
        $course->addUserAsTeacher($teacher);
        $this->getEntityManager()->flush();

        $client->loginUser($teacher);
        $client->request('GET', $url.'?cid='.$course->getId());
        $this->assertResponseIsSuccessful();
    }

    public function testTheSettingsReadAndSavedAreTheOnesOfTheRouteCourse(): void
    {
        $client = self::createClient();
        $managed = $this->createCourse('Settings managed');
        $attended = $this->createCourse('Settings attended');
        $teacher = $this->createUser('settings_two_courses');
        $managed->addUserAsTeacher($teacher);
        $attended->addUserAsStudent($teacher);
        $em = $this->getEntityManager();

        foreach ([[$managed, '0'], [$attended, '1']] as [$course, $value]) {
            $em->persist(
                (new CCourseSetting())
                    ->setTitle('allow_user_image_forum')
                    ->setVariable('allow_user_image_forum')
                    ->setCategory('forum')
                    ->setValue($value)
                    ->setCId((int) $course->getId())
            );
        }
        $em->flush();
        $url = '/course/'.$managed->getId().'/settings/forum?cid='.$attended->getId();

        $client->loginUser($teacher);
        $crawler = $client->request('GET', $url);
        $this->assertResponseIsSuccessful();
        $form = $crawler->filter('form.form-horizontal')->form();
        $values = $form->getPhpValues();
        $this->assertSame('0', $values['form']['allow_user_image_forum']);

        $values['form']['enabled'] = '0';
        $client->request('POST', $url, $values);
        $this->assertResponseRedirects();

        $rows = self::getContainer()->get('doctrine')->getConnection()->fetchFirstColumn(
            "SELECT CONCAT(c_id, ':', variable, '=', value) FROM c_course_setting
              WHERE category = 'forum' AND c_id IN (?, ?) ORDER BY c_id, variable",
            [$managed->getId(), $attended->getId()]
        );
        $this->assertSame(
            [
                $managed->getId().':allow_user_image_forum=0',
                $managed->getId().':enabled=0',
                $attended->getId().':allow_user_image_forum=1',
            ],
            $rows
        );
    }

    public function testAnAdministratorOfAnotherAccessUrlIsRefused(): void
    {
        $client = self::createClient();
        $course = $this->createCourse('Settings other url');
        $admin = $this->createUser('settings_url_admin', '', '', 'ROLE_ADMIN');

        $url = (new AccessUrl())
            ->setUrl('https://settings-other.example.org/')
            ->setActive(1)
            ->setCreator($this->getUser('admin'))
        ;
        $em = $this->getEntityManager();
        $em->persist($url);
        $em->flush();
        $connection = $em->getConnection();
        $connection->delete('access_url_rel_user', ['user_id' => $admin->getId()]);
        $connection->insert('access_url_rel_user', ['user_id' => $admin->getId(), 'access_url_id' => $url->getId()]);

        $client->loginUser($admin);
        $client->request('GET', '/course/'.$course->getId().'/settings/forum');

        $this->assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
    }
}
