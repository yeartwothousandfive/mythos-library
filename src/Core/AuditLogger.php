<?php

declare(strict_types=1);

namespace Mythos\Core;

use PDO;
use Throwable;

/**
 * Append-only security & administrative audit logger.
 * Records sensitive actions in `audit_logs` (bounded to latest 1,000 rows) and structured stderr logs.
 * Never stores raw IP addresses, PINs, session IDs, or secrets.
 */
final class AuditLogger
{
    private const MAX_RETAINED_ROWS = 1000;

    private PDO $pdo;
    private string $appKey;

    public function __construct(PDO $pdo, string $appKey)
    {
        $this->pdo = $pdo;
        $this->appKey = $appKey;
    }

    /**
     * @param array<string, mixed> $details
     */
    public function record(
        string $eventType,
        string $outcome = 'ok',
        ?string $clientIp = null,
        ?string $target = null,
        array $details = []
    ): void {
        $eventType = substr(preg_replace('/[^a-z0-9._-]/i', '_', trim($eventType)) ?: 'unknown', 0, 64);
        $outcome = substr(preg_replace('/[^a-z0-9_-]/i', '_', trim($outcome)) ?: 'ok', 0, 24);
        $ipHash = ($clientIp !== null && trim($clientIp) !== '')
            ? hash_hmac('sha256', trim($clientIp), $this->appKey !== '' ? $this->appKey : 'mythos-audit-fallback')
            : null;
        $requestId = Logger::requestId();
        $targetStr = $target !== null ? mb_substr(Logger::scrub(trim($target)), 0, 255) : null;

        $detailsJson = null;
        if ($details !== []) {
            $encoded = json_encode($details, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            if ($encoded !== false) {
                $detailsJson = mb_substr(Logger::scrub($encoded), 0, 2000);
            }
        }

        // Always emit structured stderr audit event (for Render / Docker / SIEM log drains)
        Logger::info('audit.' . $eventType, '', [
            'outcome' => $outcome,
            'target' => $targetStr,
            'ip_hash' => $ipHash !== null ? substr($ipHash, 0, 16) : null,
            'details' => $details !== [] ? $details : null,
        ]);

        try {
            $stmt = $this->pdo->prepare(
                'INSERT INTO `audit_logs`
                    (`created_at`, `event_type`, `outcome`, `ip_hash`, `request_id`, `target`, `details_json`)
                 VALUES
                    (:created_at, :event_type, :outcome, :ip_hash, :request_id, :target, :details_json)'
            );
            $stmt->execute([
                'created_at' => gmdate('Y-m-d H:i:s'),
                'event_type' => $eventType,
                'outcome' => $outcome,
                'ip_hash' => $ipHash,
                'request_id' => $requestId,
                'target' => $targetStr,
                'details_json' => $detailsJson,
            ]);

            // Opportunistically bound audit table size (every ~20 inserts)
            if (random_int(1, 20) === 1) {
                $this->pruneOld();
            }
        } catch (Throwable) {
            // Never break user action if migration 005 hasn't run yet on an old schema
        }
    }

    /**
     * Returns most recent audit log rows for the /system Security Audit Log panel.
     *
     * @return list<array<string, mixed>>
     */
    public function recent(int $limit = 30): array
    {
        $limit = max(1, min(100, $limit));
        try {
            $stmt = $this->pdo->prepare(
                'SELECT `id`, `created_at`, `event_type`, `outcome`, `ip_hash`, `request_id`, `target`, `details_json`
                 FROM `audit_logs`
                 ORDER BY `id` DESC
                 LIMIT ' . $limit
            );
            $stmt->execute();
            return $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable) {
            return [];
        }
    }

    public function pruneOld(int $keep = self::MAX_RETAINED_ROWS): int
    {
        $keep = max(50, $keep);
        try {
            $stmt = $this->pdo->prepare(
                'SELECT `id` FROM `audit_logs` ORDER BY `id` DESC LIMIT 1 OFFSET ' . $keep
            );
            $stmt->execute();
            $cutoffId = $stmt->fetchColumn();
            if ($cutoffId === false || $cutoffId === null) {
                return 0;
            }
            $del = $this->pdo->prepare('DELETE FROM `audit_logs` WHERE `id` <= :cutoff');
            $del->execute(['cutoff' => (int) $cutoffId]);
            return $del->rowCount();
        } catch (Throwable) {
            return 0;
        }
    }
}
