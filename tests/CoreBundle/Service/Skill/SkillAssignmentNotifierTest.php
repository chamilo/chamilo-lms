<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Service\Skill;

use Chamilo\CoreBundle\Entity\ExtraField;
use Chamilo\CoreBundle\Entity\ExtraFieldValues;
use Chamilo\CoreBundle\Entity\Message;
use Chamilo\CoreBundle\Entity\Skill;
use Chamilo\CoreBundle\Entity\SkillRelSkill;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Entity\UserRelUser;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\Tests\ChamiloTestTrait;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

use const JSON_THROW_ON_ERROR;

/**
 * The messages that main/skills/assign.php sent and that the Vue page has to send too.
 */
final class SkillAssignmentNotifierTest extends WebTestCase
{
    use ChamiloTestTrait;

    private KernelBrowser $client;
    private User $learner;
    private User $boss;
    private Skill $parent;

    /**
     * @var list<Skill>
     */
    private array $children = [];

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
        $settings = self::getContainer()->get(SettingsManager::class);
        $settings->updateSetting('skill.allow_skills_tool', 'true');
        $settings->updateSetting('skill.badge_assignation_notification', 'false');
        $suffix = bin2hex(random_bytes(4));
        $this->learner = $this->createUser('sanlearner'.$suffix);
        $this->boss = $this->createUser('sanboss'.$suffix, '', '', 'ROLE_STUDENT_BOSS');
        $em = $this->getEntityManager();
        $em->persist((new UserRelUser())->setUser($this->learner)->setFriend($this->boss)->setRelationType(UserRelUser::USER_RELATION_TYPE_BOSS));
        $this->parent = $this->skill('Parent & co '.$suffix);
        for ($i = 0; $i < 3; $i++) {
            $child = $this->children[] = $this->skill('Child '.$i.' '.$suffix);
            $em->persist((new SkillRelSkill())->setSkill($child)->setParent($this->parent)->setRelationType(1)->setLevel(1));
        }
        $em->flush();
    }

    public function testTheBossesAreToldWhenTheLearnerHasEnoughSkillsOfTheParent(): void
    {
        $em = $this->getEntityManager();
        $this->client->loginUser($this->getAdmin());
        $this->assertFalse($this->assign($this->children[0])['bossesNotified'], 'the parent has no threshold');

        $field = (new ExtraField())->setVariable('children_auto_threshold')->setDisplayText('Threshold')->setItemType(ExtraField::SKILL_FIELD_TYPE)->setValueType(ExtraField::FIELD_TYPE_INTEGER);
        $em->persist($field);
        $em->persist((new ExtraFieldValues())->setField($field)->setItemId((int) $this->parent->getId())->setFieldValue('3'));
        $em->flush();

        $this->assertFalse($this->assign($this->children[1])['bossesNotified'], 'two skills of the three needed');
        $this->assertSame([], $this->messages($this->boss));

        $this->assertTrue($this->assign($this->children[2])['bossesNotified']);
        $messages = $this->messages($this->boss);
        $this->assertCount(1, $messages);
        $this->assertStringContainsString('/skill/assign/'.$this->learner->getId().'?skillId='.$this->parent->getId(), $messages[0]->getContent());
        $this->assertStringContainsString('Parent &amp; co', $messages[0]->getContent());
    }

    public function testTheSettingAddsAMessageToTheLearner(): void
    {
        $this->client->loginUser($this->getAdmin());
        $this->assign($this->children[0]);
        $before = \count($this->messages($this->learner));

        self::getContainer()->get(SettingsManager::class)->updateSetting('skill.badge_assignation_notification', 'true');
        $this->assign($this->children[1]);
        $titles = array_map(static fn (Message $message): string => $message->getTitle(), $this->messages($this->learner));
        $this->assertCount(2 * $before + 1, $titles);
        $this->assertContains('You have acquired the skill '.$this->children[1]->getTitle(), $titles);
    }

    private function skill(string $title): Skill
    {
        $skill = (new Skill())->setTitle($title)->setShortCode('san')->setDescription('')->setIcon('')->setAccessUrlId(1)->setStatus(Skill::STATUS_ENABLED);
        $this->getEntityManager()->persist($skill);

        return $skill;
    }

    /**
     * @return array<string, mixed>
     */
    private function assign(Skill $skill): array
    {
        $this->client->request('POST', '/api/skill-assignment/'.$this->learner->getId(), server: [
            'HTTP_SEC_FETCH_SITE' => 'same-origin',
            'HTTP_ACCEPT' => 'application/json',
            'CONTENT_TYPE' => 'application/json',
        ], content: json_encode(['action' => 'assign', 'skillId' => $skill->getId(), 'argumentation' => 'Long enough argumentation'], JSON_THROW_ON_ERROR));
        self::assertResponseIsSuccessful((string) $this->client->getResponse()->getContent());

        return json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
    }

    /**
     * @return list<Message>
     */
    private function messages(User $user): array
    {
        return $this->getEntityManager()->createQueryBuilder()
            ->select('message')
            ->from(Message::class, 'message')
            ->innerJoin('message.receivers', 'receiver')
            ->where('receiver.receiver = :user')
            ->andWhere('receiver.receiverType = 1')
            ->setParameter('user', (int) $user->getId())
            ->getQuery()
            ->getResult()
        ;
    }
}
