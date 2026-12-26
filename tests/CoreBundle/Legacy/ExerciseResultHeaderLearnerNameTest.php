<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use Chamilo\CoreBundle\Framework\Container;
use Chamilo\Tests\ChamiloTestTrait;
use ChamiloSession;
use Exercise;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Security\Http\Authenticator\Token\PostAuthenticationToken;

/**
 * Learners choose their own name, and the teacher who corrects the attempt reads it in the header.
 */
final class ExerciseResultHeaderLearnerNameTest extends KernelTestCase
{
    use ChamiloTestTrait;

    public function testTheTeacherSeesTheNameOfTheLearnerAsText(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        Container::setContainer($container);
        Container::setLegacyServices($container);
        $session = new Session(new MockArraySessionStorage());
        Container::setSession($session);
        $request = Request::create('/main/exercise/exercise_show.php');
        $request->setLocale('en_US');
        $request->setSession($session);
        Container::setRequest($request);
        $container->get('request_stack')->push($request);
        Container::$twig = $container->get('twig');

        $admin = $this->getUser('admin');
        ChamiloSession::write('_user', ['id' => $admin->getId()]);
        $container->get('security.token_storage')->setToken(
            new PostAuthenticationToken($admin, 'main', $admin->getRoles())
        );
        self::assertTrue(api_is_platform_admin(true, true));

        $course = $this->createCourse('Result header');
        $exercise = new Exercise($course->getId());
        $exercise->exercise = 'Test';

        $html = $exercise->showExerciseResultHeader(
            [
                'complete_name' => 'Ann <img src=x onerror=alert(1)>',
                'username' => 'ann',
                'avatar_medium' => '',
                'profile_url' => '/profile',
            ],
            ['exe_id' => 0, 'exe_user_id' => $admin->getId(), 'data_tracking' => '1'],
            false
        );

        self::assertStringContainsString('href="/profile"', $html);
        self::assertStringContainsString('Ann &lt;img', $html);
        self::assertStringNotContainsString('<img src=x', $html);
    }
}
