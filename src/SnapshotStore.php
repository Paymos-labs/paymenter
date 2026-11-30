<?php

declare(strict_types=1);

namespace Paymenter\Extensions\Gateways\Paymos\Internal;

use Paymos\Exception\EventInProgressException;
use Paymos\Plugin\AmountGuard;
use Paymos\Plugin\StatusMapper;

final class SnapshotStore
{
    public const TABLE = 'paymos_invoice_snapshots';
    public const STATUS_CREATING = 'creating';
    /** Paymos refused the create for good (4xx) or answered with another installation's invoice. */
    public const STATUS_CREATE_FAILED = 'create_failed';
    public const STATUS_INVOICE_MISSING = 'paymenter_invoice_missing';

    private const EXCLUDED_RECONCILE_STATUSES = [
        self::STATUS_CREATING,
        self::STATUS_CREATE_FAILED,
        self::STATUS_INVOICE_MISSING,
        'paid',
        'paid_over',
        'underpaid',
        'expired',
        'cancelled',
    ];

    private DbDriverInterface $db;

    /** @var callable */
    private $clock;

    /** @var array<string, bool> Reentrancy tracker for per-invoice advisory locks. */
    private array $heldInvoiceLocks = [];

    public function __construct(DbDriverInterface $db, ?callable $clock = null)
    {
        $this->db = $db;
        $this->clock = $clock ?: static fn (): int => time();
    }

    /**
     * Acquire a per-invoice advisory lock serializing checkout, webhook, and reconciler mutations
     * on the same Paymenter invoice.
     *
     * @template T
     * @param callable(): T $action
     * @return T
     */
    public function withInvoiceLock(string $platformRef, callable $action, int $timeoutSeconds = 10)
    {
        $ref = trim($platformRef);
        if ($ref === '') {
            throw new \InvalidArgumentException('Paymenter invoice identifier is required for locking.');
        }

        $lockName = 'paymos-paymenter-order:' . $ref;
        if (!empty($this->heldInvoiceLocks[$lockName])) {
            return $action();
        }

        $this->db->ensureSchema();
        if (!$this->db->acquireNamedLock($lockName, $timeoutSeconds)) {
            throw new EventInProgressException('Paymos invoice operation already in progress.');
        }

        $this->heldInvoiceLocks[$lockName] = true;
        try {
            return $action();
        } finally {
            unset($this->heldInvoiceLocks[$lockName]);
            $this->db->releaseNamedLock($lockName);
        }
    }

    /**
     * @param array<string, mixed> $snapshot
     */
    public function save(array $snapshot): void
    {
        $externalOrderId = trim((string) ($snapshot['external_order_id'] ?? ''));
        if ($externalOrderId === '') {
            throw new \InvalidArgumentException('Snapshot external_order_id is required.');
        }

        $this->db->ensureSchema();
        $now = $this->now();
        $existing = $this->db->selectOne(self::TABLE, ['external_order_id' => $externalOrderId]);

        $status = strtolower(
            self::nullableString($snapshot['status'] ?? null)
            ?? self::nullableString($snapshot['final_status'] ?? null)
            ?? self::STATUS_CREATING
        );
        $transactionId = self::nullableString($snapshot['transaction_id'] ?? ($existing['transaction_id'] ?? null));

        // Non-downgrade guard: never overwrite an already-terminal snapshot with a non-final status
        // (or downgrade a paid snapshot to an unpaid status) during concurrent checkout/webhook races.
        if (is_array($existing)) {
            $existingStatus = strtolower(trim((string) ($existing['status'] ?? '')));
            if (self::isDowngrade($existingStatus, $status)) {
                $status = $existingStatus;
                $transactionId = self::nullableString($existing['transaction_id'] ?? null) ?? $transactionId;
            }
        }

        $paidLateNoted = self::nullableString($snapshot['paid_late_noted'] ?? null)
            ?? self::nullableString($existing['paid_late_noted'] ?? null);

        $row = [
            'external_order_id' => $externalOrderId,
            'paymos_invoice_id' => trim((string) ($snapshot['paymos_invoice_id'] ?? '')),
            'platform_ref' => trim((string) ($snapshot['platform_ref'] ?? '')),
            'client_id' => self::nullableString($snapshot['client_id'] ?? null),
            'payload_meta' => self::nullableString($snapshot['payload_meta'] ?? ($existing['payload_meta'] ?? null)),
            'amount' => trim((string) ($snapshot['amount'] ?? '')),
            'invoice_total' => self::nullableString($snapshot['invoice_total'] ?? ($existing['invoice_total'] ?? null)),
            'currency' => strtoupper(trim((string) ($snapshot['currency'] ?? ''))),
            'environment' => strtolower(trim((string) ($snapshot['environment'] ?? ''))),
            'project_id' => trim((string) ($snapshot['project_id'] ?? '')),
            'payment_url' => trim((string) ($snapshot['payment_url'] ?? '')),
            'transaction_id' => $transactionId,
            'expires_at' => self::nullableInt($snapshot['expires_at'] ?? null),
            'renewal_attempt' => max(0, (int) ($snapshot['renewal_attempt'] ?? 0)),
            'status' => $status,
            'paid_late_noted' => $paidLateNoted,
            'created_at' => isset($snapshot['created_at']) && is_numeric($snapshot['created_at'])
                ? (int) $snapshot['created_at']
                : (isset($existing['created_at']) && is_numeric($existing['created_at']) ? (int) $existing['created_at'] : $now),
            'updated_at' => isset($snapshot['updated_at']) && is_numeric($snapshot['updated_at'])
                ? (int) $snapshot['updated_at']
                : $now,
        ];

        $this->db->upsert(self::TABLE, $row, 'external_order_id');
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findByExternalOrderId(string $externalOrderId): ?array
    {
        $externalOrderId = trim($externalOrderId);
        if ($externalOrderId === '') {
            return null;
        }

        $this->db->ensureSchema();

        return $this->db->selectOne(self::TABLE, ['external_order_id' => $externalOrderId]);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findByPaymosInvoiceId(string $paymosInvoiceId): ?array
    {
        $paymosInvoiceId = trim($paymosInvoiceId);
        if ($paymosInvoiceId === '') {
            return null;
        }

        $this->db->ensureSchema();

        return $this->db->selectOne(self::TABLE, ['paymos_invoice_id' => $paymosInvoiceId], 'updated_at DESC');
    }

    /**
     * Unambiguous snapshot lookup by confirmed transaction_id.
     *
     * @return array<string, mixed>|null
     */
    public function findByTransactionId(string $transactionId): ?array
    {
        $transactionId = trim($transactionId);
        if ($transactionId === '') {
            return null;
        }

        $this->db->ensureSchema();

        return $this->db->selectOne(self::TABLE, ['transaction_id' => $transactionId], 'updated_at DESC');
    }

    /**
     * Latest snapshot for a Paymenter invoice regardless of amount/env/project.
     *
     * @return array<string, mixed>|null
     */
    public function findLatestForPlatformRef(
        string $platformRef,
        ?string $amount = null,
        ?string $currency = null,
        ?string $environment = null,
        ?string $projectId = null
    ): ?array {
        $platformRef = trim($platformRef);
        if ($platformRef === '') {
            return null;
        }

        $this->db->ensureSchema();
        $where = ['platform_ref' => $platformRef];
        if ($environment !== null && trim($environment) !== '') {
            $where['environment'] = strtolower(trim($environment));
        }
        if ($projectId !== null && trim($projectId) !== '') {
            $where['project_id'] = trim($projectId);
        }

        $rows = $this->db->selectAll(self::TABLE, $where, 'renewal_attempt DESC, updated_at DESC');
        $targetCurrency = $currency !== null ? strtoupper(trim($currency)) : null;

        foreach ($rows as $row) {
            if ($amount !== null && !AmountGuard::amountsEqual($row['amount'] ?? '', $amount)) {
                continue;
            }
            if ($targetCurrency !== null && strtoupper(trim((string) ($row['currency'] ?? ''))) !== $targetCurrency) {
                continue;
            }
            return $row;
        }

        return null;
    }

    /**
     * Return all paid snapshots associated with a Paymenter invoice id.
     *
     * @return list<array<string, mixed>>
     */
    public function findPaidByPlatformRef(string $platformRef): array
    {
        $platformRef = trim($platformRef);
        if ($platformRef === '') {
            return [];
        }

        $this->db->ensureSchema();
        $rows = $this->db->selectAll(self::TABLE, ['platform_ref' => $platformRef], 'updated_at DESC');

        $paid = [];
        foreach ($rows as $row) {
            $status = (string) ($row['status'] ?? '');
            if (StatusMapper::invoiceAction('', $status) === StatusMapper::ACTION_PAYMENT_COMPLETE) {
                $paid[] = $row;
            }
        }

        return $paid;
    }

    /**
     * Return up to $limit non-final snapshots created at or after $sinceTimestamp (for 24h reconciler sweep).
     * Filtering, deterministic keyset cursoring, and LIMIT happen in SQL so memory stays bounded.
     *
     * @param array{created_at: int, external_order_id: string}|null $after
     * @return list<array<string, mixed>>
     */
    public function findUnpaidRecent(int $limit = 50, int $sinceTimestamp = 0, ?array $after = null): array
    {
        $this->db->ensureSchema();
        $boundedLimit = max(1, $limit);
        $keysetDesc = $after !== null
            ? [
                'columns' => ['created_at', 'external_order_id'],
                'values' => [(int) $after['created_at'], (string) $after['external_order_id']],
            ]
            : null;

        $rows = $this->db->selectAll(
            self::TABLE,
            [],
            'created_at DESC, external_order_id DESC',
            $boundedLimit,
            ['created_at' => max(0, $sinceTimestamp)],
            [],
            [],
            ['status' => self::EXCLUDED_RECONCILE_STATUSES],
            $keysetDesc
        );

        $unpaid = [];
        foreach ($rows as $row) {
            $status = strtolower(trim((string) ($row['status'] ?? '')));
            if ($status === self::STATUS_CREATING || $status === self::STATUS_CREATE_FAILED || $status === self::STATUS_INVOICE_MISSING) {
                continue;
            }
            if (StatusMapper::isFinalStatus($status)) {
                continue;
            }
            $unpaid[] = $row;
            if (count($unpaid) >= $boundedLimit) {
                break;
            }
        }

        return $unpaid;
    }

    /**
     * Ends a `creating` intent that must never be replayed: the next checkout cuts a new attempt.
     */
    public function markCreateFailed(string $externalOrderId): void
    {
        $this->updateStatusByExternalOrderId($externalOrderId, self::STATUS_CREATE_FAILED);
    }

    public function markCompleted(string $externalOrderId, string $transactionId, string $finalStatus): void
    {
        $this->db->ensureSchema();
        $this->db->updateWhere(
            self::TABLE,
            [
                'transaction_id' => trim($transactionId),
                'status' => strtolower(trim($finalStatus)),
                'updated_at' => $this->now(),
            ],
            [
                'external_order_id' => trim($externalOrderId),
            ]
        );
    }

    public function updateStatus(string $paymosInvoiceId, string $status): void
    {
        $paymosInvoiceId = trim($paymosInvoiceId);
        $nextStatus = strtolower(trim($status));
        if ($paymosInvoiceId === '' || $nextStatus === '') {
            return;
        }

        $this->db->ensureSchema();
        $existing = $this->db->selectOne(self::TABLE, ['paymos_invoice_id' => $paymosInvoiceId], 'updated_at DESC');
        if ($existing === null) {
            return;
        }

        $currentStatus = strtolower(trim((string) ($existing['status'] ?? '')));
        if (self::isDowngrade($currentStatus, $nextStatus)) {
            return;
        }

        $this->db->updateWhere(
            self::TABLE,
            [
                'status' => $nextStatus,
                'updated_at' => $this->now(),
            ],
            [
                'external_order_id' => (string) $existing['external_order_id'],
            ]
        );
    }

    public function updateStatusByExternalOrderId(string $externalOrderId, string $status): void
    {
        $externalOrderId = trim($externalOrderId);
        $nextStatus = strtolower(trim($status));
        if ($externalOrderId === '' || $nextStatus === '') {
            return;
        }

        $this->db->ensureSchema();
        $existing = $this->db->selectOne(self::TABLE, ['external_order_id' => $externalOrderId]);
        if ($existing === null) {
            return;
        }

        $currentStatus = strtolower(trim((string) ($existing['status'] ?? '')));
        if (self::isDowngrade($currentStatus, $nextStatus)) {
            return;
        }

        $this->db->updateWhere(
            self::TABLE,
            [
                'status' => $nextStatus,
                'updated_at' => $this->now(),
            ],
            [
                'external_order_id' => $externalOrderId,
            ]
        );
    }

    /**
     * Atomically record idempotent paid_late marker on both column and payload_meta.
     * Uses `paid_late_noted IS NULL` in WHERE so concurrent webhook + reconciler calls
     * cannot both observe true and emit duplicate manual-review warnings.
     */
    public function markPaidLateNoted(string $externalOrderId, string $marker): bool
    {
        $externalOrderId = trim($externalOrderId);
        $row = $this->findByExternalOrderId($externalOrderId);
        if ($row === null) {
            return false;
        }

        $meta = $this->decodeMeta($row);
        if (!empty($row['paid_late_noted']) || !empty($meta['paid_late_noted'])) {
            return false;
        }

        $value = trim($marker) !== '' ? trim($marker) : '1';
        $meta['paid_late_noted'] = $value;

        $affected = $this->db->updateWhere(
            self::TABLE,
            [
                'paid_late_noted' => $value,
                'payload_meta' => $this->encodeMeta($meta),
                'updated_at' => $this->now(),
            ],
            [
                'external_order_id' => $externalOrderId,
                'paid_late_noted' => null,
            ]
        );

        return $affected === 1;
    }

    /**
     * Persist refund marker metadata on the snapshot for idempotent projection inspection.
     *
     * @param array<string, mixed> $marker
     */
    public function recordRefundMarker(string $externalOrderId, string $markerKey, array $marker): void
    {
        $row = $this->findByExternalOrderId($externalOrderId);
        if ($row === null) {
            throw new \RuntimeException('Snapshot not found for refund marker.');
        }

        $meta = $this->decodeMeta($row);
        if (!isset($meta['refund_markers']) || !is_array($meta['refund_markers'])) {
            $meta['refund_markers'] = [];
        }
        $meta['refund_markers'][$markerKey] = $marker;

        $this->db->updateWhere(
            self::TABLE,
            [
                'payload_meta' => $this->encodeMeta($meta),
                'updated_at' => $this->now(),
            ],
            [
                'external_order_id' => trim($externalOrderId),
            ]
        );
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    public function readRefundMarkers(array $row): array
    {
        $meta = $this->decodeMeta($row);
        if (!isset($meta['refund_markers']) || !is_array($meta['refund_markers'])) {
            return [];
        }

        return $meta['refund_markers'];
    }

    /**
     * Refuse to downgrade terminal Paymos statuses back to non-final states,
     * and refuse to overwrite a paid snapshot with any non-payment-complete status.
     */
    private static function isDowngrade(string $currentStatus, string $nextStatus): bool
    {
        if ($currentStatus === '' || $currentStatus === $nextStatus) {
            return false;
        }

        if (
            StatusMapper::invoiceAction('', $currentStatus) === StatusMapper::ACTION_PAYMENT_COMPLETE
            && StatusMapper::invoiceAction('', $nextStatus) !== StatusMapper::ACTION_PAYMENT_COMPLETE
        ) {
            return true;
        }

        return StatusMapper::isFinalStatus($currentStatus) && !StatusMapper::isFinalStatus($nextStatus);
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function decodeMeta(array $row): array
    {
        $rawMeta = $row['payload_meta'] ?? null;
        if (is_string($rawMeta) && trim($rawMeta) !== '') {
            $decoded = json_decode($rawMeta, true);
            if (is_array($decoded)) {
                return $decoded;
            }
        }

        return [];
    }

    /**
     * @param array<string, mixed> $meta
     */
    private function encodeMeta(array $meta): string
    {
        $encoded = json_encode($meta, JSON_UNESCAPED_SLASHES);

        return is_string($encoded) ? $encoded : '{}';
    }

    private function now(): int
    {
        return (int) ($this->clock)();
    }

    private static function nullableString(mixed $value): ?string
    {
        if ($value === null || !is_scalar($value)) {
            return null;
        }
        $trimmed = trim((string) $value);

        return $trimmed === '' ? null : $trimmed;
    }

    private static function nullableInt(mixed $value): ?int
    {
        if ($value === null || !is_numeric($value)) {
            return null;
        }

        return (int) $value;
    }
}
