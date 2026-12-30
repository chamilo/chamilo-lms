<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Api;

use Chamilo\CoreBundle\Entity\AccessUrl;
use Chamilo\CoreBundle\Entity\AccessUrlRelColorTheme;
use Chamilo\CoreBundle\Entity\ColorTheme;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Helpers\ThemeHelper;
use Chamilo\CoreBundle\Repository\Node\AccessUrlRepository;
use Chamilo\CoreBundle\Service\ColorTheme\ColorThemeArchive;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;
use League\Flysystem\FilesystemOperator;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Throwable;
use ZipArchive;

use const JSON_THROW_ON_ERROR;

/**
 * Regression test for the CSS-injection fix on /api/color_themes/{id}.
 *
 * Before the fix, ColorThemeStateProcessor interpolated the client-supplied
 * theme variables straight into colors.css without validation, so an admin
 * could close the :root block and append arbitrary CSS rules to a stylesheet
 * that every portal page loads. The processor also never checked that the
 * theme belonged to the current portal, so an admin of portal B could rewrite
 * the stylesheet of a theme used by portal A.
 *
 * Each write must now validate the variables (rejecting with 400), store only
 * the colour variables, and refuse a theme bound to another portal with 404.
 */
class ColorThemeApiSecurityTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    /**
     * Slugs whose theme directory a successful write created and must be removed.
     *
     * @var list<string>
     */
    private array $writtenSlugs = [];

    /**
     * Files added to a theme that already existed. Only the file is removed.
     *
     * @var list<string>
     */
    private array $temporaryThemeFiles = [];

    /**
     * Directories created only for the query-parameter check.
     *
     * @var list<string>
     */
    private array $temporaryThemeDirectories = [];

    protected function tearDown(): void
    {
        $filesystem = $this->themesFilesystem();
        foreach ($this->writtenSlugs as $slug) {
            try {
                if ($filesystem->directoryExists($slug)) {
                    $filesystem->deleteDirectory($slug);
                }
            } catch (Throwable) {
                // Best-effort cleanup; the themes filesystem is not transactional.
            }
        }
        $this->writtenSlugs = [];
        foreach ($this->temporaryThemeFiles as $path) {
            try {
                if ($filesystem->fileExists($path)) {
                    $filesystem->delete($path);
                }
            } catch (Throwable) {
                // Best-effort cleanup; the themes filesystem is not transactional.
            }
        }
        $this->temporaryThemeFiles = [];
        foreach ($this->temporaryThemeDirectories as $path) {
            try {
                if ($filesystem->directoryExists($path)) {
                    $filesystem->deleteDirectory($path);
                }
            } catch (Throwable) {
                // Best-effort cleanup; the themes filesystem is not transactional.
            }
        }
        $this->temporaryThemeDirectories = [];

        parent::tearDown();
    }

    public function testValueBreakingOutOfTheRootBlockIsRejected(): void
    {
        $theme = $this->createBoundTheme('theme_sec_break', $this->getAccessUrl());

        $this->patchVariables($theme->getId(), [
            '--color-primary-base' => "0 0 0} body{background:url('//evil.example/p')} :root{--x:1",
        ]);

        $this->assertResponseStatusCodeSame(Response::HTTP_BAD_REQUEST);
    }

    public function testKeyNotMatchingThePatternIsRejected(): void
    {
        $theme = $this->createBoundTheme('theme_sec_key', $this->getAccessUrl());

        $this->patchVariables($theme->getId(), [
            '--color-primary-base' => '0 0 0',
            'color-primary' => '1 2 3',
        ]);

        $this->assertResponseStatusCodeSame(Response::HTTP_BAD_REQUEST);
    }

    public function testValueThatIsNotThreeRgbChannelsIsRejected(): void
    {
        $theme = $this->createBoundTheme('theme_sec_value', $this->getAccessUrl());

        $this->patchVariables($theme->getId(), [
            '--color-primary-base' => 'red',
        ]);

        $this->assertResponseStatusCodeSame(Response::HTTP_BAD_REQUEST);
    }

    public function testMoreThan64VariablesAreRejected(): void
    {
        $theme = $this->createBoundTheme('theme_sec_count', $this->getAccessUrl());

        $variables = ['--color-primary-base' => '0 0 0'];
        for ($i = 0; $i < 65; $i++) {
            $variables['--color-x'.$i] = '1 2 3';
        }

        $this->patchVariables($theme->getId(), $variables);

        $this->assertResponseStatusCodeSame(Response::HTTP_BAD_REQUEST);
    }

    public function testValidPaletteIsStoredWithoutExtraRules(): void
    {
        $theme = $this->createBoundTheme('theme_sec_valid', $this->getAccessUrl());
        $palette = $this->validPalette();

        $this->patchVariables($theme->getId(), $palette);

        $this->assertResponseIsSuccessful();

        $slug = $this->reloadSlug($theme->getId());
        $this->writtenSlugs[] = $slug;

        $css = $this->themesFilesystem()->read($slug.'/colors.css');

        // The stylesheet holds exactly the :root block for the palette, nothing else. The line order is not
        // compared: a MySQL JSON column reorders the keys of the stored variables (MariaDB keeps them).
        $expectedLines = explode("\n", ColorThemeArchive::colorCss($palette));
        $actualLines = explode("\n", $css);
        sort($expectedLines);
        sort($actualLines);
        $this->assertSame($expectedLines, $actualLines);
        $this->assertStringNotContainsString('body', $css);
        $this->assertStringNotContainsString('url(', $css);
    }

    public function testThemeBoundToAnotherPortalIsNotFound(): void
    {
        $otherUrl = $this->createAccessUrl('https://other-portal.example.org/');
        $foreignTheme = $this->createBoundTheme('theme_sec_foreign', $otherUrl);

        // The admin acts on the default portal (http://localhost/), so the
        // foreign theme is invisible to it and the write must 404.
        $this->patchVariables($foreignTheme->getId(), $this->validPalette());

        $this->assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
    }

    public function testPutUpdatesTheThemeOfTheCurrentPortal(): void
    {
        // Standard PUT sends a new ColorTheme. The portal check has to use the
        // stored row (previous_data), then the same row is updated (#9591).
        $theme = $this->createBoundTheme('theme_sec_put', $this->getAccessUrl());
        $themeId = $theme->getId();
        $admin = $this->createUser('theme_admin', '', '', 'ROLE_ADMIN');
        $palette = $this->validPalette();
        $palette['--color-primary-base'] = '10 20 30';
        $before = $this->getEntityManager()->getRepository(ColorTheme::class)->count([]);

        $this
            ->createClientWithCredentials($this->getUserTokenFromUser($admin))
            ->request('PUT', '/api/color_themes/'.$themeId, [
                'json' => ['title' => 'theme_sec_put_2', 'variables' => $palette],
            ])
        ;

        $this->assertResponseIsSuccessful();

        $em = $this->getEntityManager();
        $em->clear();
        $updated = $em->getRepository(ColorTheme::class)->find($themeId);
        self::assertInstanceOf(ColorTheme::class, $updated);
        self::assertSame('theme_sec_put_2', $updated->getTitle());
        self::assertSame('10 20 30', $updated->getVariables()['--color-primary-base'] ?? null);
        self::assertSame($before, $em->getRepository(ColorTheme::class)->count([]));

        $slug = (string) $updated->getSlug();
        $this->writtenSlugs[] = $slug;
        $css = $this->themesFilesystem()->read($slug.'/colors.css');
        self::assertStringContainsString('--color-primary-base: 10 20 30;', $css);
    }

    public function testPutOnThemeBoundToAnotherPortalIsNotFound(): void
    {
        $otherUrl = $this->createAccessUrl('https://other-portal-put.example.org/');
        $foreignTheme = $this->createBoundTheme('theme_sec_put_foreign', $otherUrl);
        $themeId = $foreignTheme->getId();
        $admin = $this->createUser('theme_admin', '', '', 'ROLE_ADMIN');

        $this
            ->createClientWithCredentials($this->getUserTokenFromUser($admin))
            ->request('PUT', '/api/color_themes/'.$themeId, [
                'json' => ['title' => 'theme_sec_put_hijack', 'variables' => $this->validPalette()],
            ])
        ;

        $this->assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);

        $em = $this->getEntityManager();
        $em->clear();
        $reloaded = $em->getRepository(ColorTheme::class)->find($themeId);
        self::assertInstanceOf(ColorTheme::class, $reloaded);
        self::assertSame('theme_sec_put_foreign', $reloaded->getTitle());
    }

    public function testPutWithoutTitleIsRejected(): void
    {
        $this->assertRejectedPut(['variables' => $this->validPalette()]);
    }

    public function testPutWithEmptyTitleIsRejected(): void
    {
        $this->assertRejectedPut(['title' => '', 'variables' => $this->validPalette()]);
    }

    public function testPutWithWhitespaceTitleIsRejected(): void
    {
        $this->assertRejectedPut(['title' => '   ', 'variables' => $this->validPalette()]);
    }

    public function testPutWithInvalidPaletteIsRejected(): void
    {
        $this->assertRejectedPut([
            'title' => 'theme_sec_put_invalid_update',
            'variables' => ['--color-primary-base' => 'red'],
        ]);
    }

    public function testPutOnMissingThemeIsNotFound(): void
    {
        $em = $this->getEntityManager();
        $id = 1 + (int) $em->createQuery('SELECT MAX(t.id) FROM '.ColorTheme::class.' t')->getSingleScalarResult();
        $admin = $this->createUser('theme_admin', '', '', 'ROLE_ADMIN');
        $before = $em->getRepository(ColorTheme::class)->count([]);

        $this
            ->createClientWithCredentials($this->getUserTokenFromUser($admin))
            ->request('PUT', '/api/color_themes/'.$id, [
                'json' => ['title' => 'theme_sec_put_missing', 'variables' => $this->validPalette()],
            ])
        ;

        $this->assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
        self::assertSame($before, $this->getEntityManager()->getRepository(ColorTheme::class)->count([]));
    }

    public function testCustomCssSurvivesSavingColors(): void
    {
        $theme = $this->createBoundTheme('theme_css_keep', $this->getAccessUrl());
        $slug = $this->reloadSlug($theme->getId());
        $this->writtenSlugs[] = $slug;
        $filesystem = $this->themesFilesystem();
        if (!$filesystem->directoryExists($slug)) {
            $filesystem->createDirectory($slug);
        }
        $filesystem->write($slug.'/custom.css', ".banner{color:red}\n");
        $filesystem->write($slug.'/colors.css', "old\n");

        $this->patchVariables($theme->getId(), $this->validPalette());

        $this->assertResponseIsSuccessful();
        self::assertSame(".banner{color:red}\n", $filesystem->read($slug.'/custom.css'));
        self::assertStringContainsString('--color-primary-base: 46 117 163;', $filesystem->read($slug.'/colors.css'));
        self::assertStringNotContainsString('old', $filesystem->read($slug.'/colors.css'));
    }

    public function testImportWithoutTrustIsRefusedWhenArchiveHasCustomCss(): void
    {
        $admin = $this->createUser('theme_css_import', '', '', 'ROLE_ADMIN');
        $zip = $this->uploadedThemeZip("@import url('https://evil.example/a.css');\n.banner{color:red}\n");

        $response = $this->createClientWithCredentials($this->getUserTokenFromUser($admin))->request(
            'POST',
            '/api/color-theme-packages/import',
            [
                'headers' => ['Content-Type' => 'multipart/form-data'],
                'extra' => [
                    'parameters' => ['name' => 'Trusted later '.bin2hex(random_bytes(4))],
                    'files' => ['archive' => $zip],
                ],
            ]
        );

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        self::assertSame('custom_css_confirmation_required', $response->toArray(false)['code'] ?? null);
    }

    public function testTrustedCustomCssImportStaysInactiveAndDropsImports(): void
    {
        $admin = $this->createUser('theme_css_import_ok', '', '', 'ROLE_ADMIN');
        $name = 'Trusted theme '.bin2hex(random_bytes(4));
        $zip = $this->uploadedThemeZip("@import url('https://evil.example/a.css');\n.banner{color:red}\n");

        $response = $this->createClientWithCredentials($this->getUserTokenFromUser($admin))->request(
            'POST',
            '/api/color-theme-packages/import',
            [
                'headers' => ['Content-Type' => 'multipart/form-data'],
                'extra' => [
                    'parameters' => ['name' => $name, 'trustCustomCss' => '1'],
                    'files' => ['archive' => $zip],
                ],
            ]
        );

        self::assertSame(Response::HTTP_CREATED, $response->getStatusCode());
        $payload = $response->toArray(false);
        $this->writtenSlugs[] = (string) $payload['slug'];

        $em = $this->getEntityManager();
        $em->clear();
        $theme = $em->getRepository(ColorTheme::class)->find($payload['id']);
        self::assertInstanceOf(ColorTheme::class, $theme);
        self::assertFalse($theme->isCustomCssDisabled());
        self::assertGreaterThan(0, $theme->getUrls()->count());
        foreach ($theme->getUrls() as $relation) {
            self::assertFalse($relation->isActive());
        }

        $css = $this->themesFilesystem()->read($payload['slug'].'/custom.css');
        self::assertStringContainsString('.banner', $css);
        self::assertStringNotContainsString('@import', strtolower($css));
        self::assertStringNotContainsString('evil.example', $css);
        self::assertStringContainsString('--color-primary-base', $this->themesFilesystem()->read($payload['slug'].'/colors.css'));
    }

    public function testInvalidCustomCssIsRejectedOnImport(): void
    {
        $admin = $this->createUser('theme_css_bad', '', '', 'ROLE_ADMIN');
        $zip = $this->uploadedRawThemeZip([
            'theme.json' => json_encode([
                'formatVersion' => 1,
                'chamiloVersion' => '3.1',
                'name' => 'Broken',
                'variables' => ['--color-primary-base' => '46 117 163'],
            ], JSON_THROW_ON_ERROR),
            'custom.css' => '{{{{',
        ]);

        $response = $this->createClientWithCredentials($this->getUserTokenFromUser($admin))->request(
            'POST',
            '/api/color-theme-packages/import',
            [
                'headers' => ['Content-Type' => 'multipart/form-data'],
                'extra' => [
                    'parameters' => ['name' => 'Broken theme', 'trustCustomCss' => '1'],
                    'files' => ['archive' => $zip],
                ],
            ]
        );

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        self::assertStringContainsString('not valid CSS', (string) ($response->toArray(false)['error'] ?? ''));
    }

    public function testDisableCustomCssAndStylesheetHeaders(): void
    {
        $theme = $this->createBoundTheme('theme_css_switch', $this->getAccessUrl());
        $slug = $this->reloadSlug($theme->getId());
        $this->writtenSlugs[] = $slug;
        $filesystem = $this->themesFilesystem();
        if (!$filesystem->directoryExists($slug)) {
            $filesystem->createDirectory($slug);
        }
        $filesystem->write($slug.'/custom.css', ".banner{color:red}\n");
        $admin = $this->createUser('theme_css_switch_admin', '', '', 'ROLE_ADMIN');
        $client = $this->createClientWithCredentials($this->getUserTokenFromUser($admin));

        $status = $client->request('GET', '/api/color-theme-packages/'.$theme->getId().'/custom-css');
        self::assertSame(Response::HTTP_OK, $status->getStatusCode());
        self::assertTrue($status->toArray(false)['exists']);
        self::assertFalse($status->toArray(false)['disabled']);

        $updated = $client->request('PATCH', '/api/color-theme-packages/'.$theme->getId().'/custom-css', [
            'json' => ['disabled' => true],
        ]);
        self::assertSame(Response::HTTP_OK, $updated->getStatusCode());
        self::assertTrue($updated->toArray(false)['disabled']);

        $em = $this->getEntityManager();
        $em->clear();
        $reloaded = $em->getRepository(ColorTheme::class)->find($theme->getId());
        self::assertInstanceOf(ColorTheme::class, $reloaded);
        self::assertTrue($reloaded->isCustomCssDisabled());
        self::assertSame(".banner{color:red}\n", $filesystem->read($slug.'/custom.css'));

        $asset = static::createClient()->request('GET', '/themes/'.$slug.'/custom.css');
        self::assertSame(Response::HTTP_OK, $asset->getStatusCode());
        self::assertStringContainsString('text/css', (string) $asset->getHeaders()['content-type'][0]);
        self::assertSame('nosniff', $asset->getHeaders()['x-content-type-options'][0] ?? null);
        self::assertStringContainsString("img-src 'self' data:", (string) ($asset->getHeaders()['content-security-policy'][0] ?? ''));
    }

    public function testStudentCannotChangeCustomCss(): void
    {
        $theme = $this->createBoundTheme('theme_css_student', $this->getAccessUrl());
        $student = $this->createUser('theme_css_student_user', '', '', 'ROLE_STUDENT');

        $response = $this->createClientWithCredentials($this->getUserTokenFromUser($student))->request(
            'PATCH',
            '/api/color-theme-packages/'.$theme->getId().'/custom-css',
            ['json' => ['disabled' => true]]
        );

        self::assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode());
        $em = $this->getEntityManager();
        $em->clear();
        $reloaded = $em->getRepository(ColorTheme::class)->find($theme->getId());
        self::assertInstanceOf(ColorTheme::class, $reloaded);
        self::assertFalse($reloaded->isCustomCssDisabled());
    }

    public function testAdministratorCanSkipCustomCssForOneRequest(): void
    {
        /** @var ThemeHelper $helper */
        $helper = static::getContainer()->get(ThemeHelper::class);
        $slug = $helper->getVisualTheme();
        self::assertMatchesRegularExpression('/^[A-Za-z0-9][A-Za-z0-9_-]{0,254}$/', $slug);

        $filesystem = $this->themesFilesystem();
        $path = $slug.'/custom.css';
        if (!$filesystem->fileExists($path)) {
            if (!$filesystem->directoryExists($slug)) {
                $filesystem->createDirectory($slug);
                $this->temporaryThemeDirectories[] = $slug;
            }
            $filesystem->write($path, ".banner{color:red}\n");
            $this->temporaryThemeFiles[] = $path;
        }

        $admin = $this->createUser('theme_css_skip_admin', '', '', 'ROLE_ADMIN');
        $student = $this->createUser('theme_css_skip_student');

        $this->authenticate($admin);
        $this->pushRequest('/?nocustomcss=1');
        self::assertSame('', $helper->getCustomCssUrl());

        $this->authenticate($admin);
        $this->pushRequest('/');
        $normal = $helper->getCustomCssUrl();
        self::assertStringContainsString('/themes/'.$slug.'/custom.css', $normal);

        $this->authenticate($student);
        $this->pushRequest('/?nocustomcss=1');
        self::assertSame($normal, $helper->getCustomCssUrl());
    }

    public function testPutByStudentIsForbidden(): void
    {
        $this->assertRejectedPut(
            ['title' => 'theme_sec_put_forbidden', 'variables' => $this->validPalette()],
            Response::HTTP_FORBIDDEN,
            'ROLE_STUDENT',
        );
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function assertRejectedPut(array $payload, int $status = Response::HTTP_BAD_REQUEST, string $role = 'ROLE_ADMIN'): void
    {
        $title = 'theme_sec_put_reject_'.bin2hex(random_bytes(8));
        $theme = $this->createBoundTheme($title, $this->getAccessUrl());
        $id = $theme->getId();
        $slug = (string) $theme->getSlug();
        $this->writtenSlugs[] = $slug;
        $palette = $theme->getVariables();
        $user = $this->createUser('theme_put_user', '', '', $role);
        $before = $this->getEntityManager()->getRepository(ColorTheme::class)->count([]);

        $this
            ->createClientWithCredentials($this->getUserTokenFromUser($user))
            ->request('PUT', '/api/color_themes/'.$id, ['json' => $payload])
        ;

        $this->assertResponseStatusCodeSame($status);

        $em = $this->getEntityManager();
        $em->clear();
        $reloaded = $em->getRepository(ColorTheme::class)->find($id);
        self::assertInstanceOf(ColorTheme::class, $reloaded);
        self::assertSame($title, $reloaded->getTitle());
        self::assertEquals($palette, $reloaded->getVariables());
        self::assertSame($slug, $reloaded->getSlug());
        self::assertSame($before, $em->getRepository(ColorTheme::class)->count([]));
        self::assertFalse($this->themesFilesystem()->fileExists($slug.'/colors.css'));
    }

    /**
     * @return array<string, string>
     */
    private function validPalette(): array
    {
        return [
            '--color-primary-base' => '46 117 163',
            '--color-primary-gradient' => '36 77 103',
            '--color-secondary-base' => '243 126 47',
        ];
    }

    private function createBoundTheme(string $title, AccessUrl $url): ColorTheme
    {
        $em = $this->getEntityManager();

        $theme = (new ColorTheme())
            ->setTitle($title)
            ->setVariables($this->validPalette())
        ;
        $em->persist($theme);

        $binding = (new AccessUrlRelColorTheme())
            ->setColorTheme($theme)
            ->setUrl($url)
            ->setActive(false)
        ;
        $em->persist($binding);
        $em->flush();

        return $theme;
    }

    private function createAccessUrl(string $url): AccessUrl
    {
        /** @var AccessUrlRepository $repo */
        $repo = static::getContainer()->get(AccessUrlRepository::class);

        $accessUrl = (new AccessUrl())
            ->setUrl($url)
            ->setActive(1)
            ->setCreator($this->getAdmin())
        ;
        $repo->create($accessUrl);

        return $accessUrl;
    }

    /**
     * @param array<string, string> $variables
     */
    private function patchVariables(int $themeId, array $variables): void
    {
        $admin = $this->createUser('theme_admin', '', '', 'ROLE_ADMIN');

        $this
            ->createClientWithCredentials($this->getUserTokenFromUser($admin))
            ->request('PATCH', '/api/color_themes/'.$themeId, [
                'headers' => ['content-type' => ['application/merge-patch+json']],
                'json' => ['variables' => $variables],
            ])
        ;
    }

    private function reloadSlug(int $themeId): string
    {
        $em = $this->getEntityManager();
        $em->clear();

        $theme = $em->getRepository(ColorTheme::class)->find($themeId);
        self::assertInstanceOf(ColorTheme::class, $theme);

        return (string) $theme->getSlug();
    }

    private function uploadedThemeZip(string $css): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'theme_zip_');
        self::assertIsString($path);
        ColorThemeArchive::write($path, 'Packed', ['--color-primary-base' => '46 117 163'], [
            'custom.css' => $css,
        ]);

        return new UploadedFile($path, 'theme.zip', 'application/zip', null, true);
    }

    /**
     * @param array<string, string> $files
     */
    private function uploadedRawThemeZip(array $files): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'theme_zip_');
        self::assertIsString($path);
        $zip = new ZipArchive();
        self::assertTrue(true === $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE));
        foreach ($files as $name => $content) {
            $zip->addFromString($name, $content);
        }
        $zip->close();

        return new UploadedFile($path, 'theme.zip', 'application/zip', null, true);
    }

    private function authenticate(User $user): void
    {
        $token = new UsernamePasswordToken($user, 'main', $user->getRoles());
        static::getContainer()->get('security.token_storage')->setToken($token);
    }

    private function pushRequest(string $uri): void
    {
        static::getContainer()->get('request_stack')->push(Request::create($uri));
    }

    private function themesFilesystem(): FilesystemOperator
    {
        /** @var FilesystemOperator $filesystem */
        $filesystem = static::getContainer()->get('oneup_flysystem.themes_filesystem');

        return $filesystem;
    }
}
