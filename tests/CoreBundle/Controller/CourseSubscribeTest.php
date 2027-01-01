<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Controller;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\CourseRelUser;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Repository\Node\CourseRepository;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\Tests\ChamiloTestTrait;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Form;

/**
 * The "Subscribe" button of the "About" page of a course.
 */
class CourseSubscribeTest extends WebTestCase
{
    use ChamiloTestTrait;

    private const array SAME_ORIGIN = ['HTTP_SEC_FETCH_SITE' => 'same-origin'];

    private KernelBrowser $client;
    private User $learner;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->learner = $this->createUser('about_'.uniqid());
        $this->client->loginUser($this->learner);
    }

    public function testSubscribesAndOpensTheCourse(): void
    {
        $course = $this->course();

        $this->client->submit($this->aboutForm($course));

        $this->assertResponseRedirects('/course/'.$course->getId().'/home?sid=0');
        $this->assertTrue($this->isSubscribed($course));
    }

    public function testGoesToTheCatalogueWhenTheSettingAsksForIt(): void
    {
        self::getContainer()->get(SettingsManager::class)->updateSetting(
            'catalog.course_catalog_settings',
            '{"redirect_after_subscription":"course_catalog"}'
        );
        $course = $this->course();

        $this->client->submit($this->aboutForm($course));

        $this->assertResponseRedirects('/catalogue/courses');
        $this->assertTrue($this->isSubscribed($course));
    }

    public function testAsksForThePasswordOfTheCourse(): void
    {
        $course = $this->course('secret');
        $form = $this->aboutForm($course);

        $form['course_registration_code'] = 'wrong';
        $this->client->submit($form);
        $this->assertResponseRedirects('/course/'.$course->getId().'/about');
        $this->assertFalse($this->isSubscribed($course));

        $form['course_registration_code'] = 'secret';
        $this->client->submit($form);
        $this->assertResponseRedirects('/course/'.$course->getId().'/home?sid=0');
        $this->assertTrue($this->isSubscribed($course));
    }

    public function testAcceptsThePasswordOfAnOldPortal(): void
    {
        $course = $this->course(sha1('secret'));

        $this->client->submit($this->aboutForm($course), ['course_registration_code' => 'secret']);

        $this->assertTrue($this->isSubscribed($course));
    }

    public function testRefusesACourseThatDoesNotAllowIt(): void
    {
        $form = $this->aboutForm($this->course());
        $token = $form['_token']->getValue();

        $noSubscription = $this->course();
        $noSubscription->setSubscribe(false);
        $closed = $this->course();
        $closed->setVisibility(Course::CLOSED);
        self::getContainer()->get(CourseRepository::class)->update($noSubscription);
        self::getContainer()->get(CourseRepository::class)->update($closed);

        $this->post($noSubscription, $token);
        $this->assertResponseRedirects('/course/'.$noSubscription->getId().'/about');
        $this->assertFalse($this->isSubscribed($noSubscription));

        $this->post($closed, $token);
        $this->assertResponseStatusCodeSame(403);
        $this->assertFalse($this->isSubscribed($closed));
    }

    public function testRefusesAWrongToken(): void
    {
        $course = $this->course();

        $this->client->request('POST', '/course/'.$course->getId().'/subscribe', ['_token' => 'wrong']);

        $this->assertResponseStatusCodeSame(403);
        $this->assertFalse($this->isSubscribed($course));
    }

    private function aboutForm(Course $course): Form
    {
        $crawler = $this->client->request('GET', '/course/'.$course->getId().'/about');
        $this->assertResponseIsSuccessful();

        return $crawler->filter('form[action$="/subscribe"]')->form();
    }

    private function post(Course $course, string $token): void
    {
        $this->client->request('POST', '/course/'.$course->getId().'/subscribe', ['_token' => $token], [], self::SAME_ORIGIN);
    }

    private function course(string $registrationCode = ''): Course
    {
        $course = $this->createCourse('About '.uniqid());
        $course->setRegistrationCode($registrationCode);
        self::getContainer()->get(CourseRepository::class)->update($course);

        return $course;
    }

    private function isSubscribed(Course $course): bool
    {
        return self::getContainer()->get('doctrine')->getRepository(CourseRelUser::class)
            ->count(['course' => $course->getId(), 'user' => $this->learner->getId()]) > 0
        ;
    }
}
