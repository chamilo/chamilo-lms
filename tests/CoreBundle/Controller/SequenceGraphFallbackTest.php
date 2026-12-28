<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Controller;

use Chamilo\CoreBundle\Entity\Sequence;
use Chamilo\CoreBundle\Entity\SequenceResource;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;
use Fhaculty\Graph\Graph;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

/**
 * Graphviz is optional: without it, the requirements of a course or session are still listed.
 */
final class SequenceGraphFallbackTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    private false|string $path = false;

    protected function setUp(): void
    {
        parent::setUp();
        $this->path = getenv('PATH');
    }

    protected function tearDown(): void
    {
        putenv(false === $this->path ? 'PATH' : 'PATH='.$this->path);
        parent::tearDown();
    }

    public function testTheCourseRequirementsAreListedWithoutGraphviz(): void
    {
        $first = $this->createCourse('Sequence first');
        $second = $this->createCourse('Sequence second');
        $student = $this->createUser('sequence_course_student');
        $this->createSequence((int) $first->getId(), (int) $second->getId(), SequenceResource::COURSE_TYPE);

        $data = $this->read($student, '/course/'.$second->getId().'/next-course');

        $this->assertNull($data['graph']);
        $this->assertNotEmpty($data['sequenceList']);
        $this->assertFalse($data['allowSubscription']);
    }

    public function testTheSessionRequirementsAreListedWithoutGraphviz(): void
    {
        $first = $this->createSession('Sequence first session');
        $second = $this->createSession('Sequence second session');
        $student = $this->createUser('sequence_session_student');
        $this->createSequence((int) $first->getId(), (int) $second->getId(), SequenceResource::SESSION_TYPE);

        $data = $this->read($student, '/sessions/'.$second->getId().'/next-session');

        $this->assertNull($data['graph']);
        $this->assertNotEmpty($data['requirements']);
    }

    private function createSequence(int $firstId, int $secondId, int $type): void
    {
        $em = $this->getEntityManager();
        $graph = new Graph();
        $graph->createVertex($firstId)->createEdgeTo($graph->createVertex($secondId));
        $sequence = (new Sequence())->setTitle('Sequence without Graphviz')->setGraphAndSerialize($graph);
        $em->persist($sequence);
        foreach ([$firstId, $secondId] as $resourceId) {
            $em->persist((new SequenceResource())->setSequence($sequence)->setResourceId($resourceId)->setType($type));
        }
        $em->flush();
    }

    private function read(User $user, string $url): array
    {
        self::ensureKernelShutdown();

        /** @var KernelBrowser $client */
        $client = self::createClient()->getKernelBrowser();
        $client->loginUser($client->getContainer()->get('doctrine')->getRepository(User::class)->find($user->getId()));

        // Where "dot" cannot be found, as on a server without Graphviz.
        putenv('PATH=/nonexistent');
        $client->request('GET', $url);
        $response = $client->getResponse();

        $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());

        return json_decode((string) $response->getContent(), true);
    }
}
