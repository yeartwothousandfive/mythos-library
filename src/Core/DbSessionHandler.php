<?php

declare(strict_types=1);

namespace Mythos\Core;

use PDO;
use SessionHandlerInterface;
use SessionUpdateTimestampHandlerInterface;
use Throwable;

/**
 * Stores PHP sessions in TiDB/MySQL (or SQLite in tests) so ephemeral hosts (like Render Free)
 * do not lose active sessions on restarts, while enforcing strict mode, row-level advisory
 * locking (preventing lost-update races during parallel uploads), and strict idle expiry.
 */
final class DbSessionHandler implements SessionHandlerInterface, SessionUpdateTimestampHandlerInterface
{
    private const MAX_ID_LENGTH = 128;

    private PDO $pdo;
    private int $idleLifetimeSeconds;
    private ?string $heldLockName = null;

    public function __construct(PDO $pdo, int $idleLifetimeSeconds)
    {
        $this->pdo = $pdo;
        $this->idleLifetimeSeconds = $idleLifetimeSeconds;
    }

    public function open(string $path, string $name): bool
    {
        return true;
    }

    public function close(): bool
    {
        $this->releaseSessionLock();
        return true;
    }

    /**
     * Enforces PHP `session.use_strict_mode = 1`: rejects caller-supplied session IDs
     * that exceed DB column bounds or do not exist as an active row in `sessions`.
     */
    public function validateId(string $id): bool
    {
        if (!$this->isValidSessionIdFormat($id)) {
            return false;
        }

        $stmt = $this->pdo->prepare(
            'SELECT 1 FROM `sessions` WHERE `id` = :id AND `expires_at` > :now LIMIT 1'
        );
        $stmt->execute([
            'id' => $id,
            'now' => time(),
        ]);

        return $stmt->fetchColumn() !== false;
    }

    public function updateTimestamp(string $id, string $data): bool
    {
        if (!$this->isValidSessionIdFormat($id)) {
            return false;
        }

        $now = time();
        $expiresAt = $now + $this->idleLifetimeSeconds;

        $stmt = $this->pdo->prepare(
            'UPDATE `sessions` SET `last_activity` = :last_activity, `expires_at` = :expires_at WHERE `id` = :id'
        );
        return $stmt->execute([
            'id' => $id,
            'last_activity' => $now,
            'expires_at' => $expiresAt,
        ]);
    }

    public function read(string $id): string|false
    {
        if (!$this->isValidSessionIdFormat($id)) {
            return '';
        }

        $this->acquireSessionLock($id);

        $stmt = $this->pdo->prepare(
            'SELECT `payload` FROM `sessions` WHERE `id` = :id AND `expires_at` > :now LIMIT 1'
        );
        $stmt->execute([
            'id' => $id,
            'now' => time(),
        ]);

        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row) || !isset($row['payload'])) {
            return '';
        }

        return (string) $row['payload'];
    }

    public function write(string $id, string $data): bool
    {
        if (!$this->isValidSessionIdFormat($id)) {
            return false;
        }
        // Avoid writing empty rows to TiDB for cookieless unauthenticated 404/GET probes
        if ($data === '') {
            return true;
        }

        $now = time();
        $expiresAt = $now + $this->idleLifetimeSeconds;

        if ($this->isMysql()) {
            $stmt = $this->pdo->prepare(
                'INSERT INTO `sessions` (`id`, `payload`, `last_activity`, `expires_at`)
                 VALUES (:id, :payload, :last_activity, :expires_at)
                 ON DUPLICATE KEY UPDATE
                    `payload` = :payload_u,
                    `last_activity` = :last_activity_u,
                    `expires_at` = :expires_at_u'
            );

            return $stmt->execute([
                'id' => $id,
                'payload' => $data,
                'last_activity' => $now,
                'expires_at' => $expiresAt,
                'payload_u' => $data,
                'last_activity_u' => $now,
                'expires_at_u' => $expiresAt,
            ]);
        }

        $stmt = $this->pdo->prepare(
            'INSERT INTO `sessions` (`id`, `payload`, `last_activity`, `expires_at`)
             VALUES (:id, :payload, :last_activity, :expires_at)
             ON CONFLICT(`id`) DO UPDATE SET
                `payload` = excluded.`payload`,
                `last_activity` = excluded.`last_activity`,
                `expires_at` = excluded.`expires_at`'
        );

        return $stmt->execute([
            'id' => $id,
            'payload' => $data,
            'last_activity' => $now,
            'expires_at' => $expiresAt,
        ]);
    }

    public function destroy(string $id): bool
    {
        if (!$this->isValidSessionIdFormat($id)) {
            $this->releaseSessionLock();
            return true;
        }

        $stmt = $this->pdo->prepare('DELETE FROM `sessions` WHERE `id` = :id');
        $ok = $stmt->execute(['id' => $id]);
        $this->releaseSessionLock();
        return $ok;
    }

    public function gc(int $max_lifetime): int|false
    {
        $stmt = $this->pdo->prepare('DELETE FROM `sessions` WHERE `expires_at` <= :now');
        $stmt->execute(['now' => time()]);
        return $stmt->rowCount();
    }

    private function isValidSessionIdFormat(string $id): bool
    {
        $len = strlen($id);
        return $len >= 16 && $len <= self::MAX_ID_LENGTH && preg_match('/^[A-Za-z0-9,-]+$/', $id) === 1;
    }

    private function isMysql(): bool
    {
        return (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
    }

    private function acquireSessionLock(string $id): void
    {
        if (!$this->isMysql()) {
            return;
        }

        $lockName = 'mythos_sess_' . substr(hash('sha256', $id), 0, 32);
        if ($this->heldLockName === $lockName) {
            return;
        }
        $this->releaseSessionLock();

        try {
            $stmt = $this->pdo->prepare('SELECT GET_LOCK(:name, 5)');
            $stmt->execute(['name' => $lockName]);
            if ((int) $stmt->fetchColumn() === 1) {
                $this->heldLockName = $lockName;
            }
        } catch (Throwable) {
            // Best-effort lock; continue gracefully if restricted proxy disallows GET_LOCK
        }
    }

    private function releaseSessionLock(): void
    {
        if ($this->heldLockName === null || !$this->isMysql()) {
            $this->heldLockName = null;
            return;
        }

        $lockName = $this->heldLockName;
        $this->heldLockName = null;

        try {
            $stmt = $this->pdo->prepare('SELECT RELEASE_LOCK(:name)');
            $stmt->execute(['name' => $lockName]);
        } catch (Throwable) {
            // Best-effort release
        }
    }
}
