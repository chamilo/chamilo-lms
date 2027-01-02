<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Api;

use Chamilo\CoreBundle\Entity\Message;
use Chamilo\CoreBundle\Entity\MessageRelUser;
use Chamilo\CoreBundle\Entity\SocialPost;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\CourseBundle\Entity\CBlog;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;

/**
 * The editors of these contents set enable-image-map to false, because no reader gets the image map.
 * If one of these tests fails, the content keeps the map now: give the button back to its editor.
 */
final class ImageMapContentApiTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    private const string HTML = '<p>Before</p><p><img src="/a.png" alt="Zones" usemap="#m1" /></p>'
        .'<map id="m1" name="m1"><area shape="rect" coords="1,1,9,9" href="/b" alt="Zone" /></map>';

    public function testMessageReceiverGetsNoImageMap(): void
    {
        self::getContainer()->get(SettingsManager::class)
            ->updateSetting('mail.mailer_from_email', 'noreply@example.com')
        ;
        $admin = $this->getAdmin();
        $receiver = $this->createUser('map_receiver');

        $iri = $this->post('/api/messages', [
            'title' => 'Map',
            'content' => self::HTML,
            'msgType' => Message::MESSAGE_TYPE_INBOX,
            'sender' => '/api/users/'.$admin->getId(),
            'receivers' => [
                ['receiver' => '/api/users/'.$receiver->getId(), 'receiverType' => MessageRelUser::TYPE_TO],
            ],
        ]);

        $response = $this->createClientWithCredentials($this->getUserTokenFromUser($receiver))->request('GET', $iri);

        $this->assertResponseIsSuccessful();
        $this->assertImageWithoutMap($response->toArray()['content']);
    }

    public function testCalendarEventHasNoImageMap(): void
    {
        $iri = $this->post('/api/c_calendar_events', [
            'allDay' => false,
            'collective' => false,
            'title' => 'Map',
            'content' => self::HTML,
            'startDate' => '2040-06-30 11:00:00',
            'endDate' => '2040-06-30 15:00:00',
            'parentResourceNode' => $this->getAdmin()->getResourceNode()->getId(),
        ]);

        $response = $this->createClientWithCredentials($this->getUserToken())->request('GET', $iri);

        $this->assertResponseIsSuccessful();
        $this->assertImageWithoutMap($response->toArray()['content']);
    }

    public function testSocialPostHasNoImageMap(): void
    {
        $iri = $this->post('/api/social_posts', [
            'content' => self::HTML,
            'type' => SocialPost::TYPE_WALL_POST,
            'sender' => '/api/users/'.$this->getAdmin()->getId(),
        ]);

        $response = $this->createClientWithCredentials($this->getUserToken())->request('GET', $iri);

        $this->assertResponseIsSuccessful();
        $this->assertImageWithoutMap($response->toArray()['content']);
    }

    public function testBlogPostHasNoImageMapAfterItsCreationAndItsEdition(): void
    {
        $course = $this->createCourse('Image map blog');
        $blog = (new CBlog())
            ->setTitle('Blog')
            ->setBlogSubtitle('Subtitle')
            ->setParent($course)
            ->setCreator($this->getAdmin())
            ->addCourseLink($course)
        ;
        $em = $this->getEntityManager();
        $em->persist($blog);
        $em->flush();

        $client = $this->createClientWithCredentials($this->getUserToken());
        $query = '?cid='.$course->getId();
        $client->request('POST', '/api/c_blog_posts'.$query, [
            // The action reads multipart form fields, not a JSON body.
            'headers' => ['Content-Type' => 'multipart/form-data'],
            'extra' => ['parameters' => [
                'title' => 'Map',
                'fullText' => self::HTML,
                'blog' => '/api/c_blogs/'.$blog->getIid(),
            ]],
        ]);
        $this->assertResponseIsSuccessful();

        $list = '/api/c_blog_posts'.$query.'&blog='.$blog->getIid();
        $post = $client->request('GET', $list)->toArray()['hydra:member'][0];
        $this->assertImageWithoutMap($post['fullText']);

        $client->request('PATCH', $post['@id'].$query, [
            'headers' => ['Content-Type' => 'application/merge-patch+json'],
            'json' => ['fullText' => self::HTML],
        ]);
        $this->assertResponseIsSuccessful();

        $post = $client->request('GET', $list)->toArray()['hydra:member'][0];
        $this->assertImageWithoutMap($post['fullText']);
    }

    /**
     * Creates the content as the administrator, the most trusted author, and returns its IRI.
     *
     * @param array<string, mixed> $data
     */
    private function post(string $url, array $data): string
    {
        $response = $this->createClientWithCredentials($this->getUserToken())->request('POST', $url, ['json' => $data]);

        $this->assertResponseIsSuccessful();

        return $response->toArray()['@id'];
    }

    private function assertImageWithoutMap(string $html): void
    {
        $this->assertStringContainsString('<p>Before</p>', $html);
        $this->assertStringContainsString('<img', $html);
        $this->assertStringNotContainsString('usemap', $html);
        $this->assertStringNotContainsString('<map', $html);
        $this->assertStringNotContainsString('<area', $html);
    }
}
