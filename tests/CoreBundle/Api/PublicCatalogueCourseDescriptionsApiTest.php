<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Api;

use Chamilo\CoreBundle\Entity\ResourceLink;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\CourseBundle\Entity\CCourseDescription;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;

/**
 * /api/public_courses answers anonymous visitors when the catalogue is published, and carries the
 * descriptions of each course: only the published ones may be in it.
 */
final class PublicCatalogueCourseDescriptionsApiTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    public function testAnonymousCatalogueListsOnlyThePublishedDescriptions(): void
    {
        self::getContainer()->get(SettingsManager::class)->updateSetting('catalog.course_catalog_published', 'true');

        $title = 'PubCat desc '.bin2hex(random_bytes(3));
        $course = $this->createCourse($title);
        $em = $this->getEntityManager();

        foreach ([
            'PubCatPublishedMarker' => ResourceLink::VISIBILITY_PUBLISHED,
            'PubCatDraftMarker' => ResourceLink::VISIBILITY_DRAFT,
            'PubCatPendingMarker' => ResourceLink::VISIBILITY_PENDING,
        ] as $marker => $visibility) {
            $item = (new CCourseDescription())
                ->setTitle($marker)
                ->setContent('<p>body of '.$marker.'</p>')
                ->setDescriptionType(CCourseDescription::TYPE_DESCRIPTION)
                ->setProgress(0)
                ->setParent($course)
                ->setCreator($this->getUser('admin'))
                ->addCourseLink($course, null, null, $visibility)
            ;
            $em->persist($item);
        }
        $em->flush();
        $courseId = $course->getId();

        $client = self::createClient();
        $data = $client->request('GET', '/api/public_courses', ['query' => ['title' => $title]])->toArray();
        $this->assertResponseIsSuccessful();

        $members = $data['hydra:member'] ?? $data['member'] ?? [];
        $found = array_values(array_filter(
            $members,
            static fn (array $member): bool => '/api/courses/'.$courseId === ($member['@id'] ?? '')
        ));
        $this->assertCount(1, $found, 'The test course must be in the public catalogue.');

        $descriptions = json_encode($found[0]['catalogueDescriptions'] ?? []);
        $this->assertStringContainsString('PubCatPublishedMarker', $descriptions);
        $this->assertStringNotContainsString('PubCatDraftMarker', $descriptions);
        $this->assertStringNotContainsString('PubCatPendingMarker', $descriptions);
    }
}
