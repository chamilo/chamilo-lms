<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Controller\Admin;

use Chamilo\CoreBundle\Helpers\FileIntegrityChecker;
use Chamilo\Tests\ChamiloTestTrait;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

use const JSON_THROW_ON_ERROR;

final class FileIntegrityControllerTest extends WebTestCase
{
    use ChamiloTestTrait;

    public function testScanAndReauthenticationWithoutChangingFiles(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $checker = $this->createMock(FileIntegrityChecker::class);
        $report = [
            'at' => 123,
            'added' => [],
            'modified' => [],
            'deleted' => [],
            'permissionsChanged' => [],
            'scannedCount' => 1,
            'gitConfigChanged' => false,
            'scanIncomplete' => false,
        ];
        $checker->method('getLastReport')->willReturn($report);
        $checker->method('hasBaseline')->willReturn(true);
        $checker->method('getCefLogPath')->willReturn('/nonexistent-qa10d-cef.log');
        $checker->method('getHistory')->willReturn([]);
        $checker->method('getRunStatus')->willReturn(null);
        $checker->expects(self::once())->method('scan')->willReturn($report);
        $checker->method('hasDrift')->willReturn(false);
        $checker->expects(self::never())->method('snooze');
        $checker->expects(self::never())->method('generateBaseline');
        self::getContainer()->set(FileIntegrityChecker::class, $checker);
        $portal = $this->getAccessUrl();
        self::assertNotNull($portal);
        $base = rtrim($portal->getUrl(), '/');
        $client->loginUser($this->getAdmin());
        $client->request('GET', $base.'/admin/security/file-integrity-data', [], [], ['HTTP_ACCEPT' => 'application/json']);
        self::assertResponseIsSuccessful();
        $data = json_decode((string) $client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        $headers = ['HTTP_ACCEPT' => 'application/json', 'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest', 'HTTP_SEC_FETCH_SITE' => 'same-origin'];
        foreach (['pause', 'rebaseline', 'scan'] as $action) {
            $client->request('POST', $base.'/admin/security/file-integrity/action', ['_token' => $data['csrf_token'], 'action' => $action], [], $headers);
            self::assertResponseIsSuccessful();
            $result = json_decode((string) $client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
            self::assertSame('scan' === $action ? 'success' : 'warning', $result['severity']);
        }
    }
}
