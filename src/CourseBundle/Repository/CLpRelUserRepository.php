<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CourseBundle\Repository;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Helpers\UserHelper;
use Chamilo\CoreBundle\Repository\ResourceRepository;
use Chamilo\CourseBundle\Entity\CLp;
use Chamilo\CourseBundle\Entity\CLpRelUser;
use DateTime;
use DateTimeZone;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ResourceRepository<CLpRelUser>
 */
final class CLpRelUserRepository extends ResourceRepository
{
    public function __construct(
        ManagerRegistry $registry,
        private readonly UserHelper $userHelper,
    ) {
        parent::__construct($registry, CLpRelUser::class);
    }

    /**
     * Get users subscribed to a item LP.
     *
     * @return array
     */
    public function getUsersSubscribedToItem(
        CLp $lp,
        Course $course,
        ?Session $session = null
    ) {
        $criteria = [
            'lp' => $lp,
            'course' => $course,
            'session' => $session,
        ];

        return $this->findBy($criteria);
    }

    /**
     * Subscribe users to a LP.
     *
     * @param User  $currentUser
     * @param array $newUserList
     * @param bool  $deleteUsers
     */
    public function subscribeUsersToItem(
        $currentUser,
        Course $course,
        CLp $lp,
        ?Session $session = null,
        $newUserList = [],
        $deleteUsers = true
    ): void {
        $em = $this->getEntityManager();
        $user = $em->getRepository(User::class);

        $usersSubscribedToItem = $this->getUsersSubscribedToItem(
            $lp,
            $course,
            $session
        );

        $alreadyAddedUsers = [];
        if ($usersSubscribedToItem) {
            /** @var CLpRelUser $lpUser */
            foreach ($usersSubscribedToItem as $lpUser) {
                $getToUser = $lpUser->getUser();
                if ($getToUser) {
                    $alreadyAddedUsers[] = $lpUser->getUser()->getId();
                }
            }
        }

        if ($deleteUsers) {
            $usersToDelete = $alreadyAddedUsers;
            if (!empty($newUserList)) {
                $usersToDelete = array_diff($alreadyAddedUsers, $newUserList);
            }

            if ($usersToDelete) {
                $this->unsubcribeUsersToItem(
                    $course,
                    $lp,
                    $usersToDelete,
                    $session
                );
            }
        }

        foreach ($newUserList as $userId) {
            if (!\in_array($userId, $alreadyAddedUsers, true)) {
                $userObj = $user->find($userId);
                if ($userObj) {
                    $item = new CLpRelUser();
                    $item
                        ->setUser($userObj)
                        ->setCourse($course)
                        ->setLp($lp)
                        ->setCreatedAt(new DateTime('now', new DateTimeZone('UTC')))
                        ->setCreatorUser($this->getEntityManager()->find(User::class, $this->userHelper->getCurrentId()))
                    ;

                    if (!empty($session)) {
                        $item->setSession($session);
                    }
                    $em->persist($item); // $em is an instance of EntityManager
                }
            }
        }

        $em->flush();
    }

    /**
     * Unsubscribe users to Lp.
     *
     * @param array $usersToDelete
     */
    public function unsubcribeUsersToItem(
        Course $course,
        CLp $lp,
        $usersToDelete,
        ?Session $session = null
    ): void {
        $em = $this->getEntityManager();

        if (!empty($usersToDelete)) {
            foreach ($usersToDelete as $userId) {
                $userId = (int) $userId;
                $item = $this->findOneBy(
                    [
                        'course' => $course,
                        'session' => $session,
                        'lp' => $lp,
                        'user' => $this->getEntityManager()->find(User::class, $userId),
                    ]
                );
                if ($item) {
                    $em->remove($item);
                }
            }
            $em->flush();
        }
    }
}
