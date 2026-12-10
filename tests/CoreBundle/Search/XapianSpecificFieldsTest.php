<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Search;

use Chamilo\CoreBundle\Search\Xapian\SearchIndexPathResolver;
use Chamilo\CoreBundle\Search\Xapian\XapianIndexService;
use Chamilo\CoreBundle\Search\Xapian\XapianSearchService;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use XapianDatabase;
use XapianWritableDatabase;

final class XapianSpecificFieldsTest extends TestCase
{
    public function testSpecificFieldMatchesPlainAndPrefixedQueries(): void
    {
        if (!class_exists(XapianWritableDatabase::class) || !class_exists(XapianDatabase::class)) {
            self::markTestSkipped('Xapian PHP bindings are not loaded.');
        }

        $directory = sys_get_temp_dir().'/chamilo-xapian-test-'.bin2hex(random_bytes(8));
        $resolver = new SearchIndexPathResolver($directory);
        $indexer = new XapianIndexService($resolver, $this->createMock(EntityManagerInterface::class));
        $connection = $this->createMock(Connection::class);
        $connection->method('fetchAllAssociative')->willReturn([['code' => 'k'], ['code' => 't']]);
        $search = new XapianSearchService($resolver, $connection);

        try {
            $id = $indexer->indexDocument(['title' => 'Ordinary document', 'content' => 'Example content'], [], 'en', ['K' => 'quartzkeyword']);
            $indexer->indexDocument(['title' => 'Unrelated document'], [], 'en', ['k' => 'otherkeyword']);

            foreach (['quartzkeyword', 'k:quartzkeyword'] as $query) {
                $results = $search->search($query, extra: ['language' => 'en']);
                self::assertSame(1, $results['count']);
                self::assertSame($id, $results['results'][0]['doc_id']);
            }
            self::assertSame(0, $search->search('t:quartzkeyword', extra: ['language' => 'en'])['count']);
        } finally {
            (new Filesystem())->remove($directory);
        }
    }

    public function testInventoryAndMatchesUsePhysicalDocumentsAndSelectedIds(): void
    {
        if (!class_exists(XapianWritableDatabase::class) || !class_exists(XapianDatabase::class)) {
            self::markTestSkipped('Xapian PHP bindings are not loaded.');
        }

        $directory = sys_get_temp_dir().'/chamilo-xapian-scope-test-'.bin2hex(random_bytes(8));
        $resolver = new SearchIndexPathResolver($directory);
        $indexer = new XapianIndexService($resolver, $this->createMock(EntityManagerInterface::class));
        $connection = $this->createMock(Connection::class);
        $connection->method('fetchAllAssociative')->willReturn([]);
        $search = new XapianSearchService($resolver, $connection);

        try {
            $local = $indexer->indexDocument(['title' => 'quartzkeyword', 'resource_node_id' => '11', 'content' => 'Local content']);
            $foreign = $indexer->indexDocument(['title' => 'quartzkeyword', 'resource_node_id' => '12', 'content' => 'Foreign content']);
            $other = $indexer->indexDocument(['title' => 'differentkeyword', 'resource_node_id' => '13']);
            $deleted = $indexer->indexDocument(['title' => 'quartzkeyword', 'resource_node_id' => '14']);
            $indexer->deleteDocument($deleted);
            $allIds = [];
            $scan = $search->scanIndexAndMatches('quartzkeyword', ['language' => 'en'], static function (iterable $batches) use ($local, $other, &$allIds): array {
                $selected = [];
                foreach ($batches as $batch) {
                    foreach ($batch as $hit) {
                        $allIds[] = $hit['doc_id'];
                        self::assertArrayNotHasKey('content', $hit['data']);
                        if (\in_array($hit['doc_id'], [$local, $other], true)) {
                            $selected[$hit['doc_id']] = (int) $hit['data']['resource_node_id'];
                        }
                    }
                }

                return $selected;
            });
            self::assertEqualsCanonicalizing([$local, $foreign, $other], $allIds);
            self::assertEquals([$local => 11, $other => 13], $scan['inventory']);
            $matches = [];
            foreach ($scan['matches'] as $batch) {
                $matches = array_merge($matches, $batch);
            }
            self::assertSame([$local], array_column($matches, 'doc_id'));
            self::assertSame('Local content', $matches[0]['data']['content']);
            $empty = $search->scanIndexAndMatches('quartzkeyword', [], static fn (iterable $batches): array => []);
            self::assertSame([], iterator_to_array($empty['matches']));
        } finally {
            (new Filesystem())->remove($directory);
        }
    }
}
