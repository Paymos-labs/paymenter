<?php

declare(strict_types=1);

namespace Paymenter\Extensions\Gateways\Paymos;

require_once __DIR__ . '/src/Autoloader.php';
Internal\Autoloader::register();

use App\Attributes\ExtensionMeta;
use App\Classes\Extension\Gateway;
use App\Helpers\ExtensionHelper;
use App\Models\Invoice;
use App\Models\InvoiceTransaction;
use Illuminate\Http\Request;
use Paymos\Client;
use Paymos\Exception\ApiException;
use Paymos\Http\TransportInterface;
use Paymos\Plugin\AmountGuard;
use Paymos\Plugin\InvoiceReplacementBlockedException;
use Paymenter\Extensions\Gateways\Paymos\Internal\CallbackProcessor;
use Paymenter\Extensions\Gateways\Paymos\Internal\CheckoutService;
use Paymenter\Extensions\Gateways\Paymos\Internal\Config;
use Paymenter\Extensions\Gateways\Paymos\Internal\ConnectHandler;
use Paymenter\Extensions\Gateways\Paymos\Internal\CredentialStore;
use Paymenter\Extensions\Gateways\Paymos\Internal\DbDriverInterface;
use Paymenter\Extensions\Gateways\Paymos\Internal\PdoDbDriver;
use Paymenter\Extensions\Gateways\Paymos\Internal\PdoEventStore;
use Paymenter\Extensions\Gateways\Paymos\Internal\Reconciler;
use Paymenter\Extensions\Gateways\Paymos\Internal\RefundAdapter;
use Paymenter\Extensions\Gateways\Paymos\Internal\RefundIntentStore;
use Paymenter\Extensions\Gateways\Paymos\Internal\SnapshotStore;
use Paymenter\Extensions\Gateways\Paymos\Internal\Translation;

#[ExtensionMeta(
    name: 'Paymos',
    description: 'Accept USDT, USDC, USD1, DAI stablecoins and gold-backed XAUT payments via Paymos.',
    version: '1.0.13',
    author: 'Paymos Labs',
    url: 'https://paymos.io',
    icon: 'data:image/svg+xml;base64,PHN2ZyB4bWxucz0iaHR0cDovL3d3dy53My5vcmcvMjAwMC9zdmciIHZpZXdCb3g9IjAgMCA2NCA2NCIgd2lkdGg9IjY0IiBoZWlnaHQ9IjY0Ij48cmVjdCB3aWR0aD0iNjQiIGhlaWdodD0iNjQiIHJ4PSIxNCIgZmlsbD0iIzBCMEYxQSIvPjxwYXRoIGQ9Ik0yMiAxOGgxNGM3LjczIDAgMTMgNC43IDEzIDEycy01LjI3IDEyLTEzIDEyaC03djhoLTdWMTh6bTcgMTdoNi42YzMuODcgMCA2LjQtMi4wMiA2LjQtNXMtMi41My01LTYuNC01SDI5djEweiIgZmlsbD0iI0Y2NzYxNyIvPjwvc3ZnPg=='
)]
class Paymos extends Gateway
{
    public const CALLBACK_PATH = '/extensions/gateways/paymos/webhook';

    private ?DbDriverInterface $dbDriver = null;
    private ?TransportInterface $transport = null;

    /** @var callable|null */
    private $clock = null;

    /** @var callable|null */
    private $logger = null;

    /** @var callable|null */
    private $adminNotifier = null;

    /** @var callable|null */
    private $keyProvider = null;

    /** @var callable|null */
    private $previousKeysProvider = null;

    /** @var callable|null */
    private $refundNativeHandler = null;

    /** @var callable|null */
    private $adminAuthorizer = null;

    private ?string $sourceUrlOverride = null;
    private ?string $connectBaseUrlOverride = null;
    private ?string $localeOverride = null;

    /** @var list<array{platform_ref: string, note: string, context: array<string, mixed>}> */
    private array $recordedNotes = [];

    public function boot(): void
    {
        require __DIR__ . '/routes.php';

        if (class_exists(\Illuminate\Support\Facades\View::class)) {
            \Illuminate\Support\Facades\View::addNamespace('paymos', __DIR__ . '/resources/views');
        }

        if (class_exists(\Filament\Support\Facades\FilamentView::class)) {
            $renderHook = function (...$args): string {
                return $this->renderInvoiceRefundsHook($args);
            };
            $viewScopes = [
                'App\\Admin\\Resources\\InvoiceResource\\Pages\\ViewInvoice',
                'App\\Filament\\Resources\\InvoiceResource\\Pages\\ViewInvoice',
            ];
            $editScopes = [
                'App\\Admin\\Resources\\InvoiceResource\\Pages\\EditInvoice',
                'App\\Filament\\Resources\\InvoiceResource\\Pages\\EditInvoice',
            ];
            \Filament\Support\Facades\FilamentView::registerRenderHook(
                'panels::page.footer-widgets.after',
                $renderHook,
                $viewScopes
            );
            \Filament\Support\Facades\FilamentView::registerRenderHook(
                'panels::page.footer-widgets.after',
                $renderHook,
                $editScopes
            );
        }

        if ($this->shouldRegisterSchedule() && class_exists(\Illuminate\Support\Facades\Schedule::class)) {
            $event = \Illuminate\Support\Facades\Schedule::call(function (): void {
                try {
                    $this->runScheduledReconciliationFromWorker();
                } catch (\Throwable $e) {
                    ($this->resolveLogger())('warning', 'Scheduled reconciliation failed: ' . Config::redactSecrets($e->getMessage()), []);
                }
            });
            if (is_object($event)) {
                if (method_exists($event, 'everyTenMinutes')) {
                    $event->everyTenMinutes();
                }
                if (method_exists($event, 'name')) {
                    $event->name('paymos-reconcile');
                }
                if (method_exists($event, 'withoutOverlapping')) {
                    $event->withoutOverlapping();
                }
            }
        }
    }

    public function installed(): void
    {
        try {
            $this->resolveDbDriver()->ensureSchema();
        } catch (\Throwable $e) {
            // Tables are also lazily ensured outside active transactions on first use.
        }
    }

    /**
     * Paymenter CreateGateway::afterCreate() calls enabled($record) rather than installed().
     *
     * @param mixed $extension
     */
    public function enabled($extension = null): void
    {
        $this->installed();
    }

    /**
     * Paymenter EditGateway calls disabled($record); clear ephemeral device-connect state
     * while preserving encrypted credentials so webhooks and refunds for in-flight invoices still work.
     *
     * @param mixed $extension
     */
    public function disabled($extension = null): void
    {
        try {
            $this->makeCredentialStore()->clearState();
        } catch (\Throwable $e) {
            // Ignore cleanup errors if tables or app.key are unavailable.
        }
    }

    /**
     * Clear stored credentials and ephemeral connect state when the extension is uninstalled.
     *
     * @param mixed $extension
     */
    public function uninstalled($extension = null): void
    {
        try {
            $this->makeCredentialStore()->clearCredentials();
        } catch (\Throwable $e) {
            // Ignore cleanup errors if tables are already dropped.
        }
    }

    /**
     * Connect-only settings: Filament Placeholder for One-Click Connect Paymos and mode.
     * Paymenter labels the payment button with the gateway name, so there is no button text setting.
     * ZERO manual API key, API secret, project ID, or webhook secret fields.
     *
     * @param array<string, mixed> $values
     * @return list<mixed>
     */
    public function getConfig($values = []): array
    {
        $locale = $this->resolveLocale();
        $connected = false;
        try {
            $connected = $this->makeCredentialStore()->loadCredentials() !== [];
        } catch (\Throwable $e) {
            $connected = false;
        }

        $connectHtml = $this->renderConnectHtml($connected, $locale);
        $connectContent = class_exists(\Illuminate\Support\HtmlString::class)
            ? new \Illuminate\Support\HtmlString($connectHtml)
            : $connectHtml;
        $connectField = [
            'name' => 'paymos_connect',
            'label' => $connectContent,
            'type' => 'placeholder',
            'description' => Translation::text('config_connection_label', $locale),
            'content' => $connectHtml,
            'connected' => $connected,
        ];

        return [
            $connectField,
            [
                'name' => 'mode',
                'label' => Translation::text('config_mode_label', $locale),
                'type' => 'select',
                'description' => Translation::text('config_mode_description', $locale),
                'required' => true,
                'default' => Config::ENV_SANDBOX,
                'options' => [
                    Config::ENV_SANDBOX => Translation::text('config_mode_sandbox', $locale),
                    Config::ENV_LIVE => Translation::text('config_mode_live', $locale),
                ],
            ],
        ];
    }

    /**
     * @param mixed             $total
     * @param mixed             $currency
     * @param mixed             $type
     * @param array<int, mixed> $items
     */
    public function canUseGateway($total, $currency, $type, $items = []): bool
    {
        try {
            $this->loadActiveConfig();
        } catch (\Throwable $e) {
            return false;
        }

        $normalized = self::normalizePaymenterMoney($total);
        if ($normalized === null || $normalized === '0' || $normalized[0] === '-') {
            return false;
        }

        return is_string($currency) && trim($currency) !== '';
    }

    /**
     * Create or safely reuse/replace a Paymos hosted invoice and return its payment URL.
     * A checkout the buyer cannot use comes back as HTML (Paymenter renders a non-string
     * pay() result in the payment modal); an exception would reach the buyer as "Server Error".
     *
     * @param mixed $total
     * @return string|\Illuminate\Support\HtmlString
     */
    public function pay(Invoice $invoice, $total)
    {
        $locale = 'en';
        try {
            $locale = $this->resolveLocale();

            $invoiceStatus = strtolower(trim((string) ($invoice->status ?? '')));
            if ($invoiceStatus !== '' && $invoiceStatus !== 'pending') {
                return self::checkoutErrorHtml(Translation::text('payment_cannot_be_used', $locale));
            }

            $chargeAmount = $this->extractChargeAmount($invoice, $total);
            if ($chargeAmount === '') {
                return self::checkoutErrorHtml(Translation::text('payment_cannot_be_used', $locale));
            }

            $config = $this->loadActiveConfig();
            $checkout = new CheckoutService(
                $config,
                $this->makeSnapshotStore(),
                $this->makeClientFactory(),
                $this->resolveClock(),
                $this->resolveLogger()
            );

            $invoiceId = trim((string) $invoice->id);
            $invoiceTotal = $this->extractInvoiceTotal($invoice);
            $currency = $this->extractInvoiceCurrency($invoice);
            $clientId = $this->extractClientId($invoice);
            $items = $this->extractInvoiceItems($invoice);

            $result = $checkout->createCheckout([
                'platform_ref' => $invoiceId,
                'amount' => $chargeAmount,
                'invoice_total' => $invoiceTotal,
                'currency' => $currency,
                'client_id' => $clientId,
                'items' => $items,
                'locale' => $locale,
            ]);

            return $result['payment_url'];
        } catch (\Throwable $e) {
            ($this->resolveLogger())('warning', 'Paymos checkout failed: ' . Config::redactSecrets($e->getMessage()), [
                'invoice_id' => isset($invoice->id) && is_scalar($invoice->id) ? (string) $invoice->id : '',
            ]);

            return self::checkoutErrorHtml(CheckoutService::safeFailureMessage($e, $locale));
        }
    }

    private static function checkoutErrorHtml(string $message): \Illuminate\Support\HtmlString
    {
        return new \Illuminate\Support\HtmlString(
            '<div class="paymos-checkout-error" role="alert">'
            . htmlspecialchars($message, ENT_QUOTES, 'UTF-8')
            . '</div>'
        );
    }

    /**
     * Handle signed Paymos webhooks on POST /extensions/gateways/paymos/webhook.
     *
     * @return mixed
     */
    public function webhook(Request $request)
    {
        try {
            $config = $this->loadWebhookConfig();
        } catch (\Throwable $e) {
            return $this->respondJson(500, ['error' => 'configuration_error']);
        }

        $rawBody = (string) $request->getContent();
        $signatureHeader = $this->extractWebhookSignature($request);

        $processor = $this->makeCallbackProcessor($config);
        $result = $processor->handle(
            $rawBody,
            $signatureHeader,
            $this->makeBillingInvoiceLoader(),
            $this->makePaymentApplier(),
            $this->makeNoteRecorder(),
            ($this->resolveClock())()
        );

        return $this->respondJson($result['status'], $result['body']);
    }

    public function supportsRefunds(): bool
    {
        return true;
    }

    /**
     * Async-safe Paymenter Gateway::refund() entry point.
     * Never returns true while Paymos refund is pending, processing, or unknown.
     *
     * @param mixed $amount
     */
    public function refund(InvoiceTransaction $transaction, $amount): bool
    {
        // Paymenter calls refund() inside DB::transaction() and rolls it back when it throws. A
        // Paymos refund finishes later, so this call always throws until then: the refund would be
        // sent while its intent is rolled back. Nothing is sent; the panel tracks the refund.
        if ($this->resolveDbDriver()->inTransaction()) {
            throw new \RuntimeException(Translation::text('refund_native_use_panel', $this->resolveLocale()));
        }

        $config = $this->loadWebhookConfig();
        $authorize = $this->adminAuthorizer ?: function (): void {
            if (!$this->isAdminAuthorized(new Request(), 'admin.invoices.update', Invoice::class)) {
                throw new \RuntimeException('refund_admin_access_denied');
            }
        };

        $adapter = $this->makeRefundAdapter($config, $authorize);
        $token = null;
        if (isset($transaction->paymos_refund_token) && is_string($transaction->paymos_refund_token) && trim($transaction->paymos_refund_token) !== '') {
            $token = trim($transaction->paymos_refund_token);
        }

        return $adapter->nativeRefund($transaction, $amount, $token, $this->resolveLocale());
    }

    /**
     * Protected admin route: POST /extensions/gateways/paymos/admin/connect/start
     *
     * @return mixed
     */
    public function connectStart(Request $request)
    {
        $authError = $this->enforceAdminRouteAuth($request, 'admin.gateways.update', \App\Models\Gateway::class, true);
        if ($authError !== null) {
            return $authError;
        }

        try {
            $handler = new ConnectHandler(
                $this->makeCredentialStore(),
                $this->transport,
                static function (): void {
                },
                $this->connectBaseUrlOverride ?? ConnectHandler::CONNECT_BASE_URL
            );
            $sourceUrl = $this->resolveSourceUrl($request);
            $returnUrl = $this->requestString($request, 'return_url');
            $data = $handler->start($sourceUrl, $returnUrl);

            return $this->respondJson(200, $data);
        } catch (\InvalidArgumentException $e) {
            // Starting Connect only rejects arguments for the installation URL (not HTTPS or not a
            // clean origin, e.g. APP_URL=http:// behind a TLS proxy): say so in the admin's language.
            return $this->respondJson(400, ['error' => Translation::text('connect_https_required', $this->resolveLocale())]);
        } catch (\Throwable $e) {
            return $this->respondJson(400, [
                'error' => Translation::text('connect_failed', $this->resolveLocale()),
            ]);
        }
    }

    /**
     * Protected admin route: POST /extensions/gateways/paymos/admin/connect/poll
     *
     * @return mixed
     */
    public function connectPoll(Request $request)
    {
        $authError = $this->enforceAdminRouteAuth($request, 'admin.gateways.update', \App\Models\Gateway::class, true);
        if ($authError !== null) {
            return $authError;
        }

        try {
            $handler = new ConnectHandler(
                $this->makeCredentialStore(),
                $this->transport,
                static function (): void {
                },
                $this->connectBaseUrlOverride ?? ConnectHandler::CONNECT_BASE_URL
            );
            $sourceUrl = $this->resolveSourceUrl($request);
            $data = $handler->poll($sourceUrl);

            return $this->respondJson(200, $data);
        } catch (\InvalidArgumentException $e) {
            return $this->respondJson(400, ['error' => Translation::text('connect_https_required', $this->resolveLocale())]);
        } catch (\RuntimeException $e) {
            return $this->respondJson(400, [
                'error' => $this->connectErrorMessage($e, $this->resolveLocale()),
            ]);
        } catch (\Throwable $e) {
            return $this->respondJson(400, [
                'error' => Translation::text('connect_failed', $this->resolveLocale()),
            ]);
        }
    }

    /**
     * Protected admin route: POST /extensions/gateways/paymos/admin/connect/disconnect
     *
     * @return mixed
     */
    public function connectDisconnect(Request $request)
    {
        $authError = $this->enforceAdminRouteAuth($request, 'admin.gateways.update', \App\Models\Gateway::class, true);
        if ($authError !== null) {
            return $authError;
        }

        try {
            $this->makeCredentialStore()->clearCredentials();

            return $this->respondJson(200, ['status' => 'disconnected']);
        } catch (\Throwable $e) {
            return $this->respondJson(500, [
                'error' => Translation::text('connect_failed', $this->resolveLocale()),
            ]);
        }
    }

    /**
     * Protected admin route: GET /extensions/gateways/paymos/admin/refunds/{invoiceId}
     *
     * @param int|string $invoiceId
     * @return mixed
     */
    public function refundPanel(Request $request, $invoiceId)
    {
        $authError = $this->enforceAdminRouteAuth($request, 'admin.invoices.update', Invoice::class, false);
        if ($authError !== null) {
            return $authError;
        }

        try {
            $config = $this->loadWebhookConfig();
            $adapter = $this->makeRefundAdapter($config, static function (): void {
            });
            $panel = $adapter->panel($invoiceId, $this->resolveLocale());

            return $this->respondJson(200, $panel);
        } catch (\Throwable $e) {
            return $this->respondJson(400, [
                'message' => Translation::text('refund_failed', $this->resolveLocale()),
                'reason' => Config::redactSecrets($e->getMessage()),
            ]);
        }
    }

    /**
     * Protected admin route: POST /extensions/gateways/paymos/admin/refunds/submit
     *
     * @return mixed
     */
    public function refundSubmit(Request $request)
    {
        $authError = $this->enforceAdminRouteAuth($request, 'admin.invoices.update', Invoice::class, true);
        if ($authError !== null) {
            return $authError;
        }

        try {
            $config = $this->loadWebhookConfig();
            $adapter = $this->makeRefundAdapter($config, static function (): void {
            });
            $input = $this->extractRequestPayload($request);
            $intent = $adapter->submit($input);

            return $this->respondJson(200, [
                'operation_id' => $intent->operationId(),
                'withdrawal_id' => $intent->withdrawalId(),
                'cash_state' => $intent->cashState(),
                'projection_state' => $intent->projectionState(),
                'review_reason' => $intent->toArray()['review_reason'],
            ]);
        } catch (\Throwable $e) {
            $reason = Config::redactSecrets($e->getMessage());
            $locale = $this->resolveLocale();
            $message = Translation::text('refund_failed', $locale);
            if ($reason === 'refund_reconnect_required') {
                $message .= ' ' . Translation::text('refund_reconnect_hint', $locale);
            }

            return $this->respondJson(409, [
                'message' => $message,
                'reason' => $reason,
            ]);
        }
    }

    /**
     * Protected admin route: POST /extensions/gateways/paymos/admin/refunds/check
     *
     * @return mixed
     */
    public function refundCheck(Request $request)
    {
        $authError = $this->enforceAdminRouteAuth($request, 'admin.invoices.update', Invoice::class, true);
        if ($authError !== null) {
            return $authError;
        }

        try {
            $operationId = $this->requestString($request, 'operation_id');
            if ($operationId === '') {
                return $this->respondJson(400, ['message' => 'operation_id is required.']);
            }
            $config = $this->loadWebhookConfig();
            $adapter = $this->makeRefundAdapter($config, static function (): void {
            });
            $action = $adapter->reconcile($operationId);

            return $this->respondJson(200, ['ok' => true, 'action' => $action]);
        } catch (\Throwable $e) {
            return $this->respondJson(409, [
                'message' => Translation::text('refund_failed', $this->resolveLocale()),
                'reason' => Config::redactSecrets($e->getMessage()),
            ]);
        }
    }

    /**
     * Execute 10-minute scheduled invoice + refund reconciliation.
     *
     * @return array{invoices: int, refunds: int}
     */
    public function runScheduledReconciliation(bool $force = false): array
    {
        $config = $this->loadWebhookConfig();
        $credentialStore = $this->makeCredentialStore();
        $snapshots = $this->makeSnapshotStore();
        $processor = $this->makeCallbackProcessor($config);

        $reconciler = new Reconciler(
            $config,
            $credentialStore,
            $snapshots,
            $processor,
            $this->makeClientFactory(),
            $this->resolveClock(),
            $this->resolveLogger()
        );

        $invoicesApplied = $reconciler->run(
            $this->makeBillingInvoiceLoader(),
            $this->makePaymentApplier(),
            $this->makeNoteRecorder(),
            $force
        );

        $refundAdapter = $this->makeRefundAdapter($config, static function (): void {
        });
        $refundsChecked = $refundAdapter->run(($this->resolveClock())());

        return [
            'invoices' => $invoicesApplied,
            'refunds' => $refundsChecked,
        ];
    }

    public function setDbDriver(DbDriverInterface $dbDriver): self
    {
        $this->dbDriver = $dbDriver;

        return $this;
    }

    public function setTransport(TransportInterface $transport): self
    {
        $this->transport = $transport;

        return $this;
    }

    public function setClock(callable $clock): self
    {
        $this->clock = $clock;

        return $this;
    }

    public function setLogger(callable $logger): self
    {
        $this->logger = $logger;

        return $this;
    }

    /**
     * @param callable(string, string): void $notifier receives the Paymenter invoice id and the review note
     */
    public function setAdminNotifier(callable $notifier): self
    {
        $this->adminNotifier = $notifier;

        return $this;
    }

    public function setKeyProvider(callable $keyProvider): self
    {
        $this->keyProvider = $keyProvider;

        return $this;
    }

    public function setPreviousKeysProvider(callable $previousKeysProvider): self
    {
        $this->previousKeysProvider = $previousKeysProvider;

        return $this;
    }

    public function setRefundNativeHandler(callable $handler): self
    {
        $this->refundNativeHandler = $handler;

        return $this;
    }

    public function setAdminAuthorizer(callable $authorizer): self
    {
        $this->adminAuthorizer = $authorizer;

        return $this;
    }

    public function setSourceUrlOverride(?string $sourceUrl): self
    {
        $this->sourceUrlOverride = $sourceUrl;

        return $this;
    }

    public function setConnectBaseUrlOverride(?string $connectBaseUrl): self
    {
        $this->connectBaseUrlOverride = $connectBaseUrl;

        return $this;
    }

    public function setLocaleOverride(?string $locale): self
    {
        $this->localeOverride = $locale;

        return $this;
    }

    /**
     * @return list<array{platform_ref: string, note: string, context: array<string, mixed>}>
     */
    public function getRecordedNotes(): array
    {
        return $this->recordedNotes;
    }

    public function getCredentialStore(): CredentialStore
    {
        return $this->makeCredentialStore();
    }

    public function getSnapshotStore(): SnapshotStore
    {
        return $this->makeSnapshotStore();
    }

    public function getRefundIntentStore(): RefundIntentStore
    {
        return $this->makeRefundIntentStore();
    }

    /**
     * All Extension::config() calls MUST live directly inside Paymos because
     * Paymenter's base Extension::config() resolves settings via debug_backtrace()[1]['class'].
     *
     * @return array<string, mixed>
     */
    private function readRawConfig(): array
    {
        return [
            'mode' => $this->config('mode'),
        ];
    }

    private function loadActiveConfig(): Config
    {
        $settings = $this->readRawConfig();
        $credentials = $this->makeCredentialStore()->loadCredentials();

        return Config::fromSettings($settings, $credentials);
    }

    private function loadWebhookConfig(): Config
    {
        $settings = $this->readRawConfig();
        $credentials = $this->makeCredentialStore()->loadCredentials();

        return Config::forWebhook($settings, $credentials);
    }

    private function makeCredentialStore(): CredentialStore
    {
        return new CredentialStore(
            $this->resolveDbDriver(),
            $this->keyProvider,
            $this->resolveClock(),
            $this->previousKeysProvider
        );
    }

    private function makeSnapshotStore(): SnapshotStore
    {
        return new SnapshotStore(
            $this->resolveDbDriver(),
            $this->resolveClock()
        );
    }

    private function makeRefundIntentStore(): RefundIntentStore
    {
        return new RefundIntentStore(
            $this->resolveDbDriver(),
            $this->makeCredentialStore(),
            $this->resolveClock()
        );
    }

    private function makeCallbackProcessor(Config $config): CallbackProcessor
    {
        $eventStore = new PdoEventStore($this->resolveDbDriver(), $this->resolveClock());
        $refundHandler = function (\Paymos\Webhook\WebhookEvent $event, string $environment) use ($config): void {
            $adapter = $this->makeRefundAdapter($config, static function (): void {
            });
            $adapter->callback($event, $environment);
        };

        return new CallbackProcessor(
            $config,
            $this->makeSnapshotStore(),
            $eventStore,
            $this->makeClientFactory(),
            $refundHandler,
            $this->resolveLogger()
        );
    }

    private function makeRefundAdapter(Config $config, ?callable $authorize = null): RefundAdapter
    {
        return new RefundAdapter(
            $config,
            $this->makeCredentialStore(),
            $this->makeSnapshotStore(),
            $this->makeRefundIntentStore(),
            $this->makeClientFactory(),
            $this->refundNativeHandler,
            $authorize,
            $this->resolveClock(),
            $this->resolveLogger()
        );
    }

    private function makeClientFactory(): callable
    {
        $transport = $this->transport;

        return static function (string $environment, Config $config) use ($transport): Client {
            return new Client($config->clientConfig($environment), $transport);
        };
    }

    private function makeBillingInvoiceLoader(): callable
    {
        return function (string $platformRef): ?array {
            $invoice = Invoice::find($platformRef);
            if (!$invoice instanceof Invoice) {
                return null;
            }

            $amount = $this->extractInvoiceRemainingOrTotal($invoice);
            $total = $this->extractInvoiceTotal($invoice);
            $currency = $this->extractInvoiceCurrency($invoice);
            $status = strtolower(trim((string) ($invoice->status ?? '')));
            $transactionIds = [];
            if (isset($invoice->transactions) && is_iterable($invoice->transactions)) {
                foreach ($invoice->transactions as $transaction) {
                    if (!is_object($transaction) || !isset($transaction->transaction_id) || !is_scalar($transaction->transaction_id)) {
                        continue;
                    }
                    if (isset($transaction->status)) {
                        $txStatus = $transaction->status instanceof \BackedEnum
                            ? strtolower(trim((string) $transaction->status->value))
                            : strtolower(trim((string) $transaction->status));
                        if ($txStatus !== '' && $txStatus !== 'succeeded') {
                            continue;
                        }
                    }
                    $transactionIds[] = (string) $transaction->transaction_id;
                }
            }

            return [
                'id' => (string) $invoice->id,
                'amount' => $amount,
                'total' => $total,
                'currency' => $currency,
                'status' => $status,
                'is_paid' => ($status === 'paid'),
                'transaction_ids' => $transactionIds,
            ];
        };
    }

    private function makePaymentApplier(): callable
    {
        return static function (string $platformRef, string $amount, string $transactionId, array $eventData): void {
            $invoiceId = ctype_digit($platformRef) ? (int) $platformRef : $platformRef;
            ExtensionHelper::addPayment($invoiceId, 'Paymos', $amount, transactionId: $transactionId);
        };
    }

    private function makeNoteRecorder(): callable
    {
        return function (string $platformRef, string $note, array $context): void {
            $safeNote = Config::redactSecrets($note);
            $this->recordedNotes[] = [
                'platform_ref' => $platformRef,
                'note' => $safeNote,
                'context' => $context,
            ];
            // Manual review and paid_late must not disappear under LOG_LEVEL=warning.
            $level = ($context['severity'] ?? '') === 'warning' ? 'warning' : 'info';
            ($this->resolveLogger())($level, $safeNote, $context);
            if ($level === 'warning') {
                $this->notifyAdmin($platformRef, $safeNote);
            }
        };
    }

    /**
     * A review note must reach the admin, not only the log file (CMSP-12). A notification
     * failure never fails the webhook or the reconcile pass that recorded the note.
     */
    private function notifyAdmin(string $platformRef, string $note): void
    {
        try {
            ($this->resolveAdminNotifier())($platformRef, $note);
        } catch (\Throwable $e) {
            ($this->resolveLogger())('warning', 'Paymos admin notification failed: ' . Config::redactSecrets($e->getMessage()), []);
        }
    }

    private function resolveAdminNotifier(): callable
    {
        if ($this->adminNotifier !== null) {
            return $this->adminNotifier;
        }

        // Paymenter invoices have no notes. Its own channel to the admin is the system email
        // (Settings, system email address), which Admin > Email logs also lists. Older v1
        // releases without it keep the warning log only.
        return static function (string $platformRef, string $note): void {
            if (!method_exists(\App\Helpers\NotificationHelper::class, 'sendSystemEmailNotification')) {
                return;
            }
            // Webhook retries and every reconcile pass repeat a review note: one letter a day per invoice and note.
            // Check cache before sending and persist the cache marker ONLY after delivery succeeds so a transient
            // mail/queue outage does not suppress retries for 24 hours.
            $cacheKey = 'paymos:admin-note:' . sha1($platformRef . "\n" . $note);
            $hasCache = class_exists(\Illuminate\Support\Facades\Cache::class);
            if ($hasCache && method_exists(\Illuminate\Support\Facades\Cache::class, 'has')
                && \Illuminate\Support\Facades\Cache::has($cacheKey)) {
                return;
            }
            \App\Helpers\NotificationHelper::sendSystemEmailNotification(
                'Paymos: invoice #' . $platformRef . ' needs review',
                $note
            );
            if ($hasCache) {
                if (method_exists(\Illuminate\Support\Facades\Cache::class, 'put')) {
                    \Illuminate\Support\Facades\Cache::put($cacheKey, 1, 86400);
                } elseif (method_exists(\Illuminate\Support\Facades\Cache::class, 'add')) {
                    \Illuminate\Support\Facades\Cache::add($cacheKey, 1, 86400);
                }
            }
        };
    }

    /**
     * Strict admin authorization + CSRF verification for Connect and Refunds routes.
     * Regular authenticated customers (no admin role/permission) MUST be rejected with HTTP 403.
     *
     * @return mixed|null JSON error response if unauthorized, or null when authorized.
     */
    private function enforceAdminRouteAuth(
        Request $request,
        string $permission,
        string $modelClass,
        bool $requireCsrf
    ) {
        if ($this->adminAuthorizer !== null) {
            try {
                ($this->adminAuthorizer)($request, $permission, $modelClass);
            } catch (\Throwable $e) {
                return $this->respondJson(403, ['error' => 'forbidden']);
            }
        } elseif (!$this->isAdminAuthorized($request, $permission, $modelClass)) {
            return $this->respondJson(403, ['error' => 'forbidden']);
        }

        if ($requireCsrf && !$this->hasValidCsrfToken($request)) {
            return $this->respondJson(419, ['error' => 'csrf_token_mismatch']);
        }

        return null;
    }

    private function isAdminAuthorized(Request $request, string $permission, string $modelClass): bool
    {
        $user = null;
        if (method_exists($request, 'user')) {
            $user = $request->user();
        }
        if ($user === null && class_exists(\Illuminate\Support\Facades\Auth::class)) {
            try {
                $user = \Illuminate\Support\Facades\Auth::user();
            } catch (\Throwable $e) {
                $user = null;
            }
        }

        if (!is_object($user)) {
            return false;
        }

        if (isset($user->role) && is_object($user->role) && method_exists($user->role, 'hasPermission')) {
            return $user->role->hasPermission($permission) === true;
        }

        if (method_exists($user, 'hasPermission')) {
            return $user->hasPermission($permission) === true;
        }

        if (class_exists(\Illuminate\Support\Facades\Gate::class)) {
            try {
                if (method_exists(\Illuminate\Support\Facades\Gate::class, 'forUser')) {
                    $gate = \Illuminate\Support\Facades\Gate::forUser($user);
                    if (is_object($gate) && method_exists($gate, 'allows')) {
                        return $gate->allows('update', $modelClass) === true;
                    }
                }
                if (method_exists(\Illuminate\Support\Facades\Gate::class, 'allows')) {
                    return \Illuminate\Support\Facades\Gate::allows('update', $modelClass) === true;
                }
            } catch (\Throwable $e) {
                return false;
            }
        }

        return false;
    }

    private function hasValidCsrfToken(Request $request): bool
    {
        $expected = null;
        if (method_exists($request, 'session')) {
            try {
                $session = $request->session();
                if (is_object($session) && method_exists($session, 'token')) {
                    $token = $session->token();
                    if (is_string($token) && $token !== '') {
                        $expected = $token;
                    }
                }
            } catch (\Throwable $e) {
                $expected = null;
            }
        }

        if ($expected === null) {
            // Fail closed when session CSRF token is absent (misconfigured or bypassed web middleware).
            return false;
        }

        $provided = $request->header('X-CSRF-TOKEN');
        if (!is_string($provided) || trim($provided) === '') {
            $provided = $this->requestString($request, '_token');
        }

        return is_string($provided) && $provided !== '' && hash_equals($expected, trim($provided));
    }

    private function renderConnectHtml(bool $connected, string $locale): string
    {
        $labels = Translation::all($locale);
        $gatewaySaved = $this->isGatewaySaved();
        $webhookUrl = $this->buildExtensionUrl(self::CALLBACK_PATH, 'extensions.gateways.paymos.webhook');
        $startUrl = $this->buildExtensionUrl('/extensions/gateways/paymos/admin/connect/start', 'extensions.gateways.paymos.admin.connect.start');
        $pollUrl = $this->buildExtensionUrl('/extensions/gateways/paymos/admin/connect/poll', 'extensions.gateways.paymos.admin.connect.poll');
        $disconnectUrl = $this->buildExtensionUrl('/extensions/gateways/paymos/admin/connect/disconnect', 'extensions.gateways.paymos.admin.connect.disconnect');

        if (class_exists(\Illuminate\Support\Facades\View::class) && method_exists(\Illuminate\Support\Facades\View::class, 'addNamespace')) {
            try {
                \Illuminate\Support\Facades\View::addNamespace('paymos', __DIR__ . '/resources/views');
            } catch (\Throwable $e) {
                // Ignore outside booted view factory.
            }
        }

        if (function_exists('view') && class_exists(\Illuminate\Support\Facades\View::class)) {
            try {
                return (string) \view('paymos::connect', [
                    'connected' => $connected,
                    'gatewaySaved' => $gatewaySaved,
                    'labels' => $labels,
                    'webhookUrl' => $webhookUrl,
                    'startUrl' => $startUrl,
                    'pollUrl' => $pollUrl,
                    'disconnectUrl' => $disconnectUrl,
                ])->render();
            } catch (\Throwable $e) {
                // Fall back to static safe HTML when Blade is not booted.
            }
        }

        $status = htmlspecialchars(
            $connected ? $labels['config_connection_connected'] : $labels['config_connection_disconnected'],
            ENT_QUOTES,
            'UTF-8'
        );
        $button = htmlspecialchars(
            $connected ? $labels['connect_reconnect_button'] : $labels['connect_button'],
            ENT_QUOTES,
            'UTF-8'
        );
        $escapedWebhook = htmlspecialchars($webhookUrl, ENT_QUOTES, 'UTF-8');
        $saveFirstHtml = !$gatewaySaved
            ? '<p id="paymos-connect-save-first">' . htmlspecialchars($labels['connect_save_first'], ENT_QUOTES, 'UTF-8') . '</p>'
            : '';

        return '<div id="paymos-connect-panel"><p>' . $status . '</p>'
            . '<p><code>' . $escapedWebhook . '</code></p>'
            . '<button type="button" id="paymos-connect-button"' . (!$gatewaySaved ? ' disabled' : '') . '>' . $button . '</button>'
            . $saveFirstHtml
            . '<div id="paymos-connect-status"></div></div>';
    }

    /**
     * @param list<mixed> $hookArgs
     */
    private function renderInvoiceRefundsHook(array $hookArgs = []): string
    {
        if (!function_exists('request') || !function_exists('view')) {
            return '';
        }

        try {
            $request = \request();
            if (!$request instanceof Request) {
                return '';
            }
            if (!$this->isAdminAuthorized($request, 'admin.invoices.update', Invoice::class)) {
                return '';
            }

            $invoiceId = $this->resolveInvoiceIdForRenderHook($request, $hookArgs);
            if ($invoiceId === '') {
                return '';
            }

            $paidSnapshots = $this->makeSnapshotStore()->findPaidByPlatformRef($invoiceId);
            if ($paidSnapshots === []) {
                return '';
            }

            if (class_exists(\Illuminate\Support\Facades\View::class) && method_exists(\Illuminate\Support\Facades\View::class, 'addNamespace')) {
                try {
                    \Illuminate\Support\Facades\View::addNamespace('paymos', __DIR__ . '/resources/views');
                } catch (\Throwable $e) {
                    // Ignore outside booted view factory.
                }
            }

            $config = $this->loadWebhookConfig();
            $adapter = $this->makeRefundAdapter($config, static function (): void {
            });
            $panel = $adapter->panel($invoiceId, $this->resolveLocale());

            return (string) \view('paymos::refunds-panel', [
                'panel' => $panel,
                'submitUrl' => $this->buildExtensionUrl('/extensions/gateways/paymos/admin/refunds/submit', 'extensions.gateways.paymos.admin.refunds.submit'),
                'checkUrl' => $this->buildExtensionUrl('/extensions/gateways/paymos/admin/refunds/check', 'extensions.gateways.paymos.admin.refunds.check'),
            ])->render();
        } catch (\Throwable $e) {
            return '';
        }
    }

    /**
     * Resolve the Invoice ID strictly on InvoiceResource view/edit pages — including Livewire
     * update requests (POST /paymenter/update) where $request->route() is paymenter.livewire.update.
     *
     * @param list<mixed> $hookArgs
     */
    private function resolveInvoiceIdForRenderHook(Request $request, array $hookArgs): string
    {
        // 1. Direct Filament render-hook arguments (when Filament passes ['record' => Invoice] or Invoice).
        foreach ($hookArgs as $arg) {
            if ($arg instanceof Invoice) {
                return trim((string) $arg->id);
            }
            if (is_array($arg) && isset($arg['record']) && $arg['record'] instanceof Invoice) {
                return trim((string) $arg['record']->id);
            }
            if (is_object($arg) && method_exists($arg, 'getRecord')) {
                try {
                    $rec = $arg->getRecord();
                    if ($rec instanceof Invoice) {
                        return trim((string) $rec->id);
                    }
                } catch (\Throwable $e) {
                    // Continue to route inspection.
                }
            }
        }

        $route = method_exists($request, 'route') ? $request->route() : null;
        if (is_object($route)) {
            $record = method_exists($route, 'parameter') ? $route->parameter('record') : null;
            if ($this->isInvoiceResourceRoute($route, $record)) {
                return $record instanceof Invoice
                    ? trim((string) $record->id)
                    : (is_scalar($record) ? trim((string) $record) : '');
            }
        }

        // 2. Livewire subsequent updates (POST /paymenter/update, paymenter.livewire.update):
        // resolve the originating InvoiceResource route cleanly without relaxing non-invoice guards.
        if (!$this->isLivewireUpdateRequest($request, $route)) {
            return '';
        }

        $previousUrl = $this->resolveLivewirePageUrl($request);
        if ($previousUrl !== '') {
            if (
                class_exists(\Illuminate\Support\Facades\Route::class)
                && method_exists(\Illuminate\Support\Facades\Route::class, 'getRoutes')
                && method_exists(Request::class, 'create')
            ) {
                try {
                    $routes = \Illuminate\Support\Facades\Route::getRoutes();
                    if (is_object($routes) && method_exists($routes, 'match')) {
                        $matched = $routes->match(Request::create($previousUrl, 'GET'));
                        if (is_object($matched)) {
                            $matchedRecord = method_exists($matched, 'parameter') ? $matched->parameter('record') : null;
                            if ($this->isInvoiceResourceRoute($matched, $matchedRecord)) {
                                return $matchedRecord instanceof Invoice
                                    ? trim((string) $matchedRecord->id)
                                    : (is_scalar($matchedRecord) ? trim((string) $matchedRecord) : '');
                            }
                            return '';
                        }
                    }
                } catch (\Throwable $e) {
                    // Fall through to Livewire snapshot inspection.
                }
            }
        }

        return $this->extractInvoiceIdFromLivewireSnapshot($request);
    }

    private function isLivewireUpdateRequest(Request $request, ?object $route): bool
    {
        if (is_object($route) && method_exists($route, 'getName')) {
            $name = strtolower(trim((string) ($route->getName() ?? '')));
            if ($name === 'paymenter.livewire.update' || str_ends_with($name, 'livewire.update') || str_ends_with($name, 'livewire.message')) {
                return true;
            }
        }

        $lwHeader = $request->header('X-Livewire');
        return is_string($lwHeader) && trim($lwHeader) !== '';
    }

    private function resolveLivewirePageUrl(Request $request): string
    {
        if (method_exists($request, 'livewireUrl')) {
            try {
                $lwUrl = $request->livewireUrl();
                if (is_string($lwUrl) && trim($lwUrl) !== '') {
                    return trim($lwUrl);
                }
            } catch (\Throwable $e) {
                // Fall back to Referer / url()->previous().
            }
        }

        $referer = $request->header('Referer');
        if (is_string($referer) && trim($referer) !== '') {
            return trim($referer);
        }

        if (function_exists('url')) {
            try {
                $urlGen = \url();
                if (is_object($urlGen) && method_exists($urlGen, 'previous')) {
                    $prev = $urlGen->previous();
                    if (is_string($prev) && trim($prev) !== '') {
                        return trim($prev);
                    }
                }
            } catch (\Throwable $e) {
                // Ignore outside booted URL generator.
            }
        }

        return '';
    }

    private function extractInvoiceIdFromLivewireSnapshot(Request $request): string
    {
        $payload = $this->extractRequestPayload($request);
        $components = isset($payload['components']) && is_array($payload['components']) ? $payload['components'] : [];
        foreach ($components as $component) {
            if (!is_array($component) || !isset($component['snapshot']) || !is_string($component['snapshot'])) {
                continue;
            }
            $snapshot = json_decode($component['snapshot'], true);
            if (!is_array($snapshot) || !isset($snapshot['memo']) || !is_array($snapshot['memo'])) {
                continue;
            }
            $memoName = strtolower(trim((string) ($snapshot['memo']['name'] ?? '')));
            $memoPath = trim((string) ($snapshot['memo']['path'] ?? ''));
            $isInvoiceComponent = str_contains($memoName, 'invoice-resource.pages.edit-invoice')
                || str_contains($memoName, 'invoice-resource.pages.view-invoice');
            if (!$isInvoiceComponent) {
                continue;
            }
            if (preg_match('#(?:^|/)invoices/([A-Za-z0-9_-]+)(?:/edit)?/?$#', $memoPath, $matches) === 1) {
                return $matches[1];
            }
        }

        return '';
    }

    private function isGatewaySaved(): bool
    {
        if (
            class_exists(\Illuminate\Support\Facades\Route::class)
            && method_exists(\Illuminate\Support\Facades\Route::class, 'has')
        ) {
            try {
                if (!\Illuminate\Support\Facades\Route::has('extensions.gateways.paymos.admin.connect.start')) {
                    return false;
                }
            } catch (\Throwable $e) {
                // Ignore outside booted router.
            }
        }

        if (
            class_exists(\App\Models\Gateway::class)
            && method_exists(\App\Models\Gateway::class, 'where')
        ) {
            try {
                $query = \App\Models\Gateway::where('extension', 'Paymos');
                if (is_object($query) && method_exists($query, 'exists')) {
                    return (bool) $query->exists();
                }
                if (is_object($query) && method_exists($query, 'first')) {
                    return $query->first() !== null;
                }
            } catch (\Throwable $e) {
                // Ignore if Eloquent is not booted.
            }
        }

        return true;
    }

    private function buildExtensionUrl(string $path, ?string $routeName = null): string
    {
        if ($routeName !== null && function_exists('route')) {
            try {
                $generated = \route($routeName);
                if (is_string($generated) && trim($generated) !== '') {
                    return $generated;
                }
            } catch (\Throwable $e) {
                // Fall back to url() / relative path.
            }
        }

        if (function_exists('url')) {
            try {
                $generated = \url($path);
                if (is_string($generated) && trim($generated) !== '') {
                    return $generated;
                }
            } catch (\Throwable $e) {
                // Keep canonical relative path outside booted request.
            }
        }

        return $path;
    }

    private function shouldRegisterSchedule(): bool
    {
        if (function_exists('app')) {
            try {
                $app = \app();
                if (is_object($app) && method_exists($app, 'runningInConsole')) {
                    return (bool) $app->runningInConsole();
                }
            } catch (\Throwable $e) {
                return true;
            }
        }

        return true;
    }

    /**
     * Execute scheduled reconciliation with fresh gateway settings and live DB connection
     * when running inside long-lived `php artisan schedule:work` workers.
     */
    private function runScheduledReconciliationFromWorker(): void
    {
        if ($this->dbDriver === null && $this->transport === null && $this->clock === null) {
            if (class_exists(ExtensionHelper::class) && method_exists(ExtensionHelper::class, 'getGateway')) {
                try {
                    $fresh = ExtensionHelper::getGateway('Paymos');
                    if ($fresh instanceof self) {
                        $fresh->runScheduledReconciliation(false);
                        return;
                    }
                } catch (\Throwable $e) {
                    // Fall back to fresh settings lookup or current instance.
                }
            }

            if (class_exists(\App\Models\Gateway::class) && method_exists(\App\Models\Gateway::class, 'where')) {
                try {
                    $query = \App\Models\Gateway::where('extension', 'Paymos');
                    $record = (is_object($query) && method_exists($query, 'first')) ? $query->first() : null;
                    if (is_object($record) && isset($record->settings) && is_iterable($record->settings)) {
                        $freshConfig = [];
                        foreach ($record->settings as $setting) {
                            if (is_object($setting) && isset($setting->key) && is_scalar($setting->key)) {
                                $freshConfig[(string) $setting->key] = $setting->value ?? null;
                            }
                        }
                        if ($freshConfig !== []) {
                            (new self($freshConfig))->runScheduledReconciliation(false);
                            return;
                        }
                    }
                } catch (\Throwable $e) {
                    // Fall back to current instance (which still resolves fresh PDO via PdoDbDriver::fromLaravel()).
                }
            }
        }

        $this->runScheduledReconciliation(false);
    }

    private function connectErrorMessage(\RuntimeException $e, string $locale): string
    {
        $raw = Config::redactSecrets(trim($e->getMessage()));
        $prefix = 'Paymos connection failed: ';
        if (str_starts_with($raw, $prefix)) {
            $detail = trim(substr($raw, strlen($prefix)));
            if ($detail !== '') {
                return $detail;
            }
        }

        return Translation::text('connect_failed', $locale);
    }

    /**
     * Ensure Filament render hook only fires on InvoiceResource view/edit pages,
     * never on unrelated Filament resources (Users, Services, Products, Tickets, etc.).
     */
    private function isInvoiceResourceRoute(object $route, mixed $record): bool
    {
        if ($record instanceof Invoice) {
            return true;
        }

        if (is_object($record)) {
            return false;
        }

        $routeName = method_exists($route, 'getName') ? (string) ($route->getName() ?? '') : '';
        if ($routeName !== '' && preg_match('/(?:^|\.)invoices\.(?:view|edit)$/', $routeName) === 1) {
            return true;
        }

        $actionName = method_exists($route, 'getActionName') ? (string) ($route->getActionName() ?? '') : '';
        if ($actionName !== ''
            && str_contains($actionName, 'InvoiceResource\\Pages\\')
            && (str_contains($actionName, 'ViewInvoice') || str_contains($actionName, 'EditInvoice'))
        ) {
            return true;
        }

        return false;
    }

    private function resolveSourceUrl(Request $request): string
    {
        if ($this->sourceUrlOverride !== null) {
            return rtrim(trim($this->sourceUrlOverride), '/');
        }

        if (function_exists('config')) {
            try {
                $appUrl = \config('app.url');
                if (is_string($appUrl) && trim($appUrl) !== '') {
                    return rtrim(trim($appUrl), '/');
                }
            } catch (\Throwable $e) {
                // Fall back to request root.
            }
        }

        if (method_exists($request, 'getSchemeAndHttpHost')) {
            $host = $request->getSchemeAndHttpHost();
            if (is_string($host) && trim($host) !== '') {
                return rtrim(trim($host), '/');
            }
        }

        return '';
    }

    /**
     * @return array<string, mixed>
     */
    private function extractRequestPayload(Request $request): array
    {
        $raw = (string) $request->getContent();
        if (trim($raw) !== '') {
            $decoded = json_decode($raw, true);
            if (is_array($decoded)) {
                return $decoded;
            }
        }

        if (method_exists($request, 'all')) {
            $all = $request->all();
            if (is_array($all)) {
                return $all;
            }
        }

        return [];
    }

    private function requestString(Request $request, string $key): string
    {
        $payload = $this->extractRequestPayload($request);
        if (isset($payload[$key]) && is_scalar($payload[$key])) {
            return trim((string) $payload[$key]);
        }

        if (method_exists($request, 'input')) {
            $val = $request->input($key);
            if (is_scalar($val)) {
                return trim((string) $val);
            }
        }

        return '';
    }

    private function resolveDbDriver(): DbDriverInterface
    {
        if ($this->dbDriver !== null) {
            return $this->dbDriver;
        }

        $this->dbDriver = PdoDbDriver::fromLaravel();

        return $this->dbDriver;
    }

    private function resolveClock(): callable
    {
        return $this->clock ?: static fn (): int => time();
    }

    private function resolveLogger(): callable
    {
        if ($this->logger !== null) {
            return $this->logger;
        }

        return static function (string $level, string $message, array $context): void {
            if (!class_exists(\Illuminate\Support\Facades\Log::class)) {
                return;
            }
            try {
                \Illuminate\Support\Facades\Log::log($level, '[Paymos] ' . $message, $context);
            } catch (\Throwable $e) {
                // Ignore logging backend errors outside a booted Laravel app.
            }
        };
    }

    private function resolveLocale(): string
    {
        return Translation::resolveLocale($this->localeOverride);
    }

    /**
     * Priority: $invoice->remaining first (for partially credited/paid Paymenter invoices),
     * then $total argument, then $invoice->total.
     *
     * CRITICAL: If $invoice->remaining (or $total) is explicitly present and <= 0 (already paid
     * or fully covered by credits), return '' immediately — NEVER fall through to $invoice->total.
     *
     * @param mixed $total
     */
    private function extractChargeAmount(Invoice $invoice, $total): string
    {
        if (isset($invoice->remaining) && is_scalar($invoice->remaining) && trim((string) $invoice->remaining) !== '') {
            $norm = self::normalizePaymenterMoney($invoice->remaining);
            if ($norm !== null) {
                if ($norm === '0' || $norm[0] === '-') {
                    return '';
                }
                return $norm;
            }
        }

        if ($total !== null && is_scalar($total) && trim((string) $total) !== '') {
            $normTotalArg = self::normalizePaymenterMoney($total);
            if ($normTotalArg !== null) {
                if ($normTotalArg === '0' || $normTotalArg[0] === '-') {
                    return '';
                }
                return $normTotalArg;
            }
        }

        if (isset($invoice->total) && is_scalar($invoice->total) && trim((string) $invoice->total) !== '') {
            $normTotal = self::normalizePaymenterMoney($invoice->total);
            if ($normTotal !== null && $normTotal !== '0' && $normTotal[0] !== '-') {
                return $normTotal;
            }
        }

        return '';
    }

    private function extractInvoiceRemainingOrTotal(Invoice $invoice): string
    {
        if (isset($invoice->remaining) && is_scalar($invoice->remaining) && trim((string) $invoice->remaining) !== '') {
            $norm = self::normalizePaymenterMoney($invoice->remaining);
            if ($norm !== null) {
                return $norm;
            }
        }

        return $this->extractInvoiceTotal($invoice);
    }

    private function extractInvoiceTotal(Invoice $invoice): string
    {
        if (isset($invoice->total) && is_scalar($invoice->total) && trim((string) $invoice->total) !== '') {
            $norm = self::normalizePaymenterMoney($invoice->total);
            if ($norm !== null) {
                return $norm;
            }
        }

        return '';
    }

    /**
     * Normalize Paymenter monetary values (decimal(17, 2)).
     * Paymenter v1.5.x computes $invoice->remaining with PHP float subtraction, producing
     * values like 0.099999999999994 (100.10 - 100.00) or 1.0E-5; formatting floats at
     * Paymenter's 2-decimal precision eliminates drift and scientific notation cleanly.
     */
    private static function normalizePaymenterMoney(mixed $value): ?string
    {
        if (is_float($value)) {
            if (!is_finite($value)) {
                return null;
            }
            return AmountGuard::normalizeDecimal(number_format($value, 2, '.', ''));
        }

        return AmountGuard::normalizeDecimal($value);
    }

    private function extractInvoiceCurrency(Invoice $invoice): string
    {
        if (isset($invoice->currency_code) && is_string($invoice->currency_code) && trim($invoice->currency_code) !== '') {
            return strtoupper(trim($invoice->currency_code));
        }

        if (isset($invoice->currency)) {
            if (is_string($invoice->currency) && trim($invoice->currency) !== '') {
                return strtoupper(trim($invoice->currency));
            }
            if (is_object($invoice->currency) && isset($invoice->currency->code) && is_string($invoice->currency->code)) {
                $code = trim($invoice->currency->code);
                if ($code !== '') {
                    return strtoupper($code);
                }
            }
        }

        throw new \InvalidArgumentException('Paymenter invoice is missing currency_code.');
    }

    /**
     * Extract native numeric/string user ID — NEVER an email address.
     */
    private function extractClientId(Invoice $invoice): ?string
    {
        if (isset($invoice->user_id) && is_scalar($invoice->user_id)) {
            $id = trim((string) $invoice->user_id);
            if ($id !== '' && $id !== '0' && !str_contains($id, '@')) {
                return $id;
            }
        }

        if (isset($invoice->user) && is_object($invoice->user) && isset($invoice->user->id) && is_scalar($invoice->user->id)) {
            $id = trim((string) $invoice->user->id);
            if ($id !== '' && $id !== '0' && !str_contains($id, '@')) {
                return $id;
            }
        }

        return null;
    }

    /**
     * @return iterable<mixed>
     */
    private function extractInvoiceItems(Invoice $invoice): iterable
    {
        if (isset($invoice->items) && is_iterable($invoice->items)) {
            return $invoice->items;
        }

        return [];
    }

    private function extractWebhookSignature(Request $request): string
    {
        $header = $request->header('X-Webhook-Signature');
        if (is_string($header) && trim($header) !== '') {
            return trim($header);
        }

        $lower = $request->header('x-webhook-signature');
        if (is_string($lower) && trim($lower) !== '') {
            return trim($lower);
        }

        if (isset($request->headers) && is_object($request->headers) && method_exists($request->headers, 'all')) {
            $all = $request->headers->all();
            if (is_array($all)) {
                foreach ($all as $name => $values) {
                    if (strtolower((string) $name) !== 'x-webhook-signature') {
                        continue;
                    }
                    if (is_array($values) && isset($values[0]) && is_string($values[0])) {
                        return trim($values[0]);
                    }
                    if (is_string($values)) {
                        return trim($values);
                    }
                }
            }
        }

        return '';
    }

    /**
     * @param array<string, mixed> $body
     * @return mixed
     */
    private function respondJson(int $status, array $body)
    {
        if (function_exists('response')) {
            $factory = \response();
            if (is_object($factory) && method_exists($factory, 'json')) {
                return $factory->json($body, $status);
            }
        }

        return [
            'status' => $status,
            'body' => $body,
        ];
    }
}
