<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Controller;

use Chamilo\CoreBundle\Entity\AccessUrl;
use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\CourseCategory;
use Chamilo\CoreBundle\Entity\CourseRelUser;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Repository\Node\AccessUrlRepository;
use Chamilo\CoreBundle\Repository\Node\CourseRepository;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\Tests\ChamiloTestTrait;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

use const JSON_THROW_ON_ERROR;

/**
 * The template of a new course is copied whole into it, unpublished documents and test answers
 * included. A teacher may only pick a course they are allowed to copy (one they teach), never
 * another teacher's course, and the template picker must not offer them other courses either.
 */
final class CourseCreationTemplateAccessTest extends WebTestCase
{
    use ChamiloTestTrait;

    public function testTeacherCannotUseAnotherTeachersCourseAsTemplate(): void
    {
        $client = self::createClient();
        $suffix = strtoupper(bin2hex(random_bytes(4)));
        [$teacher, $ownCourse, $foreignCourse] = $this->createFixtures($suffix);

        $client->loginUser($teacher);

        $client->request('GET', '/course/search_templates', ['search' => $suffix]);
        self::assertSame(200, $client->getResponse()->getStatusCode());
        $offered = array_column($this->json($client)['items'], 'id');
        self::assertContains($ownCourse->getId(), $offered);
        self::assertNotContains($foreignCourse->getId(), $offered, 'The picker offers a course the teacher does not teach.');

        $this->createCourseWithTemplate($client, 'TPLDENY'.$suffix, $foreignCourse);
        self::assertSame(403, $client->getResponse()->getStatusCode());
        self::assertNull(
            self::getContainer()->get(CourseRepository::class)->findOneBy(['code' => 'TPLDENY'.$suffix]),
            'The course must not be created when its template is refused.'
        );
    }

    public function testTeacherCanUseTheirOwnCourseAsTemplate(): void
    {
        $client = self::createClient();
        $suffix = strtoupper(bin2hex(random_bytes(4)));
        [$teacher, $ownCourse] = $this->createFixtures($suffix);

        $client->loginUser($teacher);
        $this->createCourseWithTemplate($client, 'TPLOWN'.$suffix, $ownCourse);

        self::assertSame(200, $client->getResponse()->getStatusCode(), (string) $client->getResponse()->getContent());
        self::assertTrue($this->json($client)['success']);
    }

    /**
     * The picker offers what the voter allows, as the legacy picker does: the model-category courses to a
     * teacher (not the closed ones), and every course of the URL to an admin. Narrowing the list to the
     * courses a user teaches must not take those away.
     */
    public function testPickerOffersModelCoursesAndEveryCourseToTheAdmin(): void
    {
        $client = self::createClient();
        $suffix = strtoupper(bin2hex(random_bytes(4)));
        [$teacher, $ownCourse, $foreignCourse] = $this->createFixtures($suffix);

        $em = self::getContainer()->get('doctrine.orm.entity_manager');
        $modelCategory = (new CourseCategory())
            ->setCode('TPLMODEL'.$suffix)
            ->setTitle('Model '.$suffix)
            ->setTreePos(1)
            ->setChildrenCount(0)
            ->setAuthCourseChild('TRUE')
        ;
        $em->persist($modelCategory);
        $modelCourse = $this->createCourse('Model '.$suffix);
        $modelCourse->addCategory($modelCategory);
        $closedModelCourse = $this->createCourse('Closed model '.$suffix);
        $closedModelCourse->setVisibility(Course::CLOSED);
        $closedModelCourse->addCategory($modelCategory);
        $em->flush();
        self::getContainer()->get(SettingsManager::class)
            ->updateSetting('course.course_category_code_to_use_as_model', 'TPLMODEL'.$suffix)
        ;

        $client->loginUser($teacher);
        $client->request('GET', '/course/search_templates', ['search' => $suffix]);
        $offered = array_column($this->json($client)['items'], 'id');
        self::assertContains($ownCourse->getId(), $offered);
        self::assertContains($modelCourse->getId(), $offered, 'The picker must offer the model-category courses.');
        self::assertNotContains($closedModelCourse->getId(), $offered, 'A closed model course is no template.');
        self::assertNotContains($foreignCourse->getId(), $offered);

        $client->loginUser($this->getAdmin());
        $client->request('GET', '/course/search_templates', ['search' => $suffix]);
        $offered = array_column($this->json($client)['items'], 'id');
        self::assertContains($foreignCourse->getId(), $offered, 'An admin may use any course of the URL as template.');
    }

    /**
     * The admin of one URL manages that URL only: they may not copy a course of another URL. A global admin
     * manages every URL, so they may.
     */
    public function testOnlyTheGlobalAdminUsesACourseOfAnotherUrlAsTemplate(): void
    {
        $client = self::createClient();
        $suffix = strtoupper(bin2hex(random_bytes(4)));
        $this->createFixtures($suffix);

        // The fixture admin is a global admin.
        $globalAdmin = $this->getAdmin();
        $urlAdmin = $this->createUser('tpl_url_admin_'.$suffix, '', '', 'ROLE_ADMIN');

        $otherUrl = (new AccessUrl())
            ->setUrl('https://tpl-'.strtolower($suffix).'.example.org/')
            ->setActive(1)
            ->setCreator($globalAdmin)
            ->setSuperior($this->getAccessUrl())
        ;
        self::getContainer()->get(AccessUrlRepository::class)->create($otherUrl);
        $otherUrlCourse = (new Course())
            ->setTitle('Other URL '.$suffix)
            ->addAccessUrl($otherUrl)
            ->setCreator($globalAdmin)
            ->setVisibility(Course::OPEN_PLATFORM)
        ;
        self::getContainer()->get(CourseRepository::class)->create($otherUrlCourse);

        $client->loginUser($urlAdmin);
        $client->request('GET', '/course/search_templates', ['search' => $suffix]);
        self::assertNotContains($otherUrlCourse->getId(), array_column($this->json($client)['items'], 'id'));
        $this->createCourseWithTemplate($client, 'TPLURL'.$suffix, $otherUrlCourse);
        self::assertSame(403, $client->getResponse()->getStatusCode());

        $client->loginUser($globalAdmin);
        $client->request('GET', '/course/search_templates', ['search' => $suffix]);
        self::assertContains($otherUrlCourse->getId(), array_column($this->json($client)['items'], 'id'));
        $this->createCourseWithTemplate($client, 'TPLGLOB'.$suffix, $otherUrlCourse);
        self::assertSame(200, $client->getResponse()->getStatusCode(), (string) $client->getResponse()->getContent());
    }

    /**
     * @return array{0: User, 1: Course, 2: Course}
     */
    private function createFixtures(string $suffix): array
    {
        $settingsManager = self::getContainer()->get(SettingsManager::class);
        $settingsManager->updateSetting('workflows.allow_users_to_create_courses', 'true');
        $settingsManager->updateSetting('workflows.teacher_can_select_course_template', 'true');
        $settingsManager->updateSetting('course.course_validation', 'false');

        $teacher = $this->createUser('tpl_teacher_'.$suffix, '', '', 'ROLE_TEACHER');
        $otherTeacher = $this->createUser('tpl_other_'.$suffix, '', '', 'ROLE_TEACHER');
        $courseRepo = self::getContainer()->get(CourseRepository::class);

        $ownCourse = $this->createCourse('Own '.$suffix);
        $ownCourse->addSubscriptionForUser($teacher, 0, '', CourseRelUser::TEACHER);
        $courseRepo->update($ownCourse);

        $foreignCourse = $this->createCourse('Foreign '.$suffix);
        $foreignCourse->setVisibility(Course::CLOSED);
        $foreignCourse->addSubscriptionForUser($otherTeacher, 0, '', CourseRelUser::TEACHER);
        $courseRepo->update($foreignCourse);

        return [$teacher, $ownCourse, $foreignCourse];
    }

    private function createCourseWithTemplate(KernelBrowser $client, string $code, Course $template): void
    {
        $client->request('POST', '/course/create', [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_SEC_FETCH_SITE' => 'same-origin',
        ], json_encode([
            'name' => 'Template '.$code,
            'code' => $code,
            'language' => 'en_US',
            'template' => (string) $template->getId(),
        ], JSON_THROW_ON_ERROR));
    }

    private function json(KernelBrowser $client): array
    {
        return json_decode((string) $client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
    }
}
