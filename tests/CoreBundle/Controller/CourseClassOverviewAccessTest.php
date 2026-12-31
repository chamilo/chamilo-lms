<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Controller;

use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\Tests\ChamiloTestTrait;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The class overview takes its target course from the "course" parameter, while the contextual course roles come
 * from "cid": being the teacher of the course in the request gives no right on the classes of another course.
 */
final class CourseClassOverviewAccessTest extends WebTestCase
{
    use ChamiloTestTrait;

    public function testTheTeacherRoleOfTheRequestCourseDoesNotCountForAnotherCourse(): void
    {
        $client = static::createClient();
        self::getContainer()->get(SettingsManager::class)
            ->updateSetting('workflows.allow_user_course_subscription_by_course_admin', 'true')
        ;

        $teacher = $this->createUser('class_overview_teacher', '', '', 'ROLE_TEACHER');
        $own = $this->createCourse('Class overview own');
        $own->addUserAsTeacher($teacher);
        $other = $this->createCourse('Class overview other');
        $this->getEntityManager()->flush();

        $client->loginUser($teacher);

        // The class does not exist: a manager of the course gets as far as its lookup.
        $client->request('GET', '/user/usergroup_overview?usergroup=999999&cid='.$own->getId().'&course='.$own->getId());
        $this->assertResponseStatusCodeSame(400);

        $client->request('GET', '/user/usergroup_overview?usergroup=999999&cid='.$own->getId().'&course='.$other->getId());
        $this->assertResponseStatusCodeSame(403);
    }
}
