<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Api;

use Chamilo\CoreBundle\Entity\Ticket;
use Chamilo\CoreBundle\Entity\TicketCategory;
use Chamilo\CoreBundle\Entity\TicketPriority;
use Chamilo\CoreBundle\Entity\TicketProject;
use Chamilo\CoreBundle\Entity\TicketStatus;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;
use DateTime;
use PhpOffice\PhpSpreadsheet\IOFactory;

use const JSON_THROW_ON_ERROR;

/**
 * Ticket administration (projects, categories, statuses, priorities, export) and the ticket list.
 *
 * @psalm-type Result = array{status: int, data: array<string, mixed>}
 */
final class TicketAdminApiTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    private const int STATUS_NEW = 1;
    private const int STATUS_PENDING = 2;
    private const int STATUS_CLOSED = 4;

    public function testAdministrationIsForAdministrators(): void
    {
        $user = $this->createUser('tk_plain');
        $calls = [
            ['GET', 'configuration'],
            ['GET', 'export?projectId=1'],
            ['POST', 'projects'],
            ['PUT', 'projects/1'],
            ['DELETE', 'projects/1'],
            ['POST', 'projects/1/categories'],
            ['PUT', 'categories/1'],
            ['DELETE', 'categories/1'],
            ['PUT', 'categories/1/users'],
            ['POST', 'statuses'],
            ['PUT', 'statuses/1'],
            ['DELETE', 'statuses/1'],
            ['POST', 'priorities'],
            ['PUT', 'priorities/1'],
            ['DELETE', 'priorities/1'],
            ['POST', 'close-old'],
        ];

        foreach ($calls as [$method, $path]) {
            $this->assertSame(403, $this->admin($method, $path, ['title' => 'x'], $user)['status'], $method.' '.$path);
        }
    }

    public function testAProjectAndItsCategoriesAreManaged(): void
    {
        $this->setting('ticket.ticket_allow_category_edition', 'true');
        $this->assertSame(400, $this->admin('POST', 'projects', ['title' => ' '])['status']);
        $project = $this->created('projects', ['title' => 'Helpdesk', 'description' => '<b>Ask</b><script>x()</script>']);

        $this->assertSame(200, $this->admin('PUT', 'projects/'.$project, ['title' => 'Service desk'])['status']);
        $category = $this->created('projects/'.$project.'/categories', ['title' => 'Hardware']);
        $this->assertSame(400, $this->admin('DELETE', 'projects/'.$project)['status'], 'A project with a category stays.');
        $this->assertSame(200, $this->admin('PUT', 'categories/'.$category, ['title' => 'Devices'])['status']);

        $agent = $this->createUser('tk_agent');
        $this->assertSame(400, $this->admin('PUT', 'categories/'.$category.'/users', ['userIds' => 'x'])['status']);
        $this->assertSame(400, $this->admin('PUT', 'categories/'.$category.'/users', ['userIds' => [999999999]])['status']);
        $ids = [(int) $agent->getId(), (int) $agent->getId(), 0];
        $this->assertSame(200, $this->admin('PUT', 'categories/'.$category.'/users', ['userIds' => $ids])['status']);

        $configuration = $this->admin('GET', 'configuration?projectId='.$project)['data'];
        $this->assertSame($project, $configuration['projectId']);
        $this->assertSame('Service desk', $this->byId($configuration['projects'], $project)['title']);
        $this->assertSame(1, $this->byId($configuration['projects'], $project)['categoryCount']);
        $listed = $this->byId($configuration['categories'], $category);
        $this->assertSame('Devices', $listed['title']);
        $this->assertSame([(int) $agent->getId()], array_column($listed['users'], 'id'));
        $this->assertTrue($listed['editable']);
        $this->assertTrue($configuration['allowCategoryEdition']);
        $this->assertSame(400, $this->admin('GET', 'configuration?projectId=999999999')['status']);

        $this->assertSame(200, $this->admin('PUT', 'categories/'.$category.'/users', ['userIds' => []])['status']);
        $this->assertSame(200, $this->admin('DELETE', 'categories/'.$category)['status']);
        $this->assertSame(200, $this->admin('DELETE', 'projects/'.$project)['status']);
        $this->assertNull($this->getEntityManager()->find(TicketProject::class, $project));
        $this->assertSame(404, $this->admin('PUT', 'projects/999999999', ['title' => 'x'])['status']);
        $this->assertSame(404, $this->admin('DELETE', 'categories/999999999')['status']);
    }

    public function testCategoryEditionCanBeDisabled(): void
    {
        $this->setting('ticket.ticket_allow_category_edition', 'false');
        $project = $this->created('projects', ['title' => 'Frozen']);
        $category = $this->created('projects/'.$project.'/categories', ['title' => 'Kept']);

        $this->assertSame(400, $this->admin('PUT', 'categories/'.$category, ['title' => 'No'])['status']);
        $this->assertSame(400, $this->admin('DELETE', 'categories/'.$category)['status']);
        $this->assertSame('Kept', $this->getEntityManager()->find(TicketCategory::class, $category)->getTitle());
    }

    public function testStatusesAndPrioritiesKeepTheDefaultOnes(): void
    {
        $status = $this->created('statuses', ['title' => 'Waiting for parts']);
        $priority = $this->created('priorities', ['title' => 'Very urgent']);

        $this->assertSame(200, $this->admin('PUT', 'statuses/'.$status, ['title' => 'On hold'])['status']);
        $this->assertSame(200, $this->admin('PUT', 'priorities/'.$priority, ['title' => 'Critical'])['status']);
        $configuration = $this->admin('GET', 'configuration')['data'];
        $this->assertSame('On hold', $this->byId($configuration['statuses'], $status)['title']);
        $this->assertFalse($this->byId($configuration['statuses'], $status)['protected']);
        $this->assertTrue($this->byId($configuration['statuses'], self::STATUS_NEW)['protected']);
        $this->assertSame('Critical', $this->byId($configuration['priorities'], $priority)['title']);

        $defaultPriority = (int) $this->getEntityManager()->getRepository(TicketPriority::class)->findOneBy(['code' => '1'])->getId();
        $this->assertSame(400, $this->admin('DELETE', 'statuses/'.self::STATUS_NEW)['status']);
        $this->assertSame(400, $this->admin('DELETE', 'priorities/'.$defaultPriority)['status']);

        $project = $this->created('projects', ['title' => 'Used']);
        $category = $this->created('projects/'.$project.'/categories', ['title' => 'Used']);
        $ticket = $this->ticket($project, $category, $this->getAdmin(), 'Uses both', $status, null, $priority);
        $this->assertSame(400, $this->admin('DELETE', 'statuses/'.$status)['status']);
        $this->assertSame(400, $this->admin('DELETE', 'priorities/'.$priority)['status']);
        $this->setting('ticket.ticket_allow_category_edition', 'true');
        $this->assertSame(400, $this->admin('DELETE', 'categories/'.$category)['status']);

        $em = $this->getEntityManager();
        $em->remove($em->find(Ticket::class, $ticket));
        $em->flush();
        $this->assertSame(200, $this->admin('DELETE', 'statuses/'.$status)['status']);
        $this->assertSame(200, $this->admin('DELETE', 'priorities/'.$priority)['status']);
        $this->assertNull($this->getEntityManager()->find(TicketStatus::class, $status));
    }

    public function testOldTicketsAreClosed(): void
    {
        $project = $this->created('projects', ['title' => 'Old']);
        $category = $this->created('projects/'.$project.'/categories', ['title' => 'Old']);
        $admin = $this->getAdmin();
        $stale = $this->ticket($project, $category, $admin, 'Stale', self::STATUS_PENDING, '-30 days');
        $fresh = $this->ticket($project, $category, $admin, 'Fresh', self::STATUS_PENDING, '-1 day');
        $untouched = $this->ticket($project, $category, $admin, 'Never answered', self::STATUS_NEW, '-30 days');

        $result = $this->admin('POST', 'close-old', []);

        $this->assertSame(200, $result['status'], json_encode($result['data']));
        $this->assertSame(1, $result['data']['count']);
        $status = fn (int $id): int => (int) $this->getEntityManager()->find(Ticket::class, $id)->getStatus()->getId();
        $this->getEntityManager()->clear();
        $this->assertSame(self::STATUS_CLOSED, $status($stale));
        $this->assertSame(self::STATUS_PENDING, $status($fresh));
        $this->assertSame(self::STATUS_NEW, $status($untouched));
    }

    public function testTheListShowsAUserTheirOwnTicketsAndThoseAssignedToThem(): void
    {
        $project = $this->created('projects', ['title' => 'Listing']);
        $category = $this->created('projects/'.$project.'/categories', ['title' => 'General']);
        $mine = $this->createUser('tk_mine');
        $other = $this->createUser('tk_other');
        $this->ticket($project, $category, $mine, 'My ticket', self::STATUS_NEW);
        $assigned = $this->ticket($project, $category, $other, 'Assigned to me', self::STATUS_PENDING);
        $this->ticket($project, $category, $other, 'Not mine', self::STATUS_NEW);
        $this->ticket($project, $category, $mine, 'Done', self::STATUS_CLOSED);
        $this->assign($assigned, $mine);
        $this->setting('ticket.ticket_allow_student_add', 'false');

        $result = $this->list($mine, ['projectId' => $project]);

        $this->assertFalse($result['isAdmin']);
        $this->assertFalse($result['canCreate']);
        $this->assertFalse($result['canViewAll']);
        $this->assertSame($project, $result['projectId']);
        $this->assertEqualsCanonicalizing(['My ticket', 'Assigned to me'], $this->subjects($result));
        $this->assertSame(2, $result['totalItems']);
        $this->assertSame(['Done'], $this->subjects($this->list($mine, ['projectId' => $project, 'view' => 'closed'])));
        $this->setting('ticket.ticket_allow_student_add', 'true');
        $this->assertTrue($this->list($mine, ['projectId' => $project])['canCreate']);
        $this->assertSame(400, $this->listStatus($mine, ['projectId' => $project, 'view' => 'other']));
        $this->assertSame(400, $this->listStatus($mine, ['projectId' => 999999999]));

        $all = $this->list($this->getAdmin(), ['projectId' => $project]);
        $this->assertTrue($all['canViewAll']);
        $this->assertSame(3, $all['totalItems']);
        $this->assertSame([(int) $mine->getId()], array_column($all['assignees'], 'id'));
        $this->assertSame(['General'], array_column($all['categories'], 'label'));
    }

    public function testTheListIsFilteredSortedAndPaged(): void
    {
        $project = $this->created('projects', ['title' => 'Filters']);
        $hardware = $this->created('projects/'.$project.'/categories', ['title' => 'Hardware']);
        $software = $this->created('projects/'.$project.'/categories', ['title' => 'Software']);
        $admin = $this->getAdmin();
        $agent = $this->createUser('tk_filter_agent');
        $keyboard = $this->ticket($project, $hardware, $admin, 'Keyboard', self::STATUS_NEW);
        $this->ticket($project, $software, $admin, 'Antivirus', self::STATUS_PENDING);
        $this->ticket($project, $software, $admin, 'Browser', self::STATUS_CLOSED);
        $this->assign($keyboard, $agent);

        $subjects = fn (array $query): array => $this->subjects($this->list($admin, ['projectId' => $project] + $query));

        $this->assertSame(['Antivirus', 'Keyboard'], $subjects(['sortField' => 'subject', 'sortDirection' => 'asc']));
        $this->assertSame(['Keyboard', 'Antivirus'], $subjects(['sortField' => 'subject']));
        $this->assertSame(['Antivirus', 'Keyboard'], $subjects(['sortField' => 'nonsense']), 'Newest first.');
        $this->assertSame(['Keyboard'], $subjects(['keyword' => 'Keyb']));
        $this->assertContains('Keyboard', $subjects(['keyword' => (string) $keyboard]));
        $this->assertSame(['Antivirus'], $subjects(['categoryId' => $software]));
        $this->assertSame(['Browser'], $subjects(['statusId' => self::STATUS_CLOSED]), 'A status filter alone lifts the active view.');
        $this->assertSame(['Keyboard'], $subjects(['assignedUserId' => $agent->getId()]));
        $this->assertSame(['Antivirus'], $subjects(['assignedUserId' => 0]));
        $this->assertSame([], $subjects(['course' => 'no such course']));
        $this->assertSame([], $subjects(['startDate' => '2999-01-01']));
        $this->assertSame([], $subjects(['endDate' => '2000-01-01']));
        $this->assertCount(2, $subjects(['startDate' => 'soon', 'priorityId' => 0]));

        $page = $this->list($admin, ['projectId' => $project, 'itemsPerPage' => 1, 'page' => 2]);
        $this->assertSame([2, 1, 2], [$page['page'], $page['itemsPerPage'], $page['totalItems']]);
        $this->assertSame(['Keyboard'], $this->subjects($page));
        $this->assertSame((int) $agent->getId(), $page['items'][0]['assignee']['id']);
    }

    public function testTicketsAreExportedToASpreadsheet(): void
    {
        $project = $this->created('projects', ['title' => 'Export']);
        $category = $this->created('projects/'.$project.'/categories', ['title' => 'General']);
        $admin = $this->getAdmin();
        $this->ticket($project, $category, $admin, '=1+1', self::STATUS_NEW);
        $this->ticket($project, $category, $admin, 'Closed one', self::STATUS_CLOSED);

        $rows = $this->export('projectId='.$project);
        $this->assertCount(3, $rows);
        $this->assertSame('#', $rows[0][0]);
        $this->assertSame(['General', 'General'], [$rows[1][3], $rows[2][3]]);
        $this->assertNotEmpty($rows[1][7], 'The status is named.');
        $this->assertEqualsCanonicalizing(["'=1+1", 'Closed one'], [$rows[1][5], $rows[2][5]], 'No formula reaches a cell.');
        $this->assertCount(2, $this->export('projectId='.$project.'&view=active'));
        $this->assertCount(2, $this->export('projectId='.$project.'&view=closed&keyword=Closed&categoryId='.$category));
        $this->assertCount(1, $this->export('projectId='.$project.'&course=none&assignedUserId=0&startDate=2000-01-01&endDate=2999-01-01'));

        foreach (['export', 'export?projectId='.$project.'&view=x', 'export?projectId='.$project.'&startDate=soon'] as $path) {
            $this->assertSame(400, $this->admin('GET', $path)['status'], $path);
        }
        $this->assertSame(404, $this->admin('GET', 'export?projectId=999999999')['status']);
    }

    /**
     * @param array<string, mixed>|null $body
     *
     * @return Result
     */
    private function admin(string $method, string $path, ?array $body = null, ?User $user = null): array
    {
        $options = [];
        if (null !== $body && 'GET' !== $method) {
            $options = ['headers' => ['Content-Type' => 'application/json'], 'body' => json_encode((object) $body, JSON_THROW_ON_ERROR)];
        }
        $response = $this->createClientWithCredentials($this->getUserTokenFromUser($user ?? $this->getAdmin()))
            ->request($method, '/api/ticket/admin/'.$path, $options)
        ;
        $status = $response->getStatusCode();

        return ['status' => $status, 'data' => json_decode($response->getContent(false), true) ?? []];
    }

    /**
     * @param array<string, mixed> $body
     */
    private function created(string $path, array $body): int
    {
        $result = $this->admin('POST', $path, $body);
        $this->assertSame(201, $result['status'], json_encode($result['data']));

        return $result['data']['id'];
    }

    /**
     * @return list<list<mixed>>
     */
    private function export(string $query): array
    {
        $client = $this->createClientWithCredentials($this->getUserTokenFromUser($this->getAdmin()));
        $response = $client->request('GET', '/api/ticket/admin/export?'.$query);
        $this->assertSame(200, $response->getStatusCode());
        $path = tempnam(sys_get_temp_dir(), 'tickets');
        file_put_contents($path, $client->getKernelBrowser()->getInternalResponse()->getContent());
        $rows = IOFactory::load($path)->getActiveSheet()->toArray(formatData: false);
        unlink($path);

        return $rows;
    }

    private function ticket(
        int $project,
        int $category,
        User $creator,
        string $subject,
        int $status,
        ?string $edited = null,
        ?int $priority = null,
    ): int {
        $em = $this->getEntityManager();
        $priorities = $em->getRepository(TicketPriority::class);
        $date = new DateTime($edited ?? 'now');
        $ticket = (new Ticket())
            ->setCode('T'.uniqid())
            ->setSubject($subject)
            ->setMessage('<p>Help</p>')
            ->setProject($em->find(TicketProject::class, $project))
            ->setCategory($em->find(TicketCategory::class, $category))
            ->setPriority(null === $priority ? $priorities->findOneBy(['code' => '1']) : $priorities->find($priority))
            ->setStatus($em->find(TicketStatus::class, $status))
            ->setPersonalEmail('')
            ->setTotalMessages(1)
            ->setStartDate($date)
            ->setInsertUserId((int) $creator->getId())
            ->setInsertDateTime($date)
            ->setLastEditDateTime($date)
            ->setAccessUrl($this->getAccessUrl())
        ;
        $em->persist($ticket);
        $em->flush();

        return (int) $ticket->getId();
    }

    private function assign(int $ticket, User $user): void
    {
        $em = $this->getEntityManager();
        $em->find(Ticket::class, $ticket)->setAssignedLastUser($em->find(User::class, $user->getId()));
        $em->flush();
    }

    /**
     * @param array<string, mixed> $query
     */
    private function listStatus(User $user, array $query): int
    {
        return $this->createClientWithCredentials($this->getUserTokenFromUser($user))
            ->request('GET', '/api/ticket/list?'.http_build_query($query))
            ->getStatusCode()
        ;
    }

    /**
     * @param array<string, mixed> $query
     *
     * @return array<string, mixed>
     */
    private function list(User $user, array $query): array
    {
        $response = $this->createClientWithCredentials($this->getUserTokenFromUser($user))
            ->request('GET', '/api/ticket/list?'.http_build_query($query))
        ;
        $this->assertSame(200, $response->getStatusCode(), $response->getContent(false));

        return $response->toArray();
    }

    /**
     * @param array<string, mixed> $list
     *
     * @return list<string>
     */
    private function subjects(array $list): array
    {
        return array_column($list['items'], 'subject');
    }

    /**
     * @param list<array<string, mixed>> $items
     *
     * @return array<string, mixed>
     */
    private function byId(array $items, int $id): array
    {
        return array_column($items, null, 'id')[$id];
    }

    private function setting(string $name, string $value): void
    {
        self::getContainer()->get(SettingsManager::class)->updateSetting($name, $value);
    }
}
