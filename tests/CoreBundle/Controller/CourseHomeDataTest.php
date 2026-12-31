<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Controller;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\Sequence;
use Chamilo\CoreBundle\Entity\SequenceResource;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Repository\Node\CourseRepository;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\CourseBundle\Entity\CBlog;
use Chamilo\CourseBundle\Entity\CCourseSetting;
use Chamilo\CourseBundle\Entity\CLink;
use Chamilo\CourseBundle\Entity\CThematic;
use Chamilo\CourseBundle\Entity\CThematicAdvance;
use Chamilo\CourseBundle\Repository\CShortcutRepository;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;
use DateTime;
use Fhaculty\Graph\Graph;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\Process\ExecutableFinder;

use const JSON_THROW_ON_ERROR;

/**
 * The data the course home and the "My courses" page read about one course.
 */
final class CourseHomeDataTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    private ?KernelBrowser $client = null;

    public function testTheThematicProgressFollowsTheCourseSetting(): void
    {
        [$course, $teacher, $student] = $this->homeCourse('progress');
        $url = '/course/'.$course->getId().'/thematic_progress.json';
        $this->login($student);

        $this->assertFalse($this->json('GET', $url)['data']['enabled'], 'No setting.');

        $em = $this->getEntityManager();
        $setting = (new CCourseSetting())
            ->setCId((int) $course->getId())
            ->setVariable('display_info_advance_inside_homecourse')
            ->setValue('1')
            ->setTitle('display_info_advance_inside_homecourse')
        ;
        $em->persist($setting);
        $em->flush();

        $this->login($student);
        $this->assertFalse($this->json('GET', $url)['data']['enabled'], 'Nothing planned yet.');

        $em = $this->getEntityManager();
        $managed = $em->find(Course::class, $course->getId());
        $thematic = (new CThematic())
            ->setTitle('The <b>planets</b>')
            ->setActive(true)
            ->setParent($managed)
            ->setCreator($em->find(User::class, $teacher->getId()))
            ->addCourseLink($managed)
        ;
        $em->persist($thematic);
        foreach (['2026-01-10' => ['Mercury', true], '2026-02-10' => ['Venus', false], '2026-03-10' => ['Mars', false]] as $date => [$content, $done]) {
            $advance = (new CThematicAdvance())
                ->setThematic($thematic)
                ->setContent($content)
                ->setStartDate(new DateTime($date))
                ->setDuration(2)
                ->setDoneAdvance($done)
            ;
            $em->persist($advance);
        }
        $em->flush();

        $expected = [
            '1' => [['current', 'Mercury']],
            '2' => [['next', 'Venus'], ['next', 'Mars']],
            '3' => [['current', 'Mercury'], ['next', 'Venus']],
        ];
        foreach ($expected as $mode => $items) {
            $this->getEntityManager()->getConnection()->executeStatement(
                'UPDATE c_course_setting SET value = ? WHERE c_id = ? AND variable = ?',
                [$mode, $course->getId(), 'display_info_advance_inside_homecourse']
            );
            $this->login($student);
            $data = $this->json('GET', $url)['data'];
            $this->assertTrue($data['enabled'], 'mode '.$mode);
            $this->assertSame($items, array_map(static fn (array $item): array => [$item['type'], $item['content']], $data['items']));
            $this->assertSame('The planets', $data['items'][0]['title']);
        }

        $this->login($this->createUser('home_progress_outsider'));
        $this->assertSame(403, $this->json('GET', $url)['status']);
    }

    public function testTheCourseThatRequiresAnotherSaysSo(): void
    {
        if (null === (new ExecutableFinder())->find('dot')) {
            $this->markTestSkipped('The sequence picture needs Graphviz.');
        }

        [$first, , $student] = $this->homeCourse('first');
        [$second] = $this->homeCourse('second');
        $em = $this->getEntityManager();
        $graph = new Graph();
        $from = $graph->createVertex($first->getId());
        $from->createEdgeTo($graph->createVertex($second->getId()));
        $sequence = (new Sequence())->setTitle('Home sequence')->setGraphAndSerialize($graph);
        $em->persist($sequence);
        foreach ([$first, $second] as $course) {
            $em->persist(
                (new SequenceResource())
                    ->setSequence($sequence)
                    ->setResourceId((int) $course->getId())
                    ->setType(SequenceResource::COURSE_TYPE)
            );
        }
        $em->flush();
        $this->login($student);

        $next = $this->json('GET', '/course/'.$second->getId().'/next-course');
        $this->assertSame(200, $next['status'], $next['raw']);
        $this->assertFalse($next['data']['allowSubscription'], 'The first course is not completed.');
        $this->assertNotEmpty($next['data']['sequenceList']);
        $this->assertSame([], $this->json('GET', '/course/'.$first->getId().'/next-course')['data']);

        $dependents = $this->json('GET', '/course/'.$first->getId().'/next-course?dependents=1');
        $this->assertSame(200, $dependents['status'], $dependents['raw']);
        $this->assertArrayHasKey('sequenceList', $dependents['data']);
    }

    public function testAMemberReadsTheirOwnCourseInformation(): void
    {
        [$course, , $student] = $this->homeCourse('info');
        [$other] = $this->homeCourse('info_other');
        $cid = (int) $course->getId();
        $this->setSetting('course.course_student_info', '{"score":true,"progress":true,"certificate":true,"completion":true}');
        $this->login($student);

        $this->assertSame(200, $this->json('GET', '/course/'.$cid.'/student-info.json')['status']);
        $new = $this->json('GET', '/course/'.$cid.'/new-content-tools.json?limit=500');
        $this->assertSame($cid, $new['data']['cid'], $new['raw']);
        $this->assertSame(200, $this->json('GET', '/course/'.$cid.'/new-content-tools.json?limit=-1')['status']);

        $batch = $this->json('POST', '/course/student-info-batch.json', ['courseIds' => [$cid, $other->getId(), 0, 999999999]]);
        $this->assertSame([(string) $cid], array_map('strval', array_keys($batch['data']['items'])), 'Only courses the user may see.');
        $this->assertSame([], $this->json('POST', '/course/student-info-batch.json', ['courseIds' => 'all'])['data']['items']);
        $this->assertSame([], $this->json('POST', '/course/student-info-batch.json', ['courseIds' => [$other->getId()]])['data']['items']);

        foreach (['student-info.json', 'new-content-tools.json'] as $path) {
            $this->assertSame(403, $this->json('GET', '/course/'.$other->getId().'/'.$path)['status'], $path);
        }

        foreach (['getAutoLaunchExerciseId' => 'exerciseId', 'getAutoLaunchLPId' => 'lpId'] as $path => $key) {
            $result = $this->json('GET', '/course/'.$cid.'/'.$path);
            $this->assertArrayHasKey($key, $result['data'], $result['raw']);
        }

        $enrolled = $this->json('GET', '/course/check-enrollments')['data'];
        $this->assertTrue($enrolled['isEnrolledInCourses']);
        $this->assertFalse($enrolled['isEnrolledInSessions']);
    }

    public function testStudentsOnlySeePublishedShortcutsOnTheCourseHome(): void
    {
        [$course, $teacher, $student] = $this->homeCourse('shortcuts');
        $em = $this->getEntityManager();
        $managed = $em->find(Course::class, $course->getId());
        $creator = $em->find(User::class, $teacher->getId());
        $shortcuts = self::getContainer()->get(CShortcutRepository::class);

        $link = (new CLink())
            ->setUrl('https://example.org/planets')
            ->setTitle('Planet atlas')
            ->setParent($managed)
            ->setCreator($creator)
            ->addCourseLink($managed)
        ;
        $blog = (new CBlog())
            ->setTitle('Observation blog')
            ->setDateCreation(new DateTime())
            ->setParent($managed)
            ->setCreator($creator)
            ->addCourseLink($managed)
        ;
        $em->persist($link);
        $em->persist($blog);
        $em->flush();
        foreach ([$link, $blog] as $resource) {
            $shortcut = $shortcuts->addShortCut($resource, $creator, $managed);
            $shortcuts->setVisibilityPublished($shortcut, $managed, null);
        }
        $em->flush();
        $url = '/course/'.$course->getId().'/home.json';

        $this->login($student);
        $home = $this->json('GET', $url);
        $this->assertSame(200, $home['status'], substr($home['raw'], 0, 300));
        $this->assertStringContainsString('Planet atlas', $home['raw']);
        $this->assertStringContainsString('Observation blog', $home['raw']);
        $this->assertStringContainsString('example.org', $home['raw']);

        $this->getEntityManager()->getConnection()->executeStatement(
            'UPDATE resource_link SET visibility = 0 WHERE c_id = ? AND resource_node_id IN (SELECT resource_node_id FROM c_link)',
            [$course->getId()]
        );
        $this->login($student);
        $this->assertStringNotContainsString('Planet atlas', $this->json('GET', $url)['raw'], 'The linked resource is hidden.');
    }

    /**
     * @return array{Course, User, User}
     */
    private function homeCourse(string $name): array
    {
        $course = $this->createCourse('Home course '.$name);
        $course->setVisibility(Course::REGISTERED);
        self::getContainer()->get(CourseRepository::class)->update($course);
        $teacher = $this->createUser('home_'.$name.'_teacher', '', '', 'ROLE_TEACHER');
        $student = $this->createUser('home_'.$name.'_student');
        $em = $this->getEntityManager();
        $managed = $em->find(Course::class, $course->getId());
        $managed->addUserAsTeacher($em->find(User::class, $teacher->getId()));
        $managed->addUserAsStudent($em->find(User::class, $student->getId()));
        $em->flush();

        return [$managed, $teacher, $student];
    }

    private function setSetting(string $name, string $value): void
    {
        self::getContainer()->get(SettingsManager::class)->updateSetting($name, $value);
    }

    private function login(User $user): void
    {
        self::ensureKernelShutdown();
        $this->client = self::createClient()->getKernelBrowser();
        $this->client->setServerParameter('HTTP_SEC_FETCH_SITE', 'same-origin');
        $this->client->disableReboot();
        $this->client->loginUser($this->client->getContainer()->get('doctrine')->getRepository(User::class)->find($user->getId()));
    }

    /**
     * @param array<string, mixed>|null $body
     *
     * @return array{status: int, data: mixed, raw: string}
     */
    private function json(string $method, string $url, ?array $body = null): array
    {
        $this->client->request($method, $url, [], [], ['CONTENT_TYPE' => 'application/json'], null === $body ? null : json_encode($body, JSON_THROW_ON_ERROR));
        $response = $this->client->getResponse();
        $raw = (string) $response->getContent();

        return ['status' => $response->getStatusCode(), 'data' => json_decode($raw, true), 'raw' => $raw];
    }
}
