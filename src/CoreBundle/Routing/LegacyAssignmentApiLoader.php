<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Routing;

use Symfony\Component\Config\Loader\Loader;
use Symfony\Component\Config\Loader\LoaderInterface;
use Symfony\Component\DependencyInjection\Attribute\AsDecorator;
use Symfony\Component\Routing\RouteCollection;

/**
 * Keeps the API paths the assignments had before 3.1 (/api/c_student_publications...) for the external applications.
 *
 * Each one is a second route to the same operation, so an IRI with the previous name is accepted in a request too.
 * The answers and the documentation only use the current names.
 */
#[AsDecorator('api_platform.route_loader')]
final class LegacyAssignmentApiLoader extends Loader
{
    private const string NAME_SUFFIX = '_before_3_1';

    public function __construct(
        private readonly LoaderInterface $inner,
    ) {
        parent::__construct();
    }

    public function load(mixed $resource, ?string $type = null): RouteCollection
    {
        /** @var RouteCollection $routes */
        $routes = $this->inner->load($resource, $type);

        foreach ($routes->all() as $name => $route) {
            $path = self::legacyPath($route->getPath());
            if (null !== $path) {
                $routes->add($name.self::NAME_SUFFIX, (clone $route)->setPath($path));
            }
        }

        return $routes;
    }

    public function supports(mixed $resource, ?string $type = null): bool
    {
        return $this->inner->supports($resource, $type);
    }

    private static function legacyPath(string $path): ?string
    {
        if (!preg_match('#^/c_assignment(s|_settings|_comments|_corrections|_rel_users|_rel_documents)(?=[/.{]|$)#', $path, $matches)) {
            return null;
        }

        $suffix = '_settings' === $matches[1] ? '_assignments' : $matches[1];

        return '/c_student_publication'.$suffix.substr($path, \strlen($matches[0]));
    }
}
