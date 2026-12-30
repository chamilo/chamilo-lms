<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Service\Gradebook;

use Chamilo\CoreBundle\Component\Gradebook\CourseCompletionRuleEvaluator;
use Chamilo\CoreBundle\Entity\CourseRelUser;
use Chamilo\CoreBundle\Entity\GradebookCategory;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\CoreBundle\State\Gradebook\GradebookScoreCalculator;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\ORM\EntityManagerInterface;

final readonly class AdminGradebookReport
{
    public function __construct(
        private EntityManagerInterface $em,
        private AdminGradebookAccess $access,
        private SettingsManager $settings,
        private GradebookScoreCalculator $scores,
    ) {}

    public function build(GradebookCategory $category, array $ids, int $offset, int $limit): array
    {
        $config = $this->settings->getSetting('gradebook.gradebook_dependency_mandatory_courses', true);
        if (\is_string($config)) {
            $config = json_decode($config, true) ?? @unserialize($config, ['allowed_classes' => false, 'max_depth' => 3]);
        }
        $configured = \is_array($config) ? ($config['courses'] ?? []) : [];
        $mandatory = [];
        foreach (\is_array($configured) ? $configured : [] as $id) {
            if ((\is_int($id) || (\is_string($id) && ctype_digit($id))) && (int) $id > 0) {
                $mandatory[(int) $id] = (int) $id;
            }
        }

        $report = ['mandatory' => $this->access->courseOptions($mandatory, false), 'items' => [], 'total' => 0];
        if (!$ids) {
            return $report;
        }

        // Page the union of directly subscribed learners before calculating scores.
        $db = $this->em->getConnection();
        $from = ' FROM course_rel_user r
            INNER JOIN '.$db->quoteIdentifier('user').' u ON u.id = r.user_id
            INNER JOIN access_url_rel_user a ON a.user_id = u.id AND a.access_url_id = :portal
            WHERE r.c_id IN (:courses) AND r.status = :student AND u.active <> :deleted
            AND EXISTS (SELECT 1 FROM gradebook_category g WHERE g.c_id = r.c_id
                AND g.parent_id IS NULL AND g.session_id IS NULL)';
        $params = ['courses' => $ids, 'student' => CourseRelUser::STUDENT, 'deleted' => User::SOFT_DELETED, 'portal' => $this->access->portal()];
        $types = ['courses' => ArrayParameterType::INTEGER];
        $report['total'] = (int) $db->fetchOne('SELECT COUNT(DISTINCT u.id)'.$from, $params, $types);
        $sql = $db->getDatabasePlatform()->modifyLimitQuery('SELECT DISTINCT u.id'.$from.' ORDER BY u.id', $limit, $offset);
        $users = $db->fetchFirstColumn($sql, $params, $types);
        if (!$users) {
            return $report;
        }

        $enrolments = $db->fetchAllAssociative(
            'SELECT DISTINCT r.user_id, r.c_id, r.status FROM course_rel_user r
             INNER JOIN access_url_rel_course a ON a.c_id = r.c_id AND a.access_url_id = :portal
             INNER JOIN course c ON c.id = r.c_id AND c.deleted_at IS NULL
             WHERE r.user_id IN (:users)',
            ['portal' => $params['portal'], 'users' => $users],
            ['users' => ArrayParameterType::INTEGER],
        );
        $sticky = $db->fetchFirstColumn(
            'SELECT DISTINCT c.id FROM course c
             INNER JOIN access_url_rel_course a ON a.c_id = c.id AND a.access_url_id = :portal
             WHERE c.sticky = 1 AND c.deleted_at IS NULL AND EXISTS (SELECT 1 FROM course_rel_user r WHERE r.c_id = c.id)',
            ['portal' => $params['portal']],
        );
        $inside = $outside = [];
        $dependencies = array_fill_keys($ids, false);
        $others = array_diff_key(array_fill_keys($sticky, false), $dependencies);
        foreach ($enrolments as $row) {
            $cid = (int) $row['c_id'];
            $uid = (int) $row['user_id'];
            if (!isset($dependencies[$cid])) {
                $outside[$uid][$cid] = false;
            } elseif (CourseRelUser::STUDENT === (int) $row['status']) {
                $inside[$uid][$cid] = false;
            }
        }

        $courseIds = array_unique(array_merge($ids, $sticky, array_column($enrolments, 'c_id')));
        $categories = $this->access->categories()->andWhere('g.session IS NULL AND g.parent IS NULL')
            ->andWhere('c.id IN (:courses)')->setParameter('courses', array_values($courseIds))
            ->orderBy('g.id')->getQuery()->getResult()
        ;
        $roots = [];
        foreach ($categories as $root) {
            $roots[$root->getCourse()->getId()] ??= $root;
        }
        $evaluator = new CourseCompletionRuleEvaluator($db);
        foreach ($this->em->getRepository(User::class)->findBy(['id' => $users], ['id' => 'ASC']) as $user) {
            $uid = $user->getId();
            $results = ($inside[$uid] ?? []) + ($outside[$uid] ?? []) + $others;
            foreach ($results as $cid => $_) {
                $results[$cid] = isset($roots[$cid]) && $this->passed($roots[$cid], $user, $evaluator);
            }
            $report['items'][] = ['id' => $uid, 'name' => $user->getFullName()] + AdminGradebookRules::progress(
                array_intersect_key($results, $dependencies),
                array_diff_key($results, $dependencies),
                $mandatory,
                (int) $category->getMinimumToValidate(),
                (int) $category->getGradeBooksToValidateInDependence(),
            );
        }

        return $report;
    }

    private function passed(GradebookCategory $root, User $user, CourseCompletionRuleEvaluator $evaluator): bool
    {
        $course = $root->getCourse();
        $minimum = (float) $root->getCertifMinScore();
        $rule = $evaluator->evaluate((int) $user->getId(), (int) $course->getId(), $course->getCode(), $minimum, 0);
        if (!empty($rule['supported'])) {
            return !empty($rule['complete']) && isset($rule['score']) && (float) $rule['score'] >= $minimum;
        }

        // Dependency reports sum item weights directly, without normalizing by the root weight.
        $sum = 0.0;
        $stack = [$root];
        while ($stack) {
            $current = array_pop($stack);
            foreach ($current->getSubCategories() as $child) {
                if (null === $child->getSession() && $child->getCourse()->getId() === $course->getId()) {
                    $stack[] = $child;
                }
            }
            foreach ($current->getEvaluations() as $evaluation) {
                if ($evaluation->getCourse()->getId() === $course->getId() && $evaluation->getWeight() > 0) {
                    $result = $this->scores->calculateEvaluation($evaluation, $user);
                    if ($result['maxScore'] > 0) {
                        $sum += (float) $result['weightedScore'];
                    }
                }
            }
            foreach ($current->getLinks() as $link) {
                if ($link->getCourse()->getId() === $course->getId() && $link->getWeight() > 0) {
                    $result = $this->scores->calculateLink($link, $user, $course, null);
                    if ($result['maxScore'] > 0) {
                        $sum += (float) $result['weightedScore'];
                    }
                }
            }
        }

        return $sum >= $minimum;
    }
}
