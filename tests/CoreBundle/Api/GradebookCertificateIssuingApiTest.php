<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Api;

use ApiPlatform\Symfony\Bundle\Test\Client;
use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\GradebookCategory;
use Chamilo\CoreBundle\Entity\GradebookCertificate;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Repository\Node\CourseRepository;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;

/**
 * A certificate is issued from a real score: only learners at or above the minimum get one, only
 * when the category generates certificates, and asking twice must not hand out a second certificate.
 * These tests run the issuing end to end, from the teacher's bulk action and from the learner's own
 * request, and check what ends up stored.
 */
final class GradebookCertificateIssuingApiTest extends AbstractApiTest
{
    use ChamiloTestTrait;
    use GradebookApiTestTrait;

    /**
     * s1 scored 15/20 (75%), s2 10/20 (50%), s3 has no result. Certificates need 60%.
     *
     * @return array{course: Course, teacher: User, s1: User, s2: User, s3: User, client: Client, rootId: int}
     */
    private function bootstrap(string $suffix, bool $generate = true): array
    {
        /** @var CourseRepository $courseRepo */
        $courseRepo = self::getContainer()->get(CourseRepository::class);

        $course = $this->createCourse('Gb Iss '.$suffix);
        $course->setVisibility(Course::REGISTERED);
        $teacher = $this->createUser('gb_iss_teacher_'.$suffix);
        $s1 = $this->createUser('gb_iss_s1_'.$suffix);
        $s2 = $this->createUser('gb_iss_s2_'.$suffix);
        $s3 = $this->createUser('gb_iss_s3_'.$suffix);
        $course->addUserAsTeacher($teacher);
        foreach ([$s1, $s2, $s3] as $student) {
            $course->addUserAsStudent($student);
        }
        $courseRepo->update($course);

        $client = $this->gbClient($teacher);
        $rootId = $this->gbInitialize($client, $course);
        $evaluationId = $this->gbPost($client, '/api/gradebook/evaluations/action', $course, [
            'action' => 'create',
            'categoryId' => $rootId,
            'title' => 'Final',
            'weight' => 100,
            'maxScore' => 20,
            'submittedCsrfToken' => $this->gbGet($client, '/api/gradebook/overview', $course)['evaluationCsrfToken'],
        ])['evaluationId'];
        $this->gbPost($client, '/api/gradebook/evaluation-results/action', $course, [
            'action' => 'save_scores',
            'evaluationId' => $evaluationId,
            'scores' => [(int) $s1->getId() => 15, (int) $s2->getId() => 10],
            'submittedCsrfToken' => $this->gbGet($client, '/api/gradebook/evaluation-results', $course, ['evaluationId' => $evaluationId])['csrfToken'],
        ]);
        $this->assertResponseIsSuccessful();
        $this->gbPost($client, '/api/gradebook/categories/action', $course, [
            'action' => 'update',
            'categoryId' => $rootId,
            'title' => 'Gradebook',
            'weight' => 100,
            'generateCertificates' => $generate,
            'certificateMinScore' => 60,
            'visible' => true,
            'submittedCsrfToken' => $this->gbGet($client, '/api/gradebook/overview', $course)['csrfToken'],
        ]);
        $this->assertResponseIsSuccessful();

        // A new gradebook starts hidden from learners; they can only ask for an achievement in a visible one.
        $em = $this->getEntityManager();
        $em->getRepository(GradebookCategory::class)->find($rootId)->setVisible(true);
        $em->flush();

        return compact('course', 'teacher', 's1', 's2', 's3', 'client', 'rootId');
    }

    /**
     * @param array<string, mixed> $ctx
     * @param array<string, mixed> $payload
     *
     * @return array<string, mixed>
     */
    private function certificateAction(array $ctx, array $payload): array
    {
        return $this->gbPost($ctx['client'], '/api/gradebook/certificates/action', $ctx['course'], $payload + [
            'categoryId' => $ctx['rootId'],
            'submittedCsrfToken' => $this->gbGet($ctx['client'], '/api/gradebook/certificates', $ctx['course'])['csrfToken'],
        ]);
    }

    /**
     * @return array<string, float> username => stored score
     */
    private function issued(): array
    {
        $em = $this->getEntityManager();
        $em->clear();
        $issued = [];
        foreach ($em->getRepository(GradebookCertificate::class)->findAll() as $certificate) {
            $issued[$certificate->getUser()->getUsername()] = (float) $certificate->getScoreCertificate();
        }

        return $issued;
    }

    public function testBulkIssuingGivesACertificateOnlyToLearnersAtOrAboveTheMinimum(): void
    {
        $ctx = $this->bootstrap('bulk');

        $data = $this->certificateAction($ctx, ['action' => 'generate_all']);

        $this->assertResponseIsSuccessful();
        $this->assertSame(1, $data['affected']);
        $this->assertEquals([$ctx['s1']->getUsername() => 75.0], $this->issued(), '75% passes the 60% minimum; 50% and no result do not.');
    }

    public function testIssuingAgainRefreshesTheCertificateInsteadOfDuplicatingIt(): void
    {
        $ctx = $this->bootstrap('again');
        $this->certificateAction($ctx, ['action' => 'generate_all']);
        $em = $this->getEntityManager();
        $first = $em->getRepository(GradebookCertificate::class)->findOneBy([]);
        $firstId = $first->getId();
        $firstCreatedAt = $first->getCreatedAt()->format('c');

        $data = $this->certificateAction($ctx, ['action' => 'generate_all']);

        $this->assertSame(1, $data['affected']);
        $em->clear();
        $all = $em->getRepository(GradebookCertificate::class)->findAll();
        $this->assertCount(1, $all, 'A learner has one certificate per gradebook.');
        $this->assertSame($firstId, $all[0]->getId());
        $this->assertSame($firstCreatedAt, $all[0]->getCreatedAt()->format('c'), 'The issue date of the first certificate is kept.');
    }

    public function testNothingIsIssuedWhenTheCategoryDoesNotGenerateCertificates(): void
    {
        $ctx = $this->bootstrap('disabled', false);

        $data = $this->certificateAction($ctx, ['action' => 'generate_all']);

        $this->assertResponseIsSuccessful();
        $this->assertSame(0, $data['affected'], 'A 75% score is not enough when certificates are off.');
        $this->assertSame([], $this->issued());
    }

    public function testALearnerWhoReachesTheMinimumGetsTheirCertificateWhenTheyAsk(): void
    {
        $ctx = $this->bootstrap('self');

        $learner = $this->gbClient($ctx['s1']);
        $data = $this->gbPost($learner, '/api/gradebook/achievements/sync', $ctx['course'], [
            'submittedCsrfToken' => $this->gbGet($learner, '/api/gradebook/overview', $ctx['course'])['achievementCsrfToken'],
        ]);

        $this->assertResponseIsSuccessful();
        $this->assertTrue($data['eligible']);
        $this->assertTrue($data['certificateGenerated']);
        $this->assertEquals([$ctx['s1']->getUsername() => 75.0], $this->issued());

        $this->gbSelectClient($learner);
        $mine = $learner->request('GET', '/api/gradebook/my-certificates', ['headers' => ['Accept' => 'application/json']])->toArray(false);
        $this->assertResponseIsSuccessful();
        $this->assertCount(1, $mine['courseCertificates'], 'The learner can then find it among their certificates.');
    }

    public function testALearnerBelowTheMinimumCannotGetOneByAsking(): void
    {
        $ctx = $this->bootstrap('selfbelow');
        $client = $this->gbClient($ctx['s2']);

        $data = $this->gbPost($client, '/api/gradebook/achievements/sync', $ctx['course'], [
            'submittedCsrfToken' => $this->gbGet($client, '/api/gradebook/overview', $ctx['course'])['achievementCsrfToken'],
        ]);

        $this->assertResponseIsSuccessful();
        $this->assertFalse($data['eligible']);
        $this->assertFalse($data['certificateGenerated']);
        $this->assertSame([], $this->issued());
    }
}
