<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\State;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\ResourceLink;
use Chamilo\CoreBundle\Entity\Tool;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CourseBundle\Entity\CTool;
use Chamilo\Tests\ChamiloTestTrait;
use Doctrine\ORM\EntityManagerInterface;
use JsonException;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

use const JSON_THROW_ON_ERROR;

final class CToolStateProviderTest extends WebTestCase
{
    use ChamiloTestTrait;

    /**
     * A ROLE_GLOBAL_ADMIN inherits ROLE_ADMIN through Symfony's role hierarchy,
     * but User::hasRole()/User::isAdmin() only inspect the user's literal roles.
     *
     * A draft course tool must therefore remain in /api/c_tools for a global
     * administrator so the course-home visibility control can publish it again.
     *
     * @throws JsonException
     */
    public function testGlobalAdminReceivesDraftCourseTool(): void
    {
        $client = self::createClient();

        $course = $this->createCourse('Global admin course tool visibility');
        self::assertNotNull($course);

        $globalAdmin = $this->createUser(
            'ctool_global_admin',
            '',
            '',
            'ROLE_GLOBAL_ADMIN'
        );
        self::assertNotNull($globalAdmin);
        self::assertTrue($globalAdmin->hasRole('ROLE_GLOBAL_ADMIN'));
        self::assertFalse($globalAdmin->hasRole('ROLE_ADMIN'));

        $documentTool = null;

        foreach ($course->getTools() as $courseTool) {
            if (
                $courseTool instanceof CTool
                && 'document' === $courseTool->getTool()->getTitle()
            ) {
                $documentTool = $courseTool;

                break;
            }
        }

        self::assertInstanceOf(CTool::class, $documentTool);

        $resourceNode = $documentTool->getResourceNode();
        self::assertNotNull($resourceNode);

        $courseLink = null;

        foreach ($resourceNode->getResourceLinks() as $resourceLink) {
            if (
                $resourceLink instanceof ResourceLink
                && $resourceLink->getCourse()?->getId() === $course->getId()
                && null === $resourceLink->getSession()
            ) {
                $courseLink = $resourceLink;

                break;
            }
        }

        self::assertInstanceOf(ResourceLink::class, $courseLink);

        $courseLink->setVisibility(ResourceLink::VISIBILITY_DRAFT);

        /** @var EntityManagerInterface $entityManager */
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->flush();

        $client->loginUser($globalAdmin);
        $client->request(
            'GET',
            '/api/c_tools?cid='.$course->getId().'&sid=0',
            [],
            [],
            ['HTTP_ACCEPT' => 'application/ld+json']
        );

        self::assertResponseIsSuccessful();

        $data = json_decode(
            (string) $client->getResponse()->getContent(),
            true,
            512,
            JSON_THROW_ON_ERROR
        );

        $document = null;

        foreach ($data['hydra:member'] ?? $data['member'] ?? [] as $courseTool) {
            if ('document' === ($courseTool['tool']['title'] ?? null)) {
                $document = $courseTool;

                break;
            }
        }

        self::assertNotNull(
            $document,
            'A ROLE_GLOBAL_ADMIN must receive draft course tools so they can be made visible again.'
        );
        self::assertFalse($document['visibility']);
    }

    /**
     * The course home shows every tool at once and never asks for a second page, so the tools
     * after the default page size of the API must not disappear.
     *
     * @throws JsonException
     */
    public function testAllTheCourseToolsAreReturnedWhenThereAreMoreThanOnePage(): void
    {
        $client = self::createClient();
        $course = $this->createCourse('Course with many tools');
        $admin = $this->getAdmin();
        $client->loginUser($admin);

        $expected = $this->getToolTitles($client, (int) $course->getId());
        self::assertNotEmpty($expected);

        /** @var EntityManagerInterface $entityManager */
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $course = $entityManager->find(Course::class, $course->getId());
        $documentTool = $entityManager->getRepository(Tool::class)->findOneBy(['title' => 'document']);

        // Repeated rows are shown once, but they fill the first page of the query.
        for ($i = 0; $i < 30; $i++) {
            $courseTool = (new CTool())
                ->setTool($documentTool)
                ->setTitle('document')
                ->setPosition(0)
                ->setParent($course)
                ->setCreator($entityManager->getReference(User::class, $admin->getId()))
                ->addCourseLink($course)
            ;
            $course->addTool($courseTool);
            $entityManager->persist($courseTool);
        }
        $entityManager->flush();

        self::assertEqualsCanonicalizing($expected, $this->getToolTitles($client, (int) $course->getId()));
    }

    /**
     * @return list<string>
     *
     * @throws JsonException
     */
    private function getToolTitles(KernelBrowser $client, int $courseId): array
    {
        $client->request(
            'GET',
            '/api/c_tools?cid='.$courseId.'&sid=0&order[position]=asc',
            [],
            [],
            ['HTTP_ACCEPT' => 'application/ld+json']
        );
        self::assertResponseIsSuccessful();

        $data = json_decode((string) $client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);

        return array_map(
            static fn (array $courseTool): string => $courseTool['tool']['title'],
            $data['hydra:member']
        );
    }
}
