<?php

declare(strict_types=1);

namespace Mythos\Core;

use PDO;
use SessionHandlerInterface;

/**
 * Stores PHP sessions in TiDB/MySQL so ephemeral hosts (like Render Free)
 * do not lose active sessions on restarts, while enforcing strict idle expiry.
 */
final class DbSessionHandler implements SessionHandlerInterface
{
    private PDO $pdo;
    private int $idleLifetimeSeconds;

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
        return true;
    }

    public function read(string $id): string|false
    {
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
        $now = time();
        $expiresAt = $now + $this->idleLifetimeSeconds;

        $stmt = $this->pdo->prepare(
            'INSERT INTO `sessions` (`id`, `payload`, `last_activity`, `expires_at`)
             VALUES (:id, :payload, :last_activity, :expires_at)
             ON DUPLICATE KEY UPDATE
                `payload` = VALUES(`payload`),
                `last_activity` = VALUES(`last_activity`),
                `expires_at` = VALUES(`expires_at`)'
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
        $stmt = $this->pdo->prepare('DELETE FROM `sessions` WHERE `id` = :id');
        return $stmt->execute(['id' => $id]);
    }

    public function gc(int $max_lifetime): int|false
    {
        $stmt = $this->pdo->prepare('DELETE FROM `sessions` WHERE `expires_at` <= :now');
        $stmt->execute(['now' => time()]);
        return $stmt->rowCount();
    }
}
