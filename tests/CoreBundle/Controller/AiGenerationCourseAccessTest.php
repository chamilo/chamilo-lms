<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Controller;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Repository\Node\CourseRepository;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\CourseBundle\Entity\CCourseSetting;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;

use const JSON_THROW_ON_ERROR;

/**
 * AI content is generated for one course, named by the request: only those who edit that course may
 * ask for it. No provider is configured in the test platform, so a request that passes the check
 * fails later, without contacting anyone.
 */
final class AiGenerationCourseAccessTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    private const array FEATURES = ['exercise_generator', 'image_generator', 'video_generator', 'learning_path_generator'];

    protected function setUp(): void
    {
        parent::setUp();

        $settings = self::getContainer()->get(SettingsManager::class);
        $settings->updateSetting('ai_helpers.enable_ai_helpers', 'true');
        foreach (self::FEATURES as $feature) {
            $settings->updateSetting('ai_helpers.'.$feature, 'true');
        }
        $settings->updateSetting('ai_helpers.ai_providers', '{}');
    }

    public function testOnlyThoseWhoEditTheCourseGenerateForIt(): void
    {
        $course = $this->aiCourse('AI access course');
        $teacher = $this->createUser('ai_access_teacher', '', '', 'ROLE_TEACHER');
        $course->addUserAsTeacher($teacher);
        self::getContainer()->get(CourseRepository::class)->update($course);

        $own = $this->aiCourse('AI access own course');
        $outsider = $this->createUser('ai_access_outsider', '', '', 'ROLE_TEACHER');
        $own->addUserAsTeacher($outsider);
        self::getContainer()->get(CourseRepository::class)->update($own);

        foreach ($this->generations((int) $course->getId(), 0) as $name => [$method, $url, $body]) {
            $this->assertSame(403, $this->send($outsider, $method, $url, $body), $name);
            $this->assertNotSame(403, $this->send($teacher, $method, $url, $body), $name);
        }

        // Naming a course of one's own in the address does not open the course named in the body.
        $body = ['cid' => $course->getId(), 'quiz_name' => 'Planets', 'nro_questions' => 1];
        $this->assertSame(403, $this->send($outsider, 'POST', '/ai/generate_aiken?cid='.$own->getId(), $body));
    }

    public function testTheCoachesOfASessionGenerateForItsCourses(): void
    {
        $course = $this->aiCourse('AI coach course');
        $coach = $this->createUser('ai_access_coach', '', '', 'ROLE_TEACHER');
        $session = $this->createSession('AI access session');
        $em = $this->getEntityManager();
        $session = $em->find(Session::class, $session->getId());
        $session->addCourse($em->find(Course::class, $course->getId()));
        $em->flush();
        $session->addUserInCourse(Session::COURSE_COACH, $coach, $course);
        $em->flush();
        $body = ['cid' => $course->getId(), 'sid' => $session->getId(), 'quiz_name' => 'Planets', 'nro_questions' => 1];

        $this->assertNotSame(403, $this->send($coach, 'POST', '/ai/generate_aiken', $body));
        $this->assertSame(403, $this->send($coach, 'POST', '/ai/generate_aiken', ['sid' => 0] + $body));
    }

    /**
     * @return array<string, array{string, string, array<string, mixed>}>
     */
    private function generations(int $cid, int $sid): array
    {
        $context = ['cid' => $cid, 'sid' => $sid];

        return [
            'questions' => ['POST', '/ai/generate_aiken', $context + ['quiz_name' => 'Planets', 'nro_questions' => 1]],
            'image' => ['POST', '/ai/generate_image', $context + ['prompt' => 'A planet']],
            'video' => ['POST', '/ai/generate_video', $context + ['prompt' => 'A planet']],
            'learning path' => ['POST', '/ai/generate_learnpath', $context + ['lp_name' => 'Planets', 'nro_items' => 1, 'words_count' => 10]],
            'video job' => ['GET', '/ai/video_job/job1?cid='.$cid.'&sid='.$sid, []],
        ];
    }

    /**
     * @param array<string, mixed> $body
     */
    private function send(User $user, string $method, string $url, array $body): int
    {
        $options = ['headers' => ['Content-Type' => 'application/json', 'Accept' => 'application/json']];
        if ('GET' !== $method) {
            $options['body'] = json_encode($body, JSON_THROW_ON_ERROR);
        }

        return $this->createClientWithCredentials($this->getUserTokenFromUser($user))
            ->request($method, $url, $options)
            ->getStatusCode()
        ;
    }

    private function aiCourse(string $title): Course
    {
        $course = $this->createCourse($title);
        $em = $this->getEntityManager();
        foreach (self::FEATURES as $feature) {
            $em->persist(
                (new CCourseSetting())
                    ->setCId((int) $course->getId())
                    ->setVariable($feature)
                    ->setValue('true')
                    ->setTitle($feature)
                    ->setCategory('ai_helpers')
            );
        }
        $em->flush();

        return $course;
    }
}
