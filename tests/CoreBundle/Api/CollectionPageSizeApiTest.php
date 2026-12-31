<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Api;

use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;

/**
 * A client chooses the size of a page, but it must not be able to load a whole table with one request.
 */
final class CollectionPageSizeApiTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    private const int MAXIMUM = 500;

    public function testAPageIsNotLargerThanTheMaximum(): void
    {
        $connection = $this->getEntityManager()->getConnection();
        $row = [
            'title' => 'Page size',
            'content' => 'Page size',
            'slug' => 'page-size',
            'enabled' => 1,
            'position' => 1,
            'locale' => 'en_US',
            'category_id' => (int) $connection->fetchOne('SELECT MIN(id) FROM page_category'),
            'access_url_id' => $this->getAccessUrl()->getId(),
            'creator_id' => $this->getAdmin()->getId(),
            'created_at' => '2026-01-01 00:00:00',
            'updated_at' => '2026-01-01 00:00:00',
        ];
        for ($i = 0; $i <= self::MAXIMUM; $i++) {
            $connection->insert('page', $row);
        }

        $this->assertCount(100, $this->listPages('itemsPerPage=100'));
        $this->assertCount(self::MAXIMUM, $this->listPages('itemsPerPage='.self::MAXIMUM));
        $this->assertCount(self::MAXIMUM, $this->listPages('itemsPerPage=100000'));
        $this->assertCount(30, $this->listPages('pagination=false'));
    }

    /**
     * @return array<int, mixed>
     */
    private function listPages(string $query): array
    {
        $response = $this->createClientWithCredentials($this->getUserToken())->request('GET', '/api/pages?'.$query);
        $this->assertResponseIsSuccessful();

        return $response->toArray()['hydra:member'];
    }
}
