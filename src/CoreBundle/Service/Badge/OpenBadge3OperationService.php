<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Service\Badge;

use Chamilo\CoreBundle\Component\Badge\OpenBadge3Jwt;
use Chamilo\CoreBundle\Entity\AccessUrl;
use Chamilo\CoreBundle\Entity\OpenBadge3IssuedCredential;
use Chamilo\CoreBundle\Entity\OpenBadge3Issuer;
use Chamilo\CoreBundle\Entity\OpenBadge3Operation;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Helpers\RowLock;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use InvalidArgumentException;
use OpenSSLAsymmetricKey;
use RuntimeException;
use SensitiveParameter;
use Throwable;

use const PHP_SAPI;

/** The web process may enqueue, but only the trusted CLI operator may sign. */
final readonly class OpenBadge3OperationService
{
    public function __construct(
        private EntityManagerInterface $em,
        private OpenBadge3IssuerService $issuerService
    ) {}

    public function canOperate(User $actor, AccessUrl $portal): bool
    {
        return ($actor->isAdmin() || $actor->isSuperAdmin()) && $this->issuerService->belongsToPortal($actor, $portal);
    }

    public function enqueue(int $portalId, User $actor, string $action, string $target, ?string $approvalHash): string
    {
        return $this->em->wrapInTransaction(function () use ($portalId, $actor, $action, $target, $approvalHash): string {
            $portal = $this->issuerService->portal($portalId);
            $issuer = $this->em->find(OpenBadge3Issuer::class, $portalId, LockMode::PESSIMISTIC_WRITE);
            if (!$issuer instanceof OpenBadge3Issuer || $issuer->getOrigin() !== rtrim($portal->getUrl(), '/') || !$this->canOperate($actor, $portal)) {
                throw new RuntimeException('Issuer operations are unavailable.');
            }
            if ('issue' === $action) {
                $assignment = $this->issuerService->eligibleAssignment($portal, (int) $target, true);
                $this->issuerService->assertNewAcademicAward($issuer, $assignment);
                $preview = $this->issuerService->approval($assignment);
                if (!hash_equals($preview['approvalHash'], $approvalHash ?? '')) {
                    throw new RuntimeException('Review the achievement again before approving issuance.');
                }
                if (null !== $this->em->getRepository(OpenBadge3IssuedCredential::class)->findOneBy(['issuer' => $issuer, 'assignmentId' => (int) $target])) {
                    throw new RuntimeException('An issued or retired credential already exists for this assignment.');
                }
            } elseif ('revoke' === $action) {
                $record = $this->em->find(OpenBadge3IssuedCredential::class, $target);
                if (!$record instanceof OpenBadge3IssuedCredential || $record->getIssuer()->getPortalId() !== $portalId || null !== $record->getRevokedAt()) {
                    throw new RuntimeException('The credential cannot be revoked in this portal.');
                }
            } else {
                throw new RuntimeException('Unsupported operation.');
            }
            // The issuer row lock serializes requests for this portal.
            $existing = $this->em->getRepository(OpenBadge3Operation::class)->findOneBy(['portalId' => $portalId, 'action' => 'issue' === $action ? ['issue', 'self_issue'] : $action, 'target' => $target, 'state' => 'pending']);
            if ($existing instanceof OpenBadge3Operation) {
                return $existing->getId();
            }
            $operation = new OpenBadge3Operation($portalId, $actor, $action, $target, $approvalHash, new DateTimeImmutable('now', new DateTimeZone('UTC')));
            $this->em->persist($operation);

            return $operation->getId();
        });
    }

    /**
     * Queue an explicitly requested award without granting administrative rights.
     */
    public function enqueueOwnerRequest(int $portalId, User $actor, int $assignmentId): void
    {
        $this->em->wrapInTransaction(function () use ($portalId, $actor, $assignmentId): void {
            $portal = $this->issuerService->portal($portalId);
            $issuer = $this->em->find(OpenBadge3Issuer::class, $portalId, LockMode::PESSIMISTIC_WRITE);
            if (!$issuer instanceof OpenBadge3Issuer || $issuer->getOrigin() !== rtrim($portal->getUrl(), '/')
                || !(new OpenBadge3SelfServicePolicy($this->em))->enabled($portalId)) {
                throw new RuntimeException('Self-service issuance is unavailable.');
            }
            $assignment = $this->issuerService->eligibleAssignment($portal, $assignmentId, true);
            if (!OpenBadge3SelfServicePolicy::ownsAward($actor, $assignment)) {
                throw new RuntimeException('Self-service issuance is unavailable.');
            }
            $record = $this->em->getRepository(OpenBadge3IssuedCredential::class)->findOneBy(['issuer' => $issuer, 'assignmentId' => $assignmentId]);
            if ($record instanceof OpenBadge3IssuedCredential) {
                if (null !== $record->getRevokedAt() || !$record->belongsTo($actor)
                    || !$record->matchesAcademicScope((int) $assignment->getSkill()->getId(), $assignment->getCourse()?->getId() ?? 0, $assignment->getSession()?->getId() ?? 0)) {
                    throw new RuntimeException('Self-service issuance is unavailable.');
                }

                return;
            }
            $this->issuerService->assertNewAcademicAward($issuer, $assignment);
            $target = (string) $assignmentId;
            $existing = $this->em->getRepository(OpenBadge3Operation::class)->findOneBy(['portalId' => $portalId, 'action' => ['issue', 'self_issue'], 'target' => $target, 'state' => 'pending']);
            if ($existing instanceof OpenBadge3Operation) {
                return;
            }
            $approval = $this->issuerService->approval($assignment);
            $operation = new OpenBadge3Operation($portalId, $actor, 'self_issue', $target, $approval['approvalHash'], new DateTimeImmutable('now', new DateTimeZone('UTC')));
            $this->em->persist($operation);
        });
    }

    /**
     * Cancel without removing the original request or its actor. Serialize with signing.
     */
    public function cancel(int $portalId, User $actor, string $id): void
    {
        if (!preg_match('/\A[a-f0-9]{32}\z/D', $id)) {
            throw new InvalidArgumentException('Invalid operation ID.');
        }
        $this->em->wrapInTransaction(function () use ($portalId, $actor, $id): void {
            $portal = $this->issuerService->portal($portalId);
            $issuer = $this->em->find(OpenBadge3Issuer::class, $portalId, LockMode::PESSIMISTIC_WRITE);
            if (!$issuer instanceof OpenBadge3Issuer || $issuer->getOrigin() !== rtrim($portal->getUrl(), '/') || !$this->canOperate($actor, $portal)) {
                throw new RuntimeException('Issuer operations are unavailable.');
            }
            $changed = $this->em->getConnection()->executeStatement(
                'UPDATE open_badge3_operation SET state = ?, completed_at = UTC_TIMESTAMP(), cancelled_by_id = ?, cancelled_by_uuid = ? WHERE id = ? AND portal_id = ? AND state = ?',
                ['cancelled', $actor->getId(), (string) $actor->getUuid(), $id, $portalId, 'pending'],
            );
            if (1 !== (int) $changed) {
                throw new RuntimeException('The pending operation is no longer available.');
            }
        });
    }

    /**
     * Process one request atomically. An interrupted transaction leaves it pending.
     */
    public function process(int $portalId, #[SensitiveParameter] OpenSSLAsymmetricKey $key): bool
    {
        if ('cli' !== PHP_SAPI) {
            throw new RuntimeException('Operation processing is restricted to the command line.');
        }
        $portal = $this->issuerService->portal($portalId);
        $issuer = $this->em->find(OpenBadge3Issuer::class, $portalId);
        if (!$issuer instanceof OpenBadge3Issuer || $issuer->getOrigin() !== rtrim($portal->getUrl(), '/')
            || !hash_equals(OpenBadge3Issuer::fingerprint($issuer->getPublicJwk()), OpenBadge3Issuer::fingerprint(OpenBadge3Jwt::publicJwk($key, $issuer->getKeyId())))) {
            throw new RuntimeException('The configured private key does not match this issuer. No operation was processed.');
        }
        $connection = $this->em->getConnection();
        $id = null;
        $connection->beginTransaction();

        try {
            // Lock the issuer before selecting a request, in the same order as enqueue/rotation.
            $this->em->refresh($issuer, LockMode::PESSIMISTIC_WRITE);
            if (!hash_equals(OpenBadge3Issuer::fingerprint($issuer->getPublicJwk()), OpenBadge3Issuer::fingerprint(OpenBadge3Jwt::publicJwk($key, $issuer->getKeyId())))) {
                throw new RuntimeException('The issuer key changed. Restart with the current key.');
            }
            if ($issuer->getStatusValidUntil() <= (new DateTimeImmutable('now', new DateTimeZone('UTC')))->modify('+2 hours')) {
                $this->issuerService->refresh($portalId, $key);
            }
            $id = $connection->fetchOne('SELECT id FROM open_badge3_operation WHERE portal_id = ? AND state = ? ORDER BY requested_at ASC, id ASC'.RowLock::limit($connection, 1, RowLock::forUpdate($connection)), [$portalId, 'pending']);
            if (false === $id) {
                $connection->commit();

                return false;
            }
            $operation = $this->em->find(OpenBadge3Operation::class, $id);
            if (!$operation instanceof OpenBadge3Operation) {
                throw new RuntimeException('The request is unavailable.');
            }
            $actor = $this->em->find(User::class, $operation->getActorId());
            if (!$actor instanceof User || !$operation->belongsToActor($actor)) {
                throw new RuntimeException('The requesting user is no longer authorized.');
            }
            if ('self_issue' === $operation->getAction()) {
                if (!(new OpenBadge3SelfServicePolicy($this->em))->enabled($portalId)) {
                    throw new RuntimeException('Self-service issuance is unavailable.');
                }
                $assignment = $this->issuerService->eligibleAssignment($portal, (int) $operation->getTarget(), true);
                if (!OpenBadge3SelfServicePolicy::ownsAward($actor, $assignment)) {
                    throw new RuntimeException('The requesting user is no longer authorized.');
                }
            } elseif (!$this->canOperate($actor, $portal)) {
                throw new RuntimeException('The requesting administrator is no longer authorized.');
            }
            if (\in_array($operation->getAction(), ['issue', 'self_issue'], true)) {
                $this->issuerService->issue($portalId, (int) $operation->getTarget(), $key, $operation->getApprovalHash());
            } elseif ('revoke' === $operation->getAction()) {
                $this->issuerService->refresh($portalId, $key, $operation->getTarget());
            } else {
                throw new RuntimeException('Unsupported operation.');
            }
            if (1 !== (int) $connection->executeStatement('UPDATE open_badge3_operation SET state = ?, completed_at = UTC_TIMESTAMP() WHERE id = ? AND portal_id = ? AND state = ?', ['completed', $id, $portalId, 'pending'])) {
                throw new RuntimeException('The operation state changed.');
            }
            $connection->commit();
        } catch (Throwable $exception) {
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }
            // A rolled-back request may be reviewed and submitted again. Do not leak exception data.
            // Leave unexpected database/worker failures pending; a retry is safe after rollback.
            if (\is_string($id) && \in_array($exception::class, [RuntimeException::class, InvalidArgumentException::class], true)) {
                $connection->executeStatement('UPDATE open_badge3_operation SET state = ?, completed_at = UTC_TIMESTAMP() WHERE id = ? AND portal_id = ? AND state = ?', ['failed', $id, $portalId, 'pending']);
            }

            throw new RuntimeException('Operation failed. Review the request and local service logs.');
        }

        return true;
    }
}
