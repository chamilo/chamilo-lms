<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Api;

use Chamilo\Tests\ChamiloTestTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class ExerciseGlobalReportApiTest extends WebTestCase
{
    use ChamiloTestTrait;

    #[DataProvider('queries')]
    public function testReportOpensWithoutACourse(string $query): void
    {
        $client = self::createClient();
        $client->loginUser($this->getAdmin());

        $client->request('GET', '/api/exercise/global-report'.$query, [], [], ['HTTP_ACCEPT' => 'application/json']);

        self::assertResponseIsSuccessful();
        $data = json_decode((string) $client->getResponse()->getContent(), true);
        self::assertSame(0, $data['selectedCourseId']);
    }

    public static function queries(): iterable
    {
        yield 'no parameter' => [''];

        yield 'cid=0, as the page asks for it' => ['?cid=0'];
    }

    public function testCourseIdSelectsTheCourse(): void
    {
        $client = self::createClient();
        $course = $this->createCourse('Exercise global report');
        $client->loginUser($this->getAdmin());

        foreach (['cid', 'courseId'] as $parameter) {
            $client->request('GET', '/api/exercise/global-report?'.$parameter.'='.$course->getId(), [], [], ['HTTP_ACCEPT' => 'application/json']);

            self::assertResponseIsSuccessful();
            $data = json_decode((string) $client->getResponse()->getContent(), true);
            self::assertSame($course->getId(), $data['selectedCourseId']);
        }
    }

    public function testAStudentIsRefused(): void
    {
        $client = self::createClient();
        $client->loginUser($this->createUser('global_report_student'));

        $client->request('GET', '/api/exercise/global-report', [], [], ['HTTP_ACCEPT' => 'application/json']);

        self::assertResponseStatusCodeSame(403);
    }
}
