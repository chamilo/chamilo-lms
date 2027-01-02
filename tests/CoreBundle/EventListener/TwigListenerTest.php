<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\EventListener;

use Chamilo\CoreBundle\Entity\Language;
use Chamilo\CoreBundle\EventListener\TwigListener;
use Chamilo\CoreBundle\Helpers\AccessUrlHelper;
use Chamilo\CoreBundle\Helpers\LanguageHelper;
use Chamilo\CoreBundle\Helpers\UserHelper;
use Chamilo\CoreBundle\Repository\LanguageRepository;
use Doctrine\ORM\Query;
use Doctrine\ORM\QueryBuilder;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Serializer\SerializerInterface;
use Twig\Environment;
use Twig\Loader\ArrayLoader;

final class TwigListenerTest extends TestCase
{
    /**
     * The listener runs on every request, API calls included: one query per available language would slow down the
     * whole platform. Only the two lookups of the language of the request are accepted.
     */
    public function testTheDirectionOfTheLanguagesNeedsNoQueryForEachOfThem(): void
    {
        $rows = [['isocode' => 'ar'], ['isocode' => 'ar_69'], ['isocode' => 'es'], ['isocode' => 'fr_69']];

        $query = $this->createStub(Query::class);
        $query->method('getArrayResult')->willReturn($rows);
        $queryBuilder = $this->createStub(QueryBuilder::class);
        $queryBuilder->method('getQuery')->willReturn($query);

        $lookups = 0;
        $repository = $this->createStub(LanguageRepository::class);
        $repository->method('getAllAvailable')->willReturn($queryBuilder);
        $repository->method('getParentIsocodesByChildIsocode')->willReturn(['ar_69' => 'ar', 'fr_69' => 'fr_FR']);
        $repository->method('findByIsoCode')->willReturnCallback(static function () use (&$lookups): ?Language {
            $lookups++;

            return null;
        });

        $request = new Request();
        $requestStack = new RequestStack();
        $requestStack->push($request);
        $userHelper = $this->createStub(UserHelper::class);
        $twig = new Environment(new ArrayLoader());

        (new TwigListener(
            $twig,
            $this->createStub(SerializerInterface::class),
            $repository,
            $userHelper,
            $this->createStub(AccessUrlHelper::class),
            new LanguageHelper($repository, $requestStack, $userHelper),
        ))(new ControllerEvent(
            $this->createStub(HttpKernelInterface::class),
            static fn () => null,
            $request,
            HttpKernelInterface::MAIN_REQUEST,
        ));

        self::assertLessThanOrEqual(2, $lookups, 'The languages are looked up one by one.');

        // A sub-language has the direction of its parent
        self::assertSame(
            ['ar' => 'rtl', 'ar_69' => 'rtl', 'es' => 'ltr', 'fr_69' => 'ltr'],
            array_column(json_decode($twig->getGlobals()['languages_json'], true), 'direction', 'isocode'),
        );
    }
}
