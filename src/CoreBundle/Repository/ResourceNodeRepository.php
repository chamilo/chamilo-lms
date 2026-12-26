<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Repository;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\ResourceFile;
use Chamilo\CoreBundle\Entity\ResourceNode;
use Chamilo\CoreBundle\Entity\ResourceType;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Helpers\AccessUrlHelper;
use Chamilo\CoreBundle\Helpers\ResourceFileHelper;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query\Parameter;
use Gedmo\Tree\Entity\Repository\MaterializedPathRepository;
use League\Flysystem\FilesystemOperator;
use RuntimeException;
use Symfony\Component\Filesystem\Exception\FileNotFoundException;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Routing\RouterInterface;
use Symfony\Contracts\Service\ResetInterface;
use Throwable;
use Vich\UploaderBundle\Storage\FlysystemStorage;

/**
 * @template-extends MaterializedPathRepository<ResourceNode>
 */
class ResourceNodeRepository extends MaterializedPathRepository implements ResetInterface
{
    protected FilesystemOperator $filesystem;

    /**
     * Temporary copies of files of a remote storage, by file name in the storage.
     *
     * @var array<string, string>
     */
    private array $localCopies = [];

    private ?string $localCopiesDir = null;

    /**
     * Original names of the files getLocalPath() could not read, by file name in the storage.
     *
     * @var array<string, string>
     */
    private array $unreadableFiles = [];

    public function __construct(
        private readonly EntityManagerInterface $manager,
        private readonly FlysystemStorage $storage,
        private readonly FilesystemOperator $resourceFilesystem,
        private readonly RouterInterface $router,
        private readonly AccessUrlHelper $accessUrlHelper,
        private readonly SettingsManager $settingsManager
    ) {
        $this->filesystem = $resourceFilesystem;
        parent::__construct($manager, $manager->getClassMetadata(ResourceNode::class));
    }

    public function getFilename(ResourceFile $resourceFile): ?string
    {
        return $this->storage->resolveUri($resourceFile);
    }

    /*public function create(ResourceNode $node): void
     * {
     * $this->getEntityManager()->persist($node);
     * $this->getEntityManager()->flush();
     * }
     * public function update(ResourceNode $node, bool $andFlush = true): void
     * {
     * //$node->setUpdatedAt(new \DateTime());
     * $this->getEntityManager()->persist($node);
     * if ($andFlush) {
     * $this->getEntityManager()->flush();
     * }
     * }*/
    public function getFileSystem(): FilesystemOperator
    {
        return $this->filesystem;
    }

    public function getResourceNodeFileContent(ResourceNode $resourceNode, ?ResourceFile $resourceFile = null): string
    {
        try {
            $resourceFile ??= $resourceNode->getFirstResourceFile();

            if ($resourceFile) {
                $fileName = $this->getFilename($resourceFile);

                return $this->getFileSystem()->read($fileName);
            }

            return '';
        } catch (Throwable $throwable) {
            throw new FileNotFoundException(null, 0, $throwable, $resourceNode->getTitle());
        }
    }

    /**
     * Get the file stream of a resource node's file.
     *
     * The value for $resourceFile must be set calling ResourceFileHelper::resolveResourceFileByAccessUrl()
     *
     * @see ResourceFileHelper::resolveResourceFileByAccessUrl()
     *
     * @return resource|null
     */
    public function getResourceNodeFileStream(ResourceNode $resourceNode, ResourceFile $resourceFile)
    {
        try {
            $fileName = $this->getFilename($resourceFile);

            return $this->getFileSystem()->readStream($fileName);
        } catch (Throwable $exception) {
            throw new FileNotFoundException(null, 0, $exception, $resourceNode->getTitle());
        }
    }

    /**
     * Same as getResourceNodeFileStream(), for code that needs to go back in the stream, such as ZipStream. Streams of
     * remote storages (S3, Google Cloud...) cannot: their content is copied to a temporary stream.
     *
     * @return resource|null
     */
    public function getResourceNodeFileSeekableStream(ResourceNode $resourceNode, ResourceFile $resourceFile)
    {
        $stream = $this->getResourceNodeFileStream($resourceNode, $resourceFile);
        if (!\is_resource($stream) || stream_get_meta_data($stream)['seekable']) {
            return $stream;
        }

        try {
            // Kept in memory up to 2 MB, then in a temporary file
            $copy = fopen('php://temp', 'w+');
            if (false === $copy || false === stream_copy_to_stream($stream, $copy)) {
                throw new RuntimeException('The file could not be copied from the storage.');
            }
            rewind($copy);

            return $copy;
        } finally {
            fclose($stream);
        }
    }

    public function getResourceFileUrl(?ResourceNode $resourceNode, array $extraParams = [], ?int $referenceType = null, ?ResourceFile $resourceFile = null): string
    {
        try {
            $file = $resourceFile ?? $resourceNode?->getFirstResourceFile();

            if ($file) {
                $params = [
                    'tool' => $resourceNode->getResourceType()->getTool(),
                    'type' => $resourceNode->getResourceType(),
                    'id' => $resourceNode->getUuid(),
                ];

                if ($resourceFile) {
                    $params['resourceFileId'] = $resourceFile->getId();
                }

                if (!empty($extraParams)) {
                    $params = array_merge($params, $extraParams);
                }

                $referenceType ??= UrlGeneratorInterface::ABSOLUTE_PATH;

                $mode = $params['mode'] ?? 'view';
                // Remove mode from params and sent directly to the controller.
                unset($params['mode']);

                switch ($mode) {
                    case 'download':
                        return $this->router->generate('chamilo_core_resource_download', $params, $referenceType);

                    case 'view':
                        return $this->router->generate('chamilo_core_resource_view', $params, $referenceType);
                }
            }

            return '';
        } catch (Throwable $exception) {
            throw new FileNotFoundException(null, 0, $exception, $resourceNode->getTitle());
        }
    }

    /**
     * @todo filter files, check status
     */
    public function getSize(ResourceNode $resourceNode, ResourceType $type, ?Course $course = null, ?Session $session = null): int
    {
        $qb = $this->createQueryBuilder('node')
            ->select('SUM(file.size) as total')
            ->innerJoin('node.resourceFiles', 'file')
            ->innerJoin('node.resourceLinks', 'l')
            ->where('node.resourceType = :type')
            ->andWhere('node.parent = :parentNode')
            ->andWhere('file IS NOT NULL')
        ;

        $params = [];
        if (null !== $course) {
            $qb->andWhere('l.course = :course');
            $params['course'] = $course;
        }
        $params['parentNode'] = $resourceNode;
        $params['type'] = $type;

        /** @var ArrayCollection<int, Parameter> $parameters */
        $parameters = new ArrayCollection(array_map(
            static fn ($name, $value): Parameter => new Parameter($name, $value),
            array_keys($params),
            array_values($params)
        ));

        $qb->setParameters($parameters);

        return (int) $qb->getQuery()->getSingleScalarResult();
    }

    /**
     * Get a local path to read a file, for code that cannot use a stream.
     *
     * With a local storage, it is the stored file itself: never change, move or delete it. With a remote storage (S3,
     * Google Cloud...), it is a temporary copy, deleted at the end of the request.
     *
     * @return string|null null if the file cannot be read, see getUnreadableFiles()
     */
    public function getLocalPath(ResourceFile $resourceFile): ?string
    {
        $filename = (string) $this->getFilename($resourceFile);
        if ('' === $filename) {
            return null;
        }

        if (isset($this->localCopies[$filename]) && is_file($this->localCopies[$filename])) {
            return $this->localCopies[$filename];
        }

        $stream = null;

        try {
            $stream = $this->getFileSystem()->readStream($filename);
            $metadata = stream_get_meta_data($stream);
            if ('plainfile' === $metadata['wrapper_type'] && is_file($metadata['uri'] ?? '')) {
                return $metadata['uri'];
            }

            return $this->localCopies[$filename] = $this->copyToLocalFile($stream, basename($filename));
        } catch (Throwable $exception) {
            $this->unreadableFiles[$filename] = $resourceFile->getOriginalName() ?: basename($filename);
            error_log('Resource file '.$filename.' could not be read: '.$exception->getMessage());

            return null;
        } finally {
            if (\is_resource($stream)) {
                fclose($stream);
            }
        }
    }

    /**
     * Original names of the files getLocalPath() could not read, so the user can be told what is missing.
     *
     * @return list<string>
     */
    public function getUnreadableFiles(): array
    {
        return array_values($this->unreadableFiles);
    }

    /**
     * Called between two requests or messages when the process handles several of them.
     */
    public function reset(): void
    {
        if (null !== $this->localCopiesDir) {
            (new Filesystem())->remove($this->localCopiesDir);
        }
        $this->localCopiesDir = null;
        $this->localCopies = [];
        $this->unreadableFiles = [];
    }

    /**
     * @param resource $stream
     */
    private function copyToLocalFile($stream, string $name): string
    {
        $filesystem = new Filesystem();
        if (null === $this->localCopiesDir) {
            $this->localCopiesDir = sys_get_temp_dir().'/chamilo_files_'.bin2hex(random_bytes(8));
            $filesystem->mkdir($this->localCopiesDir, 0o700);
            register_shutdown_function([$this, 'reset']);
        }

        // One directory per file, to keep its name and extension
        $path = $this->localCopiesDir.'/'.\count($this->localCopies).'/'.$name;
        $filesystem->mkdir(\dirname($path), 0o700);

        $copy = fopen($path, 'w');
        if (false === $copy) {
            throw new RuntimeException('Temporary file not writable.');
        }
        $copied = stream_copy_to_stream($stream, $copy);
        if (!fclose($copy) || false === $copied) {
            throw new RuntimeException('The file could not be copied from the storage.');
        }

        return $path;
    }

    public function findByResourceTypeAndCourse(string $type, Course $course): array
    {
        $qb = $this->createQueryBuilder('node');

        return $qb
            ->innerJoin('node.resourceType', 'resourceType')
            ->innerJoin('node.resourceLinks', 'resourceLinks')
            ->where($qb->expr()->eq('resourceType.title', ':resourceType'))
            ->andWhere($qb->expr()->eq('resourceLinks.course', ':course'))
            ->setParameter('resourceType', $type)
            ->setParameter('course', (int) $course->getId())
            ->getQuery()
            ->getResult()
        ;
    }
    public function isPersonalFileNode(ResourceNode $resourceNode): bool
    {
        $resourceNodeId = $resourceNode->getId();
        if (null === $resourceNodeId) {
            return false;
        }

        return false !== $this->getEntityManager()->getConnection()->fetchOne(
            'SELECT 1 FROM personal_file WHERE resource_node_id = :resourceNodeId LIMIT 1',
            ['resourceNodeId' => $resourceNodeId]
        );
    }
}
