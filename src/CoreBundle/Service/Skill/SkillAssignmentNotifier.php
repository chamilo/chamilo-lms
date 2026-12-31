<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Service\Skill;

use Chamilo\CoreBundle\Entity\ExtraField;
use Chamilo\CoreBundle\Entity\Skill;
use Chamilo\CoreBundle\Entity\SkillRelSkill;
use Chamilo\CoreBundle\Entity\SkillRelUser;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Helpers\MessageHelper;
use Chamilo\CoreBundle\Helpers\NameConventionHelper;
use Chamilo\CoreBundle\Repository\ExtraFieldValuesRepository;
use Chamilo\CoreBundle\Repository\Node\UserRepository;
use Chamilo\CoreBundle\Service\Message\OutgoingMessage;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

use const ENT_QUOTES;

/**
 * The messages sent when a skill is assigned by hand to a user.
 */
final readonly class SkillAssignmentNotifier
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private SettingsManager $settingsManager,
        private ExtraFieldValuesRepository $extraFieldValuesRepository,
        private UserRepository $userRepository,
        private MessageHelper $messageHelper,
        private NameConventionHelper $nameConventionHelper,
        private UrlGeneratorInterface $urlGenerator,
        private TranslatorInterface $translator,
    ) {}

    /**
     * Tells the user, with skill.badge_assignation_notification.
     */
    public function notifyUser(User $user, Skill $skill, User $author): void
    {
        if ('true' !== $this->settingsManager->getSetting('skill.badge_assignation_notification', true)) {
            return;
        }

        $locale = $user->getLocale();
        $title = $skill->getTitle();
        $url = $this->urlGenerator->generate(
            'badge_issued_all',
            ['skillId' => $skill->getId(), 'userId' => $user->getId()],
            UrlGeneratorInterface::ABSOLUTE_URL,
        );
        $this->messageHelper->send(new OutgoingMessage(
            (int) $user->getId(),
            \sprintf($this->translator->trans('You have acquired the skill %s', [], null, $locale), $title),
            \sprintf($this->translator->trans('You have acquired the skill %s.', [], null, $locale), $this->escape($title))
                .'<br /><br />'.$this->link($url),
            (int) $author->getId(),
        ));
    }

    /**
     * Tells the student bosses of the user that they can assign the parent skill, when the user has as many of its
     * skills as the "children_auto_threshold" extra field of the parent asks for.
     *
     * @return bool Whether there were bosses to tell
     */
    public function notifyBosses(User $user, Skill $skill, User $author): bool
    {
        $relations = $this->entityManager->getRepository(SkillRelSkill::class);
        foreach ($relations->findBy(['skill' => $skill], ['id' => 'ASC']) as $relation) {
            $parent = $relation->getParent();
            if (!$parent instanceof Skill) {
                continue;
            }
            $required = (int) $this->extraFieldValuesRepository
                ->getValueByVariableAndItem('children_auto_threshold', (int) $parent->getId(), ExtraField::SKILL_FIELD_TYPE)
                ?->getFieldValue()
            ;
            if ($required <= 0 || $this->countAcquiredChildren($user, $parent) < $required) {
                continue;
            }

            $bosses = $this->userRepository->getStudentBosses($user);
            foreach ($bosses as $boss) {
                $this->notifyBoss($boss, $user, $parent, $author);
            }

            return [] !== $bosses;
        }

        return false;
    }

    private function notifyBoss(User $boss, User $user, Skill $parent, User $author): void
    {
        $locale = $boss->getLocale();
        $url = $this->urlGenerator->generate(
            'skill_assign_vue_entrypoint',
            ['userId' => $user->getId(), 'skillId' => $parent->getId()],
            UrlGeneratorInterface::ABSOLUTE_URL,
        );
        $this->messageHelper->send(new OutgoingMessage(
            (int) $boss->getId(),
            $this->translator->trans('A student has obtained the number of sub-skills needed to validate the mother skill.', [], null, $locale),
            \sprintf(
                $this->translator->trans('Learner %s has enough sub-skill to get skill %s. To assign this skill it is possible to go here : %s', [], null, $locale),
                $this->escape($this->nameConventionHelper->getPersonName($user)),
                $this->escape($parent->getTitle()),
                $this->link($url),
            ),
            (int) $author->getId(),
        ));
    }

    private function countAcquiredChildren(User $user, Skill $parent): int
    {
        return (int) $this->entityManager->createQueryBuilder()
            ->select('COUNT(DISTINCT IDENTITY(acquired.skill))')
            ->from(SkillRelUser::class, 'acquired')
            ->innerJoin(SkillRelSkill::class, 'relation', 'WITH', 'relation.skill = acquired.skill')
            ->where('IDENTITY(relation.parent) = :parent')
            ->andWhere('IDENTITY(acquired.user) = :user')
            ->andWhere('acquired.status = :status')
            ->setParameter('parent', (int) $parent->getId())
            ->setParameter('user', (int) $user->getId())
            ->setParameter('status', SkillRelUser::STATUS_ACQUIRED)
            ->getQuery()
            ->getSingleScalarResult()
        ;
    }

    private function link(string $url): string
    {
        return '<a href="'.$this->escape($url).'">'.$this->escape($url).'</a>';
    }

    private function escape(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES);
    }
}
