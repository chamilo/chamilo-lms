<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Controller;

use Chamilo\CoreBundle\Repository\XApiStatementRepository;
use Chamilo\PluginBundle\XApi\Lrs\BaseController;
use Chamilo\PluginBundle\XApi\Lrs\StatementMapper;
use Chamilo\PluginBundle\XApi\Lrs\StatementsController;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;
use Database;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * A voided statement disappears from every report, so content launched for one learner
 * must not be able to void another learner's statements.
 */
class XApiStatementsVoidingTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    private const LEARNER = 'mailto:learner@example.com';
    private const OTHER_LEARNER = 'mailto:other@example.com';

    protected function setUp(): void
    {
        parent::setUp();

        Database::setManager($this->getEntityManager());
    }

    public function testLaunchCannotVoidAnotherLearnerStatement(): void
    {
        $targetId = $this->storeStatement('bbbbbbbb-0000-0000-0000-000000000001', self::OTHER_LEARNER);

        $response = $this->postVoiding($targetId, true);

        $this->assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode());
        $this->assertFalse($this->getRepository()->isVoided($targetId), 'The other learner statement must stay in the reports.');
    }

    public function testLaunchCanVoidItsOwnLearnerStatement(): void
    {
        $targetId = $this->storeStatement('bbbbbbbb-0000-0000-0000-000000000002', self::LEARNER);

        $response = $this->postVoiding($targetId, true);

        $this->assertSame(Response::HTTP_OK, $response->getStatusCode());
        $this->assertTrue($this->getRepository()->isVoided($targetId));
    }

    public function testConfiguredCredentialsCanVoidAnyStatement(): void
    {
        $targetId = $this->storeStatement('bbbbbbbb-0000-0000-0000-000000000003', self::OTHER_LEARNER);

        $response = $this->postVoiding($targetId, false);

        $this->assertSame(Response::HTTP_OK, $response->getStatusCode());
        $this->assertTrue($this->getRepository()->isVoided($targetId));
    }

    private function storeStatement(string $id, string $mbox): string
    {
        $em = $this->getEntityManager();
        $em->persist((new StatementMapper())->toEntity([
            'actor' => ['objectType' => 'Agent', 'mbox' => $mbox],
            'verb' => ['id' => 'http://adlnet.gov/expapi/verbs/completed'],
            'object' => ['objectType' => 'Activity', 'id' => 'http://example.com/activity/1'],
        ], $id));
        $em->flush();

        return $id;
    }

    private function postVoiding(string $targetId, bool $withLaunchScope): Response
    {
        $request = Request::create('/plugin/XApi/lrs/statements', 'POST', [], [], [], [], json_encode([
            'actor' => ['objectType' => 'Agent', 'mbox' => self::LEARNER],
            'verb' => ['id' => StatementMapper::VOIDED_VERB_ID],
            'object' => ['objectType' => 'StatementRef', 'id' => $targetId],
        ]));

        if ($withLaunchScope) {
            $request->attributes->set(BaseController::LAUNCH_SCOPE, [
                'agent' => ['objectType' => 'Agent', 'mbox' => self::LEARNER],
                'activity' => 'http://example.com/activity/1',
                'registration' => '',
            ]);
        }

        return (new StatementsController($request))->post();
    }

    private function getRepository(): XApiStatementRepository
    {
        return self::getContainer()->get(XApiStatementRepository::class);
    }
}
