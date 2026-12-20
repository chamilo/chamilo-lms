<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Controller\Admin;

use Chamilo\CoreBundle\Entity\AccessUrl;
use Chamilo\CoreBundle\Entity\Sequence;
use Chamilo\CoreBundle\Entity\SequenceResource;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Repository\Node\AccessUrlRepository;
use Chamilo\Tests\ChamiloTestTrait;
use Fhaculty\Graph\Graph;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

use const JSON_THROW_ON_ERROR;
use const PHP_URL_HOST;
use const PHP_URL_SCHEME;

final class ResourceSequenceControllerTest extends WebTestCase
{
    use ChamiloTestTrait;

    public function testExistingSequenceCanBeEditedWithoutChangingOtherRequirements(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $portal = $this->getAccessUrl();
        $em = $this->getEntityManager();
        $db = $em->getConnection();
        $suffix = bin2hex(random_bytes(4));
        $server = ['HTTP_ACCEPT' => 'application/json', 'HTTP_SEC_FETCH_SITE' => 'same-origin', 'CONTENT_TYPE' => 'application/json'];
        if (parse_url($portal->getUrl(), PHP_URL_HOST)) {
            $server['HTTP_HOST'] = parse_url($portal->getUrl(), PHP_URL_HOST);
            if ('https' === parse_url($portal->getUrl(), PHP_URL_SCHEME)) {
                $server['HTTPS'] = 'on';
            }
        }
        $db->beginTransaction();

        try {
            $admin = $this->getAdmin();
            $global = $admin->isSuperAdmin() ? $admin : $this->createUser('qa05seqglobal'.$suffix, '', '', 'ROLE_GLOBAL_ADMIN');
            $localAdmin = $this->createUser('qa05seqadmin'.$suffix, '', '', 'ROLE_ADMIN');
            $student = $this->createUser('qa05seqstudent'.$suffix, '', '', 'ROLE_STUDENT');
            $a = $this->createSession('QA05 sequence A '.$suffix);
            $b = $this->createSession('QA05 sequence B '.$suffix);
            $c = $this->createSession('QA05 sequence C '.$suffix);
            $courseA = $this->createCourse('QA05 sequence course A '.$suffix);
            $courseB = $this->createCourse('QA05 sequence course B '.$suffix);
            $foreignPortal = (new AccessUrl())->setUrl('https://qa05-sequence-'.$suffix.'.example.org/')->setActive(1)->setCreator($admin)->setSuperior($portal);
            self::getContainer()->get(AccessUrlRepository::class)->create($foreignPortal);
            $foreign = (new Session())->setTitle('QA05 foreign sequence '.$suffix)->addAccessUrl($foreignPortal);
            $em->persist($foreign);
            $em->flush();
            $aId = (int) $a->getId();
            $bId = (int) $b->getId();
            $cId = (int) $c->getId();
            $foreignId = (int) $foreign->getId();
            // Create a graph in the exact format consumed by the existing repositories.
            $graph = new Graph();
            $first = $graph->createVertex($aId);
            $second = $graph->createVertex($bId);
            $first->createEdgeTo($second);
            $sequence = (new Sequence())->setTitle('QA05 legacy sequence '.$suffix)->setGraphAndSerialize($graph);
            $em->persist($sequence);
            foreach ([$aId, $bId] as $id) {
                $em->persist((new SequenceResource())->setSequence($sequence)->setResourceId($id)->setType(SequenceResource::SESSION_TYPE));
            }
            $em->flush();
            $sequenceId = (int) $sequence->getId();
            $request = static function (string $method, string $path, ?array $payload = null, array $headers = []) use ($client, $server): array {
                $client->request($method, $path.'?cid=0&sid=0&gid=0', [], [], array_replace($server, $headers), null === $payload ? null : json_encode($payload, JSON_THROW_ON_ERROR));

                return json_decode((string) $client->getResponse()->getContent(), true) ?? [];
            };
            $base = '/admin/resource-sequence-data/2';
            $courses = '/admin/resource-sequence-data/1';
            $client->loginUser($global);
            $list = $request('GET', $base);
            self::assertResponseIsSuccessful();
            self::assertContains($sequenceId, array_column($list['items'], 'value'));
            self::assertNotContains($foreignId, array_column($list['resources'], 'value'));
            $initial = $request('GET', $base.'/'.$sequenceId);
            self::assertResponseIsSuccessful();
            self::assertSame([[$aId, $bId]], $initial['edges']);
            $request('GET', $courses.'/'.$sequenceId);
            self::assertResponseStatusCodeSame(404);
            $payload = array_replace($initial, ['nodes' => [$aId, $bId, $cId], 'edges' => [[$aId, $bId], [$bId, $cId]]]);
            $request('POST', $base.'/'.$sequenceId, array_replace($payload, ['edges' => [[$aId, $bId], [$bId, $cId], [$cId, $aId]]]));
            self::assertResponseStatusCodeSame(422);
            $request('POST', $base.'/'.$sequenceId, array_replace($payload, ['nodes' => [$aId, $bId, $foreignId], 'edges' => [[$aId, $foreignId]]]));
            self::assertResponseStatusCodeSame(422);
            $request('POST', $base.'/'.$sequenceId, $payload, ['HTTP_SEC_FETCH_SITE' => 'cross-site']);
            self::assertResponseStatusCodeSame(403);
            $unchanged = $request('GET', $base.'/'.$sequenceId);
            self::assertSame($initial, $unchanged);
            $request('POST', $base.'/'.$sequenceId, $payload);
            self::assertResponseIsSuccessful();
            $updated = $request('GET', $base.'/'.$sequenceId);
            self::assertResponseIsSuccessful();
            self::assertCount(2, $updated['edges']);
            $repo = $em->getRepository(SequenceResource::class);
            $requirements = $repo->getRequirements($cId, SequenceResource::SESSION_TYPE);
            self::assertArrayHasKey($sequenceId, $requirements);
            self::assertSame([$bId], array_keys($requirements[$sequenceId]['requirements']));
            $request('POST', $base.'/'.$sequenceId, $payload);
            self::assertResponseStatusCodeSame(409);
            // Remove only A -> B; B -> C must remain, with its original orientation.
            $request('POST', $base.'/'.$sequenceId, array_replace($updated, ['nodes' => [$bId, $cId], 'edges' => [[$bId, $cId]]]));
            self::assertResponseIsSuccessful();
            $reduced = $request('GET', $base.'/'.$sequenceId);
            self::assertSame([[$bId, $cId]], $reduced['edges']);
            self::assertSame(0, (int) $db->fetchOne('SELECT COUNT(*) FROM sequence_resource WHERE sequence_id = ? AND resource_id = ?', [$sequenceId, $aId]));
            $coursePayload = ['title' => 'QA05 courses '.$suffix, 'nodes' => [(int) $courseA->getId(), (int) $courseB->getId()], 'edges' => [[(int) $courseA->getId(), (int) $courseB->getId()]]];
            $created = $request('POST', $courses.'/0', $coursePayload);
            self::assertResponseStatusCodeSame(201);
            $courseId = (int) $created['id'];
            $courseState = $request('GET', $courses.'/'.$courseId);
            self::assertSame($coursePayload['edges'], $courseState['edges']);
            $request('GET', $base.'/'.$courseId);
            self::assertResponseStatusCodeSame(404);
            foreach ([$localAdmin, $student] as $user) {
                $client->loginUser($user);
                $request('GET', $base);
                self::assertResponseStatusCodeSame(403);
                $request('POST', $base.'/'.$sequenceId.'/delete', ['revision' => $reduced['revision'], 'confirmed' => true]);
                self::assertResponseStatusCodeSame(403);
            }
            $client->loginUser($global);
            $request('POST', $base.'/'.$sequenceId.'/delete', ['revision' => $reduced['revision']]);
            self::assertResponseStatusCodeSame(422);
            $request('POST', $base.'/'.$sequenceId.'/delete', ['revision' => $reduced['revision'], 'confirmed' => true]);
            self::assertResponseIsSuccessful();
            self::assertSame(0, (int) $db->fetchOne('SELECT COUNT(*) FROM sequence_resource WHERE sequence_id = ?', [$sequenceId]));
            self::assertSame(0, (int) $db->fetchOne('SELECT COUNT(*) FROM sequence WHERE id = ?', [$sequenceId]));
            self::assertSame(2, (int) $db->fetchOne('SELECT COUNT(*) FROM sequence_resource WHERE sequence_id = ?', [$courseId]));
            self::assertSame(1, (int) $db->fetchOne('SELECT COUNT(*) FROM session WHERE id = ?', [$cId]));
        } finally {
            if ($db->isTransactionActive()) {
                $db->rollBack();
            }
        }
    }
}
