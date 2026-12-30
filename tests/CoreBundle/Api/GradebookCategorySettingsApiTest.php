<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Api;

use ApiPlatform\Symfony\Bundle\Test\Client;
use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\GradebookCategory;
use Chamilo\CoreBundle\Entity\GradebookEvaluation;
use Chamilo\CoreBundle\Entity\GradeComponents;
use Chamilo\CoreBundle\Entity\GradeModel;
use Chamilo\CoreBundle\Entity\Skill;
use Chamilo\CoreBundle\Entity\SkillRelGradebook;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Repository\Node\CourseRepository;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;
use DateTime;

/**
 * The rarer category actions: moving, hiding, locking, certificate rules, grade models and skills.
 * Several of them are reserved to administrators or switched on by platform settings, and a locked
 * gradebook is what keeps grades stable after a term closes, so who may do what is the point here.
 */
final class GradebookCategorySettingsApiTest extends AbstractApiTest
{
    use ChamiloTestTrait;
    use GradebookApiTestTrait;

    /**
     * @return array{course: Course, teacher: User, admin: User, client: Client, adminClient: Client, rootId: int, unitA: int, unitB: int}
     */
    private function bootstrap(string $suffix): array
    {
        /** @var CourseRepository $courseRepo */
        $courseRepo = self::getContainer()->get(CourseRepository::class);

        $course = $this->createCourse('Gb Set '.$suffix);
        $course->setVisibility(Course::REGISTERED);
        $teacher = $this->createUser('gb_set_teacher_'.$suffix);
        $admin = $this->createUser('gb_set_admin_'.$suffix, '', '', 'ROLE_ADMIN');
        $course->addUserAsTeacher($teacher);
        $courseRepo->update($course);

        $client = $this->gbClient($teacher);
        $rootId = $this->gbInitialize($client, $course);
        $adminClient = $this->gbClient($admin);
        $ctx = compact('course', 'teacher', 'admin', 'client', 'adminClient', 'rootId');
        $ctx['unitA'] = $this->action($ctx, ['action' => 'create', 'title' => 'Unit A', 'weight' => 40])['categoryId'];
        $ctx['unitB'] = $this->action($ctx, ['action' => 'create', 'title' => 'Unit B', 'weight' => 60])['categoryId'];

        return $ctx;
    }

    /**
     * @param array<string, mixed> $ctx
     * @param array<string, mixed> $payload
     *
     * @return array<string, mixed>
     */
    private function action(array $ctx, array $payload, bool $asAdmin = false): array
    {
        $client = $asAdmin ? $ctx['adminClient'] : $ctx['client'];
        $token = $this->gbGet($client, '/api/gradebook/overview', $ctx['course'])['csrfToken'];

        return $this->gbPost($client, '/api/gradebook/categories/action', $ctx['course'], $payload + ['submittedCsrfToken' => $token]);
    }

    private function category(int $id): GradebookCategory
    {
        $em = $this->getEntityManager();
        $em->clear();

        return $em->getRepository(GradebookCategory::class)->find($id);
    }

    /**
     * @param array<string, mixed> $ctx
     */
    private function evaluationIn(array $ctx, int $categoryId, string $title): int
    {
        $id = $this->gbPost($ctx['client'], '/api/gradebook/evaluations/action', $ctx['course'], [
            'action' => 'create',
            'categoryId' => $categoryId,
            'title' => $title,
            'weight' => 10,
            'maxScore' => 20,
            'submittedCsrfToken' => $this->gbGet($ctx['client'], '/api/gradebook/overview', $ctx['course'])['evaluationCsrfToken'],
        ])['evaluationId'];
        $this->assertResponseIsSuccessful();

        return $id;
    }

    // ---------------------------------------------------------------- move

    public function testACategoryCanBeMovedIntoAnotherButNeverIntoItselfOrTheRoot(): void
    {
        $ctx = $this->bootstrap('move');
        $nested = $this->action($ctx, ['action' => 'create', 'title' => 'Nested', 'weight' => 10, 'parentCategoryId' => $ctx['unitA']])['categoryId'];

        $this->action($ctx, ['action' => 'move', 'categoryId' => $ctx['unitB'], 'targetCategoryId' => $ctx['unitA']]);
        $this->assertResponseIsSuccessful();
        $this->assertSame($ctx['unitA'], $this->category($ctx['unitB'])->getParent()?->getId());

        $this->action($ctx, ['action' => 'move', 'categoryId' => $ctx['unitA'], 'targetCategoryId' => $nested]);
        $this->assertResponseStatusCodeSame(400, 'A category cannot go below its own descendant.');

        $this->action($ctx, ['action' => 'move', 'categoryId' => $ctx['unitA'], 'targetCategoryId' => $ctx['unitA']]);
        $this->assertResponseStatusCodeSame(400, 'Nor into itself.');

        $this->action($ctx, ['action' => 'move', 'categoryId' => $ctx['rootId'], 'targetCategoryId' => $ctx['unitA']]);
        $this->assertResponseStatusCodeSame(403, 'The root cannot be moved.');

        $this->action($ctx, ['action' => 'move', 'categoryId' => $ctx['unitA']]);
        $this->assertResponseStatusCodeSame(400, 'A target is required.');

        $this->action($ctx, ['action' => 'move', 'categoryId' => $ctx['unitA'], 'targetCategoryId' => 999999]);
        $this->assertResponseStatusCodeSame(404);

        $this->assertSame($ctx['rootId'], $this->category($ctx['unitA'])->getParent()?->getId(), 'Every refused move left it where it was.');
    }

    // ---------------------------------------------------------------- visibility

    public function testHidingACategoryHidesEverythingInsideIt(): void
    {
        $ctx = $this->bootstrap('visibility');
        $nested = $this->action($ctx, ['action' => 'create', 'title' => 'Nested', 'weight' => 10, 'parentCategoryId' => $ctx['unitA']])['categoryId'];
        $evaluationId = $this->evaluationIn($ctx, $nested, 'Deep test');

        $this->action($ctx, ['action' => 'set_visibility', 'categoryId' => $ctx['unitA'], 'visible' => false]);
        $this->assertResponseIsSuccessful();

        $this->assertFalse($this->category($ctx['unitA'])->getVisible());
        $this->assertFalse($this->category($nested)->getVisible(), 'The hidden state reaches nested categories.');
        $this->assertSame(0, (int) $this->getEntityManager()->getRepository(GradebookEvaluation::class)->find($evaluationId)->getVisible());

        $this->action($ctx, ['action' => 'set_visibility', 'categoryId' => $ctx['unitA'], 'visible' => true]);
        $this->assertTrue($this->category($nested)->getVisible(), 'And showing it again reaches them too.');

        $this->action($ctx, ['action' => 'set_visibility', 'categoryId' => $ctx['unitA']]);
        $this->assertResponseStatusCodeSame(400, 'A value is required.');
        $this->action($ctx, ['action' => 'set_visibility', 'categoryId' => $ctx['rootId'], 'visible' => false]);
        $this->assertResponseStatusCodeSame(403, 'The root stays visible.');
    }

    // ---------------------------------------------------------------- locking

    public function testLockingIsOffUntilThePlatformEnablesIt(): void
    {
        $ctx = $this->bootstrap('lockoff');

        $this->action($ctx, ['action' => 'lock', 'categoryId' => $ctx['unitA']]);

        $this->assertResponseStatusCodeSame(403);
        $this->assertSame(0, (int) $this->category($ctx['unitA'])->getLocked());
    }

    public function testALockedCategoryFreezesItsContentAndOnlyAnAdministratorCanUnlockIt(): void
    {
        $ctx = $this->bootstrap('lock');
        $this->gbSetSetting('gradebook.gradebook_locking_enabled', 'true');
        $evaluationId = $this->evaluationIn($ctx, $ctx['unitA'], 'Final exam');

        $this->action($ctx, ['action' => 'lock', 'categoryId' => $ctx['unitA']]);
        $this->assertResponseIsSuccessful();
        $this->assertSame(1, (int) $this->category($ctx['unitA'])->getLocked());
        $this->assertSame(1, (int) $this->getEntityManager()->getRepository(GradebookEvaluation::class)->find($evaluationId)->getLocked(), 'Its evaluations are locked with it.');

        $this->action($ctx, ['action' => 'update', 'categoryId' => $ctx['unitA'], 'title' => 'Renamed', 'weight' => 40]);
        $this->assertResponseStatusCodeSame(403, 'A teacher cannot edit a locked category.');
        $this->action($ctx, ['action' => 'delete', 'categoryId' => $ctx['unitA']]);
        $this->assertResponseStatusCodeSame(403);
        $this->action($ctx, ['action' => 'set_visibility', 'categoryId' => $ctx['unitA'], 'visible' => false]);
        $this->assertResponseStatusCodeSame(403);
        $this->action($ctx, ['action' => 'move', 'categoryId' => $ctx['unitA'], 'targetCategoryId' => $ctx['unitB']]);
        $this->assertResponseStatusCodeSame(403);
        $this->action($ctx, ['action' => 'move', 'categoryId' => $ctx['unitB'], 'targetCategoryId' => $ctx['unitA']]);
        $this->assertResponseStatusCodeSame(403, 'Nothing can be moved into a locked category either.');

        $this->action($ctx, ['action' => 'unlock', 'categoryId' => $ctx['unitA']]);
        $this->assertResponseStatusCodeSame(403, 'Unlocking is for administrators.');
        $this->assertSame(1, (int) $this->category($ctx['unitA'])->getLocked());

        $this->action($ctx, ['action' => 'unlock', 'categoryId' => $ctx['unitA']], true);
        $this->assertResponseIsSuccessful();
        $this->assertSame(0, (int) $this->category($ctx['unitA'])->getLocked());
        $this->assertSame(0, (int) $this->getEntityManager()->getRepository(GradebookEvaluation::class)->find($evaluationId)->getLocked());
    }

    // ---------------------------------------------------------------- certificates

    public function testOnlyAnAdministratorOrAnEnabledTeacherChangesCertificateGeneration(): void
    {
        $ctx = $this->bootstrap('certs');
        $this->gbSetSetting('gradebook.teachers_can_change_grade_model_settings', 'false');
        $payload = ['action' => 'update', 'categoryId' => $ctx['rootId'], 'title' => 'Gradebook', 'weight' => 100];

        $this->action($ctx, $payload + ['generateCertificates' => true]);
        $this->assertResponseStatusCodeSame(403, 'A teacher cannot switch certificates on when the platform reserves it.');
        $this->action($ctx, $payload + ['certificateValidityPeriod' => 90]);
        $this->assertResponseStatusCodeSame(403);
        $this->assertFalse($this->category($ctx['rootId'])->getGenerateCertificates());

        $this->action($ctx, $payload + ['generateCertificates' => true, 'certificateValidityPeriod' => 90, 'certificateMinScore' => 60], true);
        $this->assertResponseIsSuccessful();
        $root = $this->category($ctx['rootId']);
        $this->assertTrue($root->getGenerateCertificates());
        $this->assertSame(90, $root->getCertificateValidityPeriod());
        $this->assertSame(60, $root->getCertifMinScore());

        $this->gbSetSetting('gradebook.teachers_can_change_grade_model_settings', 'true');
        $this->action($ctx, $payload + ['generateCertificates' => false, 'certificateValidityPeriod' => 0]);
        $this->assertResponseIsSuccessful();
        $root = $this->category($ctx['rootId']);
        $this->assertFalse($root->getGenerateCertificates(), 'Once the platform allows it, the teacher can.');
        $this->assertNull($root->getCertificateValidityPeriod(), 'A period of zero means certificates do not expire.');
    }

    public function testAMinimumScoreOnASubCategoryNeedsTheSkillsByCategorySetting(): void
    {
        $ctx = $this->bootstrap('minscore');
        $payload = ['action' => 'update', 'categoryId' => $ctx['unitA'], 'title' => 'Unit A', 'weight' => 40, 'certificateMinScore' => 50];

        $this->action($ctx, $payload);
        $this->assertResponseStatusCodeSame(403, 'Off by default.');

        $this->gbSetSetting('gradebook.gradebook_enable_subcategory_skills_independant_assignement', 'true');
        $rootPayload = ['action' => 'update', 'categoryId' => $ctx['rootId'], 'title' => 'Gradebook', 'weight' => 100];
        $this->action($ctx, $rootPayload + ['allowSkillsBySubcategory' => false]);
        $this->assertResponseIsSuccessful();
        $this->action($ctx, $payload);
        $this->assertResponseStatusCodeSame(403, 'The root must also allow it.');

        $this->action($ctx, ['action' => 'update', 'categoryId' => $ctx['rootId'], 'title' => 'Gradebook', 'weight' => 100, 'allowSkillsBySubcategory' => true]);
        $this->assertResponseIsSuccessful();
        $this->action($ctx, $payload);
        $this->assertResponseIsSuccessful();
        $this->assertSame(50, $this->category($ctx['unitA'])->getCertifMinScore());
    }

    // ---------------------------------------------------------------- grade model

    private function gradeModel(): GradeModel
    {
        $em = $this->getEntityManager();
        $model = (new GradeModel())->setTitle('Competence model '.uniqid())->setDescription('d')->setDefaultLowestEvalExclude(false)->setDefaultExternalEval(false)->setDefaultExternalEvalPrefix('');
        $em->persist($model);
        foreach ([['Theory', 'TH', 60], ['Practice', 'PR', 40]] as [$title, $acronym, $percentage]) {
            $em->persist((new GradeComponents())->setGradeModel($model)->setTitle($title)->setAcronym($acronym)->setPercentage((string) $percentage));
        }
        $em->flush();

        return $model;
    }

    public function testAGradeModelBuildsItsComponentsAsCategoriesOnAnEmptyGradebook(): void
    {
        $ctx = $this->bootstrap('model');
        $payloadFor = static fn (array $ctx, int $modelId): array => ['action' => 'update', 'categoryId' => $ctx['rootId'], 'title' => 'Gradebook', 'weight' => 100, 'gradeModelId' => $modelId];
        $model = $this->gradeModel();
        // Start from a gradebook without categories: the model is only applied to an empty one.
        $this->action($ctx, ['action' => 'delete', 'categoryId' => $ctx['unitA']]);
        $this->action($ctx, ['action' => 'delete', 'categoryId' => $ctx['unitB']]);

        $this->action($ctx, $payloadFor($ctx, (int) $model->getId()));
        $this->assertResponseStatusCodeSame(403, 'Grade models are off by default.');

        $this->gbSetSetting('gradebook.gradebook_enable_grade_model', 'true');
        $this->gbSetSetting('gradebook.teachers_can_change_grade_model_settings', 'false');
        $this->action($ctx, $payloadFor($ctx, (int) $model->getId()));
        $this->assertResponseStatusCodeSame(403, 'And need the right to change them.');

        $this->action($ctx, $payloadFor($ctx, 999999), true);
        $this->assertResponseStatusCodeSame(400, 'An unknown model.');

        $this->action($ctx, $payloadFor($ctx, (int) $model->getId()), true);
        $this->assertResponseIsSuccessful();
        $children = $this->category($ctx['rootId'])->getSubCategories();
        $weights = [];
        foreach ($children as $child) {
            $weights[$child->getTitle()] = [$child->getWeight(), $child->getVisible()];
        }
        $this->assertEquals(['TH' => [60.0, false], 'PR' => [40.0, false]], $weights, 'One hidden category per component, weighted by its percentage of the root.');

        $this->action($ctx, $payloadFor($ctx, 0), true);
        $this->assertResponseStatusCodeSame(403, 'Once categories exist the model can no longer change.');
    }

    public function testAGradeModelCanOnlyBeSetOnTheRoot(): void
    {
        $ctx = $this->bootstrap('modelroot');

        $this->action($ctx, ['action' => 'update', 'categoryId' => $ctx['unitA'], 'title' => 'Unit A', 'weight' => 40, 'gradeModelId' => 1], true);

        $this->assertResponseStatusCodeSame(403);
    }

    // ---------------------------------------------------------------- skills

    private function skill(bool $acquirable = true): Skill
    {
        $em = $this->getEntityManager();
        $skill = (new Skill())
            ->setTitle('Skill '.uniqid())
            ->setShortCode('sk')
            ->setDescription('d')
            ->setAccessUrlId((int) $this->getAccessUrl()->getId())
            ->setIcon('')
            ->setStatus(1)
            ->setAcquirable($acquirable)
            ->setUpdatedAt(new DateTime())
        ;
        $em->persist($skill);
        $em->flush();

        return $skill;
    }

    /**
     * @return list<int>
     */
    private function attachedSkills(int $categoryId): array
    {
        $em = $this->getEntityManager();
        $em->clear();
        $ids = [];
        foreach ($em->getRepository(SkillRelGradebook::class)->findBy(['gradeBookCategory' => $categoryId]) as $relation) {
            $ids[] = (int) $relation->getSkill()->getId();
        }
        sort($ids);

        return $ids;
    }

    public function testSkillsAreAttachedToACategoryOnlyWhenTheToolAndTheRoleAllowIt(): void
    {
        $ctx = $this->bootstrap('skills');
        $first = $this->skill();
        $second = $this->skill();
        $payload = static fn (array $ctx, array $ids): array => ['action' => 'update', 'categoryId' => $ctx['unitA'], 'title' => 'Unit A', 'weight' => 40, 'skillIds' => $ids];

        $this->gbSetSetting('skill.allow_skills_tool', 'false');
        $this->action($ctx, $payload($ctx, [$first->getId()]), true);
        $this->assertResponseStatusCodeSame(403, 'Nobody attaches skills while the skills tool is off.');

        $this->gbSetSetting('skill.allow_skills_tool', 'true');
        $this->action($ctx, $payload($ctx, [$first->getId()]));
        $this->assertResponseStatusCodeSame(403, 'A teacher needs the platform to let teachers assign skills.');

        $this->action($ctx, $payload($ctx, [$first->getId(), $second->getId(), 0]), true);
        $this->assertResponseIsSuccessful();
        $expected = [(int) $first->getId(), (int) $second->getId()];
        sort($expected);
        $this->assertSame($expected, $this->attachedSkills($ctx['unitA']));

        $this->action($ctx, $payload($ctx, [$second->getId()]), true);
        $this->assertSame([(int) $second->getId()], $this->attachedSkills($ctx['unitA']), 'A skill left out of the list is detached.');

        $this->gbSetSetting('skill.skills_teachers_can_assign_skills', 'true');
        $this->action($ctx, $payload($ctx, []));
        $this->assertResponseIsSuccessful();
        $this->assertSame([], $this->attachedSkills($ctx['unitA']), 'An empty list detaches everything, for an enabled teacher too.');
    }

    public function testASkillThatCannotBeAcquiredOrDoesNotExistIsRefused(): void
    {
        $ctx = $this->bootstrap('skillbad');
        $this->gbSetSetting('skill.allow_skills_tool', 'true');
        $locked = $this->skill(false);
        $payload = static fn (array $ctx, array $ids): array => ['action' => 'update', 'categoryId' => $ctx['unitA'], 'title' => 'Unit A', 'weight' => 40, 'skillIds' => $ids];

        $this->action($ctx, $payload($ctx, [$locked->getId()]), true);
        $this->assertResponseStatusCodeSame(400, 'Only acquirable skills can be earned through a gradebook.');

        $this->action($ctx, $payload($ctx, [999999]), true);
        $this->assertResponseStatusCodeSame(400);

        $this->assertSame([], $this->attachedSkills($ctx['unitA']));
    }
}
