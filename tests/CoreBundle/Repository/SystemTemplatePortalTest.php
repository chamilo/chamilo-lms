<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Repository;

use Chamilo\CoreBundle\Controller\Admin\TemplateAdministrationController;
use Chamilo\CoreBundle\DataFixtures\SystemTemplateFixtures;
use Chamilo\CoreBundle\Entity\AccessUrl;
use Chamilo\CoreBundle\Entity\Asset;
use Chamilo\CoreBundle\Entity\MailTemplate;
use Chamilo\CoreBundle\Entity\SystemTemplate;
use Chamilo\CoreBundle\Entity\SystemTemplatePortal;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CoreBundle\Repository\AssetRepository;
use Chamilo\CoreBundle\Repository\Node\AccessUrlRepository;
use Chamilo\CoreBundle\Repository\SystemTemplateRepository;
use Chamilo\Tests\ChamiloTestTrait;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

use const JSON_THROW_ON_ERROR;
use const PHP_URL_PATH;

final class SystemTemplatePortalTest extends KernelTestCase
{
    use ChamiloTestTrait;

    private AccessUrl $root;
    private AccessUrl $child;
    private User $globalAdmin;
    private User $childAdmin;
    private User $rootLearner;
    private SystemTemplate $shared;
    private SystemTemplate $rootTemplate;
    private SystemTemplate $childTemplate;
    private SystemTemplate $childFrench;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        Container::setContainer($container);
        Container::setLegacyServices($container);
        Container::setSession(new Session(new MockArraySessionStorage()));
        $this->root = $this->getAccessUrl();
        $this->child = (new AccessUrl())
            ->setUrl('https://b30-'.bin2hex(random_bytes(5)).'.example.org/')
            ->setActive(1)
            ->setCreator($this->getAdmin())
            ->setSuperior($this->root)
        ;
        $container->get(AccessUrlRepository::class)->create($this->child);
        $suffix = bin2hex(random_bytes(4));
        $this->globalAdmin = $this->createUser('b30_global_'.$suffix, '', '', 'ROLE_GLOBAL_ADMIN');
        $this->childAdmin = $this->createUser('b30_child_'.$suffix, '', '', 'ROLE_ADMIN');
        $this->rootLearner = $this->createUser('b30_reader_'.$suffix, '', '', 'ROLE_STUDENT');
        $this->childAdmin->getPortals()->clear();
        $this->child->addUser($this->childAdmin);
        $this->getEntityManager()->flush();

        $this->shared = $this->createTemplate('B30 shared '.$suffix, '');
        $this->rootTemplate = $this->createTemplate('B30 root '.$suffix, '', $this->root);
        $this->childTemplate = $this->createTemplate('B30 child '.$suffix, '', $this->child);
        $this->childFrench = $this->createTemplate('B30 French '.$suffix, 'fr', $this->child);
    }

    public function testCatalogAndLanguageFilterRespectBothPortals(): void
    {
        $this->inPortal($this->root->getUrl(), $this->globalAdmin, function (): void {
            $repo = $this->repository();
            foreach ([$repo->findVisible(), $repo->findForLanguageFilter([]), $repo->findForLanguageFilter(['fr'])] as $templates) {
                $ids = $this->ids($templates);
                self::assertContains($this->shared->getId(), $ids);
                self::assertContains($this->rootTemplate->getId(), $ids);
                self::assertNotContains($this->childTemplate->getId(), $ids);
                self::assertNotContains($this->childFrench->getId(), $ids);
            }
        });
        $this->inPortal($this->child->getUrl(), $this->childAdmin, function (): void {
            $repo = $this->repository();
            $ids = $this->ids($repo->findVisible());
            self::assertContains($this->shared->getId(), $ids);
            self::assertContains($this->childTemplate->getId(), $ids);
            self::assertContains($this->childFrench->getId(), $ids);
            self::assertNotContains($this->rootTemplate->getId(), $ids);
            $ids = $this->ids($repo->findForLanguageFilter(['en']));
            self::assertContains($this->childTemplate->getId(), $ids);
            self::assertNotContains($this->childFrench->getId(), $ids);
            self::assertNotContains($this->rootTemplate->getId(), $ids);
            self::assertContains($this->childFrench->getId(), $this->ids($repo->findForLanguageFilter(['FR'])));
        });
    }

    public function testManagementIsBoundToTheCurrentPortalEvenForGlobalAdmin(): void
    {
        $this->inPortal($this->root->getUrl(), $this->globalAdmin, function (): void {
            $repo = $this->repository();
            self::assertNotNull($repo->findManageable($this->rootTemplate->getId()));
            self::assertNotNull($repo->findManageable($this->shared->getId()));
            self::assertNull($repo->findManageable($this->childTemplate->getId()));
        });
        $this->inPortal($this->child->getUrl(), $this->globalAdmin, function (): void {
            $repo = $this->repository();
            self::assertNotNull($repo->findManageable($this->childTemplate->getId()));
            self::assertNull($repo->findManageable($this->rootTemplate->getId()));
            self::assertNull($repo->findManageable($this->shared->getId()));
        });
        $this->inPortal($this->child->getUrl(), $this->childAdmin, function (): void {
            $repo = $this->repository();
            self::assertNotNull($repo->findManageable($this->childTemplate->getId()));
            foreach ([$this->rootTemplate, $this->shared] as $foreign) {
                try {
                    $repo->requireManageable($foreign->getId());
                    self::fail('A foreign or shared template must not be editable from a child portal.');
                } catch (AccessDeniedHttpException) {
                    self::assertNotNull($repo->find($foreign->getId()));
                }
            }
        });
    }

    public function testUnknownHostAndUnregisteredUserCannotSeePrivateTemplates(): void
    {
        foreach ([[$this->child->getUrl(), $this->rootLearner], ['https://unregistered-b30.example.org/', $this->globalAdmin]] as [$host, $user]) {
            $this->inPortal($host, $user, function (): void {
                $repo = $this->repository();
                $ids = $this->ids($repo->findVisible());
                self::assertContains($this->shared->getId(), $ids);
                self::assertNotContains($this->rootTemplate->getId(), $ids);
                self::assertNotContains($this->childTemplate->getId(), $ids);

                try {
                    $repo->requireManageable($this->shared->getId());
                    self::fail('An invalid portal context must not authorize edits.');
                } catch (AccessDeniedHttpException) {
                    self::assertTrue(true);
                }
            });
        }
    }

    public function testSharedDefaultCertificateAndOrphanedOwnership(): void
    {
        $repo = $this->repository();
        $default = $repo->findSharedByTitle(SystemTemplate::DEFAULT_CERTIFICATE_TITLE)
            ?? $this->createTemplate(SystemTemplate::DEFAULT_CERTIFICATE_TITLE, '');
        $this->createTemplate(SystemTemplate::DEFAULT_CERTIFICATE_TITLE, '', $this->child);
        // The foreign key uses SET NULL when a portal is removed. A row without a portal
        // must remain private, rather than being interpreted as an old shared template.
        $this->getEntityManager()->getConnection()->update('system_template_portal', ['access_url_id' => null], ['template_id' => $this->childTemplate->getId()]);
        foreach ([$this->root, $this->child] as $portal) {
            $this->inPortal($portal->getUrl(), $this->globalAdmin, function () use ($repo, $default): void {
                self::assertSame($default->getId(), $repo->findDefaultCertificateTemplate()?->getId());
                self::assertNotContains($this->childTemplate->getId(), $this->ids($repo->findVisible()));
                self::assertNull($repo->findManageable($this->childTemplate->getId()));
            });
        }
    }

    public function testPrivatePreviewIsNotVisibleFromAnotherPortal(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'b30-preview-');
        self::assertNotFalse($path);
        copy(self::getContainer()->getParameter('kernel.project_dir').'/tests/CoreBundle/fixtures/logo.png', $path);
        $asset = (new Asset())
            ->setTitle('b30-'.bin2hex(random_bytes(8)).'.png')
            ->setCategory(Asset::SYSTEM_TEMPLATE)
            ->setFile(new UploadedFile($path, 'preview.png', 'image/png', null, true))
        ;
        $em = $this->getEntityManager();
        $repo = $this->repository();

        try {
            $this->childTemplate->setImage($asset);
            $em->persist($asset);
            $em->flush();
            $filename = (string) $asset->getTitle();
            $this->inPortal($this->child->getUrl(), $this->childAdmin, function () use ($repo, $filename): void {
                self::assertTrue($repo->isVisibleImage($filename));
            });
            $this->inPortal($this->root->getUrl(), $this->globalAdmin, function () use ($repo, $filename): void {
                self::assertFalse($repo->isVisibleImage($filename));
            });
            $this->inPortal($this->child->getUrl(), null, function () use ($repo, $filename): void {
                self::assertFalse($repo->isVisibleImage($filename));
            });
        } finally {
            $this->childTemplate->setImage(null);
            $em->flush();
            self::getContainer()->get(AssetRepository::class)->delete($asset);
            if (is_file($path)) {
                unlink($path);
            }
        }
    }

    public function testEveryBundledTemplateHasAPreview(): void
    {
        $public = self::getContainer()->getParameter('kernel.project_dir').'/public';

        // The templates of 1.11 are kept by the upgrade
        preg_match_all("/^\\('(TemplateTitle\\w+)', /m", (string) file_get_contents($public.'/main/install/data.sql'), $matches);
        self::assertCount(13, $matches[1]);

        foreach ([...array_column(SystemTemplateFixtures::getDefaultTemplates(), 'title'), ...$matches[1]] as $title) {
            $template = (new SystemTemplate())->setTitle($title);
            $url = $this->repository()->getImageUrl($template);
            self::assertNotNull($url, $title.' needs an entry in SystemTemplate::DEFAULT_THUMBNAILS.');
            self::assertFileExists($public.parse_url($url, PHP_URL_PATH));
        }

        self::assertNull($this->repository()->getImageUrl((new SystemTemplate())->setTitle('Another template')));
    }

    public function testATemplateCanBeSavedWithoutAnImage(): void
    {
        $title = 'Template without image '.bin2hex(random_bytes(4));

        $this->inPortal($this->root->getUrl(), $this->globalAdmin, function () use ($title): void {
            $controller = self::getContainer()->get(TemplateAdministrationController::class);
            $data = ['title' => $title, 'comment' => '', 'content' => '<p>Content</p>', 'deletePicture' => '0'];

            $response = $controller->save('system', 0, new Request([], $data));
            self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());

            $template = $this->repository()->findOneBy(['title' => $title]);
            self::assertInstanceOf(SystemTemplate::class, $template);
            self::assertFalse($template->hasImage());

            // And it can be edited afterwards
            $response = $controller->save('system', (int) $template->getId(), new Request([], ['title' => $title.' 2'] + $data));
            self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());

            $data['content'] = ' ';
            self::assertSame(422, $controller->save('system', 0, new Request([], $data))->getStatusCode());
        });
    }

    public function testMailAdministrationIsScopedAndDefaultIsPortalSpecific(): void
    {
        $type = 'qa07e-'.bin2hex(random_bytes(8)).'.twig';
        $rootMail = (new MailTemplate())->initialize($this->globalAdmin, $this->root)
            ->updateContent('Root mail', $type, '<p>Root</p>')->setDefaultTemplate(true)
        ;
        $childMail = (new MailTemplate())->initialize($this->childAdmin, $this->child)
            ->updateContent('Child mail', $type, '<p>Child</p>')->setDefaultTemplate(true)
        ;
        $childOther = (new MailTemplate())->initialize($this->childAdmin, $this->child)
            ->updateContent('Other child mail', $type, '<p>Other</p>')
        ;
        $em = $this->getEntityManager();
        foreach ([$rootMail, $childMail, $childOther] as $mail) {
            $em->persist($mail);
        }
        $em->flush();

        try {
            $this->inPortal($this->child->getUrl(), $this->childAdmin, function () use ($rootMail, $childMail, $childOther): void {
                $controller = self::getContainer()->get(TemplateAdministrationController::class);
                $response = $controller->list('mail');
                $data = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);
                self::assertContains($childMail->getId(), array_column($data['items'], 'id'));
                self::assertNotContains($rootMail->getId(), array_column($data['items'], 'id'));

                try {
                    $controller->detail('mail', (int) $rootMail->getId());
                    self::fail('A foreign mail template must not be readable.');
                } catch (NotFoundHttpException) {
                    self::assertTrue(true);
                }
                $controller->setDefault('mail', (int) $childOther->getId());
                self::assertTrue($rootMail->isDefaultTemplate());
                self::assertFalse($childMail->isDefaultTemplate());
                self::assertTrue($childOther->isDefaultTemplate());
            });
        } finally {
            foreach ([$rootMail, $childMail, $childOther] as $mail) {
                $em->remove($mail);
            }
            $em->flush();
        }
    }

    private function repository(): SystemTemplateRepository
    {
        return self::getContainer()->get(SystemTemplateRepository::class);
    }

    private function createTemplate(string $title, string $language, ?AccessUrl $portal = null): SystemTemplate
    {
        $template = (new SystemTemplate())->setTitle($title)->setComment('QA')->setContent('<p>QA</p>')->setLanguage($language);
        $em = $this->getEntityManager();
        $em->persist($template);
        if (null !== $portal) {
            $em->persist(new SystemTemplatePortal($template, $portal));
        }
        $em->flush();

        return $template;
    }

    private function ids(array $templates): array
    {
        return array_map(static fn (SystemTemplate $template): int => (int) $template->getId(), $templates);
    }

    private function inPortal(string $url, ?User $user, callable $callback): void
    {
        $container = self::getContainer();
        $stack = $container->get('request_stack');
        $storage = $container->get('security.token_storage');
        $previous = $storage->getToken();
        $request = Request::create($url.'?access_url_id=999999');
        $request->setSession(new Session(new MockArraySessionStorage()));
        $stack->push($request);
        Container::setRequest($request);
        $storage->setToken(null === $user ? null : new UsernamePasswordToken($user, 'main', $user->getRoles()));

        try {
            $callback();
        } finally {
            $storage->setToken($previous);
            $stack->pop();
        }
    }
}
