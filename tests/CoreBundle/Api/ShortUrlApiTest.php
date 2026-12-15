<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Api;

use Chamilo\CoreBundle\Entity\AccessUrl;
use Chamilo\CoreBundle\Entity\ShortUrl;
use Chamilo\CoreBundle\Repository\Node\AccessUrlRepository;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;
use DateTimeImmutable;
use Symfony\Component\HttpFoundation\Response;

final class ShortUrlApiTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    public function testAdminCreatesLinkWithoutExposingDestinationInResponse(): void
    {
        $admin = $this->createUser('short_url_admin', '', '', 'ROLE_ADMIN');
        $target = '/course/13/home?sid=4&gid=0#top';
        $response = $this->createClientWithCredentials($this->getUserTokenFromUser($admin))
            ->request('POST', '/api/short_urls', ['json' => ['url' => $target, 'expiresInSeconds' => 3600]])
        ;
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $data = $response->toArray();
        self::assertMatchesRegularExpression('/^[a-f0-9]{32}$/', $data['code']);
        self::assertStringEndsWith('/s/'.$data['code'], $data['shortUrl']);
        self::assertArrayNotHasKey('originalLink', $data);
        self::assertArrayNotHasKey('url', $data);
        self::assertNotNull($data['expiresAt']);

        $em = $this->getEntityManager();
        $em->clear();
        $link = $em->getRepository(ShortUrl::class)->findOneBy(['code' => $data['code']]);
        self::assertInstanceOf(ShortUrl::class, $link);
        self::assertSame($target, $link->getOriginalLink());
        self::assertNull($link->getAccessedAt());
        self::assertSame(3600, $link->getExpiresAt()->getTimestamp() - $link->getCreatedAt()->getTimestamp());
    }

    public function testStudentCannotCreateLinks(): void
    {
        $student = $this->createUser('short_url_student', '', '', 'ROLE_STUDENT');
        $student->setStatus(5);
        $this->getEntityManager()->flush();
        $this->createClientWithCredentials($this->getUserTokenFromUser($student))
            ->request('POST', '/api/short_urls', ['json' => ['url' => '/']])
        ;
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
    }

    public function testClientCannotChooseTheCodeOrPortal(): void
    {
        $admin = $this->createUser('short_url_mass_assignment', '', '', 'ROLE_ADMIN');
        $this->createClientWithCredentials($this->getUserTokenFromUser($admin))
            ->request('POST', '/api/short_urls', ['json' => [
                'url' => '/',
                'code' => str_repeat('a', 32),
                'accessUrl' => '/api/access_urls/2',
            ]])
        ;
        self::assertResponseStatusCodeSame(Response::HTTP_BAD_REQUEST);
    }

    public function testLinkCanBeCreatedWithoutExpiration(): void
    {
        $admin = $this->createUser('short_url_no_expiry', '', '', 'ROLE_ADMIN');
        $response = $this->createClientWithCredentials($this->getUserTokenFromUser($admin))
            ->request('POST', '/api/short_urls', ['json' => ['url' => '/']])
        ;
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $data = $response->toArray();
        $em = $this->getEntityManager();
        $em->clear();
        self::assertNull($em->getRepository(ShortUrl::class)->findOneBy(['code' => $data['code']])->getExpiresAt());
    }

    public function testExternalDestinationIsRejected(): void
    {
        $admin = $this->createUser('short_url_external', '', '', 'ROLE_ADMIN');
        $this->createClientWithCredentials($this->getUserTokenFromUser($admin))
            ->request('POST', '/api/short_urls', ['json' => ['url' => 'https://other.example/']])
        ;
        self::assertResponseStatusCodeSame(Response::HTTP_BAD_REQUEST);
    }

    public function testAnonymousVisitorCanResolveAndRecordLastAccess(): void
    {
        $link = $this->seedLink($this->getAccessUrl(), null);
        $code = $link->getCode();
        $response = self::createClient()->request('GET', '/s/'.$code);
        self::assertResponseStatusCodeSame(Response::HTTP_FOUND);
        self::assertSame(['/course/13/home?sid=4&gid=0#top'], $response->getHeaders(false)['location']);
        self::assertStringContainsString('no-store', implode(',', $response->getHeaders(false)['cache-control']));

        $em = $this->getEntityManager();
        $em->clear();
        self::assertNotNull($em->getRepository(ShortUrl::class)->findOneBy(['code' => $code])->getAccessedAt());
    }

    public function testHeadDoesNotRecordAnAccess(): void
    {
        $code = $this->seedLink($this->getAccessUrl(), null)->getCode();
        self::createClient()->request('HEAD', '/s/'.$code);
        self::assertResponseStatusCodeSame(Response::HTTP_FOUND);
        $em = $this->getEntityManager();
        $em->clear();
        self::assertNull($em->getRepository(ShortUrl::class)->findOneBy(['code' => $code])->getAccessedAt());
    }

    public function testExpiredLinkDoesNotRedirect(): void
    {
        $link = $this->seedLink($this->getAccessUrl(), new DateTimeImmutable('-1 second'));
        $response = self::createClient()->request('GET', '/s/'.$link->getCode());
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
        self::assertArrayNotHasKey('location', $response->getHeaders(false));
    }

    public function testForeignPortalLinkDoesNotRedirect(): void
    {
        $other = (new AccessUrl())
            ->setUrl('https://short-url-other-'.uniqid().'.example.org/')
            ->setActive(1)
            ->setCreator($this->getAdmin())
        ;
        self::getContainer()->get(AccessUrlRepository::class)->create($other);
        $link = $this->seedLink($other, null);
        $response = self::createClient()->request('GET', '/s/'.$link->getCode());
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
        self::assertArrayNotHasKey('location', $response->getHeaders(false));
    }

    public function testUnknownLinkDoesNotRedirect(): void
    {
        $response = self::createClient()->request('GET', '/s/'.bin2hex(random_bytes(16)));
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
        self::assertArrayNotHasKey('location', $response->getHeaders(false));
    }

    private function seedLink(AccessUrl $portal, ?DateTimeImmutable $expiresAt): ShortUrl
    {
        $link = new ShortUrl($portal, '/course/13/home?sid=4&gid=0#top', new DateTimeImmutable('-2 seconds'), $expiresAt);
        $em = $this->getEntityManager();
        $em->persist($link);
        $em->flush();

        return $link;
    }
}
