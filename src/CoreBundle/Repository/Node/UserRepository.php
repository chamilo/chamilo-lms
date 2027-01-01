<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Repository\Node;

use Chamilo\CoreBundle\Entity\AccessUrl;
use Chamilo\CoreBundle\Entity\AccessUrlRelUser;
use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\CourseRelUser;
use Chamilo\CoreBundle\Entity\ExtraField;
use Chamilo\CoreBundle\Entity\ExtraFieldValues;
use Chamilo\CoreBundle\Entity\Message;
use Chamilo\CoreBundle\Entity\ResourceNode;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\SessionRelCourseRelUser;
use Chamilo\CoreBundle\Entity\SessionRelUser;
use Chamilo\CoreBundle\Entity\Tag;
use Chamilo\CoreBundle\Entity\TrackELogin;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Entity\UserCareer;
use Chamilo\CoreBundle\Entity\UsergroupRelUser;
use Chamilo\CoreBundle\Entity\UserRelTag;
use Chamilo\CoreBundle\Entity\UserRelUser;
use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CoreBundle\Helpers\AccessUrlHelper;
use Chamilo\CoreBundle\Helpers\QueryCacheHelper;
use Chamilo\CoreBundle\Helpers\UserHelper;
use Chamilo\CoreBundle\Repository\ResourceRepository;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\CourseBundle\Entity\CAssignment;
use Chamilo\CourseBundle\Entity\CGroupRelUser;
use DateTime;
use Doctrine\Common\Collections\Criteria;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Query\Expr\Join;
use Doctrine\ORM\Query\Expr\Orx;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;
use Exception;
use InvalidArgumentException;
use Psr\Log\LoggerInterface;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Security\Core\Exception\UserNotFoundException;
use Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface;
use Symfony\Component\Security\Core\User\PasswordUpgraderInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

use const MB_CASE_LOWER;

/**
 * @extends ResourceRepository<User>
 */
class UserRepository extends ResourceRepository implements PasswordUpgraderInterface
{
    protected ?UserPasswordHasherInterface $hasher = null;

    public const int USER_IMAGE_SIZE_SMALL = 1;
    public const int USER_IMAGE_SIZE_MEDIUM = 2;
    public const int USER_IMAGE_SIZE_BIG = 3;
    public const int USER_IMAGE_SIZE_ORIGINAL = 4;

    public function __construct(
        ManagerRegistry $registry,
        private readonly IllustrationRepository $illustrationRepository,
        private readonly TranslatorInterface $translator,
        private readonly QueryCacheHelper $queryCacheHelper,
        private readonly SettingsManager $settingsManager,
        private readonly AccessUrlHelper $accessUrlHelper,
        private readonly UserHelper $userHelper,
        private readonly ?LoggerInterface $logger = null,
    ) {
        parent::__construct($registry, User::class);
    }

    public function isUsernameAvailable(string $username): bool
    {
        return 0 === $this->count(['username' => $username]);
    }

    public function loadUserByIdentifier(string $identifier): ?User
    {
        return $this->findOneBy([
            'username' => $identifier,
        ]);
    }

    public function setHasher(UserPasswordHasherInterface $hasher): void
    {
        $this->hasher = $hasher;
    }

    public function createUser(): User
    {
        return new User();
    }

    public function updateUser(User $user, bool $andFlush = true): void
    {
        $this->updateCanonicalFields($user);
        $this->updatePassword($user);
        $this->getEntityManager()->persist($user);
        if ($andFlush) {
            $this->getEntityManager()->flush();
        }
    }

    public function canonicalize(string $string): string
    {
        $encoding = mb_detect_encoding($string, mb_detect_order(), true);

        return $encoding
            ? mb_convert_case($string, MB_CASE_LOWER, $encoding)
            : mb_convert_case($string, MB_CASE_LOWER);
    }

    public function updateCanonicalFields(User $user): void
    {
        $user->setUsernameCanonical($this->canonicalize($user->getUsername()));
        $user->setEmailCanonical($this->canonicalize($user->getEmail()));
    }

    public function updatePassword(User $user): void
    {
        $password = (string) $user->getPlainPassword();
        if ('' !== $password) {
            $password = $this->hasher->hashPassword($user, $password);
            $user->setPassword($password);
            $user->eraseCredentials();
        }
    }

    public function isPasswordValid(User $user, string $plainPassword): bool
    {
        return $this->hasher->isPasswordValid($user, $plainPassword);
    }

    public function upgradePassword(PasswordAuthenticatedUserInterface $user, string $newHashedPassword): void
    {
        /** @var User $user */
        $this->logger?->info('Legacy password hash upgraded for user {username} (ID {id}).', [
            'username' => $user->getUsername(),
            'id' => $user->getId(),
        ]);

        $user->setPassword($newHashedPassword);
        $user->setPasswordUpdatedAt(new DateTime());
        $this->getEntityManager()->persist($user);
        $this->getEntityManager()->flush();
    }

    public function getRootUser(): User
    {
        $qb = $this->createQueryBuilder('u');
        $qb
            ->innerJoin(
                'u.resourceNode',
                'r'
            )
        ;
        $qb
            ->where('r.creator = u')
            ->andWhere('r.parent IS NULL')
            ->getFirstResult()
        ;

        $rootUser = $qb->getQuery()->getSingleResult();

        if (null === $rootUser) {
            throw new UserNotFoundException('Root user not found');
        }

        return $rootUser;
    }

    public function deleteUser(User $user, bool $destroy = false): void
    {
        $connection = $this->getEntityManager()->getConnection();
        $connection->beginTransaction();

        try {
            if ($destroy) {
                // Remove student assignment submissions through their resource nodes so
                // ResourceFile entities are removed by Doctrine/Vich before the user row is deleted.
                $this->deleteUserAssignmentFiles($user);

                // Call method to delete messages and attachments
                $this->deleteUserMessagesAndAttachments($user);

                $fallbackUser = $this->getFallbackUser();

                if ($fallbackUser) {
                    $this->reassignUserResourcesToFallbackSQL($user, $fallbackUser, $connection);
                }

                // Remove extra fields
                $connection->executeStatement(
                    'DELETE FROM extra_field_values
                WHERE item_id = :uid AND field_id IN (SELECT id FROM extra_field WHERE item_type = :userType)',
                    ['userType' => ExtraField::USER_FIELD_TYPE, 'uid' => $user->getId()]
                );

                $connection->executeStatement(
                    'DELETE FROM extra_field_rel_tag
                WHERE item_id = :uid AND field_id IN (SELECT id FROM extra_field WHERE item_type = :userType)',
                    ['userType' => ExtraField::USER_FIELD_TYPE, 'uid' => $user->getId()]
                );

                // Remove group relationships
                $connection->executeStatement(
                    'DELETE FROM usergroup_rel_user WHERE user_id = :userId',
                    ['userId' => $user->getId()]
                );

                // Remove resource node if exists
                $connection->executeStatement(
                    'DELETE FROM resource_node WHERE id = :nodeId',
                    ['nodeId' => $user->getResourceNode()->getId()]
                );

                // Remove the user itself
                $connection->executeStatement(
                    'DELETE FROM user WHERE id = :userId',
                    ['userId' => $user->getId()]
                );
            } else {
                // Soft delete the user
                $connection->executeStatement(
                    'UPDATE user SET active = :softDeleted, confirmation_token = CASE WHEN confirmation_token LIKE \'emailconfirm%\' THEN NULL ELSE confirmation_token END WHERE id = :userId',
                    ['softDeleted' => User::SOFT_DELETED, 'userId' => $user->getId()]
                );
            }

            $connection->commit();
        } catch (Exception $e) {
            $connection->rollBack();

            throw $e;
        }
    }

    /**
     * Reassigns resources and related data from a deleted user to a fallback user in the database.
     *
     * @param mixed $connection
     */
    protected function reassignUserResourcesToFallbackSQL(User $userToDelete, User $fallbackUser, $connection): void
    {
        // Update resource nodes created by the user
        $connection->executeStatement(
            'UPDATE resource_node SET creator_id = :fallbackUserId WHERE creator_id = :userId',
            ['fallbackUserId' => $fallbackUser->getId(), 'userId' => $userToDelete->getId()]
        );

        // Update child resource nodes
        $connection->executeStatement(
            'UPDATE resource_node SET parent_id = :fallbackParentId WHERE parent_id = :userParentId',
            [
                'fallbackParentId' => $fallbackUser->getResourceNode()?->getId(),
                'userParentId' => $userToDelete->getResourceNode()->getId(),
            ]
        );

        // Relations to update or delete
        $relations = $this->getRelations();

        foreach ($relations as $relation) {
            $table = $relation['table'];
            $field = $relation['field'];
            $action = $relation['action'];

            if ('delete' === $action) {
                $connection->executeStatement(
                    "DELETE FROM $table WHERE $field = :userId",
                    ['userId' => $userToDelete->getId()]
                );
            } elseif ('update' === $action) {
                $connection->executeStatement(
                    "UPDATE $table SET $field = :fallbackUserId WHERE $field = :userId",
                    [
                        'fallbackUserId' => $fallbackUser->getId(),
                        'userId' => $userToDelete->getId(),
                    ]
                );
            }
        }
    }

    /**
     * Provides a list of database table relations and their respective actions
     * (update or delete) for handling user resource reassignment or deletion.
     *
     * Any new database table that stores references to users and requires updates
     * or deletions when a user is removed should be added to this list. This ensures
     * proper handling of dependencies and avoids orphaned data.
     */
    protected function getRelations(): array
    {
        return [
            ['table' => 'access_url_rel_user', 'field' => 'user_id', 'action' => 'delete'],
            ['table' => 'attempt_feedback', 'field' => 'user_id', 'action' => 'update'],
            ['table' => 'chat', 'field' => 'to_user', 'action' => 'update'],
            ['table' => 'chat_video', 'field' => 'to_user', 'action' => 'update'],
            ['table' => 'course_rel_user', 'field' => 'user_id', 'action' => 'delete'],
            ['table' => 'course_rel_user_catalogue', 'field' => 'user_id', 'action' => 'delete'],
            ['table' => 'course_request', 'field' => 'user_id', 'action' => 'update'],
            ['table' => 'c_attendance_result', 'field' => 'user_id', 'action' => 'delete'],
            ['table' => 'c_attendance_result_comment', 'field' => 'user_id', 'action' => 'update'],
            ['table' => 'c_attendance_sheet', 'field' => 'user_id', 'action' => 'delete'],
            ['table' => 'c_attendance_sheet_log', 'field' => 'lastedit_user_id', 'action' => 'delete'],
            ['table' => 'c_chat_connected', 'field' => 'user_id', 'action' => 'delete'],
            ['table' => 'c_dropbox_category', 'field' => 'user_id', 'action' => 'update'],
            ['table' => 'c_dropbox_feedback', 'field' => 'author_user_id', 'action' => 'update'],
            ['table' => 'c_dropbox_person', 'field' => 'user_id', 'action' => 'update'],
            ['table' => 'c_dropbox_post', 'field' => 'dest_user_id', 'action' => 'update'],
            ['table' => 'c_forum_mailcue', 'field' => 'user_id', 'action' => 'delete'],
            ['table' => 'c_forum_notification', 'field' => 'user_id', 'action' => 'delete'],
            ['table' => 'c_forum_post', 'field' => 'poster_id', 'action' => 'update'],
            ['table' => 'c_forum_thread', 'field' => 'thread_poster_id', 'action' => 'update'],
            ['table' => 'c_forum_thread_qualify', 'field' => 'user_id', 'action' => 'update'],
            ['table' => 'c_forum_thread_qualify_log', 'field' => 'user_id', 'action' => 'update'],
            ['table' => 'c_group_rel_tutor', 'field' => 'user_id', 'action' => 'update'],
            ['table' => 'c_group_rel_user', 'field' => 'user_id', 'action' => 'update'],
            ['table' => 'c_lp_category_rel_user', 'field' => 'user_id', 'action' => 'delete'],
            ['table' => 'c_lp_rel_user', 'field' => 'user_id', 'action' => 'delete'],
            ['table' => 'c_lp_view', 'field' => 'user_id', 'action' => 'delete'],
            ['table' => 'c_assignment_comment', 'field' => 'user_id', 'action' => 'delete'],
            ['table' => 'c_assignment_rel_user', 'field' => 'user_id', 'action' => 'delete'],
            ['table' => 'c_survey_invitation', 'field' => 'user_id', 'action' => 'update'],
            ['table' => 'c_wiki', 'field' => 'user_id', 'action' => 'update'],
            ['table' => 'c_wiki_mailcue', 'field' => 'user_id', 'action' => 'delete'],
            ['table' => 'extra_field_saved_search', 'field' => 'user_id', 'action' => 'delete'],
            ['table' => 'gradebook_category', 'field' => 'user_id', 'action' => 'update'],
            ['table' => 'gradebook_certificate', 'field' => 'user_id', 'action' => 'delete'],
            ['table' => 'gradebook_comment', 'field' => 'user_id', 'action' => 'update'],
            ['table' => 'gradebook_linkeval_log', 'field' => 'user_id_log', 'action' => 'delete'],
            ['table' => 'gradebook_result', 'field' => 'user_id', 'action' => 'delete'],
            ['table' => 'gradebook_result_log', 'field' => 'user_id', 'action' => 'delete'],
            ['table' => 'gradebook_score_log', 'field' => 'user_id', 'action' => 'delete'],
            ['table' => 'message', 'field' => 'user_sender_id', 'action' => 'update'],
            ['table' => 'message_rel_user', 'field' => 'user_id', 'action' => 'delete'],
            ['table' => 'message_tag', 'field' => 'user_id', 'action' => 'delete'],
            ['table' => 'notification', 'field' => 'dest_user_id', 'action' => 'delete'],
            ['table' => 'page_category', 'field' => 'creator_id', 'action' => 'update'],
            ['table' => 'portfolio_category', 'field' => 'user_id', 'action' => 'update'],
            ['table' => 'resource_comment', 'field' => 'author_id', 'action' => 'update'],
            ['table' => 'sequence_value', 'field' => 'user_id', 'action' => 'update'],
            ['table' => 'session_rel_course_rel_user', 'field' => 'user_id', 'action' => 'delete'],
            ['table' => 'session_rel_user', 'field' => 'user_id', 'action' => 'delete'],
            ['table' => 'skill_rel_item_rel_user', 'field' => 'user_id', 'action' => 'delete'],
            ['table' => 'skill_rel_user', 'field' => 'user_id', 'action' => 'delete'],
            ['table' => 'skill_rel_user_comment', 'field' => 'feedback_giver_id', 'action' => 'delete'],
            ['table' => 'social_post', 'field' => 'sender_id', 'action' => 'update'],
            ['table' => 'social_post', 'field' => 'user_receiver_id', 'action' => 'update'],
            ['table' => 'social_post_attachments', 'field' => 'sys_insert_user_id', 'action' => 'update'],
            ['table' => 'social_post_attachments', 'field' => 'sys_lastedit_user_id', 'action' => 'update'],
            ['table' => 'social_post_feedback', 'field' => 'user_id', 'action' => 'update'],
            ['table' => 'templates', 'field' => 'user_id', 'action' => 'update'],
            ['table' => 'ticket_assigned_log', 'field' => 'user_id', 'action' => 'update'],
            ['table' => 'ticket_assigned_log', 'field' => 'sys_insert_user_id', 'action' => 'update'],
            ['table' => 'ticket_category', 'field' => 'sys_insert_user_id', 'action' => 'update'],
            ['table' => 'ticket_category', 'field' => 'sys_lastedit_user_id', 'action' => 'update'],
            ['table' => 'ticket_category_rel_user', 'field' => 'user_id', 'action' => 'delete'],
            ['table' => 'ticket_message', 'field' => 'sys_insert_user_id', 'action' => 'update'],
            ['table' => 'ticket_message', 'field' => 'sys_lastedit_user_id', 'action' => 'update'],
            ['table' => 'ticket_message_attachments', 'field' => 'sys_insert_user_id', 'action' => 'update'],
            ['table' => 'ticket_message_attachments', 'field' => 'sys_lastedit_user_id', 'action' => 'update'],
            // Plain on-demand SQL, run only when a user is permanently deleted: no ORM association on User.
            ['table' => 'ticket_ticket', 'field' => 'assigned_last_user', 'action' => 'update'],
            ['table' => 'ticket_ticket', 'field' => 'sys_insert_user_id', 'action' => 'update'],
            ['table' => 'ticket_ticket', 'field' => 'sys_lastedit_user_id', 'action' => 'update'],
            ['table' => 'ticket_priority', 'field' => 'sys_insert_user_id', 'action' => 'update'],
            ['table' => 'ticket_priority', 'field' => 'sys_lastedit_user_id', 'action' => 'update'],
            ['table' => 'ticket_project', 'field' => 'sys_insert_user_id', 'action' => 'update'],
            ['table' => 'ticket_project', 'field' => 'sys_lastedit_user_id', 'action' => 'update'],
            ['table' => 'track_e_access', 'field' => 'access_user_id', 'action' => 'delete'],
            ['table' => 'track_e_access_complete', 'field' => 'user_id', 'action' => 'delete'],
            ['table' => 'track_e_attempt', 'field' => 'user_id', 'action' => 'delete'],
            ['table' => 'track_e_course_access', 'field' => 'user_id', 'action' => 'delete'],
            ['table' => 'track_e_default', 'field' => 'default_user_id', 'action' => 'update'],
            ['table' => 'track_e_downloads', 'field' => 'down_user_id', 'action' => 'delete'],
            ['table' => 'track_e_exercises', 'field' => 'exe_user_id', 'action' => 'delete'],
            ['table' => 'track_e_exercise_confirmation', 'field' => 'user_id', 'action' => 'delete'],
            ['table' => 'track_e_hotpotatoes', 'field' => 'exe_user_id', 'action' => 'delete'],
            ['table' => 'track_e_hotspot', 'field' => 'hotspot_user_id', 'action' => 'delete'],
            ['table' => 'track_e_lastaccess', 'field' => 'access_user_id', 'action' => 'delete'],
            ['table' => 'track_e_links', 'field' => 'links_user_id', 'action' => 'delete'],
            ['table' => 'track_e_login', 'field' => 'login_user_id', 'action' => 'delete'],
            ['table' => 'track_e_online', 'field' => 'login_user_id', 'action' => 'delete'],
            ['table' => 'track_e_uploads', 'field' => 'upload_user_id', 'action' => 'delete'],
            ['table' => 'usergroup_rel_user', 'field' => 'user_id', 'action' => 'update'],
            ['table' => 'user_rel_tag', 'field' => 'user_id', 'action' => 'delete'],
            ['table' => 'user_rel_user', 'field' => 'user_id', 'action' => 'delete'],
            ['table' => 'notification_event_rel_user', 'field' => 'user_id', 'action' => 'delete'],
            ['table' => 'reset_password_request', 'field' => 'user_id', 'action' => 'delete'],
            ['table' => 'user_career', 'field' => 'user_id', 'action' => 'delete'],
            ['table' => 'xapi_internal_log', 'field' => 'user_id', 'action' => 'update'],
            ['table' => 'support_bot_tree', 'field' => 'created_by_id', 'action' => 'update'],
        ];
    }

    /**
     * Delete assignment submission resource trees owned by the user before the raw user deletion.
     *
     * Student submissions are course resources. Removing only c_assignment rows would
     * leave ResourceFile storage objects orphaned, so we remove the ResourceNode tree instead.
     * Root assignment folders are kept, because they usually belong to the course activity itself.
     */
    private function deleteUserAssignmentFiles(User $user): void
    {
        $userId = $user->getId();
        if (null === $userId) {
            return;
        }

        $em = $this->getEntityManager();
        $qb = $em->createQueryBuilder();

        $rows = $qb
            ->select('DISTINCT resourceNode.id AS id')
            ->from(CAssignment::class, 'publication')
            ->innerJoin('publication.resourceNode', 'resourceNode')
            ->where('IDENTITY(publication.user) = :userId')
            ->andWhere('publication.filetype = :filetype')
            ->setParameter('userId', $userId, Types::INTEGER)
            ->setParameter('filetype', 'file')
            ->getQuery()
            ->getScalarResult()
        ;

        if ([] === $rows) {
            return;
        }

        $visitedNodeIds = [];

        foreach ($rows as $row) {
            $resourceNodeId = (int) ($row['id'] ?? 0);
            if (0 === $resourceNodeId || isset($visitedNodeIds[$resourceNodeId])) {
                continue;
            }

            $resourceNode = $em->find(ResourceNode::class, $resourceNodeId);
            if (!$resourceNode instanceof ResourceNode) {
                continue;
            }

            $this->removeResourceNodeTree($resourceNode, $visitedNodeIds);
        }

        $em->flush();
    }

    /**
     * Remove a resource node tree through Doctrine so ResourceFile preRemove handlers
     * delete the physical files from storage.
     *
     * @param array<int, bool> $visitedNodeIds
     */
    private function removeResourceNodeTree(ResourceNode $resourceNode, array &$visitedNodeIds): void
    {
        $resourceNodeId = $resourceNode->getId();
        if (null !== $resourceNodeId) {
            if (isset($visitedNodeIds[$resourceNodeId])) {
                return;
            }

            $visitedNodeIds[$resourceNodeId] = true;
        }

        $em = $this->getEntityManager();

        foreach (iterator_to_array($resourceNode->getChildren()) as $childNode) {
            if ($childNode instanceof ResourceNode) {
                $this->removeResourceNodeTree($childNode, $visitedNodeIds);
            }
        }

        foreach (iterator_to_array($resourceNode->getResourceFiles()) as $resourceFile) {
            $em->remove($resourceFile);
        }

        foreach (iterator_to_array($resourceNode->getResourceLinks()) as $resourceLink) {
            $em->remove($resourceLink);
        }

        $em->remove($resourceNode);
    }

    /**
     * Deletes a user's messages and their attachments, updates the message content,
     * and detaches the user as the sender.
     */
    public function deleteUserMessagesAndAttachments(User $user): void
    {
        $em = $this->getEntityManager();
        $connection = $em->getConnection();

        $currentDate = (new DateTime())->format('Y-m-d H:i:s');
        $updatedContent = \sprintf(
            $this->translator->trans('This message was deleted when the user was removed from the platform on %s'),
            $currentDate
        );

        // Attachments first: once the sender is NULLed the messages of this user can no longer be told apart
        // from the ones that never had a sender.
        $connection->executeStatement(
            'DELETE FROM message_attachment
         WHERE message_id IN (SELECT id FROM message WHERE user_sender_id = :userId)',
            [
                'userId' => $user->getId(),
            ]
        );

        $connection->executeStatement(
            'UPDATE message
         SET content = :content, user_sender_id = NULL
         WHERE user_sender_id = :userId',
            [
                'content' => $updatedContent,
                'userId' => $user->getId(),
            ]
        );

        $em->clear();
    }

    public function getFallbackUser(): ?User
    {
        return $this->findOneBy(['status' => User::ROLE_FALLBACK], ['id' => 'ASC']);
    }

    public function addUserToResourceNode(int $userId, int $creatorId): ResourceNode
    {
        /** @var User $user */
        $user = $this->find($userId);
        $creator = $this->find($creatorId);

        $resourceNode = (new ResourceNode())
            ->setTitle($user->getUsername())
            ->setCreator($creator)
            ->setResourceType($this->getResourceType())
            // ->setParent($resourceNode)
        ;

        $user->setResourceNode($resourceNode);

        $this->getEntityManager()->persist($resourceNode);
        $this->getEntityManager()->persist($user);

        return $resourceNode;
    }

    public function addRoleListQueryBuilder(array $roles, ?QueryBuilder $qb = null): QueryBuilder
    {
        $qb = $this->getOrCreateQueryBuilder($qb, 'u');
        if (!empty($roles)) {
            $orX = $qb->expr()->orX();
            foreach ($roles as $role) {
                $orX->add($qb->expr()->like('u.roles', ':'.$role));
                $qb->setParameter($role, '%'.$role.'%');
            }
            $qb->andWhere($orX);
        }

        return $qb;
    }

    public function findByUsername(string $username): ?User
    {
        $user = $this->findOneBy([
            'username' => $username,
        ]);

        if (null === $user) {
            throw new UserNotFoundException(\sprintf("User with id '%s' not found.", $username));
        }

        return $user;
    }

    public function findByEmailCaseInsensitive(string $email): ?User
    {
        return $this->createQueryBuilder('u')
            ->where('LOWER(u.email) = LOWER(:email)')
            ->setParameter('email', $email)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult()
        ;
    }

    public function findByUsernameCaseInsensitive(string $username): ?User
    {
        return $this->createQueryBuilder('u')
            ->where('LOWER(u.username) = LOWER(:username)')
            ->setParameter('username', $username)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult()
        ;
    }

    public function findAllUsers(bool $useCache = false): array
    {
        $qb = $this->createQueryBuilder('u');

        if ($useCache) {
            return $this->queryCacheHelper->run(
                $qb,
                'findAllUsers',
                []
            );
        }

        return $qb->getQuery()->getResult();
    }

    /**
     * Get a filtered list of user by role and (optionally) access url.
     *
     * @param string $keyword     The query to filter
     * @param int    $accessUrlId The access URL ID
     *
     * @return User[]
     */
    public function findByRole(
        string $role,
        string $keyword,
        int $accessUrlId = 0,
        bool $useCache = false
    ) {
        $qb = $this->createQueryBuilder('u');

        $this->addActiveAndNotAnonUserQueryBuilder($qb);
        $this->addAccessUrlQueryBuilder($accessUrlId, $qb);
        $this->addRoleQueryBuilder($role, $qb);
        $this->addSearchByKeywordQueryBuilder($keyword, $qb);

        if ($useCache) {
            return $this->queryCacheHelper->run(
                $qb,
                'findByRole',
                [
                    'role' => $role,
                    'keyword' => $keyword,
                    'accessUrlId' => $accessUrlId,
                ]
            );
        }

        return $qb->getQuery()->getResult();
    }

    public function findByRoleList(
        array $roleList,
        string $keyword,
        int $accessUrlId = 0,
        bool $useCache = false,
        ?int $limit = null
    ) {
        $qb = $this->createQueryBuilder('u');

        $this->addActiveAndNotAnonUserQueryBuilder($qb);
        $this->addAccessUrlQueryBuilder($accessUrlId, $qb);
        $this->addRoleListQueryBuilder($roleList, $qb);
        $this->addSearchByKeywordQueryBuilder($keyword, $qb);

        // Autocomplete callers only need the first matches: do not hydrate every matching user.
        if (null !== $limit && $limit > 0) {
            $qb->setMaxResults($limit);
        }

        if ($useCache) {
            return $this->queryCacheHelper->run(
                $qb,
                'findByRoleList',
                [
                    'roles' => $roleList,
                    'keyword' => $keyword,
                    'accessUrlId' => $accessUrlId,
                    'limit' => $limit,
                ]
            );
        }

        return $qb->getQuery()->getResult();
    }

    /**
     * Get the coaches for a course within a session.
     *
     * @return array<int, User>
     */
    public function getCoachesForSessionCourse(Session $session, Course $course): array
    {
        $qb = $this->createQueryBuilder('u');

        $qb->select('u')
            ->innerJoin(
                SessionRelCourseRelUser::class,
                'scu',
                Join::ON,
                'scu.user = u'
            )
            ->where(
                $qb->expr()->andX(
                    $qb->expr()->eq('scu.session', $session->getId()),
                    $qb->expr()->eq('scu.course', $course->getId()),
                    $qb->expr()->eq('scu.status', Session::COURSE_COACH)
                )
            )
        ;

        return $qb->getQuery()->getResult();
    }

    /**
     * Get the sessions admins for a user.
     *
     * @return array
     */
    public function getSessionAdmins(User $user)
    {
        $qb = $this->createQueryBuilder('u');
        $qb
            ->distinct()
            ->innerJoin(
                SessionRelUser::class,
                'su',
                Join::ON,
                'u = su.user'
            )
            ->innerJoin(
                SessionRelCourseRelUser::class,
                'scu',
                Join::ON,
                'su.session = scu.session'
            )
            ->where(
                $qb->expr()->eq('scu.user', $user->getId())
            )
            ->andWhere(
                $qb->expr()->eq('su.relationType', Session::HRM)
            )
        ;

        return $qb->getQuery()->getResult();
    }

    /**
     * Whether the target user is followed by this HR manager through the user relation.
     */
    public function isUserFollowedByHrm(int $targetUserId, int $hrmId): bool
    {
        $count = (int) $this->getEntityManager()->createQueryBuilder()
            ->select('COUNT(uru.id)')
            ->from(UserRelUser::class, 'uru')
            ->where('uru.user = :target')
            ->andWhere('uru.friend = :hrm')
            ->andWhere('uru.relationType = :relationType')
            ->setParameter('target', $targetUserId)
            ->setParameter('hrm', $hrmId)
            ->setParameter('relationType', UserRelUser::USER_RELATION_TYPE_HRM)
            ->getQuery()
            ->getSingleScalarResult()
        ;

        return $count > 0;
    }

    /**
     * Legacy alias for existing PHP callers.
     */
    public function isUserFollowedByDrh(int $targetUserId, int $drhId): bool
    {
        return $this->isUserFollowedByHrm($targetUserId, $drhId);
    }

    /**
     * Whether $bossUserId is a student boss of $targetUserId through the UserRelUser BOSS
     * relation. The legacy UserManager::userIsBossOfStudent() takes the boss first.
     */
    public function isUserBossOfStudent(int $targetUserId, int $bossUserId): bool
    {
        $count = (int) $this->getEntityManager()->createQueryBuilder()
            ->select('COUNT(uru.id)')
            ->from(UserRelUser::class, 'uru')
            ->where('uru.user = :target')
            ->andWhere('uru.friend = :boss')
            ->andWhere('uru.relationType = :relationType')
            ->setParameter('target', $targetUserId)
            ->setParameter('boss', $bossUserId)
            ->setParameter('relationType', UserRelUser::USER_RELATION_TYPE_BOSS)
            ->getQuery()
            ->getSingleScalarResult()
        ;

        return $count > 0;
    }

    /**
     * The active student bosses of a user.
     *
     * @return User[]
     */
    public function getStudentBosses(User $user): array
    {
        return $this->createQueryBuilder('boss')
            ->innerJoin(UserRelUser::class, 'uru', Join::WITH, 'uru.friend = boss')
            ->where('uru.user = :student')
            ->andWhere('uru.relationType = :relationType')
            ->andWhere('boss.active = :active')
            ->setParameter('student', (int) $user->getId())
            ->setParameter('relationType', UserRelUser::USER_RELATION_TYPE_BOSS)
            ->setParameter('active', User::ACTIVE)
            ->getQuery()
            ->getResult()
        ;
    }

    /**
     * Ids of the student bosses of a user, in the order they were assigned.
     *
     * @return list<int>
     */
    public function getStudentBossIds(int $userId): array
    {
        $ids = $this->getEntityManager()->createQueryBuilder()
            ->select('IDENTITY(uru.friend) AS boss')
            ->from(UserRelUser::class, 'uru')
            ->where('uru.user = :user')
            ->andWhere('uru.relationType = :relationType')
            ->setParameter('user', $userId)
            ->setParameter('relationType', UserRelUser::USER_RELATION_TYPE_BOSS)
            ->orderBy('uru.id', 'ASC')
            ->getQuery()
            ->getSingleColumnResult()
        ;

        return array_values(array_unique(array_map('intval', $ids)));
    }

    /**
     * Ids of the platform and global administrators, those of the current access URL when there are several.
     * The soft-deleted ones are left out; the inactive ones too when asked.
     *
     * @return list<int>
     */
    public function getAdministratorIds(bool $withInactive = false): array
    {
        $qb = $this->createQueryBuilder('u')
            ->select('u.id')
            ->where('(u.roles LIKE :roleAdmin OR u.roles LIKE :roleGlobalAdmin)')
            ->andWhere('u.active <> :softDeleted')
            ->setParameter('roleAdmin', '%ROLE_ADMIN%')
            ->setParameter('roleGlobalAdmin', '%ROLE_GLOBAL_ADMIN%')
            ->setParameter('softDeleted', User::SOFT_DELETED)
            ->orderBy('u.id', 'ASC')
        ;
        if (!$withInactive) {
            $qb->andWhere('u.active <> 0');
        }
        if ($this->accessUrlHelper->isMultiple()) {
            $this->addAccessUrlQueryBuilder($this->accessUrlHelper->getCurrentId(), $qb);
        }

        return array_map('intval', $qb->getQuery()->getSingleColumnResult());
    }

    /**
     * Users of an access URL followed by a human resources manager, ordered by name.
     *
     * @return list<User>
     */
    public function getUsersFollowedByHrm(int $hrmId, int $accessUrlId, bool $firstNameFirst): array
    {
        return $this->getFollowedUsersQueryBuilder($hrmId, UserRelUser::USER_RELATION_TYPE_HRM, $accessUrlId, $firstNameFirst)
            ->getQuery()
            ->getResult()
        ;
    }

    /**
     * Users of an access URL followed by a student boss, ordered by name. The soft-deleted ones are left out.
     *
     * @return list<User>
     */
    public function getUsersFollowedByStudentBoss(int $bossId, int $accessUrlId, bool $firstNameFirst): array
    {
        return $this->getFollowedUsersQueryBuilder($bossId, UserRelUser::USER_RELATION_TYPE_BOSS, $accessUrlId, $firstNameFirst)
            ->andWhere('u.active <> :softDeleted')
            ->setParameter('softDeleted', User::SOFT_DELETED)
            ->getQuery()
            ->getResult()
        ;
    }

    /**
     * Active teachers of an access URL (status "teacher"), ordered by name.
     *
     * @return list<User>
     */
    public function findActiveTeachers(int $accessUrlId, bool $firstNameFirst): array
    {
        $order = $firstNameFirst ? ['u.firstname', 'u.lastname'] : ['u.lastname', 'u.firstname'];

        return $this->createQueryBuilder('u')
            ->innerJoin('u.portals', 'p')
            ->where('p.url = :url')
            ->andWhere('u.status = 1')
            ->andWhere('u.active = :active')
            ->setParameter('url', $accessUrlId)
            ->setParameter('active', User::ACTIVE)
            ->orderBy($order[0], 'ASC')
            ->addOrderBy($order[1], 'ASC')
            ->addOrderBy('u.username', 'ASC')
            ->getQuery()
            ->getResult()
        ;
    }

    /**
     * Titles of the careers a user follows, the oldest subscription first.
     *
     * @return list<string>
     */
    public function getCareerTitles(int $userId): array
    {
        return $this->getEntityManager()->createQueryBuilder()
            ->select('c.title')
            ->from(UserCareer::class, 'uc')
            ->innerJoin('uc.career', 'c')
            ->where('uc.user = :user')
            ->setParameter('user', $userId)
            ->orderBy('uc.createdAt', 'ASC')
            ->getQuery()
            ->getSingleColumnResult()
        ;
    }

    /**
     * Get number of users in URL.
     *
     * @return int
     */
    public function getCountUsersByUrl(AccessUrl $url)
    {
        return $this->createQueryBuilder('u')
            ->select('COUNT(u)')
            ->innerJoin('u.portals', 'p')
            ->where('p.url = :url')
            ->setParameter('url', (int) $url->getId())
            ->getQuery()
            ->getSingleScalarResult()
        ;
    }

    /**
     * Get number of users in URL.
     *
     * @return int
     */
    public function getCountTeachersByUrl(AccessUrl $url)
    {
        $qb = $this->createQueryBuilder('u');

        $qb
            ->select('COUNT(u)')
            ->innerJoin('u.portals', 'p')
            ->where('p.url = :url')
            ->setParameter('url', (int) $url->getId())
        ;

        $this->addRoleListQueryBuilder(['ROLE_TEACHER'], $qb);

        return (int) $qb->getQuery()->getSingleScalarResult();
    }

    /**
     * Condition matching the users that an unprivileged user may see: themselves, users related
     * through UserRelUser, students of the courses they teach and of the session courses they coach.
     * The parameters are set on the given QueryBuilder.
     */
    public function getRelatedUsersCondition(QueryBuilder $qb, string $alias, int $currentUserId): Orx
    {
        $qb
            ->setParameter('currentUser', $currentUserId)
            ->setParameter('deletedRel', [UserRelUser::USER_RELATION_TYPE_DELETED])
            ->setParameter('teacherStatus', CourseRelUser::TEACHER)
            ->setParameter('courseCoachStatus', Session::COURSE_COACH)
        ;

        return $qb->expr()->orX(
            // The user themselves.
            "$alias = :currentUser",
            // Relationships the current user initiated.
            $qb->expr()->exists(
                'SELECT 1 FROM '.UserRelUser::class." uru1
                 WHERE uru1.user = :currentUser
                   AND uru1.friend = $alias
                   AND uru1.relationType NOT IN (:deletedRel)"
            ),
            // Relationships where the current user is the target.
            $qb->expr()->exists(
                'SELECT 1 FROM '.UserRelUser::class." uru2
                 WHERE uru2.friend = :currentUser
                   AND uru2.user = $alias
                   AND uru2.relationType NOT IN (:deletedRel)"
            ),
            // Students of courses where the current user is a teacher.
            $qb->expr()->exists(
                'SELECT 1 FROM '.CourseRelUser::class.' cru_t
                 WHERE cru_t.user = :currentUser
                   AND cru_t.status = :teacherStatus
                   AND EXISTS (
                       SELECT 1 FROM '.CourseRelUser::class." cru_s
                       WHERE cru_s.user = $alias
                         AND cru_s.course = cru_t.course
                   )"
            ),
            // Students of session-courses where the current user is a course coach.
            $qb->expr()->exists(
                'SELECT 1 FROM '.SessionRelCourseRelUser::class.' srcru_c
                 WHERE srcru_c.user = :currentUser
                   AND srcru_c.status = :courseCoachStatus
                   AND EXISTS (
                       SELECT 1 FROM '.SessionRelCourseRelUser::class." srcru_s
                       WHERE srcru_s.user = $alias
                         AND srcru_s.session = srcru_c.session
                         AND srcru_s.course = srcru_c.course
                   )"
            ),
        );
    }

    /**
     * Same as getRelatedUsersCondition(), but for an authorization check rather than a visibility
     * one: a user_rel_user row that is still a pending request (USER_RELATION_TYPE_FRIEND_REQUEST /
     * HRM_REQUEST) does not count. Reusing getRelatedUsersCondition() unchanged for message
     * authorization would let a user send themselves a friend/HRM request and message the target
     * immediately, before the target ever confirmed it -- defeating the point of the relationship
     * gate. The course/session teacher-coach clauses are unaffected: they were never relation rows.
     */
    public function getConfirmedRelatedUsersCondition(QueryBuilder $qb, string $alias, int $currentUserId): Orx
    {
        $qb
            ->setParameter('currentUser', $currentUserId)
            ->setParameter('nonConfirmedRel', [
                UserRelUser::USER_RELATION_TYPE_DELETED,
                UserRelUser::USER_RELATION_TYPE_FRIEND_REQUEST,
                UserRelUser::USER_RELATION_TYPE_HRM_REQUEST,
            ])
            ->setParameter('teacherStatus', CourseRelUser::TEACHER)
            ->setParameter('courseCoachStatus', Session::COURSE_COACH)
        ;

        return $qb->expr()->orX(
            // The user themselves.
            "$alias = :currentUser",
            // Confirmed relationships the current user initiated.
            $qb->expr()->exists(
                'SELECT 1 FROM '.UserRelUser::class." uru1
                 WHERE uru1.user = :currentUser
                   AND uru1.friend = $alias
                   AND uru1.relationType NOT IN (:nonConfirmedRel)"
            ),
            // Confirmed relationships where the current user is the target.
            $qb->expr()->exists(
                'SELECT 1 FROM '.UserRelUser::class." uru2
                 WHERE uru2.friend = :currentUser
                   AND uru2.user = $alias
                   AND uru2.relationType NOT IN (:nonConfirmedRel)"
            ),
            // Students of courses where the current user is a teacher.
            $qb->expr()->exists(
                'SELECT 1 FROM '.CourseRelUser::class.' cru_t
                 WHERE cru_t.user = :currentUser
                   AND cru_t.status = :teacherStatus
                   AND EXISTS (
                       SELECT 1 FROM '.CourseRelUser::class." cru_s
                       WHERE cru_s.user = $alias
                         AND cru_s.course = cru_t.course
                   )"
            ),
            // Students of session-courses where the current user is a course coach.
            $qb->expr()->exists(
                'SELECT 1 FROM '.SessionRelCourseRelUser::class.' srcru_c
                 WHERE srcru_c.user = :currentUser
                   AND srcru_c.status = :courseCoachStatus
                   AND EXISTS (
                       SELECT 1 FROM '.SessionRelCourseRelUser::class." srcru_s
                       WHERE srcru_s.user = $alias
                         AND srcru_s.session = srcru_c.session
                         AND srcru_s.course = srcru_c.course
                   )"
            ),
        );
    }

    /**
     * Whether an unprivileged user may see the given user: the users of getRelatedUsersCondition(),
     * plus the teachers of their courses and the course coaches of their session courses.
     */
    public function isRelatedUser(int $currentUserId, int $userId): bool
    {
        $qb = $this->createQueryBuilder('u');

        $condition = $this->getRelatedUsersCondition($qb, 'u', $currentUserId);
        // Teachers of the courses the current user is subscribed to.
        $condition->add(
            $qb->expr()->exists(
                'SELECT 1 FROM '.CourseRelUser::class.' cru_m
                 WHERE cru_m.user = :currentUser
                   AND EXISTS (
                       SELECT 1 FROM '.CourseRelUser::class.' cru_tt
                       WHERE cru_tt.user = u
                         AND cru_tt.course = cru_m.course
                         AND cru_tt.status = :teacherStatus
                   )'
            )
        );
        // Course coaches of the session courses the current user is subscribed to.
        $condition->add(
            $qb->expr()->exists(
                'SELECT 1 FROM '.SessionRelCourseRelUser::class.' srcru_m
                 WHERE srcru_m.user = :currentUser
                   AND EXISTS (
                       SELECT 1 FROM '.SessionRelCourseRelUser::class.' srcru_cc
                       WHERE srcru_cc.user = u
                         AND srcru_cc.session = srcru_m.session
                         AND srcru_cc.course = srcru_m.course
                         AND srcru_cc.status = :courseCoachStatus
                   )'
            )
        );

        $qb
            ->select('COUNT(u.id)')
            ->andWhere('u.id = :userId')
            ->andWhere($condition)
            ->setParameter('userId', $userId)
        ;

        return (int) $qb->getQuery()->getSingleScalarResult() > 0;
    }

    /**
     * Find potential users to send a message.
     *
     * @param int    $currentUserId The current user ID
     * @param string $searchFilter  Optional. The search text to filter the user list
     * @param int    $limit         Optional. Sets the maximum number of results to retrieve
     *
     * @return User[]
     */
    public function findUsersToSendMessage(int $currentUserId, ?string $searchFilter = null, int $limit = 10)
    {
        $allowSendMessageToAllUsers = $this->settingsManager->getSetting('allow_send_message_to_all_platform_users', true);
        $accessUrlId = $this->accessUrlHelper->isMultiple() ? $this->accessUrlHelper->getCurrentId() : 1;

        $messageTool = 'true' === $this->settingsManager->getSetting('allow_message_tool', true);
        if (!$messageTool) {
            return [];
        }

        $qb = $this->createQueryBuilder('u');
        $this->addActiveAndNotAnonUserQueryBuilder($qb);
        $this->addAccessUrlQueryBuilder($accessUrlId, $qb);

        $dql = null;
        if ('true' === $this->settingsManager->getSetting('allow_social_tool', true)) {
            // All users
            if ('true' === $allowSendMessageToAllUsers || $this->userHelper->isPlatformAdmin()) {
                $this->addNotCurrentUserQueryBuilder($currentUserId, $qb);
            /*$dql = "SELECT DISTINCT U
                    FROM Chamilo\CoreBundle\Entity\User U
                    LEFT JOIN Chamilo\CoreBundle\Entity\AccessUrlRelUser R
                    WITH U = R.user
                    WHERE
                        U.active = 1 AND
                        U.status != 6  AND
                        U.id != {$currentUserId} AND
                        R.url = {$accessUrlId}";*/
            } else {
                $this->addOnlyMyFriendsQueryBuilder($currentUserId, $qb);
                /*$dql = 'SELECT DISTINCT U
                        FROM Chamilo\CoreBundle\Entity\AccessUrlRelUser R, Chamilo\CoreBundle\Entity\UserRelUser UF
                        INNER JOIN Chamilo\CoreBundle\Entity\User AS U
                        WITH UF.friendUserId = U
                        WHERE
                            U.active = 1 AND
                            U.status != 6 AND
                            UF.relationType NOT IN('.USER_RELATION_TYPE_DELETED.', '.USER_RELATION_TYPE_RRHH.") AND
                            UF.user = {$currentUserId} AND
                            UF.friendUserId != {$currentUserId} AND
                            U = R.user AND
                            R.url = {$accessUrlId}";*/
            }
        } else {
            if ('true' === $allowSendMessageToAllUsers) {
                $this->addNotCurrentUserQueryBuilder($currentUserId, $qb);
            } else {
                return [];
            }

            /*else {
                $time_limit = (int) $this->settingsManager->getSetting('time_limit_whosonline', true);
                $online_time = time() - ($time_limit * 60);
                $limit_date = api_get_utc_datetime($online_time);
                $dql = "SELECT DISTINCT U
                        FROM Chamilo\CoreBundle\Entity\User U
                        INNER JOIN Chamilo\CoreBundle\Entity\TrackEOnline T
                        ON U.id = T.loginUserId
                        WHERE
                          U.active = 1 AND
                          T.loginDate >= '".$limit_date."'";
            }*/
        }

        if (!empty($searchFilter)) {
            $this->addSearchByKeywordQueryBuilder($searchFilter, $qb);
        }

        return $qb->getQuery()->getResult();
    }

    /**
     * Whether $currentUserId is allowed to send a message to $receiverId, applying the same
     * platform/relationship rules findUsersToSendMessage() uses to build the recipient picker
     * (allow_message_tool, allow_social_tool, allow_send_message_to_all_platform_users, and the
     * friends-only fallback). Used to re-check the recipient server-side when the request names
     * one directly, instead of trusting that it only came from that picker.
     *
     * A platform admin is exempt from the friends-only restriction below, exactly like
     * findUsersToSendMessage() -- but NOT from the access-URL scope: that method applies
     * addAccessUrlQueryBuilder() unconditionally, for every caller including admins, so a portal
     * admin of a multi-URL platform still cannot reach a user registered on another portal.
     */
    public function canSendMessageTo(int $currentUserId, int $receiverId): bool
    {
        if ($currentUserId === $receiverId) {
            return false;
        }

        if ('true' !== $this->settingsManager->getSetting('allow_message_tool', true)) {
            return false;
        }

        $allowSendMessageToAllUsers = $this->settingsManager->getSetting('allow_send_message_to_all_platform_users', true);
        $accessUrlId = $this->accessUrlHelper->isMultiple() ? $this->accessUrlHelper->getCurrentId() : 1;

        $qb = $this->createQueryBuilder('u');
        $this->addActiveAndNotAnonUserQueryBuilder($qb);
        $this->addAccessUrlQueryBuilder($accessUrlId, $qb);

        if ('true' === $this->settingsManager->getSetting('allow_social_tool', true)) {
            if ('true' !== $allowSendMessageToAllUsers && !$this->userHelper->isPlatformAdmin()) {
                $this->addOnlyMyFriendsQueryBuilder($currentUserId, $qb);
            }
        } elseif ('true' !== $allowSendMessageToAllUsers) {
            return false;
        }

        $qb
            ->andWhere('u.id = :receiverId')
            ->setParameter('receiverId', $receiverId, Types::INTEGER)
        ;

        return null !== $qb->getQuery()->getOneOrNullResult();
    }

    /**
     * Whether $currentUserId may have $receiverId as a message recipient, mirroring who
     * UserCollectionStateProvider already exposes as a selectable user on GET /api/users (the
     * API message composer's own recipient autocomplete): allow_send_message_to_all_platform_users
     * opens it to every active user, and otherwise only a user getConfirmedRelatedUsersCondition()
     * allows (a CONFIRMED relation -- never a pending friend/HRM request the sender could create
     * on the spot -- or a student of a course/session the sender teaches or coaches).
     *
     * $isPrivileged (ROLE_ADMIN / ROLE_TEACHER / ROLE_SESSION_MANAGER, decided by the caller --
     * this repository has no Security service of its own) skips ONLY that relationship
     * requirement, never the access-URL scope below: addAccessUrlQueryBuilder() applies to every
     * caller, privileged or not, exactly like canSendMessageTo() -- a portal admin/teacher must
     * not reach a user who only exists on another portal.
     */
    public function isReachableAsMessageRecipient(int $currentUserId, int $receiverId, bool $isPrivileged): bool
    {
        $accessUrlId = $this->accessUrlHelper->isMultiple() ? $this->accessUrlHelper->getCurrentId() : 1;

        $qb = $this->createQueryBuilder('u');
        $this->addActiveAndNotAnonUserQueryBuilder($qb);
        $this->addAccessUrlQueryBuilder($accessUrlId, $qb);

        if (!$isPrivileged && 'true' !== $this->settingsManager->getSetting('allow_send_message_to_all_platform_users', true)) {
            $qb->andWhere($this->getConfirmedRelatedUsersCondition($qb, 'u', $currentUserId));
        }

        $qb
            ->andWhere('u.id = :receiverId')
            ->setParameter('receiverId', $receiverId, Types::INTEGER)
        ;

        return null !== $qb->getQuery()->getOneOrNullResult();
    }

    /**
     * Get the list of HRM who have assigned this user.
     *
     * @return User[]
     */
    public function getAssignedHrmUserList(int $userId, int $urlId)
    {
        $qb = $this->createQueryBuilder('u');
        $this->addAccessUrlQueryBuilder($urlId, $qb);
        $this->addActiveAndNotAnonUserQueryBuilder($qb);
        $this->addUserRelUserQueryBuilder($userId, UserRelUser::USER_RELATION_TYPE_HRM, $qb);

        return $qb->getQuery()->getResult();
    }

    /**
     * Get the last login from the track_e_login table.
     * This might be different from user.last_login in the case of legacy users
     * as user.last_login was only implemented in 1.10 version with a default
     * value of NULL (not the last record from track_e_login).
     *
     * @return null|TrackELogin
     */
    public function getLastLogin(User $user)
    {
        $qb = $this->createQueryBuilder('u');

        return $qb
            ->select('l')
            ->innerJoin('u.logins', 'l')
            ->where(
                $qb->expr()->eq('l.user', $user)
            )
            ->setMaxResults(1)
            ->orderBy('u.loginDate', Criteria::DESC)
            ->getQuery()
            ->getOneOrNullResult()
        ;
    }

    public function addAccessUrlQueryBuilder(int $accessUrlId, ?QueryBuilder $qb = null): QueryBuilder
    {
        $qb = $this->getOrCreateQueryBuilder($qb, 'u');

        if ($accessUrlId > 0) {
            $qb
                ->innerJoin('u.portals', 'p')
                ->andWhere('p.url = :url')
                ->setParameter('url', $accessUrlId, Types::INTEGER)
            ;
        }

        return $qb;
    }

    public function addActiveAndNotAnonUserQueryBuilder(?QueryBuilder $qb = null): QueryBuilder
    {
        $qb = $this->getOrCreateQueryBuilder($qb, 'u');
        $qb
            ->andWhere('u.active = 1')
            ->andWhere('u.status <> :status')
            ->setParameter('status', User::ANONYMOUS, Types::INTEGER)
        ;

        return $qb;
    }

    public function addExpirationDateQueryBuilder(?QueryBuilder $qb = null): QueryBuilder
    {
        $qb = $this->getOrCreateQueryBuilder($qb, 'u');
        $qb
            ->andWhere('u.expirationDate IS NULL OR u.expirationDate > :now')
            ->setParameter('now', new DateTime(), Types::DATETIME_MUTABLE)
        ;

        return $qb;
    }

    private function addRoleQueryBuilder(string $role, ?QueryBuilder $qb = null): QueryBuilder
    {
        $qb = $this->getOrCreateQueryBuilder($qb, 'u');
        $qb
            ->andWhere('u.roles LIKE :roles')
            ->setParameter('roles', '%"'.$role.'"%', Types::STRING)
        ;

        return $qb;
    }

    private function addSearchByKeywordQueryBuilder(string $keyword, ?QueryBuilder $qb = null): QueryBuilder
    {
        $qb = $this->getOrCreateQueryBuilder($qb, 'u');
        $qb
            ->andWhere('
                u.firstname LIKE :keyword OR
                u.lastname LIKE :keyword OR
                u.email LIKE :keyword OR
                u.username LIKE :keyword
            ')
            ->setParameter('keyword', "%$keyword%", Types::STRING)
            ->orderBy('u.firstname', Criteria::ASC)
        ;

        return $qb;
    }

    private function addUserRelUserQueryBuilder(int $userId, int $relationType, ?QueryBuilder $qb = null): QueryBuilder
    {
        $qb = $this->getOrCreateQueryBuilder($qb, 'u');
        $qb->leftJoin('u.friendsWithMe', 'relations');
        $qb
            ->andWhere('relations.relationType = :relationType')
            ->andWhere('relations.user = :userRelation AND relations.friend <> :userRelation')
            ->setParameter('relationType', $relationType)
            ->setParameter('userRelation', $userId)
        ;

        return $qb;
    }

    private function addOnlyMyFriendsQueryBuilder(int $userId, ?QueryBuilder $qb = null): QueryBuilder
    {
        $qb = $this->getOrCreateQueryBuilder($qb, 'u');
        // u is the friend side of a confirmed relation owned by $userId (user_rel_user.user_id = $userId).
        $qb
            ->innerJoin('u.friendsWithMe', 'relations')
            ->andWhere('relations.user = :user AND u.id <> :user')
            ->andWhere('relations.relationType IN (:friendRelationTypes)')
            ->setParameter('user', $userId, Types::INTEGER)
            ->setParameter(
                'friendRelationTypes',
                [UserRelUser::USER_RELATION_TYPE_FRIEND, UserRelUser::USER_RELATION_TYPE_GOODFRIEND]
            )
        ;

        return $qb;
    }

    private function addNotCurrentUserQueryBuilder(int $userId, ?QueryBuilder $qb = null): QueryBuilder
    {
        $qb = $this->getOrCreateQueryBuilder($qb, 'u');
        $qb
            ->andWhere('u.id <> :id')
            ->setParameter('id', $userId, Types::INTEGER)
        ;

        return $qb;
    }

    public function getFriendsNotInGroup(int $userId, int $groupId)
    {
        $entityManager = $this->getEntityManager();

        $friends = $entityManager->createQueryBuilder()
            ->select('IDENTITY(relation.friend)')
            ->from(UserRelUser::class, 'relation')
            ->where('relation.user = :userId')
            ->andWhere('relation.relationType IN (:friendTypes)')
            ->getDQL()
        ;

        // Anyone already related to the group is left out: inviting them again would reset their role.
        $inGroup = $entityManager->createQueryBuilder()
            ->select('IDENTITY(ugr.user)')
            ->from(UsergroupRelUser::class, 'ugr')
            ->where('ugr.usergroup = :groupId')
            ->getDQL()
        ;

        $queryBuilder = $entityManager->createQueryBuilder();

        return $queryBuilder
            ->select('u')
            ->from(User::class, 'u')
            ->where($queryBuilder->expr()->in('u.id', $friends))
            ->andWhere($queryBuilder->expr()->notIn('u.id', $inGroup))
            ->setParameter('userId', $userId)
            ->setParameter('groupId', $groupId)
            ->setParameter('friendTypes', [UserRelUser::USER_RELATION_TYPE_FRIEND, UserRelUser::USER_RELATION_TYPE_GOODFRIEND])
            ->getQuery()
            ->getResult()
        ;
    }

    public function getExtraUserData(int $userId, bool $prefix = false, bool $allVisibility = true, bool $splitMultiple = false, ?int $fieldFilter = null): array
    {
        $qb = $this->getEntityManager()->createQueryBuilder();

        // Start building the query
        $qb->select('ef.id', 'ef.variable as fvar', 'ef.valueType as type', 'efv.fieldValue as fval', 'ef.defaultValue as fval_df')
            ->from(ExtraField::class, 'ef')
            ->leftJoin(ExtraFieldValues::class, 'efv', Join::ON, 'efv.field = ef.id AND efv.itemId = :userId')
            ->where('ef.itemType = :itemType')
            ->setParameter('userId', $userId)
            ->setParameter('itemType', ExtraField::USER_FIELD_TYPE)
        ;

        // Apply visibility filters
        if (!$allVisibility) {
            $qb->andWhere('ef.visibleToSelf = true');
        }

        // Apply field filter if provided
        if (null !== $fieldFilter) {
            $qb->andWhere('ef.id = :fieldFilter')
                ->setParameter('fieldFilter', $fieldFilter)
            ;
        }

        // Order by field order
        $qb->orderBy('ef.fieldOrder', 'ASC');

        // Execute the query
        $results = $qb->getQuery()->getResult();

        // Process results
        $extraData = [];
        foreach ($results as $row) {
            $value = $row['fval'] ?? $row['fval_df'];

            // Handle multiple values if necessary
            if ($splitMultiple && \in_array($row['type'], [ExtraField::USER_FIELD_TYPE_SELECT_MULTIPLE], true)) {
                $value = explode(';', $value);
            }

            // Handle prefix if needed
            $key = $prefix ? 'extra_'.$row['fvar'] : $row['fvar'];

            // Special handling for certain field types
            if (ExtraField::USER_FIELD_TYPE_TAG == $row['type']) {
                // Implement your logic to handle tags
            } elseif (ExtraField::USER_FIELD_TYPE_RADIO == $row['type'] && $prefix) {
                $extraData[$key][$key] = $value;
            } else {
                $extraData[$key] = $value;
            }
        }

        return $extraData;
    }

    public function getExtraUserDataByField(int $userId, string $fieldVariable, bool $allVisibility = true): array
    {
        $qb = $this->getEntityManager()->createQueryBuilder();

        $qb->select('e.id, e.variable, e.valueType, v.fieldValue')
            ->from(ExtraFieldValues::class, 'v')
            ->innerJoin('v.field', 'e')
            ->where('v.itemId = :userId')
            ->andWhere('e.variable = :fieldVariable')
            ->andWhere('e.itemType = :itemType')
            ->setParameter('userId', $userId)
            ->setParameter('fieldVariable', $fieldVariable)
            ->setParameter('itemType', ExtraField::USER_FIELD_TYPE)
        ;

        if (!$allVisibility) {
            $qb->andWhere('e.visibleToSelf = true');
        }

        $qb->orderBy('e.fieldOrder', 'ASC');

        $result = $qb->getQuery()->getResult();

        $extraData = [];
        foreach ($result as $row) {
            $value = $row['fieldValue'];
            if (ExtraField::USER_FIELD_TYPE_SELECT_MULTIPLE == $row['valueType']) {
                $value = explode(';', $row['fieldValue']);
            }

            $extraData[$row['variable']] = $value;
        }

        return $extraData;
    }

    public function searchUsersByTags(
        string $tag,
        ?int $excludeUserId = null,
        int $fieldId = 0,
        int $from = 0,
        int $number_of_items = 10,
        bool $getCount = false
    ): array|int {
        $qb = $this->createQueryBuilder('u');

        if ($getCount) {
            $qb->select('COUNT(DISTINCT u.id)');
        } else {
            $qb->select('DISTINCT u.id, u.username, u.firstname, u.lastname, u.email, u.pictureUri, u.status');
        }

        $qb->innerJoin('u.portals', 'urlRelUser')
            ->leftJoin(UserRelTag::class, 'uv', Join::ON, 'u = uv.user')
            ->leftJoin(Tag::class, 'ut', Join::ON, 'uv.tag = ut')
        ;

        // With several access URLs, a social search must never disclose the users of another one.
        if ($this->accessUrlHelper->isMultiple()) {
            $qb->andWhere('urlRelUser.url = :currentUrl')
                ->setParameter('currentUrl', $this->accessUrlHelper->getCurrentId(), Types::INTEGER)
            ;
        }

        if (0 !== $fieldId) {
            $qb->andWhere('ut.field = :fieldId')
                ->setParameter('fieldId', $fieldId)
            ;
        }

        if (null !== $excludeUserId) {
            $qb->andWhere('u.id != :excludeUserId')
                ->setParameter('excludeUserId', $excludeUserId)
            ;
        }

        $qb->andWhere(
            $qb->expr()->orX(
                $qb->expr()->like('ut.tag', ':tag'),
                $qb->expr()->like('u.firstname', ':likeTag'),
                $qb->expr()->like('u.lastname', ':likeTag'),
                $qb->expr()->like('u.username', ':likeTag'),
                "CONCAT(u.firstname, ' ', u.lastname) LIKE :likeTag",
                "CONCAT(u.lastname, ' ', u.firstname) LIKE :likeTag"
            )
        )
            ->setParameter('tag', $tag.'%')
            ->setParameter('likeTag', '%'.$tag.'%')
        ;

        // Only active users and not anonymous
        $qb->andWhere('u.active = :active')
            ->andWhere('u.status != :anonymous')
            ->setParameter('active', true)
            ->setParameter('anonymous', 6)
        ;

        if (!$getCount) {
            $qb->orderBy('u.username')
                ->setFirstResult($from)
                ->setMaxResults($number_of_items)
            ;
        }

        return $getCount ? (int) $qb->getQuery()->getSingleScalarResult() : $qb->getQuery()->getResult();
    }

    public function getUserRelationWithType(int $userId, int $friendId): ?array
    {
        $qb = $this->createQueryBuilder('u');
        $qb->select('u.id AS userId', 'u.username AS userName', 'ur.relationType', 'f.id AS friendId', 'f.username AS friendName')
            ->innerJoin('u.friends', 'ur')
            ->innerJoin('ur.friend', 'f')
            ->where('u.id = :userId AND f.id = :friendId')
            ->setParameter('userId', $userId)
            ->setParameter('friendId', $friendId)
            ->setMaxResults(1)
        ;

        return $qb->getQuery()->getOneOrNullResult();
    }

    public function relateUsers(User $user1, User $user2, int $relationType): void
    {
        $em = $this->getEntityManager();
        $relationRepository = $em->getRepository(UserRelUser::class);

        $existingRelation = $relationRepository->findOneBy([
            'user' => $user1,
            'friend' => $user2,
            'relationType' => $relationType,
        ]);

        if (!$existingRelation) {
            $newRelation = new UserRelUser();
            $newRelation->setUser($user1);
            $newRelation->setFriend($user2);
            $newRelation->setRelationType($relationType);
            $em->persist($newRelation);
        }

        $existingRelationInverse = $relationRepository->findOneBy([
            'user' => $user2,
            'friend' => $user1,
            'relationType' => $relationType,
        ]);

        if (!$existingRelationInverse) {
            $newRelationInverse = new UserRelUser();
            $newRelationInverse->setUser($user2);
            $newRelationInverse->setFriend($user1);
            $newRelationInverse->setRelationType($relationType);
            $em->persist($newRelationInverse);
        }

        $em->flush();
    }

    public function getUserPicture(
        $userId,
        int $size = self::USER_IMAGE_SIZE_MEDIUM,
        $addRandomId = true,
    ) {
        $user = $this->find($userId);
        if (!$user) {
            return '/img/user_default.svg';
        }

        switch ($size) {
            case self::USER_IMAGE_SIZE_SMALL:
                $width = 32;

                break;

            case self::USER_IMAGE_SIZE_MEDIUM:
                $width = 64;

                break;

            case self::USER_IMAGE_SIZE_BIG:
                $width = 128;

                break;

            case self::USER_IMAGE_SIZE_ORIGINAL:
            default:
                $width = 0;

                break;
        }

        $url = $this->illustrationRepository->getIllustrationUrl($user);
        $params = [];
        if (!empty($width)) {
            $params['w'] = $width;
        }

        if ($addRandomId) {
            $params['rand'] = uniqid('u_', true);
        }

        $paramsToString = '';
        if (!empty($params)) {
            $paramsToString = '?'.http_build_query($params);
        }

        return $url.$paramsToString;
    }

    /**
     * Retrieves HR managers related to a user and an access URL.
     */
    public function getHrmListFromUser(int $userId, int $accessUrlId): array
    {
        $qb = $this->createQueryBuilder('u');

        $this->addAccessUrlQueryBuilder($accessUrlId, $qb);

        $qb->select('u.id, u.username, u.firstname, u.lastname')
            ->innerJoin('u.friends', 'uru', Join::WITH, 'uru.friend = u.id')
            ->where('uru.user = :userId')
            ->andWhere('uru.relationType = :relationType')
            ->setParameter('userId', $userId)
            ->setParameter('relationType', UserRelUser::USER_RELATION_TYPE_HRM)
        ;

        $qb->orderBy('u.lastname', 'ASC')
            ->addOrderBy('u.firstname', 'ASC')
        ;

        return $qb->getQuery()->getResult();
    }

    /**
     * Legacy alias for existing PHP callers.
     */
    public function getDrhListFromUser(int $userId, int $accessUrlId): array
    {
        return $this->getHrmListFromUser($userId, $accessUrlId);
    }

    public function findUsersByContext(int $courseId, ?int $sessionId = null, ?int $groupId = null): array
    {
        $course = $this->getEntityManager()->getRepository(Course::class)->find($courseId);
        if (!$course) {
            throw new InvalidArgumentException('Course not found.');
        }

        if (null !== $sessionId) {
            $session = $this->getEntityManager()->getRepository(Session::class)->find($sessionId);
            if (!$session) {
                throw new InvalidArgumentException('Session not found.');
            }

            $list = $session->getSessionRelCourseRelUsersByStatus($course, Session::STUDENT);
            $users = [];

            if ($list) {
                foreach ($list as $sessionCourseUser) {
                    $users[$sessionCourseUser->getUser()->getId()] = $sessionCourseUser->getUser();
                }
            }

            return array_values($users);
        }

        if (null !== $groupId) {
            $qb = $this->getEntityManager()->createQueryBuilder();
            $qb->select('u')
                ->from(CGroupRelUser::class, 'cgru')
                ->innerJoin('cgru.user', 'u')
                ->where('cgru.cId = :courseId')
                ->andWhere('cgru.group = :groupId')
                ->setParameter('courseId', $courseId)
                ->setParameter('groupId', $groupId)
                ->orderBy('u.lastname', 'ASC')
                ->addOrderBy('u.firstname', 'ASC')
            ;

            return $qb->getQuery()->getResult();
        }

        $queryBuilder = $this->getEntityManager()->getRepository(Course::class)->getSubscribedStudents($course);

        return $queryBuilder->getQuery()->getResult();
    }

    public function findUsersForSessionAdmin(
        ?string $lastname,
        ?string $firstname,
        ?array $extraFilters,
        ?AccessUrl $accessUrl
    ): array {
        $qb = $this->createQueryBuilder('u');

        if (null !== $accessUrl) {
            $qb->join('u.portals', 'p')
                ->andWhere('p.url = :url')
                ->setParameter('url', (int) $accessUrl->getId())
            ;
        }

        $qb->andWhere('u.active != :softDeleted')
            ->setParameter('softDeleted', -2)
        ;

        if (!empty($lastname)) {
            $qb->andWhere('u.lastname LIKE :lastname')
                ->setParameter('lastname', '%'.$lastname.'%')
            ;
        }

        if (!empty($firstname)) {
            $qb->andWhere('u.firstname LIKE :firstname')
                ->setParameter('firstname', '%'.$firstname.'%')
            ;
        }

        if (!empty($extraFilters)) {
            foreach ($extraFilters as $field => $value) {
                $qb->andWhere(\sprintf(
                    'EXISTS (
                    SELECT 1
                    FROM Chamilo\CoreBundle\Entity\ExtraFieldValues efv
                    JOIN efv.field ef
                    WHERE efv.itemId = u.id
                      AND ef.variable = :field_%s
                      AND efv.fieldValue LIKE :value_%s
                )',
                    $field,
                    $field
                ));
                $qb->setParameter('field_'.$field, $field);
                $qb->setParameter('value_'.$field, '%'.$value.'%');
            }
        }

        return $qb->getQuery()->getResult();
    }

    /**
     * Returns the number of users registered with a given email.
     */
    public function countUsersByEmail(string $email): int
    {
        return (int) $this->createQueryBuilder('u')
            ->select('COUNT(u.id)')
            ->where('u.email = :email')
            ->setParameter('email', $email)
            ->getQuery()
            ->getSingleScalarResult()
        ;
    }

    /**
     * @return array<int, User>
     */
    public function findByAuthsource(string $authentication): array
    {
        $qb = $this->getOrCreateQueryBuilder(null, 'u');

        return $qb
            ->innerJoin('u.authSources', 'as')
            ->where(
                $qb->expr()->eq('as.authentication', ':authentication')
            )
            ->setParameter('authentication', $authentication)
            ->getQuery()
            ->getResult()
        ;
    }

    public function deactivateUsers(array $ids): void
    {
        $qb = $this->getEntityManager()->createQueryBuilder();

        $qb
            ->update(User::class, 'u')
            ->set('u.active', ':active')
            ->where(
                $qb->expr()->in('u.id', ':ids')
            )
            ->setParameter('active', false)
            ->setParameter('ids', $ids)
        ;
    }

    public function findOnePlatformAdmin(?int $accessUrlId = null): ?User
    {
        $qb = $this->createQueryBuilder('u');
        $this->addActiveAndNotAnonUserQueryBuilder($qb);

        if (null === $accessUrlId) {
            $accessUrlId = $this->accessUrlHelper->isMultiple() ? $this->accessUrlHelper->getCurrentId() : 0;
        }
        $this->addAccessUrlQueryBuilder($accessUrlId, $qb);

        $qb->andWhere($qb->expr()->orX(
            $qb->expr()->like('u.roles', ':super'),
            $qb->expr()->like('u.roles', ':admin')
        ))
            ->setParameter('super', '%ROLE_GLOBAL_ADMIN%')
            ->setParameter('admin', '%ROLE_ADMIN%')
            ->orderBy('u.id', 'ASC')
            ->setMaxResults(1)
        ;

        return $qb->getQuery()->getOneOrNullResult();
    }

    /**
     * Returns the "package" {id, username, email} to autocomplete the export.
     * Try: role-based platform admin -> current user -> fallback "1/admin/admin@example.com".
     * Only a platform admin gets the identity of a platform admin; anyone else gets their own.
     */
    public function getDefaultAdminForExport(): array
    {
        $u = api_is_platform_admin() ? $this->findOnePlatformAdmin() : null;
        if ($u instanceof User) {
            return [
                'id' => (string) $u->getId(),
                'username' => (string) $u->getUsername(),
                'email' => (string) ($u->getEmail() ?? ''),
            ];
        }

        $me = Container::$container->get(UserHelper::class)->getCurrent();
        if (null !== $me) {
            return [
                'id' => (string) $me->getId(),
                'username' => $me->getUsername(),
                'email' => (string) $me->getEmail(),
            ];
        }

        return [
            'id' => '1',
            'username' => 'admin',
            'email' => 'admin@example.com',
        ];
    }

    /**
     * Builds a SQL-level filter for users available to subscribe.
     * Pagination, sorting, keyword search and membership exclusion all happen in the database
     * so large portals (5k+ users) do not load every row into PHP memory.
     */
    public function createAvailableForCourseSubscriptionQueryBuilder(
        Course $course,
        ?Session $session,
        int $type,
        string $keyword,
        int $extraFieldId,
        string $extraFieldValue,
        ?AccessUrl $accessUrl,
        bool $profilingEnabled,
    ): QueryBuilder {
        $qb = $this->createQueryBuilder('u')
            ->andWhere('u.active != :softDeleted')
            ->setParameter('softDeleted', User::SOFT_DELETED, Types::INTEGER)
        ;

        // Role checks always use the persisted roles JSON, never user.status.
        $this->applyPersistedPlatformRoleFilter($qb);

        if (null !== $accessUrl) {
            $qb->innerJoin('u.portals', 'p')
                ->andWhere('p.url = :currentUrlId')
                ->setParameter('currentUrlId', (int) $accessUrl->getId(), Types::INTEGER)
            ;
        }

        $courseId = (int) $course->getId();
        if ($session instanceof Session) {
            $qb->andWhere('NOT EXISTS (
                SELECT 1
                FROM '.SessionRelCourseRelUser::class.' scru
                WHERE scru.user = u
                  AND scru.course = :courseId
                  AND scru.session = :sessionId
            )')
                ->setParameter('courseId', $courseId, Types::INTEGER)
                ->setParameter('sessionId', (int) $session->getId(), Types::INTEGER)
            ;
        } else {
            $qb->andWhere('NOT EXISTS (
                SELECT 1
                FROM '.CourseRelUser::class.' cru
                WHERE cru.user = u
                  AND cru.course = :courseId
            )')
                ->setParameter('courseId', $courseId, Types::INTEGER)
            ;
        }

        if (CourseRelUser::TEACHER === $type) {
            $this->applyTeacherRoleFilter($qb);
        }

        if (CourseRelUser::STUDENT === $type || $session instanceof Session) {
            $qb->andWhere('u.officialCode IS NULL OR UPPER(u.officialCode) != :adminCode')
                ->setParameter('adminCode', 'ADMIN', Types::STRING)
            ;
        }

        $this->applyAvailableKeywordFilter($qb, $keyword, $profilingEnabled);
        $this->applyAvailableExtraFieldFilter($qb, $extraFieldId, $extraFieldValue, $profilingEnabled);

        return $qb;
    }

    /**
     * Keep only users that have a real platform role in the roles column.
     * System accounts (anonymous / fallback) typically have an empty roles array or ROLE_ANONYMOUS.
     */
    private function applyPersistedPlatformRoleFilter(QueryBuilder $qb): void
    {
        $qb->andWhere('u.roles NOT LIKE :roleAnonymous')
            ->andWhere(
                $qb->expr()->orX(
                    'u.roles LIKE :roleStudent',
                    'u.roles LIKE :roleTeacher',
                    'u.roles LIKE :roleAdmin',
                    'u.roles LIKE :roleGlobalAdmin',
                    'u.roles LIKE :roleSessionManager',
                    'u.roles LIKE :roleHr',
                    'u.roles LIKE :roleStudentBoss',
                    'u.roles LIKE :roleInvitee',
                    'u.roles LIKE :roleQuestionManager',
                )
            )
            ->setParameter('roleAnonymous', '%"ROLE_ANONYMOUS"%', Types::STRING)
            ->setParameter('roleStudent', '%"ROLE_STUDENT"%', Types::STRING)
            ->setParameter('roleTeacher', '%"ROLE_TEACHER"%', Types::STRING)
            ->setParameter('roleAdmin', '%"ROLE_ADMIN"%', Types::STRING)
            ->setParameter('roleGlobalAdmin', '%"ROLE_GLOBAL_ADMIN"%', Types::STRING)
            ->setParameter('roleSessionManager', '%"ROLE_SESSION_MANAGER"%', Types::STRING)
            ->setParameter('roleHr', '%"ROLE_HR"%', Types::STRING)
            ->setParameter('roleStudentBoss', '%"ROLE_STUDENT_BOSS"%', Types::STRING)
            ->setParameter('roleInvitee', '%"ROLE_INVITEE"%', Types::STRING)
            ->setParameter('roleQuestionManager', '%"ROLE_QUESTION_MANAGER"%', Types::STRING)
        ;
    }

    private function applyTeacherRoleFilter(QueryBuilder $qb): void
    {
        $qb->andWhere(
            $qb->expr()->orX(
                'u.roles LIKE :roleTeacher',
                'u.roles LIKE :roleAdmin',
                'u.roles LIKE :roleGlobalAdmin',
                'u.roles LIKE :roleSessionManager',
            )
        )
            ->setParameter('roleTeacher', '%"ROLE_TEACHER"%', Types::STRING)
            ->setParameter('roleAdmin', '%"ROLE_ADMIN"%', Types::STRING)
            ->setParameter('roleGlobalAdmin', '%"ROLE_GLOBAL_ADMIN"%', Types::STRING)
            ->setParameter('roleSessionManager', '%"ROLE_SESSION_MANAGER"%', Types::STRING)
        ;
    }

    private function applyAvailableKeywordFilter(QueryBuilder $qb, string $keyword, bool $profilingEnabled): void
    {
        if ('' === $keyword) {
            return;
        }

        $terms = array_values(array_filter(array_map('trim', preg_split('/\s+/', $keyword) ?: [])));
        if ([] === $terms) {
            return;
        }

        $nameMatchParts = [];
        foreach ($terms as $index => $term) {
            $param = 'kw'.$index;
            $nameMatchParts[] = '(
                u.firstname LIKE :'.$param.' OR
                u.lastname LIKE :'.$param.' OR
                u.username LIKE :'.$param.' OR
                u.email LIKE :'.$param.' OR
                u.officialCode LIKE :'.$param.'
            )';
            $qb->setParameter($param, '%'.$term.'%', Types::STRING);
        }

        $nameMatch = implode(' AND ', $nameMatchParts);
        if (!$profilingEnabled) {
            $qb->andWhere($nameMatch);

            return;
        }

        $qb->andWhere('('.$nameMatch.' OR EXISTS (
            SELECT 1
            FROM '.ExtraFieldValues::class.' efv_kw
            JOIN efv_kw.field ef_kw
            WHERE efv_kw.itemId = u.id
              AND ef_kw.itemType = :userItemType
              AND ef_kw.filter = true
              AND efv_kw.fieldValue LIKE :kwFull
        ))')
            ->setParameter('userItemType', ExtraField::USER_FIELD_TYPE, Types::INTEGER)
            ->setParameter('kwFull', '%'.$keyword.'%', Types::STRING)
        ;
    }

    private function applyAvailableExtraFieldFilter(
        QueryBuilder $qb,
        int $extraFieldId,
        string $extraFieldValue,
        bool $profilingEnabled,
    ): void {
        if (!$profilingEnabled || $extraFieldId <= 0 || '' === $extraFieldValue) {
            return;
        }

        $qb->andWhere('EXISTS (
            SELECT 1
            FROM '.ExtraFieldValues::class.' efv_filter
            JOIN efv_filter.field ef_filter
            WHERE efv_filter.itemId = u.id
              AND ef_filter.id = :extraFieldId
              AND ef_filter.itemType = :filterItemType
              AND ef_filter.filter = true
              AND efv_filter.fieldValue LIKE :extraFieldValue ESCAPE \'!\'
        )')
            ->setParameter('extraFieldId', $extraFieldId)
            ->setParameter('filterItemType', ExtraField::USER_FIELD_TYPE)
            // LIKE with nothing to match but the value itself: an equality on the text of a field cannot be asked of
            // Oracle, which stores it as a CLOB.
            ->setParameter('extraFieldValue', preg_replace('/([!%_])/', '!$1', $extraFieldValue), Types::STRING)
        ;
    }

    /**
     * Users whose last name starts with the letters, without the deleted ones nor the anonymous user.
     *
     * @param list<int>|null $onlyIds     null for any user
     * @param int|null       $accessUrlId null for the users of every URL
     *
     * @return list<array{user_id: int, lastname: string|null, firstname: string|null, username: string, official_code: string|null}>
     */
    public function getPickerRows(
        string $firstLetters,
        ?array $onlyIds = null,
        bool $byOfficialCode = false,
        ?int $accessUrlId = null
    ): array {
        if ([] === $onlyIds) {
            return [];
        }
        $qb = $this->createQueryBuilder('u')
            ->select('u.id AS user_id', 'u.lastname', 'u.firstname', 'u.username', 'u.officialCode AS official_code')
            ->where('u.id <> 2')
            ->andWhere('u.lastname LIKE :letters')
            ->andWhere('u.active <> :deleted')
            ->setParameter('letters', addcslashes($firstLetters, '%_\\').'%')
            ->setParameter('deleted', User::SOFT_DELETED)
        ;
        if (null !== $accessUrlId) {
            $qb->innerJoin(AccessUrlRelUser::class, 'rel', Join::WITH, 'rel.user = u')
                ->andWhere('rel.url = :url')
                ->setParameter('url', $accessUrlId)
            ;
        }
        if (null !== $onlyIds) {
            $qb->andWhere('u.id IN (:ids)')->setParameter('ids', $onlyIds);
        }
        $order = $byOfficialCode ? ['u.officialCode', 'u.lastname', 'u.firstname', 'u.id'] : ['u.lastname', 'u.id'];
        foreach ($order as $column) {
            $qb->addOrderBy($column);
        }

        return $qb->getQuery()->getArrayResult();
    }

    /**
     * @param int|null $accessUrlId null for the users of every URL
     *
     * @return list<User>
     */
    public function findByStatus(int $status, ?int $accessUrlId = null): array
    {
        $qb = $this->createQueryBuilder('u')->where('u.status = :status')->setParameter('status', $status)->orderBy('u.id');
        if (null !== $accessUrlId) {
            $qb->innerJoin(AccessUrlRelUser::class, 'rel', Join::WITH, 'rel.user = u')
                ->andWhere('rel.url = :url')
                ->setParameter('url', $accessUrlId)
            ;
        }

        return $qb->getQuery()->getResult();
    }

    private function getFollowedUsersQueryBuilder(int $followerId, int $relationType, int $accessUrlId, bool $firstNameFirst): QueryBuilder
    {
        $order = $firstNameFirst ? ['u.firstname', 'u.lastname'] : ['u.lastname', 'u.firstname'];

        return $this->createQueryBuilder('u')
            ->innerJoin('u.portals', 'p')
            ->innerJoin(UserRelUser::class, 'uru', 'WITH', 'uru.user = u')
            ->where('p.url = :url')
            ->andWhere('uru.friend = :follower')
            ->andWhere('uru.relationType = :relationType')
            ->setParameter('url', $accessUrlId)
            ->setParameter('follower', $followerId)
            ->setParameter('relationType', $relationType)
            ->orderBy($order[0], 'ASC')
            ->addOrderBy($order[1], 'ASC')
            ->addOrderBy('u.id', 'ASC')
        ;
    }
}
