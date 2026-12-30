<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Controller;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Repository\Node\CourseRepository;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * A request that lacks what the page needs is a client mistake: it is answered with a 400, never with the 500 of a
 * TypeError that nobody reads. A crawl of the platform, which opens every page without its parameters, found these.
 */
final class RequestWithoutParametersTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    /**
     * @return array{course: Course, student: User}
     */
    private function bootstrap(string $suffix): array
    {
        /** @var CourseRepository $courseRepository */
        $courseRepository = self::getContainer()->get(CourseRepository::class);
        $course = $this->createCourse('NoParams '.$suffix);
        $student = $this->createUser('noparams_student_'.$suffix);
        $course->addUserAsStudent($student);
        $courseRepository->update($course);

        return ['course' => $course, 'student' => $student];
    }

    #[DataProvider('courseListsProvider')]
    public function testAnAssignmentListWithoutACourseIsABadRequest(string $path): void
    {
        $ctx = $this->bootstrap('nc'.substr(md5($path), 0, 4));

        $this->createClientWithCredentials($this->getUserTokenFromUser($ctx['student']))->request('GET', $path);

        $this->assertResponseStatusCodeSame(400);
    }

    #[DataProvider('courseListsProvider')]
    public function testAnAssignmentListWithACourseStillAnswers(string $path): void
    {
        $ctx = $this->bootstrap('wc'.substr(md5($path), 0, 4));

        $this->createClientWithCredentials($this->getUserTokenFromUser($ctx['student']))
            ->request('GET', $path.'?cid='.$ctx['course']->getId())
        ;

        $this->assertResponseIsSuccessful('The guard must not get in the way of a request that has its course');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function courseListsProvider(): iterable
    {
        yield 'the assignments of a student' => ['/assignments/student'];

        yield 'the progress of a student in the assignments' => ['/assignments/progress'];
    }

    public function testTheGroupActionWithoutABodyIsABadRequest(): void
    {
        $ctx = $this->bootstrap('group');

        // No Content-Type at all: the controller used to hand that null to str_starts_with()
        $this->createClientWithCredentials($this->getUserTokenFromUser($ctx['student']))
            ->request('POST', '/social-network/group-action')
        ;

        $this->assertResponseStatusCodeSame(400);
    }

    public function testTheGroupActionChangesStateSoItAnswersOnlyAPost(): void
    {
        $ctx = $this->bootstrap('group');

        // A GET is not covered by the CSRF check of the platform, which only guards the methods that change state.
        $this->createClientWithCredentials($this->getUserTokenFromUser($ctx['student']))
            ->request('GET', '/social-network/group-action')
        ;

        $this->assertResponseStatusCodeSame(405);
    }
}
