<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Api;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\ExtraField;
use Chamilo\CoreBundle\Entity\ExtraFieldValues;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Repository\Node\CourseRepository;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\CourseBundle\Entity\CForum;
use Chamilo\CourseBundle\Entity\CForumCategory;
use Chamilo\CourseBundle\Entity\CForumThread;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;
use DateTime;

use const JSON_THROW_ON_ERROR;

final class CourseToolAccessApiTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    public function testForumRestrictionAndDisabledBaseline(): void
    {
        $suffix = bin2hex(random_bytes(4));
        $course = $this->createCourse('Tool access '.$suffix);
        $other = $this->createCourse('Other course '.$suffix);
        $teacher = $this->createUser('cta_teacher_'.$suffix);
        $minor = $this->createUser('cta_minor_'.$suffix);
        $adult = $this->createUser('cta_adult_'.$suffix);
        $missing = $this->createUser('cta_missing_'.$suffix);
        $repository = self::getContainer()->get(CourseRepository::class);
        foreach ([$course, $other] as $target) {
            $target->setVisibility(Course::REGISTERED);
            $target->addUserAsTeacher($teacher);
            foreach ([$minor, $adult, $missing] as $learner) {
                $target->addUserAsStudent($learner);
            }
            $repository->update($target);
        }
        $em = $this->getEntityManager();
        $field = (new ExtraField())->setItemType(ExtraField::USER_FIELD_TYPE)
            ->setValueType(ExtraField::FIELD_TYPE_INTEGER)->setVariable('tool_access_age_'.$suffix)
            ->setDisplayText('Verified age')->setDefaultValue('')->setFieldOrder(0)
            ->setChangeable(false)->setVisibleToSelf(false)
        ;
        $em->persist($field);
        foreach ([[$minor, '17'], [$adult, '18']] as [$learner, $value]) {
            $em->persist((new ExtraFieldValues())->setField($field)->setItemId($learner->getId())->setFieldValue($value));
        }
        $category = (new CForumCategory())->setTitle('Category '.$suffix)->setCatComment('Test category')
            ->setParent($course)->setCreator($teacher)->addCourseLink($course)
        ;
        $em->persist($category);
        $forum = (new CForum())->setTitle('Restricted forum '.$suffix)->setAllowEdit(1)->setAllowAttachments(1)
            ->setForumCategory($category)->setParent($course)->setCreator($teacher)->addCourseLink($course)
        ;
        $em->persist($forum);
        $thread = (new CForumThread())->setTitle('Thread '.$suffix)->setThreadDate(new DateTime())
            ->setForum($forum)->setUser($teacher)->setParent($course)->setCreator($teacher)->addCourseLink($course)
        ;
        $em->persist($thread);
        $em->flush();

        $cid = $course->getId();
        $otherId = $other->getId();
        $threadUri = '/api/forum_threads/'.$thread->getIid().'/posts?forumId='.$forum->getIid().'&cid=';
        $nodeUri = '/api/resource_nodes/'.$forum->getResourceNode()->getId().'?cid=';
        $setting = 'course.tool_access_rules';
        $settings = self::getContainer()->get(SettingsManager::class);
        $previous = $settings->getSetting($setting, true);

        try {
            $settings->updateSetting($setting, json_encode([['course_id' => $cid, 'tool' => 'forum', 'field' => $field->getVariable(), 'operator' => 'gte', 'value' => 18]], JSON_THROW_ON_ERROR));
            self::assertSame(200, $this->requestAs($adult, $threadUri.$cid)->getStatusCode());
            self::assertSame(403, $this->requestAs($minor, $threadUri.$cid)->getStatusCode());
            self::assertSame(403, $this->requestAs($missing, $threadUri.$cid)->getStatusCode());
            self::assertSame(403, $this->requestAs($minor, $threadUri.$otherId)->getStatusCode());
            self::assertContains($this->requestAs($minor, $nodeUri.$cid)->getStatusCode(), [403, 404]);
            $collection = $this->requestAs($minor, '/api/resource_nodes?cid='.$cid.'&title='.rawurlencode('Restricted forum '.$suffix));
            self::assertSame(200, $collection->getStatusCode());
            self::assertStringNotContainsString('Restricted forum '.$suffix, $collection->getContent());
            self::getContainer()->get(SettingsManager::class)->updateSetting($setting, '[]');
            self::assertSame(200, $this->requestAs($minor, $threadUri.$cid)->getStatusCode());
        } finally {
            self::getContainer()->get(SettingsManager::class)->updateSetting($setting, $previous ?? '[]');
        }
    }

    private function requestAs(User $user, string $uri): mixed
    {
        return $this->createClientWithCredentials($this->getUserTokenFromUser($user))->request('GET', $uri, [
            'headers' => ['Accept' => 'application/ld+json'],
        ]);
    }
}
