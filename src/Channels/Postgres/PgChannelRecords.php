<?php

declare(strict_types=1);

namespace SiloKit\Channels\Postgres;

use SiloKit\Contracts\Database\WorkTransaction;
use SiloKit\Contracts\Error\ErrorCode;
use SiloKit\Contracts\Error\SiloKitException;
use SiloKit\Contracts\Time\Timestamp;

/**
 * The module's rows in the Silo database (Silo migration 0001), through Core's unit of work: row-level security
 * scopes every statement to the context Silo, and the tables' checks and triggers refuse what the rules forbid.
 * An inbound row is a contracts channels/inbound-message document plus `key_id`, `sealed` and `claimed_at`,
 * which never leave the module.
 *
 * @internal
 */
final class PgChannelRecords
{
    public const INTERNAL = ['key_id', 'sealed', 'claimed_at'];
    private const CONNECTION = 'connection_id, silo_id, provider, provider_number_ref, number_masked, mode, status, graph_api_version, webhook_url,
        secret_refs::text AS secret_refs, created_at, updated_at';
    private const INBOUND = 'inbound_id, connection_id, silo_id, provider, provider_message_ref, sender_masked, sender_fingerprint, type, status,
        attempts, provider_sent_at, received_at, next_attempt_at, closed_at, media_cleanup, key_id, sealed, claimed_at';
    private const UPDATABLE = ['status', 'attempts', 'claimed_at', 'next_attempt_at', 'closed_at', 'sealed', 'sender_masked', 'sender_fingerprint', 'media_cleanup'];

    public function lock(WorkTransaction $tx, string $name): void
    {
        $tx->connection()->prepare("SELECT pg_advisory_xact_lock(hashtextextended('silokit.channels:' || silokit_current_silo() || ':' || :n, 0))")
            ->execute(['n' => $name]);
    }

    /** @param array<string, mixed> $c */
    public function insertConnection(WorkTransaction $tx, array $c): void
    {
        $tx->connection()->prepare('INSERT INTO channel_connections (connection_id, provider, provider_number_ref, number_masked, mode, graph_api_version,
                webhook_url, secret_refs, created_at, updated_at)
            VALUES (:id, :provider, :ref, :masked, :mode, :version, :url, :secrets::jsonb, :created, :created)')->execute([
            'id' => $c['connection_id'], 'provider' => $c['provider'], 'ref' => $c['provider_number_ref'], 'masked' => $c['number_masked'],
            'mode' => $c['mode'], 'version' => $c['graph_api_version'], 'url' => $c['webhook_url'],
            'secrets' => json_encode($c['secret_refs'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES), 'created' => $c['created_at'],
        ]);
    }

    /** @return array<string, mixed>|null contracts channels/connection */
    public function connection(WorkTransaction $tx, string $connectionId): ?array
    {
        $q = $tx->connection()->prepare('SELECT ' . self::CONNECTION . ' FROM channel_connections WHERE connection_id = :id');
        $q->execute(['id' => $connectionId]);
        $r = $q->fetch(\PDO::FETCH_ASSOC);
        if ($r === false) {
            return null;
        }
        $refs = json_decode($r['secret_refs'], true, flags: JSON_THROW_ON_ERROR);
        ksort($refs);

        return ['connection_id' => $r['connection_id'], 'silo_id' => $r['silo_id'], 'provider' => $r['provider'], 'provider_number_ref' => $r['provider_number_ref'],
            'number_masked' => $r['number_masked'], 'mode' => $r['mode'], 'status' => $r['status'], 'graph_api_version' => $r['graph_api_version'],
            'webhook_url' => $r['webhook_url'], 'secret_refs' => $refs, 'created_at' => self::ts($r['created_at']), 'updated_at' => self::ts($r['updated_at'])];
    }

    public function connectionExists(WorkTransaction $tx, string $provider, string $numberRef): bool
    {
        $q = $tx->connection()->prepare('SELECT 1 FROM channel_connections WHERE provider = :p AND provider_number_ref = :r');
        $q->execute(['p' => $provider, 'r' => $numberRef]);

        return $q->fetchColumn() !== false;
    }

    public function setConnectionStatus(WorkTransaction $tx, string $connectionId, string $status, string $at): void
    {
        $tx->connection()->prepare('UPDATE channel_connections SET status = :s, updated_at = :at WHERE connection_id = :id')
            ->execute(['s' => $status, 'at' => $at, 'id' => $connectionId]);
    }

    /** @param array<string, mixed> $t contracts communications/whatsapp-template */
    public function saveTemplate(WorkTransaction $tx, array $t): void
    {
        $tx->connection()->prepare('INSERT INTO channel_templates (connection_id, name, language, category, parameter_count, provider_template_ref, reason)
            VALUES (:c, :n, :l, :cat, :p, :ref, :reason)
            ON CONFLICT (silo_id, connection_id, name, language) DO UPDATE SET category = EXCLUDED.category, parameter_count = EXCLUDED.parameter_count,
                provider_template_ref = EXCLUDED.provider_template_ref, reason = EXCLUDED.reason, updated_at = now()')->execute([
            'c' => $t['connection_id'], 'n' => $t['name'], 'l' => $t['language'], 'cat' => $t['category'], 'p' => $t['parameter_count'],
            'ref' => $t['provider_template_ref'], 'reason' => $t['reason'],
        ]);
    }

    /** @return list<array{name: string, language: string, category: string, parameter_count: int, provider_template_ref: ?string}> */
    public function templates(WorkTransaction $tx, string $connectionId): array
    {
        $q = $tx->connection()->prepare('SELECT name, language, category, parameter_count, provider_template_ref FROM channel_templates
            WHERE connection_id = :c ORDER BY name, language');
        $q->execute(['c' => $connectionId]);

        return array_map(static fn (array $r): array => ['name' => $r['name'], 'language' => $r['language'], 'category' => $r['category'],
            'parameter_count' => (int) $r['parameter_count'], 'provider_template_ref' => $r['provider_template_ref']], $q->fetchAll(\PDO::FETCH_ASSOC));
    }

    /** True when it was stored; false when this provider message id was already there (rule channels.intake). @param array<string, mixed> $row */
    public function insertInbound(WorkTransaction $tx, array $row): bool
    {
        $q = $tx->connection()->prepare('INSERT INTO channel_inbound (inbound_id, connection_id, provider, provider_message_ref, sender_masked,
                sender_fingerprint, type, key_id, sealed, provider_sent_at, received_at, media_cleanup)
            VALUES (:id, :c, :p, :ref, :masked, :fp, :type, :key, :sealed, :sent, :received, :cleanup)
            ON CONFLICT (silo_id, connection_id, provider_message_ref) DO NOTHING');
        foreach (['id' => $row['inbound_id'], 'c' => $row['connection_id'], 'p' => $row['provider'], 'ref' => $row['provider_message_ref'],
            'masked' => $row['sender_masked'], 'fp' => $row['sender_fingerprint'], 'type' => $row['type'], 'key' => $row['key_id'],
            'sent' => $row['provider_sent_at'], 'received' => $row['received_at'], 'cleanup' => $row['media_cleanup'] ?? 'none'] as $k => $v) {
            $q->bindValue($k, $v);
        }
        $q->bindValue('sealed', $row['sealed'], \PDO::PARAM_LOB);
        $q->execute();

        return $q->rowCount() === 1;
    }

    /** @return array<string, mixed>|null */
    public function inbound(WorkTransaction $tx, string $inboundId): ?array
    {
        $q = $tx->connection()->prepare('SELECT ' . self::INBOUND . ' FROM channel_inbound WHERE inbound_id = :id');
        $q->execute(['id' => $inboundId]);
        $r = $q->fetch(\PDO::FETCH_ASSOC);

        return $r === false ? null : self::inboundRow($r);
    }

    /**
     * Locks and returns the next message to hand on (rule channels.sender-order): the earliest open message of a sender
     * with nothing handed on, if it is due; or a message left `handed_on` since before $staleBefore (a worker died).
     *
     * @return array<string, mixed>|null
     */
    public function nextDue(WorkTransaction $tx, Timestamp $now, Timestamp $staleBefore): ?array
    {
        $q = $tx->connection()->prepare('SELECT ' . self::INBOUND . " FROM channel_inbound i
            WHERE (i.status = 'handed_on' AND i.claimed_at < :stale)
               OR (i.status IN ('received', 'retrying')
                   AND (i.status = 'received' OR i.next_attempt_at <= :now)
                   AND NOT EXISTS (SELECT 1 FROM channel_inbound o
                       WHERE o.connection_id = i.connection_id AND o.sender_fingerprint = i.sender_fingerprint
                         AND (o.status = 'handed_on'
                              OR (o.status IN ('received', 'retrying')
                                  AND (o.provider_sent_at, o.received_at, o.inbound_id) < (i.provider_sent_at, i.received_at, i.inbound_id)))))
            ORDER BY i.received_at, i.inbound_id LIMIT 1 FOR UPDATE OF i SKIP LOCKED");
        $q->execute(['now' => $now->toString(), 'stale' => $staleBefore->toString()]);
        $r = $q->fetch(\PDO::FETCH_ASSOC);

        return $r === false ? null : self::inboundRow($r);
    }

    /** Whether another message of this sender is handed on now (checked again under the sender's lock). */
    public function senderBusy(WorkTransaction $tx, string $connectionId, string $fingerprint, string $exceptInboundId): bool
    {
        $q = $tx->connection()->prepare("SELECT 1 FROM channel_inbound WHERE connection_id = :c AND sender_fingerprint = :f AND status = 'handed_on'
            AND inbound_id <> :id");
        $q->execute(['c' => $connectionId, 'f' => $fingerprint, 'id' => $exceptInboundId]);

        return $q->fetchColumn() !== false;
    }

    /** @return list<string> received_at of this sender's other messages in the minute up to $at */
    public function receivedInTheMinuteBefore(WorkTransaction $tx, string $connectionId, string $fingerprint, string $at, string $exceptInboundId): array
    {
        $q = $tx->connection()->prepare("SELECT received_at FROM channel_inbound WHERE connection_id = :c AND sender_fingerprint = :f
            AND received_at > (:at::timestamptz - interval '60 seconds') AND received_at <= :at::timestamptz AND inbound_id <> :id");
        $q->execute(['c' => $connectionId, 'f' => $fingerprint, 'at' => $at, 'id' => $exceptInboundId]);

        return array_map(static fn (string $t): string => self::ts($t), $q->fetchAll(\PDO::FETCH_COLUMN));
    }

    /** @param array<string, mixed> $changes */
    public function updateInbound(WorkTransaction $tx, string $inboundId, array $changes): void
    {
        if ($changes === [] || array_diff(array_keys($changes), self::UPDATABLE) !== []) {
            throw new \LogicException('Only lifecycle fields change.');
        }
        if (\array_key_exists('sealed', $changes) && $changes['sealed'] !== null) {
            throw new \LogicException('A sealed part is only ever erased.');
        }
        $set = implode(', ', array_map(static fn (string $c): string => "{$c} = :{$c}", array_keys($changes)));
        $u = $tx->connection()->prepare("UPDATE channel_inbound SET {$set} WHERE inbound_id = :inbound_id");
        $u->execute($changes + ['inbound_id' => $inboundId]);
        if ($u->rowCount() !== 1) {
            throw new SiloKitException(ErrorCode::ConcurrencyConflict, 'The inbound message changed meanwhile.');
        }
    }

    public function touchWindow(WorkTransaction $tx, string $connectionId, string $fingerprint, string $at): void
    {
        $tx->connection()->prepare('INSERT INTO channel_windows (connection_id, sender_fingerprint, last_inbound_at) VALUES (:c, :f, :at)
            ON CONFLICT (silo_id, connection_id, sender_fingerprint) DO UPDATE SET last_inbound_at = GREATEST(channel_windows.last_inbound_at, EXCLUDED.last_inbound_at)')
            ->execute(['c' => $connectionId, 'f' => $fingerprint, 'at' => $at]);
    }

    public function lastInboundAt(WorkTransaction $tx, string $connectionId, string $fingerprint): ?string
    {
        $q = $tx->connection()->prepare('SELECT last_inbound_at FROM channel_windows WHERE connection_id = :c AND sender_fingerprint = :f');
        $q->execute(['c' => $connectionId, 'f' => $fingerprint]);
        $v = $q->fetchColumn();

        return $v === false ? null : self::ts($v);
    }

    /** @return array{flood_cap_per_minute: int, retention_days: int, max_image_bytes: ?int, reason: string}|null */
    public function settings(WorkTransaction $tx): ?array
    {
        $r = $tx->connection()->query('SELECT flood_cap_per_minute, retention_days, max_image_bytes, reason FROM channel_settings')->fetch(\PDO::FETCH_ASSOC);

        return $r === false ? null : ['flood_cap_per_minute' => (int) $r['flood_cap_per_minute'], 'retention_days' => (int) $r['retention_days'],
            'max_image_bytes' => $r['max_image_bytes'] === null ? null : (int) $r['max_image_bytes'], 'reason' => $r['reason']];
    }

    /** @param array{flood_cap_per_minute: int, retention_days: int, max_image_bytes: ?int, reason: string} $s */
    public function saveSettings(WorkTransaction $tx, array $s): void
    {
        $tx->connection()->prepare('INSERT INTO channel_settings (flood_cap_per_minute, retention_days, max_image_bytes, reason) VALUES (:cap, :days, :img, :reason)
            ON CONFLICT (silo_id) DO UPDATE SET flood_cap_per_minute = EXCLUDED.flood_cap_per_minute, retention_days = EXCLUDED.retention_days,
                max_image_bytes = EXCLUDED.max_image_bytes, reason = EXCLUDED.reason, updated_at = now()')
            ->execute(['cap' => $s['flood_cap_per_minute'], 'days' => $s['retention_days'], 'img' => $s['max_image_bytes'], 'reason' => $s['reason']]);
    }

    /**
     * Closed Twilio images whose media Twilio has not yet been asked to delete (D67 I7), oldest first.
     *
     * @return list<array{inbound_id: string, connection_id: string, provider_message_ref: string}>
     */
    public function mediaToClean(WorkTransaction $tx, int $limit): array
    {
        $q = $tx->connection()->prepare("SELECT inbound_id, connection_id, provider_message_ref FROM channel_inbound
            WHERE media_cleanup = 'pending' AND closed_at IS NOT NULL ORDER BY closed_at, inbound_id LIMIT :n");
        $q->bindValue('n', $limit, \PDO::PARAM_INT);
        $q->execute();

        return $q->fetchAll(\PDO::FETCH_ASSOC);
    }

    public function purgeClosed(WorkTransaction $tx, Timestamp $before, int $limit): int
    {
        $q = $tx->connection()->prepare("DELETE FROM channel_inbound WHERE inbound_id IN (
            SELECT inbound_id FROM channel_inbound WHERE closed_at < :before AND media_cleanup <> 'pending' ORDER BY closed_at, inbound_id LIMIT :n)");
        $q->bindValue('before', $before->toString());
        $q->bindValue('n', $limit, \PDO::PARAM_INT);
        $q->execute();

        return $q->rowCount();
    }

    /** @return array{request_hash: string, result: array<string, mixed>}|null */
    public function request(WorkTransaction $tx, string $principalId, string $operation, string $keyHash): ?array
    {
        $q = $tx->connection()->prepare('SELECT request_hash, result::text AS result FROM channel_requests WHERE principal_id = :p AND operation = :o AND key_hash = :k');
        $q->execute(['p' => $principalId, 'o' => $operation, 'k' => $keyHash]);
        $r = $q->fetch(\PDO::FETCH_ASSOC);

        return $r === false ? null : ['request_hash' => $r['request_hash'], 'result' => json_decode($r['result'], true, flags: JSON_THROW_ON_ERROR)];
    }

    /** @param array<string, mixed> $result */
    public function saveRequest(WorkTransaction $tx, string $principalId, string $operation, string $keyHash, string $requestHash, array $result): void
    {
        $tx->connection()->prepare('INSERT INTO channel_requests (principal_id, operation, key_hash, request_hash, result) VALUES (:p, :o, :k, :r, :result::json)')
            ->execute(['p' => $principalId, 'o' => $operation, 'k' => $keyHash, 'r' => $requestHash,
                'result' => json_encode($result, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)]);
    }

    /** @param array<string, mixed> $r @return array<string, mixed> */
    private static function inboundRow(array $r): array
    {
        $sealed = $r['sealed'];
        if (\is_resource($sealed)) {
            $sealed = stream_get_contents($sealed);
        }
        $ts = static fn (?string $v): ?string => $v === null ? null : self::ts($v);

        return ['inbound_id' => $r['inbound_id'], 'connection_id' => $r['connection_id'], 'silo_id' => $r['silo_id'], 'provider' => $r['provider'],
            'provider_message_ref' => $r['provider_message_ref'], 'sender_masked' => $r['sender_masked'], 'sender_fingerprint' => $r['sender_fingerprint'],
            'type' => $r['type'], 'status' => $r['status'], 'attempts' => (int) $r['attempts'], 'provider_sent_at' => self::ts($r['provider_sent_at']),
            'received_at' => self::ts($r['received_at']), 'next_attempt_at' => $ts($r['next_attempt_at']), 'closed_at' => $ts($r['closed_at']),
            'media_cleanup' => $r['media_cleanup'],
            'key_id' => $r['key_id'], 'sealed' => \is_string($sealed) ? $sealed : null, 'claimed_at' => $ts($r['claimed_at'])];
    }

    private static function ts(string $v): string
    {
        return Timestamp::fromDateTime(new \DateTimeImmutable($v))->toString();
    }
}
