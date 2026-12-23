<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Api;

use Chamilo\CoreBundle\Entity\Usergroup;
use Chamilo\CoreBundle\Entity\UsergroupRelUser;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;
use Symfony\Component\HttpFoundation\Response;

/**
 * "My classes" is a page of the user, opened outside any course: its list must not ask for one.
 */
final class MyClassListApiTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    public function testTheListOfTheUserDoesNotNeedACourse(): void
    {
        $em = $this->getEntityManager();
        $student = $this->createUser('my_class_list_student');
        $titles = ['my_class_list_own', 'my_class_list_other'];
        $classes = [];
        foreach ($titles as $title) {
            $classes[] = $class = (new Usergroup())
                ->setTitle($title)
                ->setDescription('')
                ->setGroupType(Usergroup::NORMAL_CLASS)
                ->setVisibility((string) Usergroup::GROUP_PERMISSION_CLOSED)
                ->setAllowMembersToLeaveGroup(1)
                ->setCreator($this->getAdmin())
                ->addAccessUrl($this->getAccessUrl())
            ;
            $em->persist($class);
        }
        $em->persist(
            (new UsergroupRelUser())
                ->setUser($student)
                ->setUsergroup($classes[0])
                ->setRelationType(Usergroup::GROUP_USER_PERMISSION_READER)
        );
        $em->flush();

        $response = $this
            ->createClientWithCredentials($this->getUserTokenFromUser($student))
            ->request('GET', '/api/my-classes/list')
        ;

        $this->assertResponseStatusCodeSame(Response::HTTP_OK);
        $this->assertSame(['my_class_list_own'], array_column($response->toArray()['items'], 'title'));
    }
}
