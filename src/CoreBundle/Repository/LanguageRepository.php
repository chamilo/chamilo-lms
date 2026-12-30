<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Repository;

use Chamilo\CoreBundle\Entity\Language;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\NonUniqueResultException;
use Doctrine\ORM\NoResultException;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBagInterface;

/**
 * @extends ServiceEntityRepository<Language>
 */
class LanguageRepository extends ServiceEntityRepository
{
    public function __construct(
        ManagerRegistry $registry,
        private readonly ParameterBagInterface $parameterBag,
        private readonly SettingsManager $settingsManager
    ) {
        parent::__construct($registry, Language::class);
    }

    public function getAllAvailable($excludeDefaultLocale = false): QueryBuilder
    {
        $qb = $this->createQueryBuilder('l');

        $qb->where($qb->expr()->eq('l.available', ':avail'))
            ->setParameter('avail', true)
            ->orderBy('l.originalName', 'ASC')
        ;

        if ($excludeDefaultLocale) {
            $qb->andWhere($qb->expr()->neq('l.isocode', ':iso_base'))
                ->setParameter('iso_base', $this->parameterBag->get('locale'))
            ;
        }

        return $qb;
    }

    /**
     * Maps every sub-language's isocode to its parent's isocode (e.g. 'fr_69' => 'fr_FR').
     * Used to feed the Vue i18n fallback chain, since array hydration of
     * getAllAvailable() drops the un-joined 'parent' association.
     *
     * @return array<string, string>
     */
    public function getParentIsocodesByChildIsocode(): array
    {
        $rows = $this->createQueryBuilder('l')
            ->select('l.isocode AS childIso', 'p.isocode AS parentIso')
            ->innerJoin('l.parent', 'p')
            ->getQuery()
            ->getArrayResult()
        ;

        return array_column($rows, 'parentIso', 'childIso');
    }

    /**
     * @return array<string,null|string> [isocode => original_name]
     */
    public function getAllAvailableToArray(
        bool $onlyActive = true,
        bool $includePlatformDefault = false
    ): array {
        $qb = $this->getAllAvailable();

        if (!$onlyActive) {
            $qb->resetDQLPart('where');
            $qb->orderBy('l.englishName', 'ASC');
        }

        /** @var Language[] $languages */
        $languages = $qb->getQuery()->getResult();

        $list = [];

        /** @var Language $language */
        foreach ($languages as $language) {
            $list[$language->getIsocode()] = $language->getOriginalName();
        }

        if ($includePlatformDefault) {
            $defaultIso = $this->getPlatformDefaultIso();
            if ($defaultIso && !isset($list[$defaultIso])) {
                $default = $this->findOneBy(['isocode' => $defaultIso]);
                if ($default instanceof Language) {
                    $list[$default->getIsocode()] = $default->getOriginalName();
                }
            }
        }

        return $list;
    }

    public function getPlatformDefaultIso(): ?string
    {
        $iso = trim((string) $this->settingsManager->getSetting('language.platform_language', true));
        if ('' !== $iso) {
            return $iso;
        }

        $englishName = trim((string) $this->settingsManager->getSetting('language.platformLanguage'));
        if ('' === $englishName) {
            return null;
        }

        $lang = $this->findOneBy(['englishName' => $englishName]);

        return $lang?->getIsocode();
    }

    /**
     * Convenience for forms: ordered by englishName, labels = original_name,
     * and includes platform default ISO if it is not active.
     *
     * @return array<string,null|string> [isocode => original_name]
     */
    public function getAllForSelectIncludePlatformDefault(): array
    {
        return $this->getAllAvailableToArray(true, true);
    }

    /**
     * Get all the sub languages that are made available by the admin.
     *
     * @return Collection|Language[]
     */
    public function findAllSubLanguages()
    {
        $qb = $this->createQueryBuilder('l');
        $qb->select('l')
            ->where(
                $qb->expr()->eq('l.available', true)
            )
            ->andWhere(
                $qb->expr()->isNotNull('l.parent')
            )
        ;

        return $qb->getQuery()->getResult();
    }

    /**
     * Looks up display names for a fixed list of isocodes, regardless of
     * whether the language is currently available/active.
     *
     * @param string[] $isocodes
     *
     * @return array<string,string> [isocode => original_name]
     */
    public function findNamesByIsocodes(array $isocodes): array
    {
        $isocodes = array_values(array_unique(array_filter($isocodes, static fn ($isocode) => '' !== $isocode)));
        if ([] === $isocodes) {
            return [];
        }

        $rows = $this->createQueryBuilder('l')
            ->select('l.isocode AS isocode', 'l.originalName AS originalName')
            ->where('l.isocode IN (:isocodes)')
            ->setParameter('isocodes', $isocodes)
            ->getQuery()
            ->getArrayResult()
        ;

        return array_column($rows, 'originalName', 'isocode');
    }

    public function findByIsoCode(string $isoCode): ?Language
    {
        $qb = $this->createQueryBuilder('l');
        $qb->where('l.isocode = :isoCode')
            ->setParameter('isoCode', $isoCode)
            ->setMaxResults(1)
        ;

        try {
            return $qb->getQuery()->getSingleResult();
        } catch (NonUniqueResultException|NoResultException) {
            return null;
        }
    }

    /**
     * A language, available or not, by its isocode or else by its name in English.
     */
    public function findByIsoCodeOrEnglishName(string $value): ?Language
    {
        return '' === $value ? null : $this->findByIsoCode($value) ?? $this->findOneBy(['englishName' => $value]);
    }

    public function findFirstAvailableByIsoPrefix(string $prefix): ?Language
    {
        try {
            return $this->createQueryBuilder('l')
                ->where('l.isocode LIKE :prefix')
                ->andWhere('l.available = true')
                ->orderBy('l.isocode', 'ASC')
                ->setMaxResults(1)
                ->setParameter('prefix', $prefix.'_%')
                ->getQuery()
                ->getOneOrNullResult()
            ;
        } catch (NonUniqueResultException) {
            return null;
        }
    }

    /**
     * Resolves either an isocode (e.g. "es"), a human-readable title (e.g.
     * "Spanish", "Español"), or a bare ISO-639 prefix (e.g. "en" matching
     * the available "en_US") to the matching available language.
     */
    public function findOneAvailableByTitleOrCode(string $value): ?Language
    {
        $value = trim($value);
        if ('' === $value) {
            return null;
        }

        $normalized = mb_strtolower(str_replace('-', '_', $value));

        try {
            $exact = $this->createQueryBuilder('l')
                ->andWhere('l.available = true')
                ->andWhere('LOWER(l.isocode) = :value OR LOWER(l.englishName) = :value OR LOWER(l.originalName) = :value')
                ->setParameter('value', $normalized)
                ->setMaxResults(1)
                ->getQuery()
                ->getOneOrNullResult()
            ;
        } catch (NonUniqueResultException) {
            $exact = null;
        }

        if ($exact instanceof Language) {
            return $exact;
        }

        $baseIso = explode('_', $normalized, 2)[0];
        if (1 === preg_match('/^[a-z]{2,3}$/', $baseIso)) {
            return $this->findFirstAvailableByIsoPrefix($baseIso);
        }

        return null;
    }
}
