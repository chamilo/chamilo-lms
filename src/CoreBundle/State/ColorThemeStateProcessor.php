<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\Metadata\Patch;
use ApiPlatform\Metadata\Put;
use ApiPlatform\State\ProcessorInterface;
use Chamilo\CoreBundle\Entity\AccessUrlRelColorTheme;
use Chamilo\CoreBundle\Entity\ColorTheme;
use Chamilo\CoreBundle\Helpers\AccessUrlHelper;
use Doctrine\ORM\EntityManagerInterface;
use League\Flysystem\FilesystemOperator;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

use const DIRECTORY_SEPARATOR;
use const PHP_EOL;

/**
 * @implements ProcessorInterface<ColorTheme, ColorTheme|void>
 */
final readonly class ColorThemeStateProcessor implements ProcessorInterface
{
    public function __construct(
        private ProcessorInterface $persistProcessor,
        private AccessUrlHelper $accessUrlHelper,
        private EntityManagerInterface $entityManager,
        #[Autowire(service: 'oneup_flysystem.themes_filesystem')]
        private FilesystemOperator $filesystem,
    ) {}

    public function process($data, Operation $operation, array $uriVariables = [], array $context = []): ?ColorTheme
    {
        \assert($data instanceof ColorTheme);

        $accessUrl = $this->accessUrlHelper->getCurrent();

        // An update may only touch a theme already bound to the current portal.
        if (($operation instanceof Put || $operation instanceof Patch)
            && !$accessUrl->getColorThemeByTheme($data)
        ) {
            throw new NotFoundHttpException('Color theme not found.');
        }

        // The variables are written into a stylesheet: only colour variables holding an RGB triplet get there.
        $this->assertValidVariables($data->getVariables());

        /** @var ColorTheme $colorTheme */
        $colorTheme = $this->persistProcessor->process($data, $operation, $uriVariables, $context);

        if ($colorTheme) {
            $accessUrlRelColorTheme = $accessUrl->getColorThemeByTheme($colorTheme);

            if (!$accessUrlRelColorTheme) {
                $accessUrlRelColorTheme = (new AccessUrlRelColorTheme())->setColorTheme($colorTheme);

                $accessUrl->addColorTheme($accessUrlRelColorTheme);
            }

            $this->entityManager->flush();

            $contentParts = [];
            $contentParts[] = ':root {';

            foreach ($colorTheme->getVariables() as $variable => $value) {
                $contentParts[] = "  $variable: $value;";
            }

            $contentParts[] = '}';

            $this->filesystem->createDirectory($colorTheme->getSlug());
            $this->filesystem->write(
                $colorTheme->getSlug().DIRECTORY_SEPARATOR.'colors.css',
                implode(PHP_EOL, $contentParts)
            );
        }

        return $colorTheme;
    }

    private function assertValidVariables(array $variables): void
    {
        foreach ($variables as $name => $value) {
            if (!\is_string($name) || !preg_match('/^--color-[a-z0-9-]{1,60}$/D', $name)
                || !\is_string($value) || !preg_match('/^-?\d{1,3}\s+-?\d{1,3}\s+-?\d{1,3}$/D', trim($value))
            ) {
                throw new BadRequestHttpException('Invalid theme color variable.');
            }
        }
    }
}
