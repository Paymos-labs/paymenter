<?php

declare(strict_types=1);

namespace Paymenter\Extensions\Gateways\Paymos\Internal;

use Paymos\Client;
use Paymos\Exception\ApiException;
use Paymos\Exception\DuplicateEventException;
use Paymos\Exception\EventInProgressException;
use Paymos\Exception\SignatureMismatchException;
use Paymos\Exception\TimestampSkewException;
use Paymos\Plugin\AmountGuard;
use Paymos\Plugin\EnvironmentGuard;
use Paymos\Plugin\InvoiceReverseVerifier;
use Paymos\Plugin\StatusMapper;
use Paymos\Webhook\CommitAwareEventStoreInterface;
use Paymos\Webhook\MultiEnvironmentWebhookVerifier;
use Paymos\Webhook\WebhookEvent;

final class CallbackProcessor
{
    private Config $config;
    private SnapshotStore $snapshots;
    private CommitAwareEventStoreInterface $eventStore;

    /** @var callable|null */
    private $clientFactory;

    /** @var callable|null */
    private $refundHandler;

    /** @var callable */
    private $logger;

    public function __construct(
        Config $config,
        SnapshotStore $snapshots,
        CommitAwareEventStoreInterface $eventStore,
        ?callable $clientFactory = null,
        ?callable $refundHandler = null,
        ?callable $logger = null
    ) {
        $this->config = $config;
        $this->snapshots = $snapshots;
        $this->eventStore = $eventStore;
        $this->clientFactory = $clientFactory;
        $this->refundHandler = $refundHandler;
        $this->logger = $logger ?: static function (string $level, string $message, array $context): void {
        };
    }

    /**
     * Handle a signed Paymos webhook across Sandbox and Live environments.
     *
     * @param callable(string): (?array{id: string, amount: string, total?: string, currency: string, status?: string, is_paid: bool, transaction_ids?: list<string>}) $loadBillingInvoice
     * @param callable(string, string, string, array<string, mixed>): void                                                                                                $applyPayment
     * @param callable(string, string, array<string, mixed>): void                                                                                                        $recordNote
     * @return array{status: int, body: array<string, mixed>, duplicate: bool}
     */
    public function handle(
        string $rawBody,
        string $signatureHeader,
        callable $loadBillingInvoice,
        callable $applyPayment,
        callable $recordNote,
        ?int $now = null
    ): array {
        $reservedEventId = null;

        try {
            $verified = (new MultiEnvironmentWebhookVerifier($this->config->webhookSecrets(), $this->eventStore))
                ->process($signatureHeader, $rawBody, $now);
            $environment = $verified->environment();
            $event = $verified->event();
            $reservedEventId = $event->id();

            $payload = $event->toArray();
            $data = isset($payload['data']) && is_array($payload['data']) ? $payload['data'] : [];

            // Route refund withdrawal.* events to RefundAdapter::callback()
            if (
                str_starts_with(strtolower($event->type()), 'withdrawal.')
                && (($data['type'] ?? '') === 'refund' || !empty($data['invoice_id']))
            ) {
                if ($this->refundHandler !== null) {
                    ($this->refundHandler)($event, $environment);
                }
                $this->commitEvent($reservedEventId);

                return [
                    'status' => 200,
                    'body' => ['ok' => true, 'event_type' => $event->type()],
                    'duplicate' => false,
                ];
            }

            if (!$event->isInvoiceEvent()) {
                $this->commitEvent($reservedEventId);

                return [
                    'status' => 200,
                    'body' => ['ok' => true, 'ignored' => true, 'event_type' => $event->type()],
                    'duplicate' => false,
                ];
            }

            $this->assertPayloadEnvironment($event, $environment);

            $outcome = $this->applyVerifiedEvent(
                $event,
                $environment,
                $loadBillingInvoice,
                $applyPayment,
                $recordNote,
                true,
                false
            );

            $this->commitEvent($reservedEventId);

            return [
                'status' => 200,
                'body' => $outcome,
                'duplicate' => false,
            ];
        } catch (DuplicateEventException $e) {
            return [
                'status' => 200,
                'body' => ['ok' => true, 'duplicate' => true],
                'duplicate' => true,
            ];
        } catch (EventInProgressException $e) {
            if ($reservedEventId !== null) {
                $this->releaseEvent($reservedEventId);
            }
            return [
                'status' => 409,
                'body' => ['error' => 'event_in_progress'],
                'duplicate' => false,
            ];
        } catch (SignatureMismatchException $e) {
            return [
                'status' => 401,
                'body' => ['error' => 'invalid_signature'],
                'duplicate' => false,
            ];
        } catch (TimestampSkewException $e) {
            return [
                'status' => 401,
                'body' => ['error' => 'timestamp_skew'],
                'duplicate' => false,
            ];
        } catch (\InvalidArgumentException $e) {
            if ($reservedEventId !== null) {
                $this->releaseEvent($reservedEventId);
            }
            $this->log('error', 'Paymos webhook configuration error: ' . $e->getMessage());
            return [
                'status' => 500,
                'body' => ['error' => 'configuration_error'],
                'duplicate' => false,
            ];
        } catch (\PDOException $e) {
            if ($reservedEventId !== null) {
                $this->releaseEvent($reservedEventId);
            }
            $this->log('error', 'Paymos webhook temporary database failure: ' . $e->getMessage());
            return [
                'status' => 503,
                'body' => ['error' => 'temporary_failure'],
                'duplicate' => false,
            ];
        } catch (ApiException $e) {
            $code = $e->statusCode();
            if ($code === 408 || $code === 429 || $code >= 500 || $code === 0) {
                if ($reservedEventId !== null) {
                    $this->releaseEvent($reservedEventId);
                }
                $this->log('error', 'Paymos webhook temporary upstream API failure: ' . $e->getMessage());
                return [
                    'status' => 503,
                    'body' => ['error' => 'temporary_failure'],
                    'duplicate' => false,
                ];
            }
            if ($code >= 400 && $code < 500) {
                if ($reservedEventId !== null) {
                    try {
                        $this->commitEvent($reservedEventId);
                    } catch (\Throwable $commitError) {
                        $this->releaseEvent($reservedEventId);
                        $this->log('error', 'Paymos webhook failed committing dedup after permanent API 4xx: ' . $commitError->getMessage());
                        return [
                            'status' => 503,
                            'body' => ['error' => 'temporary_failure'],
                            'duplicate' => false,
                        ];
                    }
                }
                $this->log('warning', 'Paymos webhook permanent upstream API 4xx (manual review, no retry): ' . $e->getMessage(), [
                    'status_code' => $code,
                    'error_code' => $e->errorCode(),
                    'event_id' => $reservedEventId,
                ]);
                return [
                    'status' => 200,
                    'body' => [
                        'ok' => true,
                        'manual_review' => true,
                        'reason' => 'upstream_api_' . $code,
                        'applied' => false,
                    ],
                    'duplicate' => false,
                ];
            }
            if ($reservedEventId !== null) {
                $this->releaseEvent($reservedEventId);
            }
            $this->log('warning', 'Paymos webhook upstream API rejection: ' . $e->getMessage());
            return [
                'status' => 502,
                'body' => ['error' => 'upstream_api_error'],
                'duplicate' => false,
            ];
        } catch (\RuntimeException $e) {
            if ($reservedEventId !== null) {
                $this->releaseEvent($reservedEventId);
            }
            if ($e->getMessage() === 'refund_unbound_review') {
                return [
                    'status' => 409,
                    'body' => ['error' => 'refund_unbound_review'],
                    'duplicate' => false,
                ];
            }
            if (self::isTransientRuntimeFailure($e)) {
                $this->log('error', 'Paymos webhook temporary transport or storage failure: ' . $e->getMessage());
                return [
                    'status' => 503,
                    'body' => ['error' => 'temporary_failure'],
                    'duplicate' => false,
                ];
            }
            $this->log('warning', 'Paymos webhook rejected: ' . $e->getMessage());
            return [
                'status' => 400,
                'body' => [
                    'error' => 'processing_failed',
                    'reason' => self::safeDomainErrorCode($e->getMessage()),
                ],
                'duplicate' => false,
            ];
        } catch (\Throwable $e) {
            if ($reservedEventId !== null) {
                $this->releaseEvent($reservedEventId);
            }
            $this->log('error', 'Paymos webhook internal failure: ' . $e->getMessage());
            return [
                'status' => 500,
                'body' => ['error' => 'internal_error'],
                'duplicate' => false,
            ];
        }
    }

    /**
     * Apply a live invoice fetched by Reconciler through the exact same guards as webhooks.
     *
     * @param array<string, mixed> $invoice
     * @param array<string, mixed> $snapshot
     * @param callable(string): (?array{id: string, amount: string, total?: string, currency: string, status?: string, is_paid: bool, transaction_ids?: list<string>}) $loadBillingInvoice
     * @param callable(string, string, string, array<string, mixed>): void                                                                                                $applyPayment
     * @param callable(string, string, array<string, mixed>): void                                                                                                        $recordNote
     */
    public function applyTrustedInvoice(
        array $invoice,
        array $snapshot,
        callable $loadBillingInvoice,
        callable $applyPayment,
        callable $recordNote,
        int $now,
        ?string $overrideEventType = null
    ): bool {
        $invoiceId = isset($invoice['invoice_id']) && is_scalar($invoice['invoice_id']) ? (string) $invoice['invoice_id'] : '';
        $status = isset($invoice['status']) && is_scalar($invoice['status']) ? strtolower(trim((string) $invoice['status'])) : '';
        $eventType = $overrideEventType ?? self::eventTypeForStatus($status);

        $event = new WebhookEvent([
            'event_id' => 'reconcile_' . $invoiceId . '_' . ($overrideEventType === 'invoice.paid_late' ? 'paid_late' : $status),
            'event_type' => $eventType,
            'version' => 1,
            'occurred_at' => $now,
            'data' => $invoice,
        ]);

        $outcome = $this->applyVerifiedEvent(
            $event,
            (string) $snapshot['environment'],
            $loadBillingInvoice,
            $applyPayment,
            $recordNote,
            false,
            true
        );

        return !empty($outcome['applied']);
    }

    /**
     * @param callable(string): (?array{id: string, amount: string, total?: string, currency: string, status?: string, is_paid: bool, transaction_ids?: list<string>}) $loadBillingInvoice
     * @param callable(string, string, string, array<string, mixed>): void                                                                                                $applyPayment
     * @param callable(string, string, array<string, mixed>): void                                                                                                        $recordNote
     * @return array<string, mixed>
     */
    private function applyVerifiedEvent(
        WebhookEvent $event,
        string $environment,
        callable $loadBillingInvoice,
        callable $applyPayment,
        callable $recordNote,
        bool $reverseVerify,
        bool $fromCron
    ): array {
        $externalOrderId = $event->externalOrderId();
        $snapshot = $externalOrderId !== '' ? $this->snapshots->findByExternalOrderId($externalOrderId) : null;
        if ($snapshot === null && $event->invoiceId() !== '') {
            $snapshot = $this->snapshots->findByPaymosInvoiceId($event->invoiceId());
        }
        if ($snapshot === null) {
            if (!EnvironmentGuard::isSettlementAllowed($environment, $this->config->environment())) {
                $note = EnvironmentGuard::mismatchNote($event->invoiceId(), $environment, $this->config->environment());
                $this->log('warning', 'Paymos ignored webhook for unmatched snapshot from inactive environment.', [
                    'invoice_id' => $event->invoiceId(),
                    'attempt_environment' => $environment,
                    'active_environment' => $this->config->environment(),
                    'event_type' => $event->type(),
                ]);
                return [
                    'ok' => true,
                    'ignored' => true,
                    'status' => 'environment_mismatch',
                    'reason' => 'environment_mismatch',
                    'applied' => false,
                    'message' => $note,
                ];
            }
            $this->log('info', 'Paymos ignored foreign invoice webhook without a local Paymenter snapshot.', [
                'invoice_id' => $event->invoiceId(),
                'project_id' => $event->projectId(),
                'external_order_id' => $externalOrderId,
                'environment' => $environment,
                'event_type' => $event->type(),
            ]);
            return [
                'ok' => true,
                'ignored' => true,
                'reason' => 'ignored_foreign_invoice',
                'applied' => false,
            ];
        }

        $this->assertSnapshotMatchesEvent($snapshot, $event, $environment);

        $action = StatusMapper::invoiceAction($event->type(), $event->status());
        $platformRef = (string) $snapshot['platform_ref'];
        $recordedStatus = (string) ($snapshot['status'] ?? '');

        $activeEnvironment = $this->config->environment();
        $snapshotEnvironment = (string) ($snapshot['environment'] ?? '');
        if (
            !EnvironmentGuard::isSettlementAllowed($environment, $activeEnvironment)
            || !EnvironmentGuard::isSettlementAllowed($snapshotEnvironment, $activeEnvironment)
        ) {
            return $this->snapshots->withInvoiceLock($platformRef, function () use (
                $event,
                $snapshot,
                $environment,
                $activeEnvironment,
                $action,
                $platformRef,
                $recordNote,
                $fromCron
            ): array {
                $freshSnapshot = $this->snapshots->findByExternalOrderId((string) $snapshot['external_order_id']) ?? $snapshot;
                return $this->handleEnvironmentMismatch(
                    $event,
                    $freshSnapshot,
                    $environment,
                    $activeEnvironment,
                    $action,
                    $platformRef,
                    $recordNote,
                    $fromCron
                );
            });
        }

        // Stale-after-final guard (checked BEFORE reverse-verify for everything except paid_late):
        // nothing leaves a terminal status on the server, so late out-of-order events for a finalized
        // snapshot are ignored cleanly with 200 without redundant API calls or retry loops.
        if ($action !== StatusMapper::ACTION_NOTE_PAID_LATE && StatusMapper::isFinalStatus($recordedStatus)) {
            return [
                'ok' => true,
                'ignored' => true,
                'reason' => 'stale_after_final',
                'applied' => false,
            ];
        }

        // Reverse-verify terminal and paid_late events before trusting webhook state.
        // Retain the live verified invoice so confirmed tx_hash is extracted authoritatively.
        $verifiedInvoice = null;
        if ($reverseVerify && $this->requiresReverseVerify($action)) {
            try {
                $verification = (new InvoiceReverseVerifier($this->client($environment)))->verify($event, [
                    'invoice_id' => (string) $snapshot['paymos_invoice_id'],
                    'project_id' => (string) $snapshot['project_id'],
                    'external_order_id' => (string) $snapshot['external_order_id'],
                    'amount' => (string) $snapshot['amount'],
                    'currency' => (string) $snapshot['currency'],
                    'environment' => $environment,
                ]);
            } catch (ApiException $e) {
                $code = $e->statusCode();
                if ($code >= 400 && $code < 500 && $code !== 408 && $code !== 429) {
                    $recordNote($platformRef, 'Paymos manual review: reverse verification returned permanent API error HTTP ' . $code . ' (' . ($e->errorCode() !== '' ? $e->errorCode() : 'api_error') . ').', [
                        'status_code' => $code,
                        'error_code' => $e->errorCode(),
                        'invoice_id' => $event->invoiceId(),
                        'event_id' => $event->id(),
                        'severity' => 'warning',
                    ]);
                    return [
                        'ok' => true,
                        'manual_review' => true,
                        'reason' => 'upstream_api_' . $code,
                        'applied' => false,
                    ];
                }
                throw $e;
            }

            if (!$verification->isVerified()) {
                $recordNote($platformRef, 'Paymos manual review: reverse verification failed (' . $verification->reason() . ').', [
                    'reason' => $verification->reason(),
                    'invoice_id' => $event->invoiceId(),
                    'event_id' => $event->id(),
                    'severity' => 'warning',
                ]);
                return [
                    'ok' => true,
                    'manual_review' => true,
                    'reason' => 'reverse_verification_failed',
                    'detail' => $verification->reason(),
                    'applied' => false,
                ];
            }

            $verifiedInvoice = $verification->invoice();
        }

        // Serialize state reads, AmountGuard checks, native addPayment(), and snapshot updates
        // per Paymenter invoice so concurrent webhooks and Reconciler cannot double-credit or downgrade.
        return $this->snapshots->withInvoiceLock($platformRef, function () use (
            $event,
            $environment,
            $snapshot,
            $action,
            $platformRef,
            $loadBillingInvoice,
            $applyPayment,
            $recordNote,
            $fromCron,
            $verifiedInvoice
        ): array {
            $freshSnapshot = $this->snapshots->findByExternalOrderId((string) $snapshot['external_order_id']) ?? $snapshot;
            $freshRecordedStatus = (string) ($freshSnapshot['status'] ?? '');

            $activeEnvironment = $this->config->environment();
            if (
                !EnvironmentGuard::isSettlementAllowed($environment, $activeEnvironment)
                || !EnvironmentGuard::isSettlementAllowed((string) ($freshSnapshot['environment'] ?? ''), $activeEnvironment)
            ) {
                return $this->handleEnvironmentMismatch(
                    $event,
                    $freshSnapshot,
                    $environment,
                    $activeEnvironment,
                    $action,
                    $platformRef,
                    $recordNote,
                    $fromCron
                );
            }

            if ($action !== StatusMapper::ACTION_NOTE_PAID_LATE && StatusMapper::isFinalStatus($freshRecordedStatus)) {
                return [
                    'ok' => true,
                    'ignored' => true,
                    'reason' => 'stale_after_final',
                    'applied' => false,
                ];
            }

            // invoice.paid_late: note-only after terminal unpaid status — never credits or reopens the invoice.
            if ($action === StatusMapper::ACTION_NOTE_PAID_LATE) {
                $firstTime = $this->snapshots->markPaidLateNoted((string) $freshSnapshot['external_order_id'], $event->id());
                if ($firstTime) {
                    $recordNote(
                        $platformRef,
                        'Paymos: customer finished paying after the invoice closed (paid_late). Review manually before fulfilling or refunding. Invoice: '
                        . $event->invoiceId(),
                        [
                            'event_id' => $event->id(),
                            'invoice_id' => $event->invoiceId(),
                            'paid_late_at' => $event->paidLateAt(),
                            'severity' => 'warning',
                        ]
                    );
                }

                return [
                    'ok' => true,
                    'action' => $action,
                    'paid_late_noted' => true,
                    'applied' => $firstTime,
                ];
            }

            $billingInvoice = $loadBillingInvoice($platformRef);
            if (!is_array($billingInvoice)) {
                if ($fromCron) {
                    $this->snapshots->updateStatusByExternalOrderId(
                        (string) $freshSnapshot['external_order_id'],
                        SnapshotStore::STATUS_INVOICE_MISSING
                    );
                    return ['ok' => true, 'ignored' => true, 'reason' => 'billing_invoice_missing', 'applied' => false];
                }
                throw new \RuntimeException('Paymenter invoice was not found: ' . $platformRef);
            }

            $billingStatus = isset($billingInvoice['status']) && is_scalar($billingInvoice['status'])
                ? strtolower(trim((string) $billingInvoice['status']))
                : (!empty($billingInvoice['is_paid']) ? 'paid' : 'pending');
            $isPaid = !empty($billingInvoice['is_paid']) || $billingStatus === 'paid';

            // Roll-back & double-payment guard: an already-paid Paymenter invoice must never
            // be downgraded or credited a second time.
            if ($isPaid && self::isCompleteOrDowngrade($action)) {
                if ($action === StatusMapper::ACTION_PAYMENT_COMPLETE) {
                    return $this->recordPaymentOnPaidInvoice($event, $freshSnapshot, $billingInvoice, $recordNote, $verifiedInvoice);
                }

                // Record what Paymos reported, not "paid": a later real payment must not look stale.
                $observed = $event->status() !== '' ? $event->status() : $action;
                $this->snapshots->updateStatusByExternalOrderId((string) $freshSnapshot['external_order_id'], $observed);
                $recordNote($platformRef, 'Paymos: ignored ' . $event->type() . ' because Paymenter invoice is already paid.', [
                    'event_id' => $event->id(),
                    'invoice_id' => $event->invoiceId(),
                ]);

                return [
                    'ok' => true,
                    'ignored' => true,
                    'reason' => 'already_paid',
                    'applied' => false,
                ];
            }

            // Cancelled / draft / non-pending invoice guard: NEVER reopen or auto-provision
            // a cancelled or draft Paymenter invoice when a late/concurrent Paymos payment arrives.
            if ($action === StatusMapper::ACTION_PAYMENT_COMPLETE && $billingStatus !== '' && $billingStatus !== 'pending') {
                return $this->recordPaymentOnUnpayableInvoice($event, $freshSnapshot, $billingStatus, $recordNote, $verifiedInvoice);
            }

            if ($action !== StatusMapper::ACTION_PAYMENT_COMPLETE) {
                $nextStatus = $event->status() !== '' ? $event->status() : $action;
                $this->snapshots->updateStatusByExternalOrderId((string) $freshSnapshot['external_order_id'], $nextStatus);
                if (in_array($action, [StatusMapper::ACTION_CANCEL_ORDER, StatusMapper::ACTION_FAIL_ORDER], true)) {
                    $recordNote($platformRef, 'Paymos invoice closed without full payment (' . $nextStatus . ').', [
                        'event_id' => $event->id(),
                        'invoice_id' => $event->invoiceId(),
                        'status' => $nextStatus,
                    ]);
                }

                return [
                    'ok' => true,
                    'status' => $nextStatus,
                    'applied' => false,
                ];
            }

            // AmountGuard triangulation: snapshot ↔ current Paymenter invoice ↔ webhook order.
            $billingAmount = (string) ($billingInvoice['amount'] ?? '');
            $billingCurrency = strtoupper(trim((string) ($billingInvoice['currency'] ?? '')));

            $safe = AmountGuard::isSafeToComplete(
                $freshSnapshot['amount'],
                $freshSnapshot['currency'],
                $billingAmount,
                $billingCurrency,
                $event->orderAmount(),
                $event->orderCurrency()
            );

            if (!$safe) {
                $summary = AmountGuard::mismatchSummary(
                    $freshSnapshot['amount'],
                    $freshSnapshot['currency'],
                    $billingAmount,
                    $billingCurrency,
                    $event->orderAmount(),
                    $event->orderCurrency()
                );
                $recordNote($platformRef, 'Manual review: ' . $summary, [
                    'event_id' => $event->id(),
                    'invoice_id' => $event->invoiceId(),
                    'reason' => 'manual_review',
                    'severity' => 'warning',
                ]);
                throw new \RuntimeException('Paymos payment amount or currency mismatch requires manual review.');
            }

            $transactionId = self::extractTransactionId($event, $verifiedInvoice);
            $creditAmount = AmountGuard::normalizeDecimal($freshSnapshot['amount']);
            if ($creditAmount === null) {
                throw new \RuntimeException('Paymos snapshot amount is invalid.');
            }

            $payload = $event->toArray();
            $eventData = is_array($verifiedInvoice) && $verifiedInvoice !== []
                ? $verifiedInvoice
                : (isset($payload['data']) && is_array($payload['data']) ? $payload['data'] : []);

            $applyPayment($platformRef, $creditAmount, $transactionId, $eventData);

            $finalStatus = $event->status() !== '' ? strtolower(trim($event->status())) : 'paid';
            $this->snapshots->markCompleted((string) $freshSnapshot['external_order_id'], $transactionId, $finalStatus);

            return [
                'ok' => true,
                'status' => $finalStatus,
                'transaction_id' => $transactionId,
                'applied' => true,
            ];
        });
    }

    /**
     * Hold or ignore events whose verified environment does not match the active gateway mode.
     *
     * @param array<string, mixed>                                 $snapshot
     * @param callable(string, string, array<string, mixed>): void $recordNote
     * @return array<string, mixed>
     */
    private function handleEnvironmentMismatch(
        WebhookEvent $event,
        array $snapshot,
        string $attemptEnvironment,
        string $activeEnvironment,
        string $action,
        string $platformRef,
        callable $recordNote,
        bool $fromCron
    ): array {
        $invoiceId = $event->invoiceId() !== ''
            ? $event->invoiceId()
            : (string) ($snapshot['paymos_invoice_id'] ?? '');
        $note = EnvironmentGuard::mismatchNote($invoiceId, $attemptEnvironment, $activeEnvironment);

        if ($action === StatusMapper::ACTION_PAYMENT_COMPLETE) {
            $externalOrderId = (string) ($snapshot['external_order_id'] ?? '');
            $markerKey = 'paymos_env_mismatch_' . EnvironmentGuard::normalize($attemptEnvironment) . '_' . EnvironmentGuard::normalize($activeEnvironment);
            $markers = $this->snapshots->readRefundMarkers($snapshot);
            if (!isset($markers[$markerKey])) {
                if ($externalOrderId !== '') {
                    $this->snapshots->recordRefundMarker($externalOrderId, $markerKey, [
                        'kind' => 'environment_mismatch',
                        'attempt_environment' => EnvironmentGuard::normalize($attemptEnvironment),
                        'active_environment' => EnvironmentGuard::normalize($activeEnvironment),
                        'invoice_id' => $invoiceId,
                    ]);
                }
                $recordNote($platformRef, $note, [
                    'event_id' => $event->id(),
                    'invoice_id' => $invoiceId,
                    'attempt_environment' => $attemptEnvironment,
                    'active_environment' => $activeEnvironment,
                    'reason' => 'environment_mismatch',
                    'severity' => 'warning',
                    'from_cron' => $fromCron,
                ]);
            }

            return [
                'ok' => true,
                'ignored' => true,
                'status' => 'environment_mismatch',
                'reason' => 'environment_mismatch',
                'manual_review' => true,
                'applied' => false,
                'message' => $note,
            ];
        }

        $this->log('warning', 'Paymos ignored non-settlement event from inactive environment.', [
            'invoice_id' => $invoiceId,
            'platform_ref' => $platformRef,
            'attempt_environment' => $attemptEnvironment,
            'active_environment' => $activeEnvironment,
            'event_type' => $event->type(),
            'from_cron' => $fromCron,
        ]);

        return [
            'ok' => true,
            'ignored' => true,
            'status' => 'environment_mismatch',
            'reason' => 'environment_mismatch',
            'applied' => false,
            'message' => $note,
        ];
    }

    /**
     * The Paymenter invoice is already paid and Paymos reports a completed payment. The Paymos
     * money is real: record it with its transaction (refundable from the panel) and never add a
     * second Paymenter payment. Unless this payment is already on the invoice, the admin is asked
     * to review it.
     *
     * @param array<string, mixed>                               $snapshot
     * @param array<string, mixed>                               $billingInvoice
     * @param callable(string, string, array<string, mixed>): void $recordNote
     * @param array<string, mixed>|null                          $verifiedInvoice
     * @return array<string, mixed>
     */
    private function recordPaymentOnPaidInvoice(
        WebhookEvent $event,
        array $snapshot,
        array $billingInvoice,
        callable $recordNote,
        ?array $verifiedInvoice = null
    ): array {
        $transactionId = self::extractTransactionId($event, $verifiedInvoice);
        $finalStatus = $event->status() !== '' ? strtolower(trim($event->status())) : 'paid';
        $this->snapshots->markCompleted((string) $snapshot['external_order_id'], $transactionId, $finalStatus);

        $onInvoice = isset($billingInvoice['transaction_ids']) && is_array($billingInvoice['transaction_ids'])
            && in_array($transactionId, $billingInvoice['transaction_ids'], true);
        if (!$onInvoice) {
            $recordNote(
                (string) $snapshot['platform_ref'],
                'Manual review: Paymos payment ' . $event->invoiceId() . ' (' . $transactionId . ') arrived for an invoice that was already paid another way. Refund it in Paymos refunds or credit the client.',
                [
                    'event_id' => $event->id(),
                    'invoice_id' => $event->invoiceId(),
                    'reason' => 'manual_review',
                    'severity' => 'warning',
                ]
            );
        }

        return [
            'ok' => true,
            'ignored' => true,
            'reason' => 'already_paid',
            'status' => $finalStatus,
            'transaction_id' => $transactionId,
            'applied' => false,
        ];
    }

    /**
     * Paymenter invoice is not payable (e.g. cancelled or draft) when a Paymos payment completes.
     * Never call ExtensionHelper::addPayment() (which would reopen a cancelled invoice or auto-provision
     * a draft/cancelled service). Record the completed Paymos snapshot with transaction_id so the
     * admin can refund the customer from the Paymos refunds panel, alert the admin, and return 200.
     *
     * @param array<string, mixed>                               $snapshot
     * @param callable(string, string, array<string, mixed>): void $recordNote
     * @param array<string, mixed>|null                          $verifiedInvoice
     * @return array<string, mixed>
     */
    private function recordPaymentOnUnpayableInvoice(
        WebhookEvent $event,
        array $snapshot,
        string $billingStatus,
        callable $recordNote,
        ?array $verifiedInvoice = null
    ): array {
        $transactionId = self::extractTransactionId($event, $verifiedInvoice);
        $finalStatus = $event->status() !== '' ? strtolower(trim($event->status())) : 'paid';
        $this->snapshots->markCompleted((string) $snapshot['external_order_id'], $transactionId, $finalStatus);

        $recordNote(
            (string) $snapshot['platform_ref'],
            'Manual review: Paymos payment ' . $event->invoiceId() . ' (' . $transactionId
            . ') arrived for an invoice with status "' . $billingStatus
            . '". Payment was not applied so the invoice was not reopened; review or refund it in Paymos refunds.',
            [
                'event_id' => $event->id(),
                'invoice_id' => $event->invoiceId(),
                'invoice_status' => $billingStatus,
                'reason' => 'invoice_not_payable',
                'severity' => 'warning',
            ]
        );

        return [
            'ok' => true,
            'ignored' => true,
            'reason' => 'invoice_not_payable',
            'invoice_status' => $billingStatus,
            'status' => $finalStatus,
            'transaction_id' => $transactionId,
            'applied' => false,
        ];
    }

    /**
     * Extract confirmed on-chain tx_hash from verified invoice (preferentially) or webhook event
     * data.payment.transfers[], falling back to invoice_id.
     *
     * @param array<string, mixed>|null $verifiedInvoice
     */
    public static function extractTransactionId(WebhookEvent $event, ?array $verifiedInvoice = null): string
    {
        if (is_array($verifiedInvoice)) {
            $verifiedHash = self::extractConfirmedTransferHash($verifiedInvoice['payment']['transfers'] ?? null);
            if ($verifiedHash !== '') {
                return $verifiedHash;
            }
        }

        $payload = $event->toArray();
        $eventHash = self::extractConfirmedTransferHash($payload['data']['payment']['transfers'] ?? null);
        if ($eventHash !== '') {
            return $eventHash;
        }

        if (is_array($verifiedInvoice) && isset($verifiedInvoice['invoice_id']) && is_scalar($verifiedInvoice['invoice_id'])) {
            $verifiedId = trim((string) $verifiedInvoice['invoice_id']);
            if ($verifiedId !== '') {
                return $verifiedId;
            }
        }

        $invoiceId = $event->invoiceId();

        return $invoiceId !== '' ? $invoiceId : $event->id();
    }

    private static function extractConfirmedTransferHash(mixed $transfers): string
    {
        if (!is_array($transfers)) {
            return '';
        }

        $lastConfirmed = '';
        foreach ($transfers as $transfer) {
            if (!is_array($transfer)) {
                continue;
            }
            $status = strtolower(trim((string) ($transfer['status'] ?? '')));
            $txHash = isset($transfer['tx_hash']) && is_scalar($transfer['tx_hash'])
                ? trim((string) $transfer['tx_hash'])
                : '';
            if ($status === 'confirmed' && $txHash !== '') {
                $lastConfirmed = $txHash;
            }
        }

        return $lastConfirmed;
    }

    private static function isTransientRuntimeFailure(\RuntimeException $e): bool
    {
        if ($e->getPrevious() instanceof \PDOException) {
            return true;
        }

        $msg = $e->getMessage();
        foreach ([
            'Paymos HTTP error:',
            'Unable to initialize cURL',
            'default transport requires ext-curl',
            'Paymos database ',
            'Failed to prepare Paymos database',
            'Failed to initialize Paymos database',
            'Failed to inspect Paymos database',
            'Failed to start Paymos database',
            'Failed to create Paymos database',
            'Laravel DB ',
            'SQLSTATE[',
            'MySQL server has gone away',
        ] as $prefix) {
            if (str_contains($msg, $prefix)) {
                return true;
            }
        }

        return false;
    }

    private static function safeDomainErrorCode(string $message): string
    {
        $map = [
            'Paymos Paymenter invoice snapshot was not found.' => 'snapshot_not_found',
            'Paymos payment amount or currency mismatch requires manual review.' => 'amount_or_currency_mismatch',
            'Paymos snapshot amount is invalid.' => 'invalid_snapshot_amount',
            'Sandbox webhook payload is not marked as test.' => 'environment_mismatch',
            'Live webhook payload is marked as test.' => 'environment_mismatch',
            'Paymos webhook payload is_test does not match verified environment.' => 'environment_mismatch',
            'Paymos event environment does not match Paymenter invoice snapshot.' => 'snapshot_mismatch',
            'Paymos event project does not match Paymenter invoice snapshot.' => 'snapshot_mismatch',
            'Paymos event external order id does not match Paymenter invoice snapshot.' => 'snapshot_mismatch',
            'Paymos event invoice id does not match Paymenter invoice snapshot.' => 'snapshot_mismatch',
            'Webhook event reservation could not be committed.' => 'event_commit_failed',
            'refund_callback_scope_missing' => 'refund_callback_scope_missing',
            'refund_callback_scope_conflict' => 'refund_callback_scope_conflict',
            'refund_external_scope_conflict' => 'refund_external_scope_conflict',
        ];
        if (isset($map[$message])) {
            return $map[$message];
        }
        if (str_starts_with($message, 'Paymos reverse verification failed:')) {
            return 'reverse_verification_failed';
        }
        if (str_starts_with($message, 'Paymenter invoice was not found:')) {
            return 'billing_invoice_not_found';
        }

        return 'processing_failed';
    }

    private function assertPayloadEnvironment(WebhookEvent $event, string $environment): void
    {
        $payload = $event->toArray();
        $data = isset($payload['data']) && is_array($payload['data']) ? $payload['data'] : [];
        $rawIsTest = array_key_exists('is_test', $data) ? $data['is_test'] : null;

        if (!EnvironmentGuard::matchesIsTest($rawIsTest, $environment)) {
            throw new \RuntimeException('Paymos webhook payload is_test does not match verified environment.');
        }
    }

    /**
     * @param array<string, mixed> $snapshot
     */
    private function assertSnapshotMatchesEvent(array $snapshot, WebhookEvent $event, string $environment): void
    {
        if (strtolower((string) ($snapshot['environment'] ?? '')) !== $environment) {
            throw new \RuntimeException('Paymos event environment does not match Paymenter invoice snapshot.');
        }
        if (($snapshot['project_id'] ?? '') !== '' && $event->projectId() !== '' && (string) $snapshot['project_id'] !== $event->projectId()) {
            throw new \RuntimeException('Paymos event project does not match Paymenter invoice snapshot.');
        }
        if (($snapshot['external_order_id'] ?? '') !== '' && $event->externalOrderId() !== '' && (string) $snapshot['external_order_id'] !== $event->externalOrderId()) {
            throw new \RuntimeException('Paymos event external order id does not match Paymenter invoice snapshot.');
        }
        if (($snapshot['paymos_invoice_id'] ?? '') !== '' && $event->invoiceId() !== '' && (string) $snapshot['paymos_invoice_id'] !== $event->invoiceId()) {
            throw new \RuntimeException('Paymos event invoice id does not match Paymenter invoice snapshot.');
        }
    }

    private function requiresReverseVerify(string $action): bool
    {
        return in_array($action, [
            StatusMapper::ACTION_PAYMENT_COMPLETE,
            StatusMapper::ACTION_FAIL_ORDER,
            StatusMapper::ACTION_CANCEL_ORDER,
            StatusMapper::ACTION_NOTE_PAID_LATE,
        ], true);
    }

    private static function isCompleteOrDowngrade(string $action): bool
    {
        return in_array($action, [
            StatusMapper::ACTION_PAYMENT_COMPLETE,
            StatusMapper::ACTION_CONFIRMING,
            StatusMapper::ACTION_AWAITING_PAYMENT,
            StatusMapper::ACTION_FAIL_ORDER,
            StatusMapper::ACTION_CANCEL_ORDER,
        ], true);
    }

    private static function eventTypeForStatus(string $status): string
    {
        return match (StatusMapper::invoiceAction('', $status)) {
            StatusMapper::ACTION_CONFIRMING => 'invoice.confirming',
            StatusMapper::ACTION_AWAITING_PAYMENT => 'invoice.underpaid_waiting',
            StatusMapper::ACTION_PAYMENT_COMPLETE => ($status === 'paid_over') ? 'invoice.paid_over' : 'invoice.paid',
            StatusMapper::ACTION_FAIL_ORDER => 'invoice.underpaid',
            StatusMapper::ACTION_CANCEL_ORDER => ($status === 'expired') ? 'invoice.expired' : 'invoice.cancelled',
            default => 'invoice.updated',
        };
    }

    private function client(string $environment): Client
    {
        if ($this->clientFactory !== null) {
            return ($this->clientFactory)($environment, $this->config);
        }

        return new Client($this->config->clientConfig($environment));
    }

    private function commitEvent(string $eventId): void
    {
        if (method_exists($this->eventStore, 'commit')) {
            if ($this->eventStore->commit($eventId) !== true) {
                throw new \RuntimeException('Webhook event reservation could not be committed.');
            }
        }
    }

    private function releaseEvent(string $eventId): void
    {
        if (method_exists($this->eventStore, 'release')) {
            try {
                $this->eventStore->release($eventId);
            } catch (\Throwable $e) {
                // Preserve original failure; reservation expires naturally.
            }
        }
    }

    /**
     * @param array<string, mixed> $context
     */
    private function log(string $level, string $message, array $context = []): void
    {
        ($this->logger)($level, $this->config->sanitizeMessage($message), $context);
    }
}
