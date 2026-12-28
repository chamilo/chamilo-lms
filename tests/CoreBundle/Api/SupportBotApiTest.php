<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Api;

use Chamilo\CoreBundle\Entity\SupportBotTree;
use Chamilo\CoreBundle\Entity\Ticket;
use Chamilo\CoreBundle\Entity\TicketCategory;
use Chamilo\CoreBundle\Entity\TicketProject;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;
use DateTime;
use Symfony\Component\HttpFoundation\File\UploadedFile;

use const JSON_THROW_ON_ERROR;

/**
 * The support bot: administrators build decision trees, users walk the published one, and may end with a ticket.
 *
 * @psalm-type Result = array{status: int, data: array<string, mixed>}
 */
final class SupportBotApiTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    private const string ADMIN_URL = '/api/support-bot/admin/trees';

    public function testOnlyAdministratorsManageTrees(): void
    {
        $this->enable();
        $user = $this->createUser('sb_plain');
        $calls = [
            ['POST', ''],
            ['PATCH', '/1'],
            ['POST', '/1/publish'],
            ['POST', '/1/archive'],
            ['POST', '/1/duplicate'],
            ['GET', '/1/export'],
            ['DELETE', '/1'],
        ];
        foreach ($calls as [$method, $path]) {
            $this->assertSame(403, $this->send($method, self::ADMIN_URL.$path, $this->tree('x'), $user)['status'], $method.' '.$path);
        }
        foreach (['/api/support-bot/trees', '/api/support-bot/trees/configuration', '/api/support-bot/trees/1/conversations'] as $url) {
            $this->assertSame(403, $this->send('GET', $url, null, $user)['status'], $url);
        }
    }

    public function testADisabledBotAnswersNothing(): void
    {
        $this->setting('ticket.ticket_support_bot_enabled', 'false');
        $user = $this->createUser('sb_off');

        $this->assertSame(404, $this->send('POST', self::ADMIN_URL, $this->tree('x'))['status']);
        $this->assertFalse($this->send('GET', '/api/support-bot/runtime', null, $user)['data']['enabled']);
        $this->assertSame(404, $this->send('POST', '/api/support-bot/runtime/start', [], $user)['status']);
    }

    public function testBrokenTreesAreRefused(): void
    {
        $this->enable();
        $end = ['label' => 'Bye', 'actionType' => 'end_conversation'];
        $goto = static fn (string $ref): array => ['label' => 'Go', 'actionType' => 'goto_node', 'targetRef' => $ref];
        $node = static fn (string $ref, array $options): array => ['ref' => $ref, 'content' => 'c', 'options' => $options];
        $trees = [
            'no title' => ['title' => ' '] + $this->tree('x'),
            'no nodes' => ['nodes' => []] + $this->tree('x'),
            'no entry' => ['entryNodeRef' => ''] + $this->tree('x'),
            'unknown entry' => ['entryNodeRef' => 'zz'] + $this->tree('x'),
            'duplicate ref' => ['nodes' => [$node('a', [$end]), $node('a', [$end])], 'entryNodeRef' => 'a'] + $this->tree('x'),
            'no options' => ['nodes' => [$node('a', [])], 'entryNodeRef' => 'a'] + $this->tree('x'),
            'bad action' => ['nodes' => [$node('a', [['label' => 'l', 'actionType' => 'nonsense']])], 'entryNodeRef' => 'a'] + $this->tree('x'),
            'unknown target' => ['nodes' => [$node('a', [$goto('zz')])], 'entryNodeRef' => 'a'] + $this->tree('x'),
            'outside link' => ['nodes' => [$node('a', [['label' => 'l', 'actionType' => 'open_link', 'targetUrl' => 'https://example.org'], $end])], 'entryNodeRef' => 'a'] + $this->tree('x'),
            'no category' => ['nodes' => [$node('a', [['label' => 'l', 'actionType' => 'escalate_ticket']])], 'entryNodeRef' => 'a'] + $this->tree('x'),
            'link only leaf' => ['nodes' => [$node('a', [['label' => 'l', 'actionType' => 'open_link', 'targetUrl' => '/x']])], 'entryNodeRef' => 'a'] + $this->tree('x'),
            'cycle' => ['nodes' => [$node('a', [$goto('b')]), $node('b', [$goto('a')])], 'entryNodeRef' => 'a'] + $this->tree('x'),
            'unreachable' => ['nodes' => [$node('a', [$end]), $node('b', [$end])], 'entryNodeRef' => 'a'] + $this->tree('x'),
        ];

        // The control: the same shape without a fault is accepted.
        $this->created(['nodes' => [$node('a', [$goto('b')]), $node('b', [$end])], 'entryNodeRef' => 'a'] + $this->tree('control'));

        foreach ($trees as $label => $tree) {
            $this->assertSame(400, $this->send('POST', self::ADMIN_URL, $tree)['status'], $label);
        }
    }

    public function testATreeIsEditedPublishedArchivedAndDeleted(): void
    {
        $this->enable();
        $id = $this->created($this->tree('Help'));

        $updated = $this->send('PATCH', self::ADMIN_URL.'/'.$id, ['description' => 'About'] + $this->tree('Help desk'));
        $this->assertSame(200, $updated['status'], json_encode($updated['data']));
        $this->assertSame(['Help desk', 'draft'], [$updated['data']['title'], $updated['data']['status']]);
        $detail = $this->send('GET', '/api/support-bot/trees/'.$id);
        $this->assertSame(200, $detail['status'], json_encode($detail['data']));
        $this->assertSame('About', $detail['data']['description']);
        $this->assertCount(2, $detail['data']['nodes']);
        $this->assertTrue($detail['data']['editable']);
        $this->assertSame(200, $this->send('GET', '/api/support-bot/trees/configuration')['status']);

        $this->assertSame(409, $this->send('POST', self::ADMIN_URL.'/'.$id.'/archive')['status'], 'Not yet published.');
        $this->assertSame('published', $this->send('POST', self::ADMIN_URL.'/'.$id.'/publish')['data']['status']);
        $this->assertSame(409, $this->send('POST', self::ADMIN_URL.'/'.$id.'/publish')['status']);
        $this->assertSame(409, $this->send('PATCH', self::ADMIN_URL.'/'.$id, $this->tree('No'))['status'], 'Published trees are immutable.');
        $this->assertSame(409, $this->send('DELETE', self::ADMIN_URL.'/'.$id)['status']);

        $copy = $this->send('POST', self::ADMIN_URL.'/'.$id.'/duplicate');
        $this->assertSame(201, $copy['status'], json_encode($copy['data']));
        $this->assertSame(['Help desk (copy)', 'draft', 2], [$copy['data']['title'], $copy['data']['status'], $copy['data']['version']]);
        $this->send('POST', self::ADMIN_URL.'/'.$copy['data']['id'].'/publish');
        $listed = array_column($this->send('GET', '/api/support-bot/trees')['data']['trees'], 'status', 'id');
        $this->assertSame('archived', $listed[$id], 'Publishing a tree retires the one before.');
        $this->assertSame('published', $listed[$copy['data']['id']]);

        $this->assertSame('archived', $this->send('POST', self::ADMIN_URL.'/'.$copy['data']['id'].'/archive')['data']['status']);
        $this->assertSame(200, $this->send('DELETE', self::ADMIN_URL.'/'.$id)['status']);
        $this->getEntityManager()->clear();
        $this->assertNull($this->getEntityManager()->find(SupportBotTree::class, $id));
        $this->assertSame(404, $this->send('DELETE', self::ADMIN_URL.'/999999999')['status']);
    }

    public function testAUserWalksThePublishedTreeToItsEnd(): void
    {
        $this->enable();
        $user = $this->createUser('sb_walker');
        $other = $this->createUser('sb_other');
        $this->assertFalse($this->send('GET', '/api/support-bot/runtime', null, $user)['data']['enabled']);
        $this->assertSame(404, $this->send('POST', '/api/support-bot/runtime/start', [], $user)['status']);
        $id = $this->publish($this->tree('Walk'));
        $this->assertTrue($this->send('GET', '/api/support-bot/runtime', null, $user)['data']['enabled']);
        $this->setting('ticket.ticket_support_bot_enabled', 'false');
        $this->assertFalse($this->send('GET', '/api/support-bot/runtime', null, $user)['data']['enabled'], 'A published tree does not switch it on.');
        $this->enable();

        $start = $this->send('POST', '/api/support-bot/runtime/start', [], $user);
        $this->assertSame(201, $start['status'], json_encode($start['data']));
        $conversation = $start['data']['conversationId'];
        $this->assertSame([$id, 'in_progress', 'Start'], [$start['data']['treeId'], $start['data']['outcome'], $start['data']['node']['content']]);
        $options = array_column($start['data']['node']['options'], 'id', 'label');

        $this->assertSame(400, $this->advance($user, $conversation, 0)['status']);
        $this->assertSame(404, $this->advance($user, $conversation, 999999999)['status']);
        $this->assertSame(404, $this->advance($other, $conversation, $options['Next'])['status'], 'Not their conversation.');

        $link = $this->advance($user, $conversation, $options['Read']);
        $this->assertSame('/faq', $link['data']['targetUrl'], json_encode($link['data']));
        $this->assertSame('in_progress', $link['data']['outcome']);

        $next = $this->advance($user, $conversation, $options['Next']);
        $this->assertSame('Second', $next['data']['node']['content']);
        $this->assertSame(404, $this->advance($user, $conversation, $options['Next'])['status'], 'An option of an earlier step.');
        $done = $this->advance($user, $conversation, $next['data']['node']['options'][0]['id']);
        $this->assertSame(['resolved', 'Glad to help'], [$done['data']['outcome'], $done['data']['closingMessage']]);
        $this->assertNull($done['data']['node'] ?? null);
        $this->assertSame(409, $this->advance($user, $conversation, $options['Next'])['status'], 'Already ended.');

        $this->send('POST', self::ADMIN_URL.'/'.$id.'/archive');
        $this->assertSame(409, $this->send('DELETE', self::ADMIN_URL.'/'.$id)['status'], 'A tree with history stays.');
    }

    public function testAnEscalationOpensATicketAndTheConversationIsListed(): void
    {
        $this->enable();
        [$project, $category] = $this->ticketCategory('Bot project', 'Bot category');
        $user = $this->createUser('sb_escalate');
        $tree = [
            'title' => 'Escalate',
            'defaultTicketProjectId' => $project,
            'entryNodeRef' => 'a',
            'nodes' => [['ref' => 'a', 'content' => 'Need a <human>?', 'options' => [
                ['label' => 'Yes', 'actionType' => 'escalate_ticket', 'ticketCategoryId' => $category],
            ]]],
        ];
        $this->assertSame(400, $this->send('POST', self::ADMIN_URL, ['defaultTicketProjectId' => null] + $tree)['status']);
        [$otherProject] = $this->ticketCategory('Other project', 'Other category');
        $this->assertSame(400, $this->send('POST', self::ADMIN_URL, ['defaultTicketProjectId' => $otherProject] + $tree)['status']);
        $id = $this->publish($tree);
        $start = $this->send('POST', '/api/support-bot/runtime/start', [], $user);

        $result = $this->advance($user, $start['data']['conversationId'], $start['data']['node']['options'][0]['id']);

        $this->assertSame(201, $result['status'], json_encode($result['data']));
        $this->assertSame('escalated', $result['data']['outcome']);
        $ticket = $this->getEntityManager()->find(Ticket::class, $result['data']['ticketId']);
        $this->assertSame('Support Bot: Escalate', $ticket->getSubject());
        $this->assertStringContainsString('&lt;human&gt;', (string) $ticket->getMessage());
        $this->assertSame((int) $user->getId(), (int) $ticket->getInsertUserId());

        $url = '/api/support-bot/trees/'.$id.'/conversations';
        $subjects = fn (string $query): array => array_column($this->send('GET', $url.$query)['data']['conversations'] ?? [], 'username');
        $this->assertSame(['sb_escalate'], $subjects(''));
        $this->assertSame(['sb_escalate'], $subjects('?outcome=escalated&keyword=human&startDate=2000-01-01&endDate=2999-01-01'));
        $this->assertSame([], $subjects('?outcome=resolved'));
        $this->assertSame([], $subjects('?keyword=nobody'));
        $this->assertSame([], $subjects('?startDate=2999-01-01'));
        $this->assertSame(400, $this->send('GET', $url.'?outcome=x')['status']);
        $this->assertSame(400, $this->send('GET', $url.'?startDate=soon')['status']);
        $detail = $this->send('GET', $url.'/'.$start['data']['conversationId']);
        $this->assertSame(200, $detail['status'], json_encode($detail['data']));
        $this->assertSame('escalated', $detail['data']['outcome']);
        $this->assertSame('Yes', $detail['data']['steps'][0]['selectedOptionLabel']);
    }

    public function testATreeTravelsAsJsonAndCsv(): void
    {
        $this->enable();
        [$project, $category] = $this->ticketCategory('Travel project', 'Travel category');
        $tree = $this->tree('Travel');
        $tree['defaultTicketProjectId'] = $project;
        $tree['nodes'][1]['options'][] = ['label' => 'Ticket', 'actionType' => 'escalate_ticket', 'ticketCategoryId' => $category];
        $id = $this->created($tree);

        $export = $this->send('GET', self::ADMIN_URL.'/'.$id.'/export');
        $this->assertSame(200, $export['status']);
        $this->assertSame('Travel project', $export['data']['tree']['defaultTicketProject']);
        $this->assertSame('n1', $export['data']['entryNode']);

        $imported = $this->import('tree.json', json_encode($export['data'], JSON_THROW_ON_ERROR));
        $this->assertSame(201, $imported['status'], json_encode($imported['data']));
        $this->assertSame($export['data'], $this->send('GET', self::ADMIN_URL.'/'.$imported['data']['id'].'/export')['data'], 'Nothing is lost on the way.');

        $csv = "tree_title,default_ticket_project,node_ref,node_content,option_label,option_action,option_target_ref,option_ticket_category\n"
            ."From CSV,Travel project,a,First,Go,goto_node,b,\n"
            ."From CSV,,b,Second,Help,escalate_ticket,,Travel category\n"
            ."From CSV,,b,Second,Done,end_conversation,,\n";
        $fromCsv = $this->import('tree.csv', $csv);
        $this->assertSame(201, $fromCsv['status'], json_encode($fromCsv['data']));
        $this->assertSame('From CSV', $fromCsv['data']['title']);

        $bad = [
            'not json' => ['x.json', '{'],
            'empty' => ['x.json', ' '],
            'scalar' => ['x.json', '"text"'],
            'missing column' => ['x.csv', "node_ref,node_content\na,b\n"],
            'no rows' => ['x.csv', "node_ref,node_content,option_label,option_action\n"],
            'no ref' => ['x.csv', "node_ref,node_content,option_label,option_action\n,c,l,end_conversation\n"],
            'unknown project' => ['x.json', '{"tree":{"title":"t","defaultTicketProject":"Nowhere"},"nodes":[]}'],
            'wrong type' => ['x.txt', 'hello'],
        ];
        foreach ($bad as $label => [$name, $contents]) {
            $this->assertSame(400, $this->import($name, $contents)['status'], $label);
        }
        $this->assertSame(400, $this->import(null, '')['status']);
    }

    /**
     * @return array<string, mixed>
     */
    private function tree(string $title): array
    {
        return [
            'title' => $title,
            'entryNodeRef' => 'start',
            'nodes' => [
                ['ref' => 'start', 'content' => 'Start', 'options' => [
                    ['label' => 'Next', 'actionType' => 'goto_node', 'targetRef' => 'second'],
                    ['label' => 'Read', 'actionType' => 'open_link', 'targetUrl' => '/faq'],
                ]],
                ['ref' => 'second', 'content' => 'Second', 'options' => [
                    ['label' => 'Done', 'actionType' => 'end_conversation', 'closingMessage' => 'Glad to help'],
                ]],
            ],
        ];
    }

    private function enable(): void
    {
        $this->setting('ticket.ticket_support_bot_enabled', 'true');
    }

    private function setting(string $name, string $value): void
    {
        self::getContainer()->get(SettingsManager::class)->updateSetting($name, $value);
    }

    /**
     * @return array{0: int, 1: int}
     */
    private function ticketCategory(string $projectTitle, string $categoryTitle): array
    {
        $em = $this->getEntityManager();
        $admin = $this->getAdmin();
        $project = (new TicketProject())
            ->setTitle($projectTitle)
            ->setDescription('')
            ->setOtherArea(0)
            ->setInsertUserId((int) $admin->getId())
            ->setInsertDateTime(new DateTime())
        ;
        $em->persist($project);
        $category = (new TicketCategory())
            ->setTitle($categoryTitle)
            ->setDescription('')
            ->setTotalTickets(0)
            ->setCourseRequired(false)
            ->setProject($project)
            ->setInsertUserId((int) $admin->getId())
            ->setInsertDateTime(new DateTime())
        ;
        $em->persist($category);
        $em->flush();

        return [(int) $project->getId(), (int) $category->getId()];
    }

    /**
     * @param array<string, mixed>|null $body
     *
     * @return Result
     */
    private function send(string $method, string $url, ?array $body = null, ?User $user = null): array
    {
        $options = [];
        if ('GET' !== $method && 'DELETE' !== $method) {
            $type = str_starts_with($url, self::ADMIN_URL) ? 'application/json' : 'application/ld+json';
            $options = ['headers' => ['Content-Type' => $type], 'body' => json_encode((object) ($body ?? []), JSON_THROW_ON_ERROR)];
        }
        $response = $this->createClientWithCredentials($this->getUserTokenFromUser($user ?? $this->getAdmin()))->request($method, $url, $options);
        $status = $response->getStatusCode();

        return ['status' => $status, 'data' => json_decode($response->getContent(false), true) ?? []];
    }

    /**
     * @return Result
     */
    private function advance(User $user, int $conversation, int $option): array
    {
        return $this->send('POST', '/api/support-bot/runtime/'.$conversation.'/advance', ['optionId' => $option], $user);
    }

    /**
     * @param array<string, mixed> $tree
     */
    private function created(array $tree): int
    {
        $result = $this->send('POST', self::ADMIN_URL, $tree);
        $this->assertSame(201, $result['status'], json_encode($result['data']));

        return $result['data']['id'];
    }

    /**
     * @param array<string, mixed> $tree
     */
    private function publish(array $tree): int
    {
        $id = $this->created($tree);
        $result = $this->send('POST', self::ADMIN_URL.'/'.$id.'/publish');
        $this->assertSame(200, $result['status'], json_encode($result['data']));

        return $id;
    }

    /**
     * @return Result
     */
    private function import(?string $name, string $contents): array
    {
        $files = [];
        if (null !== $name) {
            $path = tempnam(sys_get_temp_dir(), 'bot');
            file_put_contents($path, $contents);
            $files['file'] = new UploadedFile($path, $name, null, null, true);
        }
        $response = $this->createClientWithCredentials($this->getUserTokenFromUser($this->getAdmin()))->request(
            'POST',
            self::ADMIN_URL.'/import',
            ['headers' => ['Content-Type' => 'multipart/form-data'], 'extra' => ['parameters' => [], 'files' => $files]],
        );
        $status = $response->getStatusCode();

        return ['status' => $status, 'data' => json_decode($response->getContent(false), true) ?? []];
    }
}
