<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Controller\Admin;

use Chamilo\CoreBundle\Controller\Admin\SystemStatusController;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;
use ReflectionClass;
use ReflectionMethod;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

/**
 * The system status page of the administration.
 */
final class SystemStatusDataTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    private ?KernelBrowser $client = null;

    public function testOnlyAdministratorsReadTheStatus(): void
    {
        $this->login($this->createUser('status_teacher', '', '', 'ROLE_TEACHER'));

        foreach (['', '-cache', '-database', '-webserver'] as $part) {
            $this->assertSame(403, $this->get('/admin/system-status'.$part.'-data')[0], $part);
        }
        $this->client->request('POST', '/admin/system-status-migration-history');
        $this->assertSame(403, $this->client->getResponse()->getStatusCode());
    }

    public function testEverySectionHasRows(): void
    {
        $this->createCourse('Status course');
        $this->login($this->getUser('admin'));

        $types = ['chamilo' => 'generic', 'php' => 'generic', 'database' => 'generic', 'webserver' => 'generic', 'paths' => 'paths', 'courses_space' => 'coursesSpace'];
        foreach ($types as $section => $type) {
            [$status, $data] = $this->get('/admin/system-status-data?section='.$section);
            $this->assertSame(200, $status, $section);
            $this->assertSame($section, $data['currentSection']);
            $this->assertSame($type, $data['rowType']);
            $this->assertNotEmpty($data['rows'], $section);
        }
        $this->assertSame('chamilo', $this->get('/admin/system-status-data?section=../etc')[1]['currentSection']);
    }

    public function testTheLiveFiguresDoNotRevealCredentials(): void
    {
        $this->login($this->getUser('admin'));

        [$status, $cache] = $this->get('/admin/system-status-cache-data');
        $this->assertSame(200, $status);
        $this->assertArrayHasKey('opcache', $cache);
        $this->assertArrayHasKey('apcu', $cache);

        [$status, $database, $raw] = $this->get('/admin/system-status-database-data');
        $this->assertSame(200, $status);
        $this->assertTrue($database['server']['available'], $raw);
        $this->assertContains($database['privileges']['scope'], ['global', 'database']);
        $this->assertStringNotContainsStringIgnoringCase('IDENTIFIED BY', $raw);
        $this->assertStringNotContainsStringIgnoringCase('GRANT ', $raw);

        foreach (['Apache/2.4', 'nginx/1.24', 'PHP built-in', ''] as $software) {
            $this->client->setServerParameter('SERVER_SOFTWARE', $software);
            [$status, $webserver, $raw] = $this->get('/admin/system-status-webserver-data');
            $this->assertSame(200, $status, $software);
            $this->assertArrayHasKey('fetchedAt', $webserver, $raw);
        }
    }

    public function testTheWebServerStatusPagesAreRead(): void
    {
        $apache = $this->parse('parseApacheStatusAuto', implode("\n", [
            'ServerVersion: Apache/2.4.62',
            'Total Accesses: 120',
            'Total kBytes: 2048',
            'BusyWorkers: 3',
            'IdleWorkers: 7',
            'Uptime: 60',
            'ReqPerSec: 2.0',
            'Scoreboard: __WWK.._R',
        ]));
        $this->assertNotNull($apache);
        $this->assertStringContainsString('3', json_encode($apache));
        $this->assertNull($this->parse('parseApacheStatusAuto', '<html>Forbidden</html>'));

        $nginx = $this->parse('parseNginxStubStatus', "Active connections: 4\nserver accepts handled requests\n 10 10 25\nReading: 0 Writing: 1 Waiting: 3\n");
        $this->assertSame(
            [4, 10, 25, 3],
            [$nginx['activeConnections'], $nginx['accepts'], $nginx['requests'], $nginx['waiting']]
        );
        $this->assertNull($this->parse('parseNginxStubStatus', '<html>Not found</html>'));
    }

    private function parse(string $method, string $body): ?array
    {
        $controller = (new ReflectionClass(SystemStatusController::class))->newInstanceWithoutConstructor();

        return (new ReflectionMethod(SystemStatusController::class, $method))->invoke($controller, $body);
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
     * @return array{int, mixed, string}
     */
    private function get(string $url): array
    {
        $this->client->request('GET', $url);
        $response = $this->client->getResponse();
        $raw = (string) $response->getContent();

        return [$response->getStatusCode(), json_decode($raw, true), $raw];
    }
}
