<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Controller;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\ResourceLink;
use Chamilo\CoreBundle\Repository\Node\CourseRepository;
use Chamilo\CourseBundle\Entity\CCourseDescription;
use Chamilo\CourseBundle\Settings\SettingsCourseManager;
use Chamilo\Tests\ChamiloTestTrait;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Response;

use const JSON_THROW_ON_ERROR;

class CourseControllerTest extends WebTestCase
{
    use ChamiloTestTrait;

    public function testCheckTermsAndConditionJson(): void
    {
        $client = static::createClient();
        $course = $this->createCourse('course 1');

        $admin = $this->getUser('admin');
        $client->loginUser($admin);

        // Test as admin.
        $client->request(
            'GET',
            '/course/'.$course->getId().'/checkLegal.json'
        );
        $this->assertResponseIsSuccessful();

        $this->assertResponseStatusCodeSame(200);
    }

    public function testIndexJson(): void
    {
        $client = static::createClient();
        $course = $this->createCourse('course 1');

        $admin = $this->getUser('admin');
        $client->loginUser($admin);

        // Test as admin.
        $client->request(
            'GET',
            '/course/'.$course->getId().'/home.json'
        );
        $this->assertResponseIsSuccessful();

        // Test as registered user (course is open).
        $test = $this->createUser('test');
        $client->loginUser($test);

        $client->request(
            'GET',
            '/course/'.$course->getId().'/home.json'
        );
        $this->assertResponseIsSuccessful();
    }

    public function testIndexJsonWithAccessRegistered(): void
    {
        $client = static::createClient();

        $courseRepo = self::getContainer()->get(CourseRepository::class);

        $course = $this->createCourse('course with acess for registered users');
        $course->setVisibility(Course::REGISTERED);
        $courseRepo->update($course);

        $userTest1 = $this->createUser('test1');
        $client->loginUser($userTest1);

        $client->request('GET', '/course/'.$course->getId().'/home.json');
        $this->assertResponseStatusCodeSame(403);
    }

    public function testIndexJsonInviteeAction(): void
    {
        $client = static::createClient();
        $course = $this->createCourse('course 1');
        $test = $this->createUser('test');
        $test->addRole('ROLE_INVITEE');

        $em = $this->getEntityManager();
        $em->persist($test);
        $em->flush();

        $test = $this->getUser('test');
        $course = $this->getCourse($course->getId());

        $course->addUserAsStudent($test);
        $em->persist($course);
        $em->flush();

        $client->loginUser($test);
        $client->request(
            'GET',
            '/course/'.$course->getId().'/home.json'
        );
        $this->assertResponseIsSuccessful();
    }

    public function testReorderToolsIsDeniedForStudent(): void
    {
        $client = static::createClient();
        $course = $this->createCourse('course to reorder');

        $student = $this->createUser('student');
        $course->addUserAsStudent($student);

        $em = $this->getEntityManager();
        $em->persist($course);
        $em->flush();

        $client->loginUser($student);
        $this->postToolOrder($client, $course, $this->getFirstToolId($course), 0);

        // A student can read the course home, so the GET flow would let them
        // through: reordering must be gated on its own, not on VIEW.
        $this->assertResponseStatusCodeSame(403);

        // ...and denied by the voter, not by the central CSRF gate, which also
        // answers 403 and would keep this test green if the check were removed.
        $this->assertStringNotContainsString(
            'The security token is invalid.',
            (string) $client->getResponse()->getContent()
        );
    }

    public function testReorderToolsIsAllowedForTeacher(): void
    {
        $client = static::createClient();
        $course = $this->createCourse('course to reorder by teacher');

        $teacher = $this->createUser('teacher');
        $course->addUserAsTeacher($teacher);

        $em = $this->getEntityManager();
        $em->persist($course);
        $em->flush();

        $client->loginUser($teacher);
        $this->postToolOrder($client, $course, $this->getFirstToolId($course), 0);

        $this->assertResponseIsSuccessful();
    }

    public function testRedirectTool(): void
    {
        $client = static::createClient();
        $course = $this->createCourse('new');
        $admin = $this->getUser('admin');

        $client->loginUser($admin);
        $client->request(
            'GET',
            '/course/'.$course->getId().'/tool/document'
        );

        $this->assertResponseStatusCodeSame(302);
        $this->assertResponseHasHeader('location');
        $this->assertResponseRedirects(
            '/resources/document/'.$course->getResourceNode()->getId().'/?cid='.$course->getId().'&sid=0&gid=0'
        );
    }

    public function testUpdateSettings(): void
    {
        $client = static::createClient();

        $course = $this->createCourse('new');
        $admin = $this->getUser('admin');

        $client->request(
            'GET',
            '/course/'.$course->getId().'/settings/announcement'
        );
        $this->assertSame(Response::HTTP_FOUND, $client->getResponse()->getStatusCode());

        $client->loginUser($admin);
        $client->request(
            'GET',
            '/course/'.$course->getId().'/settings/announcement'
        );
        $this->assertResponseIsSuccessful();

        $this->assertStringContainsString(
            'Allow user edit announcement',
            $client->getResponse()->getContent()
        );

        $client->submitForm('Save settings', [
            'form[enabled]' => '0',
        ]);
    }

    /**
     * The cid of the request grants the teacher role on its own course only, so it must not
     * open the settings of the course named in the route.
     */
    public function testUpdateSettingsIsDeniedToTheTeacherOfAnotherCourse(): void
    {
        $client = static::createClient();

        $ownCourse = $this->createCourse('own course');
        $otherCourse = $this->createCourse('other course');
        $teacher = $this->createUser('teacher');
        $ownCourse->addUserAsTeacher($teacher);

        $em = $this->getEntityManager();
        $em->persist($ownCourse);
        $em->flush();

        $client->loginUser($teacher);

        $settingsUrl = '/course/'.$otherCourse->getId().'/settings/announcement';

        $client->request('GET', $settingsUrl.'?cid='.$ownCourse->getId());
        $this->assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        $client->request(
            'POST',
            $settingsUrl.'?cid='.$ownCourse->getId(),
            ['form' => ['enabled' => '0']],
        );
        $this->assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        $client->request('GET', $settingsUrl);
        $this->assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
    }

    public function testUpdateSettingsIsAllowedToTheTeacherOfTheCourse(): void
    {
        $client = static::createClient();

        $course = $this->createCourse('own course');
        $teacher = $this->createUser('teacher');
        $course->addUserAsTeacher($teacher);

        $em = $this->getEntityManager();
        $em->persist($course);
        $em->flush();

        $client->loginUser($teacher);

        $client->request('GET', '/course/'.$course->getId().'/settings/announcement?cid='.$course->getId());
        $this->assertResponseIsSuccessful();
        $this->assertStringContainsString('Allow user edit announcement', $client->getResponse()->getContent());
    }

    public function testListSettings(): void
    {
        $client = static::createClient();

        $course = $this->createCourse('new');
        $admin = $this->getUser('admin');

        $courseSettingsManager = $this->getContainer()->get(SettingsCourseManager::class);

        $client->loginUser($admin);
        $schemas = $courseSettingsManager->getSchemas();

        foreach ($schemas as $name => $schema) {
            $category = $courseSettingsManager->convertServiceToNameSpace($name);
            $client->request('GET', '/course/'.$course->getId().'/settings/'.$category);

            // A category whose settings page already moved out of the legacy form
            // answers with a redirect to its new location rather than rendering.
            $this->assertContains(
                $client->getResponse()->getStatusCode(),
                [Response::HTTP_OK, Response::HTTP_FOUND],
                \sprintf('Course settings category "%s" is not reachable', $category)
            );
        }
    }

    public function testWelcomeAction(): void
    {
        $client = static::createClient();
        $course = $this->createCourse('new course');
        $admin = $this->getUser('admin');

        // simulate $testUser being logged in
        $client->loginUser($admin);

        $client->request('GET', '/course/'.$course->getId().'/welcome');
        $this->assertResponseIsSuccessful();
        $this->assertStringContainsString('new course', $client->getResponse()->getContent());
    }

    public function testWelcomeIsDeniedToAnonymousVisitors(): void
    {
        $client = static::createClient();
        $course = $this->createCourse('welcome anonymous');

        // No loginUser() call: the request is anonymous.
        $client->request('GET', '/course/'.$course->getId().'/welcome');
        $this->assertResponseStatusCodeSame(Response::HTTP_FOUND);
        $this->assertStringContainsString('/login', (string) $client->getResponse()->headers->get('Location'));
    }

    public function testWelcomeIsDeniedToAUserWithNoRelationToAClosedCourse(): void
    {
        $client = static::createClient();

        $courseRepo = self::getContainer()->get(CourseRepository::class);

        $course = $this->createCourse('welcome closed course');
        $course->setVisibility(Course::CLOSED);
        $courseRepo->update($course);

        $outsider = $this->createUser('welcome_outsider');
        $client->loginUser($outsider);

        $client->request('GET', '/course/'.$course->getId().'/welcome');
        $this->assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
    }

    public function testWelcomeEscapesTheCourseTitle(): void
    {
        $client = static::createClient();
        $course = $this->createCourse('V3 <img src=x onerror=alert(1)>');
        $admin = $this->getUser('admin');

        $client->loginUser($admin);

        $client->request('GET', '/course/'.$course->getId().'/welcome');
        $this->assertResponseIsSuccessful();

        $content = (string) $client->getResponse()->getContent();
        $this->assertStringNotContainsString('<img src=x onerror=alert(1)>', $content);
        $this->assertStringContainsString('&lt;img src=x onerror=alert(1)&gt;', $content);
    }

    public function testAboutAction(): void
    {
        $client = static::createClient();
        $course = $this->createCourse('new course');
        $admin = $this->getUser('admin');
        $teacher = $this->createUser('teacher');

        // simulate $testUser being logged in
        $client->loginUser($admin);

        $course->addUserAsTeacher($teacher);
        $em = $this->getEntityManager();

        $types = CCourseDescription::getTypes();
        foreach ($types as $type) {
            $item = (new CCourseDescription())
                ->setTitle('title')
                ->setContent('content')
                ->setDescriptionType($type)
                ->setProgress(100)
                ->setParent($course)
                ->setCreator($teacher)
                ->addCourseLink($course)
            ;
            $em->persist($item);
        }
        $em->persist($course);
        $em->flush();

        $client->request('GET', '/course/'.$course->getId().'/about');
        $this->assertResponseIsSuccessful();
        $this->assertStringContainsString('new course', $client->getResponse()->getContent());
    }

    /**
     * The teacher writes the diplomas with an editor: the page shows the format, but runs no script.
     */
    public function testAboutPageShowsTheDiplomasOfTheTeacherAsCleanHtml(): void
    {
        $client = static::createClient();
        $course = $this->createCourse('about diplomas');
        $teacher = $this->createUser('about_teacher');
        $teacher->setDiplomas('<p>Master</p><script>window.diploma = 1</script>');
        $course->addUserAsTeacher($teacher);
        $this->getEntityManager()->flush();
        $client->loginUser($this->getUser('admin'));

        $client->request('GET', '/course/'.$course->getId().'/about');

        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextSame('.course-about-teacher .rich-html-content p', 'Master');
        $this->assertStringNotContainsString('window.diploma', (string) $client->getResponse()->getContent());
    }

    /**
     * The about page is public on an open-world course: a draft description is the teacher's work in
     * progress and must not be listed to a visitor.
     */
    public function testAboutPageDoesNotShowDraftDescriptionsToAnAnonymousVisitor(): void
    {
        $client = static::createClient();
        $course = $this->createCourse('about visibility');
        $course->setVisibility(Course::OPEN_WORLD);
        $em = $this->getEntityManager();

        foreach ([
            'AboutPublishedMarker' => ResourceLink::VISIBILITY_PUBLISHED,
            'AboutDraftMarker' => ResourceLink::VISIBILITY_DRAFT,
        ] as $marker => $visibility) {
            $item = (new CCourseDescription())
                ->setTitle($marker)
                ->setContent('<p>body of '.$marker.'</p>')
                ->setDescriptionType(CCourseDescription::TYPE_DESCRIPTION)
                ->setProgress(0)
                ->setParent($course)
                ->setCreator($this->getUser('admin'))
                ->addCourseLink($course, null, null, $visibility)
            ;
            $em->persist($item);
        }
        $em->persist($course);
        $em->flush();

        $client->request('GET', '/course/'.$course->getId().'/about');
        $this->assertResponseIsSuccessful();
        $content = $client->getResponse()->getContent();
        $this->assertStringContainsString('AboutPublishedMarker', $content);
        $this->assertStringNotContainsString('AboutDraftMarker', $content);
    }

    private function getFirstToolId(Course $course): int
    {
        $tool = $course->getTools()->first();

        $this->assertNotFalse($tool, 'The course was created without tools.');

        return (int) $tool->getIid();
    }

    /**
     * Sec-Fetch-Site is what a browser sends on a same-origin write, and what
     * CsrfProtectionListener checks. Without it the central gate answers 403
     * before the controller runs, which would both break the teacher case and
     * make the student case pass for the wrong reason.
     */
    private function postToolOrder(KernelBrowser $client, Course $course, int $toolId, int $index): void
    {
        $client->request(
            'POST',
            '/course/'.$course->getId().'/home.json',
            [],
            [],
            [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_SEC_FETCH_SITE' => 'same-origin',
            ],
            json_encode(['toolId' => $toolId, 'index' => $index], JSON_THROW_ON_ERROR)
        );
    }
}
