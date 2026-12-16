<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Command;

use Chamilo\CoreBundle\Command\Concerns\WebServerUserWarningTrait;
use Chamilo\CoreBundle\DataFixtures\DemoCoursesFixtures;
use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Repository\Node\CourseRepository;
use Chamilo\CourseBundle\Entity\CDocument;
use Chamilo\CourseBundle\Repository\CDocumentRepository;
use Doctrine\ORM\EntityManagerInterface;
use RuntimeException;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Throwable;
use ZipArchive;

#[AsCommand(
    name: 'chamilo:localize-demo-course-images',
    description: 'Download the images that the bundled demo courses load from GitHub and make the courses use the local copies.',
)]
final class LocalizeDemoCourseImagesCommand extends Command
{
    use WebServerUserWarningTrait;

    /**
     * Folder served by the web server (public/.htaccess lets /img through), relative to the project directory.
     */
    private const string LOCAL_DIR = 'public/img/demo-courses';

    /**
     * Path written into the course documents: root-relative, so it works under any host name.
     */
    private const string LOCAL_URL_PREFIX = '/img/demo-courses/';

    private const string REMOTE_HOST = 'raw.githubusercontent.com';

    private const string DEFAULT_ZIP = 'demo-course-images.zip';

    /**
     * An <img> whose src points at the remote host; group 1 = the URL.
     */
    private const string IMG_REGEX = '~<img\b[^>]*?\bsrc\s*=\s*["\'](https://raw\.githubusercontent\.com/[^"\'\s<>]+)["\']~i';

    public function __construct(
        private readonly CourseRepository $courseRepository,
        private readonly CDocumentRepository $documentRepository,
        private readonly EntityManagerInterface $entityManager,
        private readonly HttpClientInterface $httpClient,
        #[Autowire(param: 'kernel.project_dir')]
        private readonly string $projectDir,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption(
                'extract-only',
                null,
                InputOption::VALUE_OPTIONAL,
                'Only download the images and pack them in a zip (no database access, no course change). To run on a machine that can reach '.self::REMOTE_HOST.'.',
                false
            )
            ->setHelp(
                <<<'HELP'
Makes the bundled demo courses (those of DemoCoursesFixtures) self-contained:

  1. checks that the demo courses are installed;
  2. looks for <img> tags still pointing at raw.githubusercontent.com in their HTML documents;
  3. checks which of those images already exist in public/img/demo-courses/;
  4. downloads the missing ones. If the download is not possible, nothing else is done: use
     --extract-only on a machine with internet access, unzip the result in public/img/demo-courses/
     and run this command again;
  5. rewrites the image URLs in the documents to /img/demo-courses/<file> (no host name).

Run it as the web server's user (www-data, apache, httpd, nginx... depending on the system), so the
downloaded images and the updated document files stay readable and writable by the web server, e.g.:
  sudo -u <web-server-user> php bin/console chamilo:localize-demo-course-images
The command warns when the current user is not the owner of var/upload/resource.

  php bin/console chamilo:localize-demo-course-images
  php bin/console chamilo:localize-demo-course-images --extract-only[=/path/to/images.zip]
HELP
            )
        ;
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $localDir = $this->projectDir.'/'.self::LOCAL_DIR;

        $extractOnly = $input->getOption('extract-only');
        if (false !== $extractOnly) {
            return $this->extractOnly($io, \is_string($extractOnly) && '' !== $extractOnly ? $extractOnly : getcwd().'/'.self::DEFAULT_ZIP);
        }

        $this->warnIfNotWebServerUser($io, $this->projectDir, 'chamilo:localize-demo-course-images');

        // 1. Demo courses deployed?
        $courses = [];
        $missingCourses = [];
        foreach (DemoCoursesFixtures::DEMO_COURSES as $definition) {
            $course = $this->courseRepository->findOneByCode($definition['code']);
            if ($course instanceof Course) {
                $courses[] = $course;
            } else {
                $missingCourses[] = $definition['code'];
            }
        }

        if ([] !== $missingCourses) {
            $io->warning('Demo course(s) not installed: '.implode(', ', $missingCourses).'. Use "php bin/console chamilo:install-demo-courses-on-update" to install them.');
        }
        if ([] === $courses) {
            $io->error('None of the demo courses is installed, nothing to do.');

            return Command::FAILURE;
        }

        // 2. Documents still pointing to the remote host.
        /** @var array<int, array{doc: CDocument, content: string}> $documents */
        $documents = [];

        /** @var array<string, string> $urlToFile remote URL => local file name */
        $urlToFile = [];
        foreach ($courses as $course) {
            foreach ($this->findHtmlDocuments($course) as $document) {
                $content = $this->documentRepository->getResourceFileContent($document);
                if (!preg_match_all(self::IMG_REGEX, $content, $matches)) {
                    continue;
                }
                $documents[(int) $document->getIid()] = ['doc' => $document, 'content' => $content];
                foreach (array_unique($matches[1]) as $url) {
                    $file = $this->localFileName($url);
                    if (null === $file) {
                        $io->error('Unsafe image URL, refusing to handle it: '.$url);

                        return Command::FAILURE;
                    }
                    if (isset($urlToFile[$url])) {
                        continue;
                    }
                    if (\in_array($file, $urlToFile, true)) {
                        $io->error(\sprintf('Two different URLs would be stored as "%s", aborting: %s', $file, $url));

                        return Command::FAILURE;
                    }
                    $urlToFile[$url] = $file;
                }
            }
        }

        if ([] === $urlToFile) {
            $io->success('No demo course image points to '.self::REMOTE_HOST.' anymore. Nothing to do.');

            return Command::SUCCESS;
        }
        $io->writeln(\sprintf('%d image(s) referenced from %d document(s) still point to %s.', \count($urlToFile), \count($documents), self::REMOTE_HOST));

        // 3. Already available locally?
        $toDownload = array_filter($urlToFile, static fn (string $file): bool => !is_file($localDir.'/'.$file));
        $io->writeln(\sprintf('%d already in %s, %d to download.', \count($urlToFile) - \count($toDownload), self::LOCAL_DIR, \count($toDownload)));

        // 4. Download the missing ones, or stop and explain how to provide them.
        if ([] !== $toDownload) {
            try {
                (new Filesystem())->mkdir($localDir, 0775);
                foreach ($toDownload as $url => $file) {
                    $this->download($url, $localDir.'/'.$file);
                    $io->writeln(' downloaded '.$file);
                }
            } catch (Throwable $e) {
                $io->error('Could not download the images: '.$e->getMessage());
                $io->writeln([
                    'No course was modified. To provide the images manually:',
                    '  1. On a machine that can reach '.self::REMOTE_HOST.' (with a Chamilo checkout), run:',
                    '       php bin/console chamilo:localize-demo-course-images --extract-only',
                    '     It creates '.self::DEFAULT_ZIP.' in the current directory.',
                    '  2. Unzip it here (the files must sit directly in this folder):',
                    '       '.$localDir.'/',
                    '  3. Make sure the web server can read them, then run this command again.',
                    '',
                    'Or download these files yourself into that folder:',
                ]);
                foreach ($toDownload as $url => $file) {
                    if (!is_file($localDir.'/'.$file)) {
                        $io->writeln('  '.$url);
                    }
                }

                return Command::FAILURE;
            }
        }

        // 5. Rewrite the documents.
        $updated = 0;
        foreach ($documents as $entry) {
            $newContent = str_replace(array_keys($urlToFile), array_map(static fn (string $f): string => self::LOCAL_URL_PREFIX.$f, array_values($urlToFile)), $entry['content']);
            if ($newContent === $entry['content']) {
                continue;
            }

            try {
                $this->documentRepository->updateStoredFileContent($entry['doc'], $newContent, 'text/html');
            } catch (Throwable $e) {
                $this->entityManager->flush();
                $io->error(\sprintf('Could not update document "%s": %s (run the command with the web server user?)', $entry['doc']->getTitle(), $e->getMessage()));

                return Command::FAILURE;
            }
            ++$updated;
        }
        $this->entityManager->flush();

        $io->success(\sprintf('%d document(s) updated to use %s.', $updated, self::LOCAL_URL_PREFIX));

        return Command::SUCCESS;
    }

    /**
     * No database: read the URLs from the demo course archives, download them and zip them.
     */
    private function extractOnly(SymfonyStyle $io, string $zipPath): int
    {
        $urls = [];
        $archiveDir = \dirname(__DIR__).'/Resources/fixtures/courses';
        foreach (DemoCoursesFixtures::DEMO_COURSES as $definition) {
            $archive = new ZipArchive();
            if (true !== $archive->open($archiveDir.'/'.$definition['archive'])) {
                continue;
            }
            for ($i = 0; $i < $archive->numFiles; ++$i) {
                $content = (string) $archive->getFromIndex($i);
                if (preg_match_all(self::IMG_REGEX, $content, $matches)) {
                    foreach ($matches[1] as $url) {
                        $urls[$url] = $this->localFileName($url);
                    }
                }
            }
            $archive->close();
        }
        $urls = array_filter($urls);

        if ([] === $urls) {
            $io->success('The demo course archives reference no image on '.self::REMOTE_HOST.'.');

            return Command::SUCCESS;
        }

        $tmpDir = sys_get_temp_dir().'/chamilo-demo-images-'.bin2hex(random_bytes(4));
        $fs = new Filesystem();
        $fs->mkdir($tmpDir);

        try {
            $zip = new ZipArchive();
            if (true !== $zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE)) {
                throw new RuntimeException('Cannot create '.$zipPath);
            }
            foreach ($urls as $url => $file) {
                $this->download($url, $tmpDir.'/'.$file);
                $zip->addFile($tmpDir.'/'.$file, $file);
                $io->writeln(' downloaded '.$file);
            }
            $zip->close();
        } catch (Throwable $e) {
            $io->error('Could not build the zip: '.$e->getMessage());

            return Command::FAILURE;
        } finally {
            $fs->remove($tmpDir);
        }

        $io->success(\sprintf('%d image(s) written to %s. Unzip it in %s/ on the Chamilo server, then run chamilo:localize-demo-course-images again.', \count($urls), $zipPath, self::LOCAL_DIR));

        return Command::SUCCESS;
    }

    /**
     * @return list<CDocument>
     */
    private function findHtmlDocuments(Course $course): array
    {
        return $this->documentRepository->createQueryBuilder('d')
            ->innerJoin('d.resourceNode', 'rn')
            ->innerJoin('rn.resourceLinks', 'rl')
            ->innerJoin('rn.resourceFiles', 'rf')
            ->andWhere('rl.course = :course')
            ->andWhere('d.filetype = :filetype')
            ->andWhere('rf.mimeType = :mime')
            ->setParameter('course', (int) $course->getId())
            ->setParameter('filetype', 'file')
            ->setParameter('mime', 'text/html')
            ->getQuery()
            ->getResult()
        ;
    }

    /**
     * Local file name for a remote image URL, or null when the URL is not an https URL of the expected host
     * or its file name is not a plain image file name (the name ends up in a path, so it is allow-listed).
     */
    private function localFileName(string $url): ?string
    {
        $parts = parse_url($url);
        if (!\is_array($parts) || 'https' !== ($parts['scheme'] ?? '') || self::REMOTE_HOST !== ($parts['host'] ?? '')
            || isset($parts['user']) || isset($parts['port']) || !isset($parts['path'])) {
            return null;
        }

        $file = basename($parts['path']);

        return 1 === preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]*\.(png|jpe?g|gif|webp)$/i', $file) ? $file : null;
    }

    /**
     * @throws RuntimeException when the file cannot be fetched or is not an image
     */
    private function download(string $url, string $target): void
    {
        try {
            $response = $this->httpClient->request('GET', $url, ['timeout' => 10, 'max_redirects' => 0]);
            $body = $response->getContent();
        } catch (Throwable $e) {
            throw new RuntimeException($url.': '.$e->getMessage(), 0, $e);
        }

        if (false === @getimagesizefromstring($body)) {
            throw new RuntimeException($url.': the response is not an image.');
        }

        $tmp = $target.'.part';
        if (false === file_put_contents($tmp, $body) || !rename($tmp, $target)) {
            throw new RuntimeException('Cannot write '.$target);
        }
        chmod($target, 0664);
    }
}
