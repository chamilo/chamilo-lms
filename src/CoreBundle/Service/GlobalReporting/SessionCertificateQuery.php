<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Service\GlobalReporting;

use Chamilo\CoreBundle\ApiResource\GlobalReporting\SessionCertificateReport;
use Chamilo\CoreBundle\Entity\ExtraField;
use Chamilo\CoreBundle\Entity\ExtraFieldValues;
use Chamilo\CoreBundle\Entity\GradebookCategory;
use Chamilo\CoreBundle\Entity\GradebookCertificate;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\SessionRelCourseRelUser;
use Chamilo\CoreBundle\Entity\SessionRelUser;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Helpers\AccessUrlHelper;
use Chamilo\CoreBundle\Helpers\PluginHelper;
use Chamilo\CoreBundle\Repository\Node\AccessUrlRepository;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Contracts\Translation\TranslatorInterface;

use const FILTER_VALIDATE_INT;
use const PATHINFO_FILENAME;
use const PHP_SESSION_ACTIVE;

final readonly class SessionCertificateQuery
{
    private const int ALPHANUMERIC = 21;

    public function __construct(
        private GlobalReportingContextResolver $resolver,
        private EntityManagerInterface $em,
        private AccessUrlHelper $urls,
        private AccessUrlRepository $portals,
        private RequestStack $requests,
        private PluginHelper $plugins,
        private TranslatorInterface $translator,
    ) {}

    public function report(array $params): SessionCertificateReport
    {
        [$out, $query, $zone] = $this->prepare($params);
        if (null === $query) {
            return $out;
        }
        $page = filter_var($params['page'] ?? 1, FILTER_VALIDATE_INT);
        $size = filter_var($params['size'] ?? 20, FILTER_VALIDATE_INT);
        if (!$page || $page < 1 || $page > 1000000 || !$size || $size < 1 || $size > 500) {
            throw new BadRequestHttpException('Invalid page.');
        }

        $out->total = (int) (clone $query)->select('COUNT(DISTINCT cert.id)')->getQuery()->getSingleScalarResult();
        $out->items = $this->rows($query, $zone, ($page - 1) * $size, $size);

        return $out;
    }

    public function export(array $params): iterable
    {
        [$out, $query, $zone] = $this->prepare($params);
        if (null === $query) {
            throw new BadRequestHttpException('Invalid selection.');
        }

        return $this->csv($out, $query, $zone);
    }

    private function prepare(array $params): array
    {
        $ctx = $this->resolver->resolve();
        $portal = $this->urls->getCurrent();
        $actor = $ctx->currentUser;
        if (!$actor->isActive() || !$portal || !$this->portals->isUrlActiveForUser($portal, $actor)
            || (!$ctx->isAdministrator && !$ctx->isHumanResourcesManager && !$actor->isTeacher())
            || ($this->portals->count([]) > 1 && $portal->getUrl() !== $this->requests->getCurrentRequest()?->getSchemeAndHttpHost().'/')
        ) {
            throw new AccessDeniedHttpException();
        }

        $out = new SessionCertificateReport();
        $zone = new DateTimeZone(\in_array($actor->getTimezone(), DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC), true) ? $actor->getTimezone() : 'UTC');
        $scope = $this->em->createQueryBuilder()->from(Session::class, 's')
            ->innerJoin('s.urls', 'sp')->innerJoin('s.courses', 'sc')->innerJoin('sc.course', 'c')->innerJoin('c.urls', 'cp')
            ->where('sp.url = :portal AND cp.url = :portal AND c.deletedAt IS NULL')->setParameter('portal', $ctx->accessUrlId)
        ;
        if (!$ctx->isAdministrator) {
            $scope->setParameter('viewer', $actor->getId());
            $relation = 'EXISTS (SELECT sr.id FROM '.SessionRelUser::class.' sr WHERE sr.session = s AND sr.user = :viewer AND sr.relationType = :role)';
            if ($ctx->isHumanResourcesManager) {
                $scope->andWhere($relation)->setParameter('role', Session::HRM);
            } else {
                $scope->andWhere('('.$relation.' OR EXISTS (SELECT cr.id FROM '.SessionRelCourseRelUser::class.' cr WHERE cr.session = s AND cr.course = c AND cr.user = :viewer AND cr.status = :coach))')
                    ->setParameter('role', Session::GENERAL_COACH)->setParameter('coach', Session::COURSE_COACH)
                ;
            }
        }

        $sessions = (clone $scope)->select('DISTINCT s.id AS sessionId, s.title AS label')->orderBy('s.title', 'ASC')->addOrderBy('s.id', 'ASC')->getQuery()->getArrayResult();
        $out->sessions = $sessions;
        $sid = filter_var($params['session_id'] ?? 0, FILTER_VALIDATE_INT);
        if (false === $sid || $sid < 0) {
            throw new BadRequestHttpException('Invalid selection.');
        }
        if ($sid && !\in_array($sid, array_map('intval', array_column($sessions, 'sessionId')), true)) {
            throw new AccessDeniedHttpException();
        }

        $out->fields = $this->fields();
        if (!$sid) {
            return [$out, null, $zone];
        }

        $query = $scope->innerJoin(GradebookCategory::class, 'cat', 'WITH', 'cat.course = c AND cat.session = s')
            ->innerJoin(GradebookCertificate::class, 'cert', 'WITH', 'cert.category = cat')
            ->innerJoin('cert.user', 'u')->innerJoin('u.portals', 'up')
            ->andWhere('s.id = :sid AND up.url = :portal AND u.active <> :deleted')
            ->setParameter('sid', $sid)->setParameter('deleted', User::SOFT_DELETED)
        ;
        $plugin = ['session_id' => $sid];
        foreach (['date_begin', 'date_end'] as $key) {
            $day = $params[$key] ?? '';
            if ('' === $day) {
                continue;
            }
            if (!\is_string($day) || !preg_match('/\A(\d{4})-(\d{2})-(\d{2})\z/', $day, $parts)
                || !checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])) {
                throw new BadRequestHttpException('Invalid date range');
            }
            $plugin[$key] = $day;
            $boundary = new DateTimeImmutable($day, $zone);
            if ('date_end' === $key) {
                $boundary = $boundary->modify('+1 day');
            }
            $query->andWhere('date_begin' === $key ? 'cert.createdAt >= :date_begin' : 'cert.createdAt < :date_end')
                ->setParameter($key, $boundary->setTimezone(new DateTimeZone('UTC')))
            ;
        }
        if (isset($plugin['date_begin'], $plugin['date_end']) && $plugin['date_begin'] > $plugin['date_end']) {
            throw new BadRequestHttpException('Invalid date range');
        }

        $known = [];
        foreach ($out->fields as $index => $field) {
            $key = 'extra_'.$field['variable'];
            $known[$key] = true;
            $value = $params[$key] ?? '';
            if (ExtraField::FIELD_TYPE_RADIO === $field['type'] && \is_array($value)) {
                $value = $value[$key] ?? null;
            }
            if ('' === $value) {
                continue;
            }
            if (!\is_string($value) || mb_strlen($value) > 255) {
                throw new BadRequestHttpException('Invalid selection.');
            }
            $plugin[$key] = ExtraField::FIELD_TYPE_RADIO === $field['type'] ? [$key => $value] : $value;
            $alias = 'fv'.$index;
            $match = $field['partial'] ? "LOCATE(LOWER(:v$index), LOWER($alias.fieldValue)) > 0" : "$alias.fieldValue = :v$index";
            $query->andWhere('EXISTS (SELECT '.$alias.'.id FROM '.ExtraFieldValues::class." $alias WHERE $alias.itemId = u.id AND $alias.field = :f$index AND $match)")
                ->setParameter('f'.$index, $field['id'])->setParameter('v'.$index, $value)
            ;
        }
        foreach ($params as $key => $value) {
            if (str_starts_with((string) $key, 'extra_') && !isset($known[$key]) && '' !== $value) {
                throw new BadRequestHttpException('Invalid selection.');
            }
        }

        if (($ctx->isAdministrator || $ctx->isHumanResourcesManager)
            && \in_array($this->plugins->getPluginSetting('customcertificate', 'enable_plugin_customcertificate'), [true, 'true'], true)
        ) {
            $out->pluginUrl = '/plugin/CustomCertificate/src/export_pdf_all_in_one.php?'.http_build_query($plugin);
        }
        if (PHP_SESSION_ACTIVE === session_status()) {
            session_write_close();
        }

        return [$out, $query, $zone];
    }

    private function fields(): array
    {
        $fields = $this->em->createQueryBuilder()->select('f', 'opt')->from(ExtraField::class, 'f')
            ->leftJoin('f.options', 'opt')->where('f.itemType = :user AND f.filter = true')->setParameter('user', ExtraField::USER_FIELD_TYPE)
            ->orderBy('f.fieldOrder', 'ASC')->addOrderBy('f.id', 'ASC')->addOrderBy('opt.optionOrder', 'ASC')->getQuery()->getResult()
        ;
        $result = [];
        foreach ($fields as $field) {
            $choices = [];
            if (\in_array($field->getValueType(), [ExtraField::FIELD_TYPE_RADIO, ExtraField::FIELD_TYPE_SELECT], true)) {
                foreach ($field->getOptions() as $option) {
                    $choices[] = ['value' => (string) $option->getValue(), 'label' => $option->getDisplayText() ?: $option->getValue()];
                }
            }
            $result[] = [
                'id' => $field->getId(),
                'variable' => $field->getVariable(),
                'label' => $field->getDisplayText() ?: $field->getVariable(),
                'type' => $field->getValueType(),
                'partial' => \in_array($field->getValueType(), [ExtraField::FIELD_TYPE_TEXT, self::ALPHANUMERIC], true),
                'options' => $choices,
            ];
        }

        return $result;
    }

    private function rows(QueryBuilder $query, DateTimeZone $zone, int $offset, int $limit): array
    {
        $rows = (clone $query)->select('DISTINCT cert.id AS id, u.id AS learnerId, u.firstname, u.lastname, u.username, s.title AS sessionTitle, c.title AS courseTitle, cert.scoreCertificate AS score, cert.createdAt AS issued, cert.pathCertificate AS filePath')
            ->orderBy('cert.createdAt', 'DESC')->addOrderBy('cert.id', 'DESC')->setFirstResult($offset)->setMaxResults($limit)->getQuery()->getArrayResult()
        ;
        foreach ($rows as &$row) {
            $row['issued'] = DateTimeImmutable::createFromInterface($row['issued'])->setTimezone($zone)->format('Y-m-d H:i:s');
            $hash = pathinfo(basename((string) $row['filePath']), PATHINFO_FILENAME);
            $row['certificate'] = '' === $hash ? '' : '/certificates/'.rawurlencode($hash);
            unset($row['filePath']);
        }

        return $rows;
    }

    private function csv(SessionCertificateReport $out, QueryBuilder $query, DateTimeZone $zone): iterable
    {
        $translate = $this->translator->trans(...);

        yield array_merge(array_map($translate, ['Session', 'Course', 'First name', 'Last name', 'Score', 'Date']), array_column($out->fields, 'label'));
        for ($offset = 0;; $offset += 250) {
            $rows = $this->rows($query, $zone, $offset, 250);
            if ([] === $rows) {
                break;
            }
            $values = [];
            if ([] !== $out->fields) {
                $results = $this->em->createQueryBuilder()->select('v.itemId AS learnerId, IDENTITY(v.field) AS fieldId, v.fieldValue AS stored')
                    ->from(ExtraFieldValues::class, 'v')->where('v.itemId IN (:users) AND v.field IN (:fields)')
                    ->setParameter('users', array_unique(array_column($rows, 'learnerId')))->setParameter('fields', array_column($out->fields, 'id'))
                    ->orderBy('v.id', 'ASC')->getQuery()->getArrayResult()
                ;
                foreach ($results as $result) {
                    $values[$result['learnerId']][$result['fieldId']] = $result['stored'];
                }
            }
            foreach ($rows as $row) {
                $line = [$row['sessionTitle'], $row['courseTitle'], $row['firstname'], $row['lastname'], $row['score'], $row['issued']];
                foreach ($out->fields as $field) {
                    $value = $values[$row['learnerId']][$field['id']] ?? '';
                    $line[] = match ($value) {
                        'true' => $translate('Yes'),
                        'false' => $translate('No'),
                        default => $value,
                    };
                }

                yield $line;
            }
            if (\count($rows) < 250) {
                break;
            }
        }
    }
}
