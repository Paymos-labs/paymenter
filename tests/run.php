<?php

declare(strict_types=1);

namespace App\Attributes {
    #[\Attribute(\Attribute::TARGET_CLASS)]
    class ExtensionMeta
    {
        public string $name;
        public string $description;
        public string $version;
        public string $author;
        public string $url;
        public string $icon;

        public function __construct(
            string $name,
            string $description,
            string $version,
            string $author,
            string $url = '',
            string $icon = ''
        ) {
            $this->name = $name;
            $this->description = $description;
            $this->version = $version;
            $this->author = $author;
            $this->url = $url;
            $this->icon = $icon;
        }
    }
}

namespace App\Classes\Extension {
    /**
     * Realistic Paymenter v1 Extension stub enforcing debug_backtrace()[1]['class'] locality.
     */
    abstract class Extension
    {
        /** @var array<string, mixed> */
        protected array $config = [];

        /**
         * @param array<string, mixed> $config
         */
        public function __construct(array $config = [])
        {
            $this->config = $config;
        }

        /**
         * @param array<string, mixed> $config
         */
        public function setStubConfig(array $config): void
        {
            $this->config = $config;
        }

        /**
         * Mirrors Paymenter's Extension::config($key) which inspects debug_backtrace()[1]['class'].
         *
         * @return mixed
         */
        public function config(string $key)
        {
            $trace = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 2);
            $callerClass = $trace[1]['class'] ?? null;
            if ($callerClass !== static::class) {
                throw new \LogicException(
                    'Paymenter Extension::config() must be called directly from '
                    . static::class . ', got ' . (string) ($callerClass ?? 'global')
                );
            }

            return $this->config[$key] ?? null;
        }
    }

    abstract class Gateway extends Extension
    {
        public function boot(): void
        {
        }

        public function installed(): void
        {
        }

        public function supportsRefunds(): bool
        {
            return false;
        }
    }
}

namespace App\Models {
    class Gateway
    {
        public static ?bool $existsOverride = null;

        public static function reset(): void
        {
            self::$existsOverride = null;
        }

        public static function where(string $column, mixed $value): object
        {
            return new class($column, $value) {
                private string $column;
                private mixed $value;
                public function __construct(string $column, mixed $value)
                {
                    $this->column = $column;
                    $this->value = $value;
                }
                public function exists(): bool
                {
                    if (Gateway::$existsOverride !== null) {
                        return Gateway::$existsOverride;
                    }
                    return $this->column === 'extension' && $this->value === 'Paymos';
                }
                public function first(): ?object
                {
                    return $this->exists() ? (object) ['extension' => 'Paymos'] : null;
                }
            };
        }
    }

    class InvoiceItem
    {
        public string $description;
        public string|float|int $price;
        public int $quantity;
        public ?string $type;

        public function __construct(string $description, string|float|int $price, int $quantity = 1, ?string $type = null)
        {
            $this->description = $description;
            $this->price = $price;
            $this->quantity = $quantity;
            $this->type = $type;
        }
    }

    class Invoice
    {
        /** @var array<string, self> */
        public static array $store = [];

        public int|string $id;
        public string $currency_code;
        public string|float|int $total;
        public string|float|int $remaining;
        public string $status;
        public int|string|null $user_id;
        public ?object $user;

        /** @var list<mixed> */
        public array $items = [];

        /** @var list<InvoiceTransaction> */
        public array $transactions = [];

        public function __construct(
            int|string $id,
            string|float|int $total,
            string $currencyCode = 'USD',
            string $status = 'pending',
            int|string|null $userId = null,
            ?object $user = null,
            array $items = []
        ) {
            $this->id = $id;
            $this->total = $total;
            $this->remaining = $total;
            $this->currency_code = $currencyCode;
            $this->status = $status;
            $this->user_id = $userId;
            $this->user = $user;
            $this->items = $items;
        }

        public static function resetStore(): void
        {
            self::$store = [];
        }

        public static function put(self $invoice): void
        {
            self::$store[(string) $invoice->id] = $invoice;
        }

        public static function find(int|string $id): ?self
        {
            return self::$store[(string) $id] ?? null;
        }
    }

    class InvoiceTransaction
    {
        public int|string $id;
        public int|string $invoice_id;
        public string $transaction_id;
        public string|float|int $amount;
        public string $status = 'succeeded';
        public bool $is_refunded = false;
        /** Paymenter master: ExtensionHelper::recordRefund() increments this instead of a status. */
        public string|float|int $refunded_amount = 0;
        public ?string $paymos_refund_token = null;

        public function __construct(
            int|string $id,
            int|string $invoiceId,
            string $transactionId,
            string|float|int $amount
        ) {
            $this->id = $id;
            $this->invoice_id = $invoiceId;
            $this->transaction_id = $transactionId;
            $this->amount = $amount;
        }
    }
}

namespace App\Helpers {
    use App\Classes\Extension\Gateway;
    use App\Models\Invoice;
    use App\Models\InvoiceTransaction;

    class NotificationHelper
    {
        /** @var list<array{subject: string, body: string}> */
        public static array $sent = [];

        public static ?\Throwable $throwOnNext = null;

        public static function reset(): void
        {
            self::$sent = [];
            self::$throwOnNext = null;
        }

        public static function sendSystemEmailNotification(string $subject, string $body): void
        {
            if (self::$throwOnNext !== null) {
                $err = self::$throwOnNext;
                self::$throwOnNext = null;
                throw $err;
            }
            self::$sent[] = ['subject' => $subject, 'body' => $body];
        }
    }

    class ExtensionHelper
    {
        /** @var list<array{invoice_id: int|string, gateway: string, amount: string|float|int, fee: ?float, transaction_id: ?string}> */
        public static array $payments = [];

        /** @var list<array{transaction_id: string, invoice_id: int|string, amount: string|float|int}> */
        public static array $recordRefundCalls = [];

        /** @var list<array{transaction_id: string, invoice_id: int|string, amount: string|float|int}> */
        public static array $refundLocallyCalls = [];

        public static ?\Throwable $throwOnNextPayment = null;

        public static function reset(): void
        {
            self::$payments = [];
            self::$recordRefundCalls = [];
            self::$refundLocallyCalls = [];
            self::$throwOnNextPayment = null;
        }

        public static function addPayment(
            int|string $invoiceId,
            string $gateway,
            string|float|int $amount,
            ?float $fee = null,
            ?string $transactionId = null
        ): void {
            if (self::$throwOnNextPayment !== null) {
                $err = self::$throwOnNextPayment;
                self::$throwOnNextPayment = null;
                throw $err;
            }

            self::$payments[] = [
                'invoice_id' => $invoiceId,
                'gateway' => $gateway,
                'amount' => $amount,
                'fee' => $fee,
                'transaction_id' => $transactionId,
            ];

            $invoice = Invoice::find($invoiceId);
            if ($invoice !== null) {
                $invoice->status = 'paid';
                $invoice->remaining = '0';
                $tx = new InvoiceTransaction(count($invoice->transactions) + 1, $invoice->id, (string) $transactionId, $amount);
                $invoice->transactions[] = $tx;
            }
        }

        /**
         * Mirrors upstream Paymenter ExtensionHelper::refund(): synchronously invokes
         * recordRefund() if and only if Gateway::refund() returns true.
         */
        public static function refund(Gateway $gateway, InvoiceTransaction $transaction, mixed $amount): bool
        {
            $ok = $gateway->refund($transaction, $amount);
            if ($ok === true) {
                self::recordRefund($transaction, $amount);
            }

            return $ok;
        }

        public static function recordRefund(InvoiceTransaction $transaction, mixed $amount): void
        {
            self::$recordRefundCalls[] = [
                'transaction_id' => $transaction->transaction_id,
                'invoice_id' => $transaction->invoice_id,
                'amount' => $amount,
            ];
            $transaction->status = 'refunded';
            $transaction->is_refunded = true;
            $invoice = Invoice::find($transaction->invoice_id);
            if ($invoice !== null) {
                $invoice->status = 'refunded';
            }
        }

        /**
         * Upstream signature (Paymenter master): refundLocally(InvoiceTransaction $transaction, float $amount).
         */
        public static function refundLocally(InvoiceTransaction $transaction, float $amount): void
        {
            self::$refundLocallyCalls[] = [
                'transaction_id' => $transaction->transaction_id,
                'invoice_id' => $transaction->invoice_id,
                'amount' => $amount,
            ];
            $transaction->refunded_amount = (float) $transaction->refunded_amount + $amount;
            $transaction->status = 'refunded';
            $transaction->is_refunded = true;
            $invoice = Invoice::find($transaction->invoice_id);
            if ($invoice !== null) {
                $invoice->status = 'refunded';
            }
        }
    }
}

namespace Filament\Forms\Components {
    class Placeholder
    {
        public string $name;
        public string $label = '';
        public mixed $content = null;

        private function __construct(string $name)
        {
            $this->name = $name;
        }

        public static function make(string $name): self
        {
            return new self($name);
        }

        public function label(string $label): self
        {
            $this->label = $label;

            return $this;
        }

        public function content(mixed $content): self
        {
            $this->content = $content;

            return $this;
        }
    }
}

namespace Filament\Support\Facades {
    class FilamentView
    {
        /** @var list<array{name: string, hook: callable, scopes: mixed}> */
        public static array $hooks = [];

        public static function reset(): void
        {
            self::$hooks = [];
        }

        public static function registerRenderHook(string $name, callable $hook, string|array|null $scopes = null): void
        {
            self::$hooks[] = ['name' => $name, 'hook' => $hook, 'scopes' => $scopes];
        }
    }
}

namespace Illuminate\Foundation\Http\Middleware {
    class PreventRequestForgery
    {
    }

    class ValidateCsrfToken
    {
    }

    class VerifyCsrfToken
    {
    }
}

namespace Illuminate\Support {
    class HtmlString
    {
        public string $html;

        public function __construct(string $html)
        {
            $this->html = $html;
        }

        public function __toString(): string
        {
            return $this->html;
        }
    }
}

namespace Illuminate\Support\Facades {
    class RegisteredRoute
    {
        public string $method;
        public string $uri;

        /** @var array<int, mixed> */
        public array $action;

        /** @var list<string> */
        public array $middleware = [];

        /** @var list<string> */
        public array $withoutMiddleware = [];

        public ?string $name = null;

        /**
         * @param array<int, mixed> $action
         */
        public function __construct(string $method, string $uri, array $action)
        {
            $this->method = $method;
            $this->uri = $uri;
            $this->action = $action;
        }

        /**
         * @param list<string>|string $middleware
         */
        public function middleware(array|string $middleware): self
        {
            $list = is_array($middleware) ? $middleware : [$middleware];
            $this->middleware = array_values(array_merge($this->middleware, $list));

            return $this;
        }

        /**
         * @param list<string> $middleware
         */
        public function withoutMiddleware(array $middleware): self
        {
            $this->withoutMiddleware = array_values(array_merge($this->withoutMiddleware, $middleware));

            return $this;
        }

        public function name(string $name): self
        {
            $this->name = $name;

            return $this;
        }
    }

    class Route
    {
        /** @var list<RegisteredRoute> */
        public static array $registered = [];

        /** @var callable|null */
        public static $matcher = null;

        public static ?bool $hasOverride = null;

        public static function reset(): void
        {
            self::$registered = [];
            self::$matcher = null;
            self::$hasOverride = null;
        }

        public static function has(string $name): bool
        {
            if (self::$hasOverride !== null) {
                return self::$hasOverride;
            }
            if (self::$registered === []) {
                return true;
            }
            foreach (self::$registered as $r) {
                if ($r->name === $name) {
                    return true;
                }
            }
            return false;
        }

        public static function getRoutes(): object
        {
            return new class {
                public function match(\Illuminate\Http\Request $request): ?object
                {
                    if (Route::$matcher !== null) {
                        return (Route::$matcher)($request);
                    }
                    return null;
                }
            };
        }

        /**
         * @param array<int, mixed> $action
         */
        public static function post(string $uri, array $action): RegisteredRoute
        {
            $route = new RegisteredRoute('POST', $uri, $action);
            self::$registered[] = $route;

            return $route;
        }

        /**
         * @param array<int, mixed> $action
         */
        public static function get(string $uri, array $action): RegisteredRoute
        {
            $route = new RegisteredRoute('GET', $uri, $action);
            self::$registered[] = $route;

            return $route;
        }
    }

    class Cache
    {
        /** @var array<string, mixed> */
        public static array $store = [];

        public static function reset(): void
        {
            self::$store = [];
        }

        public static function has(string $key): bool
        {
            return array_key_exists($key, self::$store);
        }

        public static function put(string $key, mixed $value, int $ttl = 0): bool
        {
            self::$store[$key] = $value;
            return true;
        }

        public static function add(string $key, mixed $value, int $ttl = 0): bool
        {
            if (array_key_exists($key, self::$store)) {
                return false;
            }
            self::$store[$key] = $value;
            return true;
        }
    }

    class View
    {
        /** @var array<string, string> */
        public static array $namespaces = [];

        public static function reset(): void
        {
            self::$namespaces = [];
        }

        public static function addNamespace(string $namespace, string $path): void
        {
            self::$namespaces[$namespace] = $path;
        }
    }

    class ScheduledEvent
    {
        /** @var callable */
        public $callback;
        public ?string $frequency = null;
        public ?string $name = null;
        public bool $withoutOverlapping = false;

        public function __construct(callable $callback)
        {
            $this->callback = $callback;
        }

        public function everyTenMinutes(): self
        {
            $this->frequency = 'everyTenMinutes';

            return $this;
        }

        public function name(string $name): self
        {
            $this->name = $name;

            return $this;
        }

        public function withoutOverlapping(): self
        {
            $this->withoutOverlapping = true;

            return $this;
        }
    }

    class Schedule
    {
        /** @var list<ScheduledEvent> */
        public static array $events = [];

        public static function reset(): void
        {
            self::$events = [];
        }

        public static function call(callable $callback): ScheduledEvent
        {
            $event = new ScheduledEvent($callback);
            self::$events[] = $event;

            return $event;
        }
    }

    class Auth
    {
        public static ?object $currentUser = null;

        public static function reset(): void
        {
            self::$currentUser = null;
        }

        public static function user(): ?object
        {
            return self::$currentUser;
        }
    }

    class Gate
    {
        /** @var callable|null */
        public static $resolver = null;

        public static function reset(): void
        {
            self::$resolver = null;
        }

        public static function forUser(?object $user): object
        {
            return new class($user) {
                private ?object $user;

                public function __construct(?object $user)
                {
                    $this->user = $user;
                }

                public function allows(string $ability, mixed $arguments = null): bool
                {
                    if (Gate::$resolver !== null) {
                        return (bool) (Gate::$resolver)($this->user, $ability, $arguments);
                    }

                    return false;
                }
            };
        }

        public static function allows(string $ability, mixed $arguments = null): bool
        {
            return self::forUser(Auth::user())->allows($ability, $arguments);
        }
    }
}

namespace Illuminate\Http {
    class HeaderBag
    {
        /** @var array<string, list<string>> */
        private array $headers = [];

        /**
         * @param array<string, string|list<string>> $headers
         */
        public function __construct(array $headers = [])
        {
            foreach ($headers as $key => $value) {
                $this->headers[strtolower($key)] = is_array($value) ? array_values($value) : [(string) $value];
            }
        }

        /**
         * @return array<string, list<string>>
         */
        public function all(): array
        {
            return $this->headers;
        }

        public function get(string $key, ?string $default = null): ?string
        {
            $normalized = strtolower($key);
            if (!isset($this->headers[$normalized][0])) {
                return $default;
            }

            return $this->headers[$normalized][0];
        }
    }

    class SessionStub
    {
        private string $token;

        public function __construct(string $token)
        {
            $this->token = $token;
        }

        public function token(): string
        {
            return $this->token;
        }
    }

    class Request
    {
        public HeaderBag $headers;
        private string $content;
        private ?object $user;
        private ?SessionStub $session;
        private string $hostUrl;

        /** @var array<string, mixed> */
        private array $inputs;

        private ?object $routeObject = null;
        private ?string $livewirePageUrl = null;
        public string $requestUri = '/';

        /**
         * @param array<string, string|list<string>> $headers
         * @param array<string, mixed>               $inputs
         */
        public function __construct(
            string $content = '',
            array $headers = [],
            ?object $user = null,
            ?string $sessionCsrfToken = null,
            array $inputs = [],
            string $hostUrl = 'https://billing.example.com',
            ?object $routeObject = null,
            ?string $livewirePageUrl = null
        ) {
            $this->content = $content;
            $this->headers = new HeaderBag($headers);
            $this->user = $user;
            $this->session = $sessionCsrfToken !== null ? new SessionStub($sessionCsrfToken) : null;
            $this->inputs = $inputs;
            $this->hostUrl = $hostUrl;
            $this->routeObject = $routeObject;
            $this->livewirePageUrl = $livewirePageUrl;
        }

        public static function create(string $uri, string $method = 'GET'): self
        {
            $req = new self();
            $req->requestUri = $uri;
            return $req;
        }

        public function livewireUrl(): ?string
        {
            return $this->livewirePageUrl;
        }

        public function route(): ?object
        {
            return $this->routeObject;
        }

        public function getContent(): string
        {
            return $this->content;
        }

        public function header(string $key, ?string $default = null): ?string
        {
            return $this->headers->get($key, $default);
        }

        public function user(): ?object
        {
            return $this->user;
        }

        public function session(): ?SessionStub
        {
            return $this->session;
        }

        /**
         * @return array<string, mixed>
         */
        public function all(): array
        {
            return $this->inputs;
        }

        public function input(string $key, mixed $default = null): mixed
        {
            return $this->inputs[$key] ?? $default;
        }

        public function getSchemeAndHttpHost(): string
        {
            return $this->hostUrl;
        }
    }
}

namespace {
    final class PaymosTestGlobalState
    {
        public static ?\Illuminate\Http\Request $currentRequest = null;
        public static ?string $baseUrl = null;
        public static ?bool $runningInConsole = null;
        /** @var list<array{name: string, data: array<string, mixed>}> */
        public static array $viewCalls = [];

        public static function reset(): void
        {
            self::$currentRequest = null;
            self::$baseUrl = null;
            self::$runningInConsole = null;
            self::$viewCalls = [];
        }
    }

    if (!function_exists('app')) {
        function app(): object
        {
            return new class {
                public function runningInConsole(): bool
                {
                    return PaymosTestGlobalState::$runningInConsole ?? true;
                }
                public function getLocale(): string
                {
                    return 'en';
                }
            };
        }
    }

    if (!function_exists('url')) {
        function url(?string $path = null): mixed
        {
            if ($path === null) {
                return new class {
                    public function previous(): string
                    {
                        return '';
                    }
                };
            }
            if (PaymosTestGlobalState::$baseUrl !== null) {
                return rtrim(PaymosTestGlobalState::$baseUrl, '/') . '/' . ltrim($path, '/');
            }
            return $path;
        }
    }

    if (!function_exists('request')) {
        function request(): ?\Illuminate\Http\Request
        {
            return PaymosTestGlobalState::$currentRequest;
        }
    }

    if (!function_exists('view')) {
        function view(string $name, array $data = []): object
        {
            PaymosTestGlobalState::$viewCalls[] = ['name' => $name, 'data' => $data];
            return new class($name, $data) {
                private string $name;
                /** @var array<string, mixed> */
                private array $data;
                public function __construct(string $name, array $data)
                {
                    $this->name = $name;
                    $this->data = $data;
                }
                public function render(): string
                {
                    if ($this->name === 'paymos::connect') {
                        $saved = !isset($this->data['gatewaySaved']) || !empty($this->data['gatewaySaved']);
                        $disabled = $saved ? '' : ' disabled';
                        $notice = !$saved ? '<div id="paymos-connect-save-first">' . htmlspecialchars((string) ($this->data['labels']['connect_save_first'] ?? ''), ENT_QUOTES, 'UTF-8') . '</div>' : '';
                        return '<div id="paymos-connect-panel" data-start-url="' . htmlspecialchars((string) ($this->data['startUrl'] ?? ''), ENT_QUOTES, 'UTF-8') . '"><button type="button" id="paymos-connect-button"' . $disabled . '>Connect Paymos</button>' . $notice . '</div>';
                    }
                    $invoiceId = (string) ($this->data['panel']['invoice_id'] ?? $this->data['panel']['payment_key'] ?? '');
                    return '<div class="paymos-refunds-panel" data-view="' . $this->name . '" data-invoice="' . $invoiceId . '" data-submit-url="' . htmlspecialchars((string) ($this->data['submitUrl'] ?? ''), ENT_QUOTES, 'UTF-8') . '"></div>';
                }
            };
        }
    }
}

namespace PaymenterPaymosTests {
    use App\Attributes\ExtensionMeta;
    use App\Helpers\ExtensionHelper;
    use App\Helpers\NotificationHelper;
    use App\Models\Gateway as GatewayModel;
    use App\Models\Invoice;
    use App\Models\InvoiceItem;
    use App\Models\InvoiceTransaction;
    use Filament\Forms\Components\Placeholder;
    use Filament\Support\Facades\FilamentView;
    use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
    use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
    use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
    use Illuminate\Http\Request;
    use Illuminate\Support\Facades\Auth;
    use Illuminate\Support\Facades\Cache;
    use Illuminate\Support\Facades\Gate;
    use Illuminate\Support\Facades\Route;
    use Illuminate\Support\Facades\Schedule;
    use Illuminate\Support\Facades\View;
    use Paymos\Http\HttpResponse;
    use Paymos\Http\MockTransport;
    use Paymos\Http\TransportInterface;
    use Paymos\Plugin\RefundIntentStoreInterface;
    use Paymos\Plugin\RefundCandidateStoreInterface;
    use Paymos\Plugin\RefundStates;
    use Paymenter\Extensions\Gateways\Paymos\Internal\Config;
    use Paymenter\Extensions\Gateways\Paymos\Internal\ConnectHandler;
    use Paymenter\Extensions\Gateways\Paymos\Internal\CredentialStore;
    use Paymenter\Extensions\Gateways\Paymos\Internal\DbDriverInterface;
    use Paymenter\Extensions\Gateways\Paymos\Internal\PdoDbDriver;
    use Paymenter\Extensions\Gateways\Paymos\Internal\PdoEventStore;
    use Paymenter\Extensions\Gateways\Paymos\Internal\RefundIntentStore;
    use Paymenter\Extensions\Gateways\Paymos\Internal\SnapshotStore;
    use Paymenter\Extensions\Gateways\Paymos\Internal\Translation;
    use Paymenter\Extensions\Gateways\Paymos\Paymos;

    require_once dirname(__DIR__) . '/Paymos.php';

    /**
     * Deterministic relational storage driver for CLI tests without pdo_sqlite,
     * mirroring PdoDbDriver unique-key, CAS, ordering, locking, and transaction semantics.
     */
    final class InMemoryDbDriver implements DbDriverInterface
    {
        public bool $schemaEnsured = false;

        /** @var array<string, array<string, array<string, mixed>>> */
        private array $tables = [
            PdoEventStore::TABLE => [],
            SnapshotStore::TABLE => [],
            CredentialStore::TABLE => [],
            RefundIntentStore::TABLE => [],
            RefundIntentStore::EXTERNAL_TABLE => [],
        ];

        /** @var array<string, bool> */
        private array $locks = [];

        /** @var list<array<string, array<string, array<string, mixed>>>> */
        private array $txStack = [];

        public function ensureSchema(): void
        {
            $this->schemaEnsured = true;
            foreach ([
                PdoEventStore::TABLE,
                SnapshotStore::TABLE,
                CredentialStore::TABLE,
                RefundIntentStore::TABLE,
                RefundIntentStore::EXTERNAL_TABLE,
            ] as $table) {
                if (!isset($this->tables[$table])) {
                    $this->tables[$table] = [];
                }
            }
        }

        public function insertUnique(string $table, array $row, string $primaryKey): bool
        {
            $this->ensureSchema();
            $pk = (string) ($row[$primaryKey] ?? '');
            if ($pk === '') {
                throw new \InvalidArgumentException('Primary key cannot be empty.');
            }
            if (array_key_exists($pk, $this->tables[$table])) {
                return false;
            }
            if ($table === RefundIntentStore::TABLE) {
                foreach ($this->tables[$table] as $existing) {
                    if (
                        ((string) $existing['installation_id'] === (string) $row['installation_id']
                            && (string) $existing['request_token'] === (string) $row['request_token'])
                        || (string) $existing['external_order_id'] === (string) $row['external_order_id']
                        || ($row['withdrawal_id'] !== null && $existing['withdrawal_id'] !== null
                            && (string) $existing['withdrawal_id'] === (string) $row['withdrawal_id'])
                    ) {
                        return false;
                    }
                }
            }
            $this->tables[$table][$pk] = $row;

            return true;
        }

        public function upsert(string $table, array $row, string $primaryKey): void
        {
            $this->ensureSchema();
            $pk = (string) ($row[$primaryKey] ?? '');
            if ($pk === '') {
                throw new \InvalidArgumentException('Primary key cannot be empty.');
            }
            $this->tables[$table][$pk] = $row;
        }

        public function selectOne(string $table, array $where, ?string $orderBy = null): ?array
        {
            $rows = $this->selectAll($table, $where, $orderBy, 1);

            return $rows[0] ?? null;
        }

        public function selectAll(
            string $table,
            array $where,
            ?string $orderBy = null,
            ?int $limit = null,
            array $gteWhere = [],
            array $lteWhere = [],
            array $gtWhere = [],
            array $notInWhere = [],
            ?array $keysetDesc = null
        ): array {
            $this->ensureSchema();
            $matches = [];
            foreach ($this->tables[$table] as $row) {
                if ($this->matchesPredicates($row, $where, [], $lteWhere, $gteWhere, $gtWhere, $notInWhere, $keysetDesc)) {
                    $matches[] = $row;
                }
            }

            if ($orderBy !== null && trim($orderBy) !== '') {
                $clauses = array_values(array_filter(array_map('trim', explode(',', $orderBy))));
                usort($matches, static function (array $a, array $b) use ($clauses): int {
                    foreach ($clauses as $clause) {
                        $parts = preg_split('/\s+/', $clause);
                        $col = $parts[0] ?? '';
                        $dir = strtoupper($parts[1] ?? 'ASC');
                        $va = $a[$col] ?? null;
                        $vb = $b[$col] ?? null;
                        if ($va == $vb) {
                            continue;
                        }
                        $cmp = ($va < $vb) ? -1 : 1;
                        return $dir === 'DESC' ? -$cmp : $cmp;
                    }
                    return 0;
                });
            }

            if ($limit !== null) {
                return array_slice($matches, 0, max(0, $limit));
            }

            return $matches;
        }

        public function updateWhere(string $table, array $values, array $where, array $lteWhere = []): int
        {
            $this->ensureSchema();
            $affected = 0;
            foreach ($this->tables[$table] as $pk => $row) {
                if (!$this->matchesPredicates($row, $where, [], $lteWhere, [], [])) {
                    continue;
                }
                foreach ($values as $col => $val) {
                    $row[$col] = $val;
                }
                $this->tables[$table][$pk] = $row;
                $affected++;
            }

            return $affected;
        }

        public function deleteWhere(
            string $table,
            array $where,
            array $ltWhere = [],
            ?int $limit = null,
            array $lteWhere = []
        ): int {
            $this->ensureSchema();
            $deleted = 0;
            foreach ($this->tables[$table] as $pk => $row) {
                if ($limit !== null && $deleted >= $limit) {
                    break;
                }
                if (!$this->matchesPredicates($row, $where, $ltWhere, $lteWhere, [], [])) {
                    continue;
                }
                unset($this->tables[$table][$pk]);
                $deleted++;
            }

            return $deleted;
        }

        public function acquireNamedLock(string $name, int $timeoutSeconds = 10): bool
        {
            if (isset($this->locks[$name])) {
                return false;
            }
            $this->locks[$name] = true;

            return true;
        }

        public function ownsNamedLock(string $name): bool
        {
            return isset($this->locks[$name]);
        }

        public function releaseNamedLock(string $name): void
        {
            unset($this->locks[$name]);
        }

        public function inTransaction(): bool
        {
            return $this->txStack !== [];
        }

        public function beginTransaction(): void
        {
            $this->txStack[] = $this->tables;
        }

        public function commit(): bool
        {
            if ($this->txStack !== []) {
                array_pop($this->txStack);
            }

            return true;
        }

        public function rollBack(): void
        {
            if ($this->txStack !== []) {
                $this->tables = array_pop($this->txStack);
            }
        }

        public function countRows(string $table): int
        {
            return count($this->tables[$table] ?? []);
        }

        /**
         * @return array<string, array<string, mixed>>
         */
        public function dumpTable(string $table): array
        {
            return $this->tables[$table] ?? [];
        }

        /**
         * @param array<string, mixed>       $row
         * @param array<string, scalar|null> $where
         * @param array<string, scalar>      $ltWhere
         * @param array<string, scalar>      $lteWhere
         * @param array<string, scalar>      $gteWhere
         * @param array<string, scalar>      $gtWhere
         */
        private function matchesPredicates(
            array $row,
            array $where,
            array $ltWhere,
            array $lteWhere,
            array $gteWhere,
            array $gtWhere,
            array $notInWhere = [],
            ?array $keysetDesc = null
        ): bool {
            foreach ($where as $col => $val) {
                $actual = $row[$col] ?? null;
                if ($val === null) {
                    if ($actual !== null) {
                        return false;
                    }
                } elseif ((string) $actual !== (string) $val) {
                    return false;
                }
            }
            foreach ($ltWhere as $col => $val) {
                if (!isset($row[$col]) || !($row[$col] < $val)) {
                    return false;
                }
            }
            foreach ($lteWhere as $col => $val) {
                if (!isset($row[$col]) || !($row[$col] <= $val)) {
                    return false;
                }
            }
            foreach ($gteWhere as $col => $val) {
                if (!isset($row[$col]) || !($row[$col] >= $val)) {
                    return false;
                }
            }
            foreach ($gtWhere as $col => $val) {
                if (!isset($row[$col]) || !($row[$col] > $val)) {
                    return false;
                }
            }
            foreach ($notInWhere as $col => $excluded) {
                $actual = $row[$col] ?? null;
                foreach ($excluded as $ex) {
                    if ($actual !== null && (string) $actual === (string) $ex) {
                        return false;
                    }
                }
            }
            if ($keysetDesc !== null) {
                $c1 = $keysetDesc['columns'][0];
                $c2 = $keysetDesc['columns'][1];
                $v1 = $keysetDesc['values'][0];
                $v2 = $keysetDesc['values'][1];
                $a1 = $row[$c1] ?? null;
                $a2 = $row[$c2] ?? null;
                if ($a1 == $v1) {
                    if (!(strcmp((string) $a2, (string) $v2) < 0)) {
                        return false;
                    }
                } elseif (!($a1 < $v1)) {
                    return false;
                }
            }

            return true;
        }
    }

    /**
     * Negative probe proving Paymenter's Extension::config() truly rejects outside callers.
     */
    final class ExternalConfigCaller
    {
        public static function readFromOutside(Paymos $gateway, string $key): mixed
        {
            return $gateway->config($key);
        }
    }

    final class RecordingPdoStatement extends \PDOStatement
    {
        private string $sql;

        /** @var callable(string, array<int, mixed>): array{rows?: list<array<string, mixed>>, column?: mixed, rowCount?: int} */
        private $handler;

        /** @var list<array<string, mixed>> */
        private array $rows = [];

        private mixed $columnValue = null;
        private int $affected = 0;

        /**
         * @param callable(string, array<int, mixed>): array{rows?: list<array<string, mixed>>, column?: mixed, rowCount?: int} $handler
         */
        public function __construct(string $sql, callable $handler)
        {
            $this->sql = $sql;
            $this->handler = $handler;
        }

        public function execute(?array $params = null): bool
        {
            $result = ($this->handler)($this->sql, array_values($params ?? []));
            $this->rows = $result['rows'] ?? [];
            $this->columnValue = $result['column'] ?? null;
            $this->affected = (int) ($result['rowCount'] ?? 0);

            return true;
        }

        public function fetchAll(int $mode = \PDO::FETCH_DEFAULT, mixed ...$args): array
        {
            return $this->rows;
        }

        public function fetchColumn(int $column = 0): mixed
        {
            return $this->columnValue;
        }

        public function rowCount(): int
        {
            return $this->affected;
        }
    }

    final class RecordingPdo extends \PDO
    {
        public string $driver;
        public bool $tablesExist;
        public bool $txActive;

        /** @var list<string> */
        public array $execCalls = [];

        /** @var list<array{sql: string, params: array<int, mixed>}> */
        public array $preparedCalls = [];

        public function __construct(string $driver, bool $tablesExist = false, bool $txActive = false)
        {
            $this->driver = $driver;
            $this->tablesExist = $tablesExist;
            $this->txActive = $txActive;
        }

        public function getAttribute(int $attribute): mixed
        {
            return $attribute === \PDO::ATTR_DRIVER_NAME ? $this->driver : null;
        }

        public function inTransaction(): bool
        {
            return $this->txActive;
        }

        public function exec(string $statement): int|false
        {
            $this->execCalls[] = $statement;
            if (stripos($statement, 'CREATE TABLE') === 0) {
                $this->tablesExist = true;
            }

            return 0;
        }

        public function prepare(string $query, array $options = []): \PDOStatement|false
        {
            return new RecordingPdoStatement($query, function (string $sql, array $params): array {
                $this->preparedCalls[] = ['sql' => $sql, 'params' => $params];
                if (stripos($sql, 'information_schema.tables') !== false || stripos($sql, 'sqlite_master') !== false) {
                    return ['column' => $this->tablesExist ? 5 : 0];
                }
                if (stripos($sql, 'GET_LOCK') !== false || stripos($sql, 'IS_USED_LOCK') !== false || stripos($sql, 'pg_try_advisory_lock') !== false || stripos($sql, 'pg_locks') !== false) {
                    return ['column' => 1];
                }
                return ['rowCount' => 1];
            });
        }
    }

    final class RoleStub
    {
        /** @var list<string> */
        private array $permissions;

        /** @param list<string> $permissions */
        public function __construct(array $permissions)
        {
            $this->permissions = $permissions;
        }

        public function hasPermission(string $permission): bool
        {
            return in_array('*', $this->permissions, true) || in_array($permission, $this->permissions, true);
        }
    }

    final class UserStub
    {
        public int $id;
        public ?RoleStub $role;

        public function __construct(int $id, ?RoleStub $role = null)
        {
            $this->id = $id;
            $this->role = $role;
        }
    }

    /**
     * Realistic Paymenter v1 User double: User implements hasPermission(), while Role does NOT.
     */
    final class PaymenterUserStub
    {
        public int $id;
        public ?object $role;

        /** @var list<string> */
        private array $permissions;

        /** @param list<string> $permissions */
        public function __construct(int $id, array $permissions)
        {
            $this->id = $id;
            $this->role = (object) ['name' => 'Admin'];
            $this->permissions = $permissions;
        }

        public function hasPermission(string $permission): bool
        {
            return in_array('*', $this->permissions, true) || in_array($permission, $this->permissions, true);
        }
    }

    function assertTrue(bool $cond, string $message): void
    {
        if (!$cond) {
            throw new \AssertionError($message);
        }
    }

    function assertSame(mixed $expected, mixed $actual, string $message): void
    {
        if ($expected !== $actual) {
            throw new \AssertionError(
                $message . ' | expected=' . var_export($expected, true) . ' actual=' . var_export($actual, true)
            );
        }
    }

    function jsonResponse(int $status, array $body, array $headers = []): HttpResponse
    {
        $encoded = json_encode($body, JSON_UNESCAPED_SLASHES);
        assertTrue(is_string($encoded), 'JSON encoding failed in test fixture.');

        return new HttpResponse($status, $encoded, array_merge(['content-type' => 'application/json'], $headers));
    }

    function signWebhook(string $secret, int $timestamp, string $rawBody, ?string $extraInvalidV1 = null): string
    {
        $sig = hash_hmac('sha256', $timestamp . '.' . $rawBody, $secret);
        if ($extraInvalidV1 !== null) {
            return 't=' . $timestamp . ',v1=' . $extraInvalidV1 . ',v1=' . $sig;
        }

        return 't=' . $timestamp . ',v1=' . $sig;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    function connectedEnvironments(bool $refundsEnabled = true): array
    {
        return [
            'sandbox' => [
                'base_url' => 'https://api.paymos.io',
                'api_key' => 'pk_test_paymenter_key_001',
                'api_secret' => 'sk_test_paymenter_secret_001',
                'project_id' => 'prj_paymenter_sandbox_001',
                'webhook_secret' => 'whsec_paymenter_sandbox_001',
                'capabilities' => $refundsEnabled ? ['invoice_refunds_v1'] : [],
                'refund_contract_version' => $refundsEnabled ? 1 : null,
                'refunds_enabled' => $refundsEnabled,
            ],
            'live' => [
                'base_url' => 'https://api.paymos.io',
                'api_key' => 'pk_live_paymenter_key_001',
                'api_secret' => 'sk_live_paymenter_secret_001',
                'project_id' => 'prj_paymenter_live_001',
                'webhook_secret' => 'whsec_paymenter_live_001',
                'capabilities' => $refundsEnabled ? ['invoice_refunds_v1'] : [],
                'refund_contract_version' => $refundsEnabled ? 1 : null,
                'refunds_enabled' => $refundsEnabled,
            ],
        ];
    }

    function appKeyFixture(): string
    {
        return 'base64:' . base64_encode(str_repeat('K', 32));
    }

    function makeGateway(
        array $settings = ['mode' => 'live', 'button_text' => 'Pay with Paymos'],
        ?InMemoryDbDriver &$db = null,
        ?TransportInterface $transport = null,
        ?callable $clock = null,
        bool $seedCredentials = true,
        bool $refundsEnabled = true,
        ?array &$logs = null
    ): Paymos {
        $db = $db ?? new InMemoryDbDriver();
        $logs = [];
        $gateway = new Paymos($settings);
        $gateway->setDbDriver($db);
        $gateway->setKeyProvider(static fn (): string => appKeyFixture());
        $gateway->setSourceUrlOverride('https://billing.example.com');
        if ($transport !== null) {
            $gateway->setTransport($transport);
        }
        if ($clock !== null) {
            $gateway->setClock($clock);
        }
        $gateway->setLogger(static function (string $level, string $message, array $context) use (&$logs): void {
            $logs[] = ['level' => $level, 'message' => $message, 'context' => $context];
        });

        if ($seedCredentials) {
            $gateway->getCredentialStore()->saveCredentials(connectedEnvironments($refundsEnabled));
        }

        return $gateway;
    }

    function resetGlobals(): void
    {
        Invoice::resetStore();
        GatewayModel::reset();
        ExtensionHelper::reset();
        NotificationHelper::reset();
        Route::reset();
        View::reset();
        FilamentView::reset();
        Schedule::reset();
        Auth::reset();
        Cache::reset();
        Gate::reset();
        \PaymosTestGlobalState::reset();
    }

    // ── 1. ExtensionMeta, boot(), config() locality & zero-secret getConfig() ─
    function testMetadataBootAndConfigLocality(): void
    {
        resetGlobals();
        $ref = new \ReflectionClass(Paymos::class);
        $attrs = $ref->getAttributes(ExtensionMeta::class);
        assertSame(1, count($attrs), 'Paymos must declare #[ExtensionMeta].');
        /** @var ExtensionMeta $meta */
        $meta = $attrs[0]->newInstance();
        assertSame('Paymos', $meta->name, 'ExtensionMeta name must be Paymos.');
        assertSame('Paymos Labs', $meta->author, 'ExtensionMeta author must be Paymos Labs.');

        $db = new InMemoryDbDriver();
        $gateway = makeGateway(['mode' => 'sandbox', 'button_text' => 'Pay crypto'], $db);
        $gateway->boot();

        // Check routes registered: 1 CSRF-exempt webhook + 6 web admin routes (including disconnect; NO plain 'auth' middleware!)
        assertSame(7, count(Route::$registered), 'routes.php must register webhook + 6 admin routes.');
        $webhookRoute = Route::$registered[0];
        assertSame('/extensions/gateways/paymos/webhook', $webhookRoute->uri, 'Canonical CallbackPath must match.');
        assertTrue(in_array(PreventRequestForgery::class, $webhookRoute->withoutMiddleware, true), 'Webhook must exempt Laravel 13 PreventRequestForgery.');
        assertTrue(in_array(ValidateCsrfToken::class, $webhookRoute->withoutMiddleware, true), 'Webhook must exempt Laravel 11/12 ValidateCsrfToken.');
        assertTrue(in_array(VerifyCsrfToken::class, $webhookRoute->withoutMiddleware, true), 'Webhook must exempt Laravel 11/12 VerifyCsrfToken.');

        for ($i = 1; $i < 7; $i++) {
            $r = Route::$registered[$i];
            assertTrue(in_array('web', $r->middleware, true), 'Admin route must use web middleware (CSRF + session): ' . $r->uri);
            assertTrue(!in_array('auth', $r->middleware, true), 'Admin route must NOT rely on plain auth middleware: ' . $r->uri);
            assertSame([], $r->withoutMiddleware, 'Admin route must NEVER bypass CSRF: ' . $r->uri);
        }

        assertTrue(isset(View::$namespaces['paymos']), 'boot() must register paymos view namespace.');
        assertSame(2, count(FilamentView::$hooks), 'boot() must register both view & edit Filament invoice refund render hooks.');
        assertSame('panels::page.footer-widgets.after', FilamentView::$hooks[0]['name'], 'Filament 4 view hook must target panels::page.footer-widgets.after.');
        assertSame('panels::page.footer-widgets.after', FilamentView::$hooks[1]['name'], 'Filament 4 edit hook must target panels::page.footer-widgets.after.');
        assertTrue(
            is_array(FilamentView::$hooks[0]['scopes']) && in_array('App\\Admin\\Resources\\InvoiceResource\\Pages\\ViewInvoice', FilamentView::$hooks[0]['scopes'], true),
            'R4: view-record render hook MUST be scoped to ViewInvoice.'
        );
        assertTrue(
            is_array(FilamentView::$hooks[1]['scopes']) && in_array('App\\Admin\\Resources\\InvoiceResource\\Pages\\EditInvoice', FilamentView::$hooks[1]['scopes'], true),
            'R4: edit-record render hook MUST be scoped to EditInvoice.'
        );

        // R4 defense-in-depth: paid invoice #5 exists, admin opens Users #5 / Services #5 / Products #5 / Tickets #5 -> hook MUST return ''!
        $inv5 = new Invoice(5, '25.00', 'USD', 'paid', 10);
        $inv5->remaining = '0';
        $inv5->transactions = [new InvoiceTransaction(1, 5, '0xtx_5', '25.00')];
        Invoice::put($inv5);
        $r4Transport = new MockTransport([
            jsonResponse(200, [
                'invoice_id' => 'inv_hook_5',
                'project_id' => 'prj_paymenter_sandbox_001',
                'status' => 'paid',
                'is_test' => true,
                'order' => ['external_id' => 'paymenter_5_0', 'amount' => '25', 'currency' => 'USD'],
                'refund_summary' => ['can_refund_full' => true, 'can_refund_overpayment' => false, 'full_refund_amount' => '25'],
            ]),
            jsonResponse(200, ['items' => [], 'next_cursor' => null]),
            jsonResponse(200, [
                'invoice_id' => 'inv_hook_5',
                'project_id' => 'prj_paymenter_sandbox_001',
                'status' => 'paid',
                'is_test' => true,
                'order' => ['external_id' => 'paymenter_5_0', 'amount' => '25', 'currency' => 'USD'],
                'refund_summary' => ['can_refund_full' => true, 'can_refund_overpayment' => false, 'full_refund_amount' => '25'],
            ]),
            jsonResponse(200, ['items' => [], 'next_cursor' => null]),
        ]);
        $r4Gw = makeGateway(['mode' => 'sandbox'], $db, $r4Transport);
        $r4Gw->getSnapshotStore()->save([
            'external_order_id' => 'paymenter_5_0',
            'paymos_invoice_id' => 'inv_hook_5',
            'platform_ref' => '5',
            'amount' => '25',
            'currency' => 'USD',
            'environment' => 'sandbox',
            'project_id' => 'prj_paymenter_sandbox_001',
            'payment_url' => 'https://checkout.paymos.io/inv_hook_5',
            'transaction_id' => '0xtx_5',
            'status' => 'paid',
            'final_status' => 'paid',
            'renewal_attempt' => 0,
            'created_at' => 1700000000,
        ]);
        FilamentView::reset();
        $prevSchedule = Schedule::$events;
        $r4Gw->boot();
        Schedule::$events = $prevSchedule;
        $hookFn = FilamentView::$hooks[1]['hook'];
        $adminUser = new UserStub(1, new RoleStub(['admin.invoices.update']));
        $makeRoute = static function (?string $name, mixed $record, string $action = ''): object {
            return new class($name, $record, $action) {
                private ?string $name;
                private mixed $record;
                private string $action;
                public function __construct(?string $name, mixed $record, string $action) {
                    $this->name = $name; $this->record = $record; $this->action = $action;
                }
                public function getName(): ?string { return $this->name; }
                public function getActionName(): string { return $this->action; }
                public function parameter(string $key): mixed { return $key === 'record' ? $this->record : null; }
            };
        };

        // Non-invoice Filament resources with record=5 MUST return ''
        foreach ([
            ['filament.admin.resources.users.edit', '5', 'App\\Admin\\Resources\\UserResource\\Pages\\EditUser'],
            ['filament.admin.resources.services.edit', '5', 'App\\Admin\\Resources\\ServiceResource\\Pages\\EditService'],
            ['filament.admin.resources.products.view', '5', 'App\\Admin\\Resources\\ProductResource\\Pages\\ViewProduct'],
            ['filament.admin.resources.tickets.edit', '5', 'App\\Admin\\Resources\\TicketResource\\Pages\\EditTicket'],
            ['', '5', ''],
            ['filament.admin.resources.invoices.edit', (object) ['id' => 5], ''],
        ] as [$rName, $rec, $act]) {
            \PaymosTestGlobalState::$currentRequest = new Request('', [], $adminUser, 'tok', [], 'https://billing.example.com', $makeRoute($rName, $rec, $act));
            assertSame('', (string) $hookFn(), "R4: Non-Invoice route '{$rName}' MUST NOT render Invoice #5 refund panel.");
        }

        // Real InvoiceResource edit route (scalar '5') and Invoice object record MUST render the refunds panel
        \PaymosTestGlobalState::$currentRequest = new Request('', [], $adminUser, 'tok', [], 'https://billing.example.com', $makeRoute('filament.admin.resources.invoices.edit', '5', 'App\\Admin\\Resources\\InvoiceResource\\Pages\\EditInvoice'));
        $renderedByRoute = (string) $hookFn();
        assertTrue(str_contains($renderedByRoute, 'paymos-refunds-panel'), 'InvoiceResource edit route must render refunds panel.');

        \PaymosTestGlobalState::$currentRequest = new Request('', [], $adminUser, 'tok', [], 'https://billing.example.com', $makeRoute('filament.admin.resources.invoices.view', $inv5, 'App\\Admin\\Resources\\InvoiceResource\\Pages\\ViewInvoice'));
        $renderedByModel = (string) $hookFn();
        assertTrue(str_contains($renderedByModel, 'paymos-refunds-panel'), 'Invoice model record must render refunds panel.');
        \PaymosTestGlobalState::$currentRequest = null;
        assertSame(1, count(Schedule::$events), 'boot() must register scheduled reconciliation.');
        assertSame('everyTenMinutes', Schedule::$events[0]->frequency, 'Schedule must run every 10 minutes.');
        assertTrue(Schedule::$events[0]->withoutOverlapping, 'Schedule must enable withoutOverlapping().');

        // getConfig(): Paymenter array spec (type=placeholder, NEVER raw Placeholder object which breaks ExtensionHelper::getConfigAsInputs)
        $fields = $gateway->getConfig();
        assertSame(2, count($fields), 'getConfig() must expose exactly 2 items (Connect placeholder, mode).');
        assertTrue(is_array($fields[0]), 'First config item must be a Paymenter array spec compatible with ExtensionHelper::getConfigAsInputs().');
        assertSame('placeholder', $fields[0]['type'] ?? null, 'First config item type must be placeholder.');
        assertTrue($fields[0]['label'] instanceof \Illuminate\Support\HtmlString, 'Placeholder label must be HtmlString for FilamentInput::convert().');
        $html = (string) $fields[0]['label'];
        assertTrue(str_contains($html, 'paymos-connect-button'), 'Connect placeholder must render Connect button.');
        assertTrue(!str_contains($html, 'sk_live_'), 'HTML must never contain API secret.');
        assertTrue(!str_contains($html, 'whsec_'), 'HTML must never contain webhook secret.');

        $names = [$fields[0]['name'], $fields[1]['name']];
        assertSame(['paymos_connect', 'mode'], $names, 'Only Connect placeholder and mode may appear.');

        // Verify Extension::config() locality guard works and catches external callers
        $threw = false;
        try {
            ExternalConfigCaller::readFromOutside($gateway, 'mode');
        } catch (\LogicException $e) {
            $threw = true;
        }
        assertTrue($threw, 'External class calling $gateway->config() must throw LogicException.');
        assertTrue($gateway->canUseGateway('10.00', 'USD', 'invoice'), 'Paymos::canUseGateway() must succeed via internal readRawConfig().');
    }

    // ── 2. CredentialStore AesGcmEnvelope & strict validation ─────────────────
    function testCredentialStoreEncryptionAndValidation(): void
    {
        resetGlobals();
        $db = new InMemoryDbDriver();
        $now = 1700000000;
        $store = new CredentialStore($db, static fn (): string => appKeyFixture(), static function () use (&$now): int {
            return $now;
        });

        assertSame([], $store->loadCredentials(), 'Empty store must return [].');
        $store->saveCredentials(connectedEnvironments(true));

        // Stored DB value must be encrypted (not plaintext secrets)
        $rawRow = $db->selectOne(CredentialStore::TABLE, ['setting_key' => 'credentials_v1']);
        assertTrue(is_array($rawRow), 'Credentials envelope must be stored.');
        assertTrue(!str_contains((string) $rawRow['setting_value'], 'sk_live_paymenter_secret_001'), 'API secret must be encrypted at rest.');
        assertTrue(!str_contains((string) $rawRow['setting_value'], 'whsec_paymenter_live_001'), 'Webhook secret must be encrypted at rest.');

        $loaded = $store->loadCredentials();
        assertSame('prj_paymenter_live_001', $loaded['live']['project_id'], 'Live project_id must decrypt cleanly.');
        assertSame('prj_paymenter_sandbox_001', $loaded['sandbox']['project_id'], 'Sandbox project_id must decrypt cleanly.');

        $refundCfg = $store->refundConfig('live');
        assertSame(['invoice_refunds_v1'], $refundCfg['capabilities'], 'Capability invoice_refunds_v1 must load.');
        assertSame(1, $refundCfg['refund_contract_version'], 'refund_contract_version must be 1.');
        assertSame(true, $refundCfg['refunds_enabled'], 'refunds_enabled must be true.');

        // Missing app.key fails closed
        $noKeyStore = new CredentialStore($db, static fn (): string => '');
        $threwNoKey = false;
        try {
            $noKeyStore->loadCredentials();
        } catch (\RuntimeException $e) {
            $threwNoKey = true;
        }
        assertTrue($threwNoKey, 'Missing app.key must fail closed.');

        // Wrong app.key fails closed (AEAD tag verification)
        $wrongKeyStore = new CredentialStore($db, static fn (): string => 'base64:' . base64_encode(str_repeat('Z', 32)));
        $threwWrongKey = false;
        try {
            $wrongKeyStore->loadCredentials();
        } catch (\RuntimeException $e) {
            $threwWrongKey = true;
        }
        assertTrue($threwWrongKey, 'Wrong app.key must fail AEAD decryption.');

        // Reject invalid project_id (no prj_ prefix) and untrusted base_url and payout key rk_
        foreach ([
            'missing prj_' => ['project_id' => 'invalid_project'],
            'untrusted base_url' => ['base_url' => 'https://evil.example.com'],
            'payout key rk_' => ['api_key' => 'rk_live_payout_not_allowed'],
            'http base_url' => ['base_url' => 'http://api.paymos.io'],
        ] as $label => $override) {
            $bad = connectedEnvironments();
            $bad['live'] = array_merge($bad['live'], $override);
            $rejected = false;
            try {
                $store->saveCredentials($bad);
            } catch (\InvalidArgumentException $e) {
                $rejected = true;
            }
            assertTrue($rejected, 'CredentialStore must reject ' . $label);
        }

        // Device state auto-expires cleanly
        $store->saveState(['device_code' => 'dev_secret_123', 'expires_in' => 60]);
        assertSame('dev_secret_123', $store->loadState()['device_code'], 'Active device state must load.');
        $now += 61;
        assertSame([], $store->loadState(), 'Expired device state must auto-clear and return [].');
    }

    // ── 3. One-Click Connect flow & strict HTTP 403 admin authorization ───────
    function testConnectFlowAndAdminAuthorization403(): void
    {
        resetGlobals();
        $db = new InMemoryDbDriver();
        $transport = new MockTransport([
            jsonResponse(200, [
                'device_code' => 'dc_test_abc',
                'user_code' => 'ABCD-1234',
                'verification_uri_complete' => 'https://app.paymos.io/connect/approve?code=ABCD-1234',
                'expires_in' => 600,
                'interval' => 5,
            ]),
            jsonResponse(400, ['error' => 'authorization_pending']),
            jsonResponse(200, [
                'paymos_config' => [
                    'plugin' => 'paymenter',
                    'source_url' => 'https://billing.example.com',
                    'environments' => connectedEnvironments(true),
                ],
            ]),
        ]);

        $gateway = makeGateway(['mode' => 'sandbox'], $db, $transport, null, false);

        // CRITICAL SECURITY: Unauthenticated user -> 403 (0 HTTP calls)
        $unauthResp = $gateway->connectStart(new Request('{}', ['X-CSRF-TOKEN' => 'tok'], null, 'tok'));
        assertSame(403, $unauthResp['status'], 'Unauthenticated user must get HTTP 403 on connectStart.');

        // CRITICAL SECURITY: Regular authenticated customer (role = null) -> 403 on ALL Connect & Refund routes!
        $customer = new UserStub(501, null);
        $custRole = new UserStub(502, new RoleStub(['client.invoices.view']));
        foreach ([$customer, $custRole] as $regularUser) {
            $req = new Request(
                json_encode(['invoice_id' => '10', 'mode' => 'full', 'request_token' => RefundIntentStore::uuid()]),
                ['X-CSRF-TOKEN' => 'tok'],
                $regularUser,
                'tok'
            );
            assertSame(403, $gateway->connectStart($req)['status'], 'Customer must get 403 on connectStart.');
            assertSame(403, $gateway->connectPoll($req)['status'], 'Customer must get 403 on connectPoll.');
            assertSame(403, $gateway->refundPanel($req, '10')['status'], 'Customer must get 403 on refundPanel.');
            assertSame(403, $gateway->refundSubmit($req)['status'], 'Customer must get 403 on refundSubmit.');
            assertSame(403, $gateway->refundCheck($req)['status'], 'Customer must get 403 on refundCheck.');
        }

        // Wrong admin permission (invoice admin hitting Connect, gateway admin hitting Refunds) -> 403
        $invoiceOnlyAdmin = new UserStub(2, new RoleStub(['admin.invoices.update']));
        $gatewayOnlyAdmin = new UserStub(3, new RoleStub(['admin.gateways.update']));
        assertSame(
            403,
            $gateway->connectStart(new Request('{}', ['X-CSRF-TOKEN' => 'tok'], $invoiceOnlyAdmin, 'tok'))['status'],
            'Invoice-only admin must get 403 on Connect routes.'
        );
        assertSame(
            403,
            $gateway->refundSubmit(new Request('{}', ['X-CSRF-TOKEN' => 'tok'], $gatewayOnlyAdmin, 'tok'))['status'],
            'Gateway-only admin must get 403 on Refund routes.'
        );

        // Bad CSRF token -> 419 before any network call
        assertSame(
            419,
            $gateway->connectStart(new Request('{}', ['X-CSRF-TOKEN' => 'wrong'], $gatewayOnlyAdmin, 'expected_tok'))['status'],
            'Mismatched CSRF token must be rejected with HTTP 419.'
        );
        assertSame(0, count($transport->requests()), 'Zero network calls may be sent for unauthorized or bad-CSRF requests.');

        // Authorized admin over plain HTTP source URL -> 400 (0 network calls)
        $gateway->setSourceUrlOverride('http://billing.example.com');
        $httpResp = $gateway->connectStart(new Request('{}', ['X-CSRF-TOKEN' => 'tok'], $gatewayOnlyAdmin, 'tok'));
        assertSame(400, $httpResp['status'], 'Non-HTTPS Paymenter URL must be rejected.');
        assertSame(0, count($transport->requests()), 'Zero network calls may be sent for non-HTTPS URL.');
        $gateway->setSourceUrlOverride('https://billing.example.com');

        // Authorized admin happy path (role->hasPermission('admin.gateways.update'))
        $startResp = $gateway->connectStart(new Request(
            json_encode(['return_url' => 'https://billing.example.com/admin/gateways']),
            ['X-CSRF-TOKEN' => 'tok'],
            $gatewayOnlyAdmin,
            'tok'
        ));
        assertSame(200, $startResp['status'], 'Authorized admin connectStart must succeed.');
        assertSame('ABCD-1234', $startResp['body']['user_code'], 'user_code must be returned.');
        assertTrue(!isset($startResp['body']['device_code']), 'device_code must never be exposed to browser.');

        $pendingResp = $gateway->connectPoll(new Request('{}', ['X-CSRF-TOKEN' => 'tok'], $gatewayOnlyAdmin, 'tok'));
        assertSame(200, $pendingResp['status'], 'Pending poll must return 200.');
        assertSame('authorization_pending', $pendingResp['body']['status'], 'Pending status must pass through.');

        $doneResp = $gateway->connectPoll(new Request('{}', ['X-CSRF-TOKEN' => 'tok'], $gatewayOnlyAdmin, 'tok'));
        assertSame(200, $doneResp['status'], 'Approved poll must return 200.');
        assertSame('connected', $doneResp['body']['status'], 'Approved poll must return connected.');
        assertSame([], $gateway->getCredentialStore()->loadState(), 'Device state must be cleared after connect.');
        assertSame('prj_paymenter_live_001', $gateway->getCredentialStore()->loadCredentials()['live']['project_id'], 'Live credentials must be saved.');
        assertSame('prj_paymenter_sandbox_001', $gateway->getCredentialStore()->loadCredentials()['sandbox']['project_id'], 'Sandbox credentials must be saved.');

        // Mismatched plugin / source_url binding must reject and NOT overwrite credentials
        $mismatchDb = new InMemoryDbDriver();
        $mismatchTransport = new MockTransport([
            jsonResponse(200, [
                'device_code' => 'dc_mismatch',
                'user_code' => 'MISM-0001',
                'verification_uri_complete' => 'https://app.paymos.io/connect/approve?code=MISM-0001',
                'expires_in' => 600,
                'interval' => 5,
            ]),
            jsonResponse(200, [
                'paymos_config' => [
                    'plugin' => 'whmcs',
                    'source_url' => 'https://billing.example.com',
                    'environments' => connectedEnvironments(true),
                ],
            ]),
        ]);
        $mismatchGateway = makeGateway(['mode' => 'sandbox'], $mismatchDb, $mismatchTransport, null, false);
        assertSame(200, $mismatchGateway->connectStart(new Request('{}', ['X-CSRF-TOKEN' => 't'], $gatewayOnlyAdmin, 't'))['status'], 'Mismatch start ok.');
        $badPoll = $mismatchGateway->connectPoll(new Request('{}', ['X-CSRF-TOKEN' => 't'], $gatewayOnlyAdmin, 't'));
        assertSame(400, $badPoll['status'], 'Mismatched plugin slug must be rejected with 400.');
        assertSame([], $mismatchGateway->getCredentialStore()->loadCredentials(), 'Mismatched response must NOT save credentials.');

        // Also verify Gate::allows fallback for admin user without explicit role object
        Gate::$resolver = static fn (?object $user, string $ability, mixed $model): bool =>
            $user !== null && $user->id === 999 && $ability === 'update' && $model === GatewayModel::class;
        $gateAdmin = new UserStub(999, null);
        $gateCustomer = new UserStub(1000, null);
        assertSame(403, $mismatchGateway->connectPoll(new Request('{}', ['X-CSRF-TOKEN' => 't'], $gateCustomer, 't'))['status'], 'Non-admin denied by Gate must get 403.');
        // Gate-allowed admin passes auth (hits 400 because no active device state, not 403)
        assertSame(400, $mismatchGateway->connectPoll(new Request('{}', ['X-CSRF-TOKEN' => 't'], $gateAdmin, 't'))['status'], 'Gate-allowed admin must pass 403 auth gate.');
    }

    // ── 4. Checkout: STATUS_CREATING recovery, remaining priority, products[], replacement, RFC 9457 ─
    function testCheckoutLifecycleAndSafeApiProblems(): void
    {
        resetGlobals();
        $now = 1700100000;
        $clock = static function () use (&$now): int {
            return $now;
        };

        $transport = new MockTransport([
            // 1) Initial create with products[] and $invoice->remaining priority
            jsonResponse(201, [
                'invoice_id' => 'inv_checkout_001',
                'payment_url' => 'https://checkout.paymos.io/inv_checkout_001',
                'status' => 'awaiting_client',
                'expires_at' => $now + 1800,
            ]),
            // 2) Live GET check on reuse -> still open
            jsonResponse(200, [
                'invoice_id' => 'inv_checkout_001',
                'status' => 'awaiting_client',
                'expires_at' => $now + 1800,
            ]),
            // 3) Amount changed -> InvoiceReplacement::close() cancels old invoice
            jsonResponse(200, [
                'invoice_id' => 'inv_checkout_001',
                'status' => 'cancelled',
            ]),
            // 4) Replacement create with renew_count = 1
            jsonResponse(201, [
                'invoice_id' => 'inv_checkout_002',
                'payment_url' => 'https://checkout.paymos.io/inv_checkout_002',
                'status' => 'awaiting_client',
                'expires_at' => $now + 1800,
            ]),
            // 5) Amount changed again, cancel returns 409 and GET says awaiting_payment -> BLOCKED!
            jsonResponse(409, [
                'type' => 'https://paymos.io/docs/errors/codes#invoice_cannot_be_cancelled',
                'title' => 'Conflict',
                'status' => 409,
                'detail' => 'Invoice cannot be cancelled once a network is selected.',
                'code' => 'invoice_cannot_be_cancelled',
            ]),
            jsonResponse(200, [
                'invoice_id' => 'inv_checkout_002',
                'status' => 'awaiting_payment',
            ]),
        ]);

        $db = new InMemoryDbDriver();
        $gateway = makeGateway(['mode' => 'live'], $db, $transport, $clock);

        $invoice = new Invoice(
            101,
            '60.00',
            'USD',
            'pending',
            42,
            null,
            [
                new InvoiceItem('VPS Starter Monthly', '35.00', 1),
                new InvoiceItem('Dedicated IPv4', '14.90', 1),
            ]
        );
        // Partially credited invoice: remaining is 49.90 while total is 60.00
        $invoice->remaining = '49.90';

        $url = $gateway->pay($invoice, '60.00');
        assertSame('https://checkout.paymos.io/inv_checkout_001', $url, 'Checkout must return hosted payment_url.');

        $req1Body = json_decode($transport->requests()[0]['body'], true);
        assertSame('49.9', $req1Body['amount'], 'Checkout must prioritize $invoice->remaining and normalize decimal.');
        assertSame('USD', $req1Body['currency'], 'Currency must match invoice.');
        assertSame('prj_paymenter_live_001', $req1Body['project_id'], 'Live project_id must be sent.');
        assertSame('paymenter_101_0', $req1Body['external_order_id'], 'Deterministic external_order_id must be sent.');
        assertSame('42', $req1Body['client_id'], 'Native user_id must be sent as client_id.');
        assertTrue(!isset($req1Body['merchant_id']), 'merchant_id must NEVER be sent.');
        assertTrue(!isset($req1Body['lifetime']) && !isset($req1Body['ttl']), 'No TTL/lifetime field may be sent.');
        assertSame(2, count($req1Body['products']), 'Valid line items must be sent in products[].');
        assertSame('VPS Starter Monthly', $req1Body['products'][0]['title'], 'First product title must match.');
        assertSame('35', $req1Body['products'][0]['unit_amount'], 'First product unit_amount must normalize.');

        // Reuse existing invoice when nothing changed
        $reusedUrl = $gateway->pay($invoice, '49.90');
        assertSame('https://checkout.paymos.io/inv_checkout_001', $reusedUrl, 'Matching open invoice must be reused.');

        // Change amount -> closes old invoice via InvoiceReplacement, creates paymenter_101_1
        $invoice->remaining = '55.00';
        $replacedUrl = $gateway->pay($invoice, '55.00');
        assertSame('https://checkout.paymos.io/inv_checkout_002', $replacedUrl, 'Replacement must succeed after cancel.');
        $req4Body = json_decode($transport->requests()[3]['body'], true);
        assertSame('paymenter_101_1', $req4Body['external_order_id'], 'Replacement must bump renewal attempt.');

        // Change amount while inv_checkout_002 is awaiting_payment -> fail-closed block!
        $invoice->remaining = '70.00';
        $blocked = $gateway->pay($invoice, '70.00');
        assertTrue($blocked instanceof \Illuminate\Support\HtmlString, 'Replacing an awaiting_payment invoice must fail closed.');
        assertTrue(
            str_contains((string) $blocked, htmlspecialchars(Translation::text('replacement_blocked', 'en'), ENT_QUOTES, 'UTF-8')),
            'Blocked replacement must show localized replacement_blocked copy.'
        );

        // Crash recovery: pre-seed STATUS_CREATING intent -> replays EXACT same payload without new external_order_id
        $crashDb = new InMemoryDbDriver();
        $crashTransport = new MockTransport([
            jsonResponse(201, [
                'invoice_id' => 'inv_recovered_001',
                'payment_url' => 'https://checkout.paymos.io/inv_recovered_001',
                'status' => 'awaiting_client',
            ]),
        ]);
        $crashGateway = makeGateway(['mode' => 'live'], $crashDb, $crashTransport, $clock);
        $crashGateway->getSnapshotStore()->save([
            'external_order_id' => 'paymenter_202_0',
            'paymos_invoice_id' => 'pending:paymenter_202_0',
            'platform_ref' => '202',
            'client_id' => '77',
            'amount' => '25',
            'currency' => 'USD',
            'environment' => 'live',
            'project_id' => 'prj_paymenter_live_001',
            'payment_url' => '',
            'status' => 'creating',
            'renewal_attempt' => 0,
        ]);
        $inv202 = new Invoice(202, '25.00', 'USD', 'pending', 77, null, [new InvoiceItem('Game Server', '25.00', 1)]);
        $recoveredUrl = $crashGateway->pay($inv202, '25.00');
        assertSame('https://checkout.paymos.io/inv_recovered_001', $recoveredUrl, 'Pending STATUS_CREATING intent must recover cleanly.');
        $recoverReq = json_decode($crashTransport->requests()[0]['body'], true);
        assertSame('paymenter_202_0', $recoverReq['external_order_id'], 'Recovery must replay exact external_order_id.');
        assertSame('25', $recoverReq['amount'], 'Recovery must replay exact amount.');

        // paid_late_noted guard blocks minting new invoice
        $crashGateway->getSnapshotStore()->markPaidLateNoted('paymenter_202_0', 'evt_late_1');
        $paidLateBlocked = $crashGateway->pay($inv202, '25.00');
        assertTrue($paidLateBlocked instanceof \Illuminate\Support\HtmlString, 'paid_late_noted snapshot must block checkout.');
        assertTrue(
            str_contains((string) $paidLateBlocked, htmlspecialchars(Translation::text('replacement_blocked', 'en'), ENT_QUOTES, 'UTF-8')),
            'paid_late_noted must block new invoice.'
        );

        // RFC 9457 application/problem+json (400/409/429) surfaces safe message without secrets
        $errTransport = new MockTransport([
            jsonResponse(400, [
                'type' => 'https://paymos.io/docs/errors/codes#unsupported_currency',
                'title' => 'Bad Request',
                'status' => 400,
                'detail' => 'Currency XYZ is not supported for this project.',
                'code' => 'unsupported_currency',
                'field' => 'currency',
            ], ['content-type' => 'application/problem+json']),
        ]);
        $errDb = new InMemoryDbDriver();
        $errGateway = makeGateway(['mode' => 'live'], $errDb, $errTransport, $clock);
        $errInv = new Invoice(303, '15.00', 'XYZ', 'pending', 88);
        $errHtml = $errGateway->pay($errInv, '15.00');
        assertTrue($errHtml instanceof \Illuminate\Support\HtmlString, 'RFC 9457 error must reach the buyer without marking invoice paid.');
        assertTrue(str_contains((string) $errHtml, 'Currency XYZ is not supported'), 'RFC 9457 detail must surface safely.');
        assertTrue(!str_contains((string) $errHtml, 'sk_live_'), 'Secret must never leak in API error message.');
        assertSame('pending', $errInv->status, 'Failed checkout must never mark invoice paid.');

        // RFC 9457 409 Conflict & 429 RateLimit + non-English (ru) localized fallback without leaking secrets
        $err409Transport = new MockTransport([
            jsonResponse(409, [
                'type' => 'https://paymos.io/docs/errors/codes#idempotency_conflict',
                'title' => 'Conflict',
                'status' => 409,
                'detail' => 'Conflicting invoice parameters for sk_live_paymenter_secret_001.',
                'code' => 'idempotency_conflict',
            ], ['content-type' => 'application/problem+json']),
            jsonResponse(429, [
                'type' => 'https://paymos.io/docs/errors/codes#rate_limited',
                'title' => 'Too Many Requests',
                'status' => 429,
                'detail' => 'Rate limit exceeded.',
                'code' => 'rate_limited',
            ], ['content-type' => 'application/problem+json', 'retry-after' => '0']),
        ]);
        $errRuDb = new InMemoryDbDriver();
        $errRuGw = makeGateway(['mode' => 'live'], $errRuDb, $err409Transport, $clock);
        $errRuGw->setLocaleOverride('ru');
        $ruHtml = $errRuGw->pay(new Invoice(304, '15.00', 'USD', 'pending', 'user@example.com'), '15.00');
        assertTrue($ruHtml instanceof \Illuminate\Support\HtmlString, '409 Conflict must show a safe localized error.');
        assertTrue(
            str_contains((string) $ruHtml, htmlspecialchars(Translation::text('payment_cannot_be_used', 'ru'), ENT_QUOTES, 'UTF-8')),
            'Non-English locale must show localized fallback on API error.'
        );
        assertTrue(!str_contains((string) $ruHtml, 'sk_live_'), 'Secret must never appear in error message.');

        // products[] amount-only fallback (>50 items), zero-price line kept as a product & email stripped from client_id
        $fallbackTransport = new MockTransport([
            jsonResponse(201, ['invoice_id' => 'inv_fb_1', 'payment_url' => 'https://checkout.paymos.io/inv_fb_1', 'status' => 'awaiting_client']),
            jsonResponse(201, ['invoice_id' => 'inv_fb_2', 'payment_url' => 'https://checkout.paymos.io/inv_fb_2', 'status' => 'awaiting_client']),
        ]);
        $fbDb = new InMemoryDbDriver();
        $fbGw = makeGateway(['mode' => 'live'], $fbDb, $fallbackTransport, $clock);
        $tooManyItems = [];
        for ($i = 1; $i <= 51; $i++) {
            $tooManyItems[] = new InvoiceItem('Item ' . $i, '1.00', 1);
        }
        $fbGw->pay(new Invoice(305, '51.00', 'USD', 'pending', 'buyer@example.com', null, $tooManyItems), '51.00');
        $fbReq1 = json_decode($fallbackTransport->requests()[0]['body'], true);
        assertTrue(!isset($fbReq1['products']), 'More than 50 line items must fall back to amount-only.');
        assertTrue(!isset($fbReq1['client_id']), 'Email address must NEVER be sent as client_id.');

        $fbGw->pay(new Invoice(306, '10.00', 'USD', 'pending', 99, null, [new InvoiceItem('Free item', '0.00', 1)]), '10.00');
        $fbReq2 = json_decode($fallbackTransport->requests()[1]['body'], true);
        assertSame('0', $fbReq2['products'][0]['unit_amount'] ?? null, 'A zero-price line item is a valid product (unit_amount 0).');
        assertSame('99', $fbReq2['client_id'], 'Numeric user_id must be sent as client_id.');
    }

    // ── 5. Webhooks: Multi-env, dual-v1, 200 vs 409 dedup, reverse verify, AmountGuard, rollback, paid_late ─
    function testWebhookSecurityGuardsAndDedup(): void
    {
        resetGlobals();
        $now = 1700200000;
        $clock = static function () use (&$now): int {
            return $now;
        };

        $db = new InMemoryDbDriver();
        $invoice = new Invoice(401, '49.90', 'USD', 'pending', 42);
        Invoice::put($invoice);

        $liveInvoiceApiPayload = [
            'invoice_id' => 'inv_wh_401',
            'project_id' => 'prj_paymenter_live_001',
            'status' => 'paid',
            'is_test' => false,
            'order' => ['external_id' => 'paymenter_401_0', 'amount' => '49.9', 'currency' => 'USD'],
            'payment' => [
                'transfers' => [
                    ['status' => 'confirmed', 'tx_hash' => '0xconfirmed_hash_401'],
                ],
            ],
        ];

        $transport = new MockTransport([
            jsonResponse(200, $liveInvoiceApiPayload), // reverse verify for paid
            jsonResponse(200, array_merge($liveInvoiceApiPayload, ['status' => 'paid_over'])), // second paid_over (ignored)
        ]);

        $gateway = makeGateway(['mode' => 'live'], $db, $transport, $clock);
        $gateway->getSnapshotStore()->save([
            'external_order_id' => 'paymenter_401_0',
            'paymos_invoice_id' => 'inv_wh_401',
            'platform_ref' => '401',
            'amount' => '49.9',
            'currency' => 'USD',
            'environment' => 'live',
            'project_id' => 'prj_paymenter_live_001',
            'payment_url' => 'https://checkout.paymos.io/inv_wh_401',
            'status' => 'awaiting_client',
            'renewal_attempt' => 0,
            'created_at' => $now,
        ]);

        $rawPaid = json_encode([
            'event_id' => 'evt_paid_401',
            'event_type' => 'invoice.paid',
            'version' => 1,
            'occurred_at' => $now,
            'data' => $liveInvoiceApiPayload,
        ], JSON_UNESCAPED_SLASHES);

        // Forged signature -> 401
        $forged = $gateway->webhook(new Request($rawPaid, ['X-Webhook-Signature' => 't=' . $now . ',v1=deadbeef']));
        assertSame(401, $forged['status'], 'Forged signature must return HTTP 401.');

        // Stale signature (>300s skew) -> 401
        $staleSig = signWebhook('whsec_paymenter_live_001', $now - 301, $rawPaid);
        $stale = $gateway->webhook(new Request($rawPaid, ['X-Webhook-Signature' => $staleSig]));
        assertSame(401, $stale['status'], 'Stale signature (>300s) must return HTTP 401.');

        // Concurrent in-flight delivery -> 409 Conflict (simulated by pre-reserving processing row)
        $otherWorkerStore = new PdoEventStore($db, $clock);
        assertTrue($otherWorkerStore->remember('evt_paid_401', 604800), 'Worker 1 reserves event.');
        $dualSig = signWebhook('whsec_paymenter_live_001', $now, $rawPaid, '0000oldrotatedsecret');
        $inFlight = $gateway->webhook(new Request($rawPaid, ['x-webhook-signature' => $dualSig]));
        assertSame(409, $inFlight['status'], 'Concurrent in-flight delivery must return HTTP 409 Conflict.');
        assertSame(0, count(ExtensionHelper::$payments), 'In-flight 409 must not credit payment.');
        $otherWorkerStore->release('evt_paid_401');

        // Valid dual-v1 webhook -> 200 + ExtensionHelper::addPayment() with confirmed tx_hash
        $ok = $gateway->webhook(new Request($rawPaid, ['x-webhook-signature' => $dualSig]));
        assertSame(200, $ok['status'], 'Valid dual-v1 webhook must return HTTP 200.');
        assertSame(1, count(ExtensionHelper::$payments), 'Payment must be credited once.');
        assertSame('0xconfirmed_hash_401', ExtensionHelper::$payments[0]['transaction_id'], 'Confirmed tx_hash must be recorded.');
        assertSame('paid', $invoice->status, 'Paymenter invoice must become paid.');

        // Committed duplicate delivery -> 200 without double credit
        $dup = $gateway->webhook(new Request($rawPaid, ['X-Webhook-Signature' => $dualSig]));
        assertSame(200, $dup['status'], 'Committed duplicate must return HTTP 200.');
        assertSame(true, $dup['body']['duplicate'] ?? false, 'Duplicate response must indicate duplicate.');
        assertSame(1, count(ExtensionHelper::$payments), 'Duplicate must NOT double-credit.');

        // Roll-back guard: late invoice.cancelled after paid -> 200 ignored, invoice stays paid!
        $rawCancel = json_encode([
            'event_id' => 'evt_late_cancel_401',
            'event_type' => 'invoice.cancelled',
            'version' => 1,
            'occurred_at' => $now + 5,
            'data' => array_merge($liveInvoiceApiPayload, ['status' => 'cancelled']),
        ], JSON_UNESCAPED_SLASHES);
        $cancelSig = signWebhook('whsec_paymenter_live_001', $now, $rawCancel);
        $cancelResp = $gateway->webhook(new Request($rawCancel, ['X-Webhook-Signature' => $cancelSig]));
        assertSame(200, $cancelResp['status'], 'Stale cancel after paid must be ignored cleanly.');
        assertSame('paid', $invoice->status, 'Paid invoice must NEVER be downgraded.');

        // AmountGuard mismatch -> manual_review, release lock, HTTP 400, 0 payments
        $inv402 = new Invoice(402, '99.00', 'USD', 'pending', 42); // tampered from 50.00 to 99.00
        Invoice::put($inv402);
        $mismatchApi = [
            'invoice_id' => 'inv_wh_402',
            'project_id' => 'prj_paymenter_sandbox_001',
            'status' => 'paid',
            'is_test' => true,
            'order' => ['external_id' => 'paymenter_402_0', 'amount' => '50', 'currency' => 'USD'],
        ];
        $mismatchTransport = new MockTransport([jsonResponse(200, $mismatchApi)]);
        $mismatchGw = makeGateway(['mode' => 'sandbox'], $db, $mismatchTransport, $clock);
        $mismatchGw->getSnapshotStore()->save([
            'external_order_id' => 'paymenter_402_0',
            'paymos_invoice_id' => 'inv_wh_402',
            'platform_ref' => '402',
            'amount' => '50',
            'currency' => 'USD',
            'environment' => 'sandbox',
            'project_id' => 'prj_paymenter_sandbox_001',
            'payment_url' => 'https://checkout.paymos.io/inv_wh_402',
            'status' => 'awaiting_client',
            'renewal_attempt' => 0,
            'created_at' => $now,
        ]);
        $raw402 = json_encode([
            'event_id' => 'evt_mismatch_402',
            'event_type' => 'invoice.paid',
            'version' => 1,
            'occurred_at' => $now,
            'data' => $mismatchApi,
        ], JSON_UNESCAPED_SLASHES);
        $sig402 = signWebhook('whsec_paymenter_sandbox_001', $now, $raw402);
        $mismatchResp = $mismatchGw->webhook(new Request($raw402, ['X-Webhook-Signature' => $sig402]));
        assertSame(400, $mismatchResp['status'], 'AmountGuard mismatch must return HTTP 400.');
        assertSame('pending', $inv402->status, 'Mismatched invoice must stay pending.');
        assertSame(false, (new PdoEventStore($db, $clock))->isCommitted('evt_mismatch_402'), 'Failed mismatch event must release reservation.');

        // invoice.paid_late -> note-only + paid_late_noted, NEVER credits!
        $inv403 = new Invoice(403, '30.00', 'USD', 'pending', 42);
        Invoice::put($inv403);
        $paidLateApi = [
            'invoice_id' => 'inv_wh_403',
            'project_id' => 'prj_paymenter_live_001',
            'status' => 'expired',
            'paid_late_at' => $now,
            'is_test' => false,
            'order' => ['external_id' => 'paymenter_403_0', 'amount' => '30', 'currency' => 'USD'],
        ];
        $lateTransport = new MockTransport([jsonResponse(200, $paidLateApi)]);
        $lateGw = makeGateway(['mode' => 'live'], $db, $lateTransport, $clock);
        $lateGw->getSnapshotStore()->save([
            'external_order_id' => 'paymenter_403_0',
            'paymos_invoice_id' => 'inv_wh_403',
            'platform_ref' => '403',
            'amount' => '30',
            'currency' => 'USD',
            'environment' => 'live',
            'project_id' => 'prj_paymenter_live_001',
            'payment_url' => 'https://checkout.paymos.io/inv_wh_403',
            'status' => 'expired',
            'renewal_attempt' => 0,
            'created_at' => $now,
        ]);
        $rawLate = json_encode([
            'event_id' => 'evt_paid_late_403',
            'event_type' => 'invoice.paid_late',
            'version' => 1,
            'occurred_at' => $now,
            'data' => $paidLateApi,
        ], JSON_UNESCAPED_SLASHES);
        $lateSig = signWebhook('whsec_paymenter_live_001', $now, $rawLate);
        $lateResp = $lateGw->webhook(new Request($rawLate, ['X-Webhook-Signature' => $lateSig]));
        assertSame(200, $lateResp['status'], 'invoice.paid_late must return HTTP 200.');
        assertSame('pending', $inv403->status, 'invoice.paid_late must NOT mark invoice paid.');
        assertSame(1, count($lateGw->getRecordedNotes()), 'invoice.paid_late must record a manual review note.');
        $snap403 = $lateGw->getSnapshotStore()->findByExternalOrderId('paymenter_403_0');
        assertSame('evt_paid_late_403', $snap403['paid_late_noted'], 'paid_late_noted must be persisted.');

        // Failed ExtensionHelper::addPayment() releases dedup reservation so retry succeeds
        $inv404 = new Invoice(404, '12.50', 'USD', 'pending', 42);
        Invoice::put($inv404);
        $retryApi = [
            'invoice_id' => 'inv_wh_404',
            'project_id' => 'prj_paymenter_live_001',
            'status' => 'paid',
            'is_test' => false,
            'order' => ['external_id' => 'paymenter_404_0', 'amount' => '12.5', 'currency' => 'USD'],
        ];
        $retryTransport = new MockTransport([jsonResponse(200, $retryApi), jsonResponse(200, $retryApi)]);
        $retryGw = makeGateway(['mode' => 'live'], $db, $retryTransport, $clock);
        $retryGw->getSnapshotStore()->save([
            'external_order_id' => 'paymenter_404_0',
            'paymos_invoice_id' => 'inv_wh_404',
            'platform_ref' => '404',
            'amount' => '12.5',
            'currency' => 'USD',
            'environment' => 'live',
            'project_id' => 'prj_paymenter_live_001',
            'payment_url' => 'https://checkout.paymos.io/inv_wh_404',
            'status' => 'awaiting_client',
            'renewal_attempt' => 0,
            'created_at' => $now,
        ]);
        $raw404 = json_encode([
            'event_id' => 'evt_retry_404',
            'event_type' => 'invoice.paid',
            'version' => 1,
            'occurred_at' => $now,
            'data' => $retryApi,
        ], JSON_UNESCAPED_SLASHES);
        $sig404 = signWebhook('whsec_paymenter_live_001', $now, $raw404);
        ExtensionHelper::$throwOnNextPayment = new \RuntimeException('transient db outage');
        $failResp = $retryGw->webhook(new Request($raw404, ['X-Webhook-Signature' => $sig404]));
        assertSame(400, $failResp['status'], 'Failed addPayment must not return 200.');
        assertSame(false, (new PdoEventStore($db, $clock))->isCommitted('evt_retry_404'), 'Failed addPayment must release dedup lock.');
        $okRetry = $retryGw->webhook(new Request($raw404, ['X-Webhook-Signature' => $sig404]));
        assertSame(200, $okRetry['status'], 'Retried event after release must succeed.');
        assertSame('paid', $inv404->status, 'Invoice 404 must become paid on retry.');
    }

    // ── 6. Reconciler: 24h sweep + 600s throttle ──────────────────────────────
    function testReconciler24hSweepAnd600sThrottle(): void
    {
        resetGlobals();
        $now = 1700300000;
        $clock = static function () use (&$now): int {
            return $now;
        };

        $db = new InMemoryDbDriver();
        $invRecent = new Invoice(501, '20.00', 'USD', 'pending', 10);
        $invOld = new Invoice(502, '20.00', 'USD', 'pending', 10);
        Invoice::put($invRecent);
        Invoice::put($invOld);

        $transport = new MockTransport([
            // First run: GET inv_rec_501 (paid) + RefundDiscovery sandbox/live empty pages
            jsonResponse(200, [
                'invoice_id' => 'inv_rec_501',
                'project_id' => 'prj_paymenter_live_001',
                'status' => 'paid',
                'is_test' => false,
                'order' => ['external_id' => 'paymenter_501_0', 'amount' => '20', 'currency' => 'USD'],
                'payment' => ['transfers' => [['status' => 'confirmed', 'tx_hash' => '0xrec_501']]],
            ]),
            jsonResponse(200, ['items' => [], 'next_cursor' => null]),
            jsonResponse(200, ['items' => [], 'next_cursor' => null]),
            // Throttled second run (+120s): 0 invoice GETs (only refund discovery pages)
            jsonResponse(200, ['items' => [], 'next_cursor' => null]),
            jsonResponse(200, ['items' => [], 'next_cursor' => null]),
        ]);

        $gateway = makeGateway(['mode' => 'live'], $db, $transport, $clock);
        $gateway->getSnapshotStore()->save([
            'external_order_id' => 'paymenter_501_0',
            'paymos_invoice_id' => 'inv_rec_501',
            'platform_ref' => '501',
            'amount' => '20',
            'currency' => 'USD',
            'environment' => 'live',
            'project_id' => 'prj_paymenter_live_001',
            'payment_url' => 'https://checkout.paymos.io/inv_rec_501',
            'status' => 'awaiting_client',
            'renewal_attempt' => 0,
            'created_at' => $now - 3600,
        ]);
        // Outside 24h window -> MUST NOT be polled
        $gateway->getSnapshotStore()->save([
            'external_order_id' => 'paymenter_502_0',
            'paymos_invoice_id' => 'inv_rec_502',
            'platform_ref' => '502',
            'amount' => '20',
            'currency' => 'USD',
            'environment' => 'live',
            'project_id' => 'prj_paymenter_live_001',
            'payment_url' => 'https://checkout.paymos.io/inv_rec_502',
            'status' => 'awaiting_client',
            'renewal_attempt' => 0,
            'created_at' => $now - 90000,
        ]);

        $res1 = $gateway->runScheduledReconciliation(false);
        assertSame(1, $res1['invoices'], 'Reconciler must apply missed paid invoice within 24h.');
        assertSame('paid', $invRecent->status, 'Recent invoice must be marked paid.');
        assertSame('pending', $invOld->status, 'Invoice older than 24h must not be swept.');

        // Immediate retry within 600s -> throttled!
        $now += 120;
        $res2 = $gateway->runScheduledReconciliation(false);
        assertSame(0, $res2['invoices'], 'Reconciler must respect 600-second throttle.');

        // R8: Reconciler MUST reject mismatched is_test and empty API fields
        $now += 650;
        $inv503 = new Invoice(503, '30.00', 'USD', 'pending', 10);
        $inv504 = new Invoice(504, '40.00', 'USD', 'pending', 10);
        Invoice::put($inv503);
        Invoice::put($inv504);
        $r8Transport = new MockTransport([
            // inv_rec_503: live snapshot gets sandbox is_test=true -> MUST reject
            jsonResponse(200, [
                'invoice_id' => 'inv_rec_503',
                'project_id' => 'prj_paymenter_live_001',
                'status' => 'paid',
                'is_test' => true,
                'order' => ['external_id' => 'paymenter_503_0', 'amount' => '30', 'currency' => 'USD'],
            ]),
            // inv_rec_504: empty project_id / order.amount -> MUST reject
            jsonResponse(200, [
                'invoice_id' => 'inv_rec_504',
                'project_id' => '',
                'status' => 'paid',
                'is_test' => false,
                'order' => ['external_id' => 'paymenter_504_0', 'amount' => '', 'currency' => 'USD'],
            ]),
            jsonResponse(200, ['items' => [], 'next_cursor' => null]),
            jsonResponse(200, ['items' => [], 'next_cursor' => null]),
        ]);
        $r8Gw = makeGateway(['mode' => 'live'], $db, $r8Transport, $clock);
        $r8Gw->getSnapshotStore()->save([
            'external_order_id' => 'paymenter_503_0',
            'paymos_invoice_id' => 'inv_rec_503',
            'platform_ref' => '503',
            'amount' => '30',
            'currency' => 'USD',
            'environment' => 'live',
            'project_id' => 'prj_paymenter_live_001',
            'payment_url' => 'https://checkout.paymos.io/inv_rec_503',
            'status' => 'awaiting_client',
            'renewal_attempt' => 0,
            'created_at' => $now - 60,
        ]);
        $r8Gw->getSnapshotStore()->save([
            'external_order_id' => 'paymenter_504_0',
            'paymos_invoice_id' => 'inv_rec_504',
            'platform_ref' => '504',
            'amount' => '40',
            'currency' => 'USD',
            'environment' => 'live',
            'project_id' => 'prj_paymenter_live_001',
            'payment_url' => 'https://checkout.paymos.io/inv_rec_504',
            'status' => 'awaiting_client',
            'renewal_attempt' => 0,
            'created_at' => $now - 50,
        ]);
        $res3 = $r8Gw->runScheduledReconciliation(false);
        assertSame(0, $res3['invoices'], 'R8: Mismatched is_test and empty API fields must NOT settle invoices.');
        assertSame('pending', $inv503->status, 'R8: Invoice 503 must remain pending.');
        assertSame('pending', $inv504->status, 'R8: Invoice 504 must remain pending.');
    }

    // ── 7. Refunds: async-safe nativeRefund(), full + overpayment, RefundDiscovery, rejects ─
    function testRefundsAsyncSafeProjectionDiscoveryAndRejects(): void
    {
        resetGlobals();
        $now = 1700400000;
        $clock = static function () use (&$now): int {
            return $now;
        };

        $db = new InMemoryDbDriver();
        $store = new RefundIntentStore($db, null, $clock);
        assertTrue($store instanceof RefundIntentStoreInterface, 'RefundIntentStore must implement RefundIntentStoreInterface.');
        assertTrue($store instanceof RefundCandidateStoreInterface, 'RefundIntentStore must implement RefundCandidateStoreInterface.');

        // Seed paid invoice 601 with paid transaction
        $inv601 = new Invoice(601, '49.90', 'USD', 'paid', 42);
        $inv601->remaining = '0';
        $tx601 = new InvoiceTransaction(1, 601, '0xtx_601', '49.90');
        $inv601->transactions = [$tx601];
        Invoice::put($inv601);

        $invoice601Api = [
            'invoice_id' => 'inv_ref_601',
            'project_id' => 'prj_paymenter_live_001',
            'status' => 'paid',
            'is_test' => false,
            'order' => ['external_id' => 'paymenter_601_0', 'amount' => '49.9', 'currency' => 'USD'],
            'refund_summary' => [
                'can_refund_full' => true,
                'can_refund_overpayment' => false,
                'full_refund_amount' => '49.9',
                'overpayment_refund_amount' => null,
            ],
        ];

        $pendingRefundWire = static fn (string $extId): array => [
            'withdrawal_id' => 'wd_ref_601',
            'invoice_id' => 'inv_ref_601',
            'project_id' => 'prj_paymenter_live_001',
            'mode' => 'full',
            'external_order_id' => $extId,
            'status' => 'created',
            'amount' => '49.9',
            'currency' => 'USDT',
            'network' => 'TRON',
            'first_sender' => 'TFirstSenderWallet111111111111111111',
            'is_test' => false,
        ];

        $completedRefundWire = static fn (string $extId): array => array_merge(
            $pendingRefundWire($extId),
            ['status' => 'completed']
        );

        // Dynamic MockTransport queue built step-by-step: first initiate pending refund via native ExtensionHelper::refund()
        $capturedExtId = '';
        $step = 0;
        $dynamicTransport = new class($step, $capturedExtId, $invoice601Api, $pendingRefundWire, $completedRefundWire) implements \Paymos\Http\TransportInterface {
            public int $postRefundCalls = 0;
            public array $requests = [];
            private int $step;
            private string $extId;
            private array $invApi;
            private $pendingWire;
            private $completedWire;
            public bool $completeNow = false;

            public function __construct(&$step, &$extId, array $invApi, callable $pendingWire, callable $completedWire)
            {
                $this->step = &$step;
                $this->extId = &$extId;
                $this->invApi = $invApi;
                $this->pendingWire = $pendingWire;
                $this->completedWire = $completedWire;
            }

            public function request($method, $url, array $headers, $body, $timeoutSeconds): HttpResponse
            {
                $this->requests[] = ['method' => $method, 'url' => $url, 'body' => $body];
                $path = (string) parse_url($url, PHP_URL_PATH);

                if ($method === 'POST' && $path === '/v1/refunds') {
                    $this->postRefundCalls++;
                    $decoded = json_decode((string) $body, true);
                    $this->extId = (string) ($decoded['external_order_id'] ?? '');
                    return jsonResponse(201, ($this->pendingWire)($this->extId));
                }
                if ($method === 'GET' && str_starts_with($path, '/v1/refunds/')) {
                    $wire = $this->completeNow ? ($this->completedWire)($this->extId) : ($this->pendingWire)($this->extId);
                    return jsonResponse(200, $wire);
                }
                if ($method === 'GET' && str_starts_with($path, '/v1/invoices/')) {
                    return jsonResponse(200, $this->invApi);
                }

                return jsonResponse(404, ['error' => 'not_found']);
            }
        };

        $gateway = makeGateway(['mode' => 'live'], $db, $dynamicTransport, $clock);
        $gateway->getSnapshotStore()->save([
            'external_order_id' => 'paymenter_601_0',
            'paymos_invoice_id' => 'inv_ref_601',
            'platform_ref' => '601',
            'amount' => '49.9',
            'currency' => 'USD',
            'environment' => 'live',
            'project_id' => 'prj_paymenter_live_001',
            'payment_url' => 'https://checkout.paymos.io/inv_ref_601',
            'transaction_id' => '0xtx_601',
            'status' => 'paid',
            'renewal_attempt' => 0,
            'created_at' => $now,
        ]);

        // Authorized admin initiating native ExtensionHelper::refund() (fail-closed auth verified separately in Bug #15 test)
        Auth::$currentUser = new UserStub(1, new RoleStub(['admin.invoices.update']));

        // Reject partial amount BEFORE any network call
        $partialThrew = false;
        try {
            ExtensionHelper::refund($gateway, $tx601, '10.00');
        } catch (\InvalidArgumentException $e) {
            $partialThrew = true;
        }
        assertTrue($partialThrew, 'Partial refund amount must be rejected immediately.');
        assertSame(0, count($dynamicTransport->requests), '0 HTTP calls allowed for partial refund.');
        assertSame(0, count(ExtensionHelper::$recordRefundCalls), 'No premature recordRefund on rejected partial.');

        // CRITICAL MONEY SAFETY: native ExtensionHelper::refund() while Paymos returns pending/created
        $inProgressThrew = false;
        try {
            ExtensionHelper::refund($gateway, $tx601, '49.90');
        } catch (\RuntimeException $e) {
            $inProgressThrew = true;
            assertTrue(str_contains($e->getMessage(), 'in progress'), 'Pending native refund must explain refund is in progress.');
        }
        assertTrue($inProgressThrew, 'nativeRefund() MUST NOT return true while refund is pending.');
        assertSame(0, count(ExtensionHelper::$recordRefundCalls), 'CRITICAL: ExtensionHelper::recordRefund() MUST NOT run on pending refund.');
        assertSame(0, count(ExtensionHelper::$refundLocallyCalls), 'CRITICAL: ExtensionHelper::refundLocally() MUST NOT run before completed.');
        assertSame('paid', $inv601->status, 'Invoice must stay paid while refund is still in progress.');
        assertSame(1, $dynamicTransport->postRefundCalls, 'Exactly 1 POST /v1/refunds must have been sent.');

        // Now Paymos completes the refund and delivers signed withdrawal.completed webhook!
        $dynamicTransport->completeNow = true;
        $whRefundBody = json_encode([
            'event_id' => 'evt_wd_completed_601',
            'event_type' => 'withdrawal.completed',
            'version' => 1,
            'occurred_at' => $now + 30,
            'data' => [
                'type' => 'refund',
                'withdrawal_id' => 'wd_ref_601',
                'invoice_id' => 'inv_ref_601',
                'project_id' => 'prj_paymenter_live_001',
                'mode' => 'full',
                'external_order_id' => $capturedExtId,
                'status' => 'completed',
                'is_test' => false,
            ],
        ], JSON_UNESCAPED_SLASHES);
        $whRefundSig = signWebhook('whsec_paymenter_live_001', $now, $whRefundBody);
        $whResp = $gateway->webhook(new Request($whRefundBody, ['X-Webhook-Signature' => $whRefundSig]));
        assertSame(200, $whResp['status'], 'withdrawal.completed refund webhook must return HTTP 200.');
        assertSame(1, count(ExtensionHelper::$refundLocallyCalls), 'ExtensionHelper::refundLocally() must fire ONCE on verified completed.');
        assertSame('refunded', $inv601->status, 'Paymenter invoice must transition to refunded on completed full refund.');
        assertSame(1, $dynamicTransport->postRefundCalls, 'No duplicate POST /v1/refunds allowed.');

        // Overpayment refund (paid_over): completes via admin route, leaves invoice paid, records note (NO refundLocally)
        $inv602 = new Invoice(602, '100.00', 'USD', 'paid', 42);
        $inv602->remaining = '0';
        $tx602 = new InvoiceTransaction(2, 602, '0xtx_602', '100.00');
        $inv602->transactions = [$tx602];
        Invoice::put($inv602);
        $gateway->getSnapshotStore()->save([
            'external_order_id' => 'paymenter_602_0',
            'paymos_invoice_id' => 'inv_ref_602',
            'platform_ref' => '602',
            'amount' => '100',
            'currency' => 'USD',
            'environment' => 'live',
            'project_id' => 'prj_paymenter_live_001',
            'payment_url' => 'https://checkout.paymos.io/inv_ref_602',
            'transaction_id' => '0xtx_602',
            'status' => 'paid_over',
            'renewal_attempt' => 0,
            'created_at' => $now,
        ]);

        $overTransport = new class implements \Paymos\Http\TransportInterface {
            public int $posts = 0;
            private string $extId = '';
            public function request($method, $url, array $headers, $body, $timeoutSeconds): HttpResponse
            {
                $path = (string) parse_url($url, PHP_URL_PATH);
                if ($method === 'POST' && $path === '/v1/refunds') {
                    $this->posts++;
                    $decoded = json_decode((string) $body, true);
                    $this->extId = (string) ($decoded['external_order_id'] ?? '');
                    return jsonResponse(201, ['withdrawal_id' => 'wd_over_602', 'status' => 'completed']);
                }
                if ($method === 'GET' && $path === '/v1/refunds/wd_over_602') {
                    return jsonResponse(200, [
                        'withdrawal_id' => 'wd_over_602',
                        'invoice_id' => 'inv_ref_602',
                        'project_id' => 'prj_paymenter_live_001',
                        'mode' => 'overpayment',
                        'external_order_id' => $this->extId,
                        'status' => 'completed',
                        'amount' => '5.5',
                        'currency' => 'USDT',
                        'network' => 'TRON',
                        'first_sender' => 'TFirstSenderWallet222222222222222222',
                        'is_test' => false,
                    ]);
                }
                if ($method === 'GET' && $path === '/v1/invoices/inv_ref_602') {
                    return jsonResponse(200, [
                        'invoice_id' => 'inv_ref_602',
                        'project_id' => 'prj_paymenter_live_001',
                        'status' => 'paid_over',
                        'is_test' => false,
                        'order' => ['external_id' => 'paymenter_602_0', 'amount' => '100', 'currency' => 'USD'],
                        'refund_summary' => [
                            'can_refund_full' => true,
                            'can_refund_overpayment' => true,
                            'full_refund_amount' => '100',
                            'overpayment_refund_amount' => '5.5',
                        ],
                    ]);
                }
                return jsonResponse(200, ['items' => [], 'next_cursor' => null]);
            }
        };

        $overGw = makeGateway(['mode' => 'live'], $db, $overTransport, $clock);
        $admin = new UserStub(1, new RoleStub(['admin.invoices.update']));

        // Reject unmanaged fields (destination_address) & invalid UUID token BEFORE network call
        $unmanagedResp = $overGw->refundSubmit(new Request(
            json_encode([
                'invoice_id' => '602',
                'mode' => 'overpayment',
                'request_token' => RefundIntentStore::uuid(),
                'destination_address' => 'TAttackerWallet',
            ]),
            ['X-CSRF-TOKEN' => 'tok'],
            $admin,
            'tok'
        ));
        assertSame(409, $unmanagedResp['status'], 'Unmanaged destination_address must be rejected.');
        assertSame('refund_managed_input_only', $unmanagedResp['body']['reason'], 'Must return refund_managed_input_only.');
        assertSame(0, $overTransport->posts, '0 HTTP calls for unmanaged refund field.');

        $badTokenResp = $overGw->refundSubmit(new Request(
            json_encode([
                'invoice_id' => '602',
                'mode' => 'overpayment',
                'request_token' => 'not-a-valid-uuid',
            ]),
            ['X-CSRF-TOKEN' => 'tok'],
            $admin,
            'tok'
        ));
        assertSame(409, $badTokenResp['status'], 'Invalid UUID token must be rejected.');
        assertSame(0, $overTransport->posts, '0 HTTP calls for invalid token.');

        // Submit valid overpayment refund
        $overToken = RefundIntentStore::uuid();
        $overResp = $overGw->refundSubmit(new Request(
            json_encode([
                'invoice_id' => '602',
                'mode' => 'overpayment',
                'request_token' => $overToken,
            ]),
            ['X-CSRF-TOKEN' => 'tok'],
            $admin,
            'tok'
        ));
        assertSame(200, $overResp['status'], 'Overpayment refund submission must succeed.');
        assertSame('completed', $overResp['body']['cash_state'], 'Overpayment cash_state must be completed.');
        assertSame('applied', $overResp['body']['projection_state'], 'Overpayment projection_state must be applied.');
        assertSame('paid', $inv602->status, 'Main invoice MUST stay paid after overpayment refund.');
        assertSame(1, count(ExtensionHelper::$refundLocallyCalls), 'Overpayment must NOT invoke ExtensionHelper::refundLocally().');

        // Dashboard-initiated RefundDiscovery test (invoice 603 refunded directly in Paymos Dashboard -> 0 POST /v1/refunds!)
        $inv603 = new Invoice(603, '75.00', 'USD', 'paid', 42);
        $inv603->remaining = '0';
        $tx603 = new InvoiceTransaction(3, 603, '0xtx_603', '75.00');
        $inv603->transactions = [$tx603];
        Invoice::put($inv603);
        $gateway->getSnapshotStore()->save([
            'external_order_id' => 'paymenter_603_0',
            'paymos_invoice_id' => 'inv_ref_603',
            'platform_ref' => '603',
            'amount' => '75',
            'currency' => 'USD',
            'environment' => 'live',
            'project_id' => 'prj_paymenter_live_001',
            'payment_url' => 'https://checkout.paymos.io/inv_ref_603',
            'transaction_id' => '0xtx_603',
            'status' => 'paid',
            'renewal_attempt' => 0,
            'created_at' => $now,
        ]);

        $discTransport = new class implements \Paymos\Http\TransportInterface {
            public int $postRefundCalls = 0;
            public function request($method, $url, array $headers, $body, $timeoutSeconds): HttpResponse
            {
                $path = (string) parse_url($url, PHP_URL_PATH);
                if ($method === 'POST' && $path === '/v1/refunds') {
                    $this->postRefundCalls++;
                }
                if ($method === 'GET' && $path === '/v1/refunds') {
                    return jsonResponse(200, [
                        'items' => [
                            [
                                'withdrawal_id' => 'wd_dash_603',
                                'invoice_id' => 'inv_ref_603',
                                'project_id' => 'prj_paymenter_live_001',
                                'mode' => 'full',
                                'external_order_id' => 'dash_ext_603',
                                'is_test' => false,
                            ],
                        ],
                        'next_cursor' => null,
                    ]);
                }
                if ($method === 'GET' && $path === '/v1/refunds/wd_dash_603') {
                    return jsonResponse(200, [
                        'withdrawal_id' => 'wd_dash_603',
                        'invoice_id' => 'inv_ref_603',
                        'project_id' => 'prj_paymenter_live_001',
                        'mode' => 'full',
                        'external_order_id' => 'dash_ext_603',
                        'status' => 'completed',
                        'amount' => '75',
                        'currency' => 'USDT',
                        'network' => 'TRON',
                        'first_sender' => 'TFirstSenderWallet333333333333333333',
                        'is_test' => false,
                    ]);
                }
                if ($method === 'GET' && $path === '/v1/invoices/inv_ref_603') {
                    return jsonResponse(200, [
                        'invoice_id' => 'inv_ref_603',
                        'project_id' => 'prj_paymenter_live_001',
                        'status' => 'paid',
                        'is_test' => false,
                        'order' => ['external_id' => 'paymenter_603_0', 'amount' => '75', 'currency' => 'USD'],
                    ]);
                }
                return jsonResponse(404, ['error' => 'not_found']);
            }
        };

        $discGw = makeGateway(['mode' => 'live'], $db, $discTransport, $clock);
        // Discovery runs in the 10-minute schedule; the GET panel only reads what it recorded (CMSP-48).
        $discGw->runScheduledReconciliation(true);
        $panelResp = $discGw->refundPanel(new Request('', [], $admin), '603');
        assertSame(200, $panelResp['status'], 'Admin refundPanel must succeed.');
        assertSame(0, $discTransport->postRefundCalls, 'RefundDiscovery must NEVER call POST /v1/refunds.');
        assertSame(1, count($panelResp['body']['external']), 'Dashboard refund must appear in external observations.');
        assertSame(2, count(ExtensionHelper::$refundLocallyCalls), 'Completed Dashboard full refund must project locally via ExtensionHelper::refundLocally().');
        assertSame('refunded', $inv603->status, 'Invoice 603 must be marked refunded after Dashboard discovery.');
        assertSame([], $panelResp['body']['available_modes'], 'No refund buttons should remain after full refund.');

        // Candidate read retry (BUG-1347): transient 404 on first GET stores candidate, later reconcile uses GET only!
        $inv604 = new Invoice(604, '40.00', 'USD', 'paid', 42);
        $inv604->remaining = '0';
        $tx604 = new InvoiceTransaction(4, 604, '0xtx_604', '40.00');
        $inv604->transactions = [$tx604];
        Invoice::put($inv604);
        $candDb = new InMemoryDbDriver();
        $candTransport = new class implements \Paymos\Http\TransportInterface {
            public int $postCount = 0;
            public int $refundGetCount = 0;
            private string $extId = '';
            public function request($method, $url, array $headers, $body, $timeoutSeconds): HttpResponse
            {
                $path = (string) parse_url($url, PHP_URL_PATH);
                if ($method === 'POST' && $path === '/v1/refunds') {
                    $this->postCount++;
                    $decoded = json_decode((string) $body, true);
                    $this->extId = (string) ($decoded['external_order_id'] ?? '');
                    return jsonResponse(201, ['withdrawal_id' => 'wd_cand_604', 'status' => 'created']);
                }
                if ($method === 'GET' && $path === '/v1/refunds/wd_cand_604') {
                    $this->refundGetCount++;
                    if ($this->refundGetCount <= 2) {
                        return jsonResponse(404, [
                            'type' => 'https://paymos.io/docs/errors/codes#not_found',
                            'title' => 'Not Found',
                            'status' => 404,
                            'detail' => 'Not found yet',
                            'code' => 'not_found',
                        ]);
                    }
                    return jsonResponse(200, [
                        'withdrawal_id' => 'wd_cand_604',
                        'invoice_id' => 'inv_ref_604',
                        'project_id' => 'prj_paymenter_live_001',
                        'mode' => 'full',
                        'external_order_id' => $this->extId,
                        'status' => 'completed',
                        'amount' => '40',
                        'currency' => 'USDT',
                        'network' => 'TRON',
                        'first_sender' => 'TFirstSenderWallet444444444444444444',
                        'is_test' => false,
                    ]);
                }
                if ($method === 'GET' && $path === '/v1/invoices/inv_ref_604') {
                    return jsonResponse(200, [
                        'invoice_id' => 'inv_ref_604',
                        'project_id' => 'prj_paymenter_live_001',
                        'status' => 'paid',
                        'is_test' => false,
                        'order' => ['external_id' => 'paymenter_604_0', 'amount' => '40', 'currency' => 'USD'],
                        'refund_summary' => [
                            'can_refund_full' => true,
                            'can_refund_overpayment' => false,
                            'full_refund_amount' => '40',
                            'overpayment_refund_amount' => null,
                        ],
                    ]);
                }
                return jsonResponse(200, ['items' => [], 'next_cursor' => null]);
            }
        };
        $candGw = makeGateway(['mode' => 'live'], $candDb, $candTransport, $clock);
        $candGw->getSnapshotStore()->save([
            'external_order_id' => 'paymenter_604_0',
            'paymos_invoice_id' => 'inv_ref_604',
            'platform_ref' => '604',
            'amount' => '40',
            'currency' => 'USD',
            'environment' => 'live',
            'project_id' => 'prj_paymenter_live_001',
            'payment_url' => 'https://checkout.paymos.io/inv_ref_604',
            'transaction_id' => '0xtx_604',
            'status' => 'paid',
            'renewal_attempt' => 0,
            'created_at' => $now,
        ]);
        $submitCand = $candGw->refundSubmit(new Request(
            json_encode(['invoice_id' => '604', 'mode' => 'full', 'request_token' => RefundIntentStore::uuid()]),
            ['X-CSRF-TOKEN' => 'tok'],
            $admin,
            'tok'
        ));
        assertSame(200, $submitCand['status'], 'Submit with transient 404 read must record candidate review.');
        assertSame('review', $submitCand['body']['cash_state'], 'Transient 404 read sets review state.');
        assertSame('refund_read_unavailable', $submitCand['body']['review_reason'], 'Reason must be refund_read_unavailable.');
        $opId = $submitCand['body']['operation_id'];

        $checkResp = $candGw->refundCheck(new Request(
            json_encode(['operation_id' => $opId]),
            ['X-CSRF-TOKEN' => 'tok'],
            $admin,
            'tok'
        ));
        assertSame(200, $checkResp['status'], 'Check status recovery must succeed.');
        assertSame(1, $candTransport->postCount, 'Candidate recovery must NEVER re-POST /v1/refunds.');
        $recoveredIntent = $candGw->getRefundIntentStore()->getIntent($opId);
        assertSame(RefundStates::COMPLETED, $recoveredIntent->cashState(), 'Recovered intent must reach completed.');
        assertSame(RefundStates::PROJECTION_APPLIED, $recoveredIntent->projectionState(), 'Recovered intent must project cleanly.');

        // Missing invoice_refunds_v1 capability -> refund_reconnect_required BEFORE any POST /v1/refunds
        $inv605 = new Invoice(605, '20.00', 'USD', 'paid', 42);
        $inv605->remaining = '0';
        $inv605->transactions = [new InvoiceTransaction(5, 605, '0xtx_605', '20.00')];
        Invoice::put($inv605);
        $noCapTransport = new MockTransport([]);
        $noCapDb = new InMemoryDbDriver();
        $noCapGw = makeGateway(['mode' => 'live'], $noCapDb, $noCapTransport, $clock, true, false);
        $noCapGw->getSnapshotStore()->save([
            'external_order_id' => 'paymenter_605_0',
            'paymos_invoice_id' => 'inv_ref_605',
            'platform_ref' => '605',
            'amount' => '20',
            'currency' => 'USD',
            'environment' => 'live',
            'project_id' => 'prj_paymenter_live_001',
            'payment_url' => 'https://checkout.paymos.io/inv_ref_605',
            'transaction_id' => '0xtx_605',
            'status' => 'paid',
            'renewal_attempt' => 0,
            'created_at' => $now,
        ]);
        $noCapResp = $noCapGw->refundSubmit(new Request(
            json_encode(['invoice_id' => '605', 'mode' => 'full', 'request_token' => RefundIntentStore::uuid()]),
            ['X-CSRF-TOKEN' => 'tok'],
            $admin,
            'tok'
        ));
        assertSame(409, $noCapResp['status'], 'Missing refund capability must reject submit.');
        assertSame('refund_reconnect_required', $noCapResp['body']['reason'], 'Must report refund_reconnect_required.');
        assertSame(0, count($noCapTransport->requests()), '0 HTTP requests may be sent when capability is absent.');
    }

    // ── 8. PdoDbDriver DDL guard across MySQL and PostgreSQL ──────────────────
    function testPdoDbDriverTransactionAndDialectSafety(): void
    {
        // Existing tables inside active tx -> 0 DDL statements
        $mysqlExisting = new RecordingPdo('mysql', true, true);
        (new PdoDbDriver($mysqlExisting))->ensureSchema();
        assertSame(0, count($mysqlExisting->execCalls), 'Existing schema inside active tx must emit zero DDL.');

        // Missing tables inside active tx -> throws RuntimeException (prevents MySQL implicit commit)
        $mysqlMissingInTx = new RecordingPdo('mysql', false, true);
        $threw = false;
        try {
            (new PdoDbDriver($mysqlMissingInTx))->ensureSchema();
        } catch (\RuntimeException $e) {
            $threw = true;
        }
        assertTrue($threw, 'Missing tables inside active transaction must fail closed.');

        // Fresh MySQL and PostgreSQL installs create all 5 tables cleanly
        $mysqlFresh = new RecordingPdo('mysql', false, false);
        $mysqlDriver = new PdoDbDriver($mysqlFresh);
        $mysqlDriver->ensureSchema();
        assertSame(5, count($mysqlFresh->execCalls), 'MySQL fresh install must create all 5 tables.');
        assertTrue($mysqlDriver->acquireNamedLock('test-lock'), 'MySQL GET_LOCK must succeed.');

        $pgsqlFresh = new RecordingPdo('pgsql', false, false);
        $pgsqlDriver = new PdoDbDriver($pgsqlFresh);
        $pgsqlDriver->ensureSchema();
        assertTrue(count($pgsqlFresh->execCalls) >= 12, 'PostgreSQL fresh install must create all 5 tables + indexes.');
        assertTrue($pgsqlDriver->acquireNamedLock('test-lock'), 'PostgreSQL pg_try_advisory_lock must succeed.');
    }

    // ── 9. Native Locales, Docs, Composer & Zero-Leak audit ───────────────────
    function testNativeLocalesAndPackageConformance(): void
    {
        $root = dirname(__DIR__);
        $locales = Translation::supportedLocales();
        $diskFiles = glob($root . '/lang/*.php');
        assertTrue(is_array($diskFiles) && count($diskFiles) > 0, 'Expected locale catalog files in lang/.');
        $diskLocales = array_map(static fn (string $p): string => basename($p, '.php'), $diskFiles);
        sort($diskLocales);
        $sortedLocales = $locales;
        sort($sortedLocales);
        assertSame($diskLocales, $sortedLocales, 'Translation::supportedLocales() must match shipped lang/*.php catalogs.');
        assertTrue(in_array('en', $locales, true), 'en must be in supportedLocales().');

        $enCatalog = Translation::catalog('en');
        $enKeys = array_keys($enCatalog);
        sort($enKeys);
        assertTrue(count($enKeys) >= 35, 'EN catalog must contain full Connect/Checkout/Refund key set.');

        $allowSameBrand = ['config_mode_sandbox', 'config_mode_live', 'connect_code'];

        foreach ($locales as $locale) {
            $catalog = Translation::catalog($locale);
            $keys = array_keys($catalog);
            sort($keys);
            assertSame($enKeys, $keys, 'Locale ' . $locale . ' must have 100% key parity with en.php.');

            foreach ($catalog as $key => $value) {
                assertTrue(is_string($value) && trim($value) !== '', "Locale {$locale} key {$key} must be non-empty.");
                if ($locale !== 'en' && !in_array($key, $allowSameBrand, true)) {
                    assertTrue(
                        $value !== $enCatalog[$key],
                        "Locale {$locale} key {$key} appears untranslated (identical to EN)."
                    );
                }
            }
        }

        // Russian tone check: no forbidden slang/bureaucratic register
        $ruJoined = implode("\n", Translation::catalog('ru'));
        assertTrue(!preg_match('/боево/ui', $ruJoined), 'RU locale must not use forbidden slang "боевой".');
        assertTrue(!preg_match('/\bданно(?:го|му|й|е)\b/ui', $ruJoined), 'RU locale must not use bureaucratic "данный".');

        // Locale alias resolution
        assertSame('zh-Hans', Translation::resolveLocale('zh_CN'), 'zh_CN must resolve to zh-Hans.');
        assertSame('ru', Translation::resolveLocale('ru_RU'), 'ru_RU must resolve to ru.');
        assertSame('de', Translation::resolveLocale('de-DE'), 'de-DE must resolve to de.');
        assertSame('en', Translation::resolveLocale('qaa'), 'Unknown private-use locale qaa must fall back to en.');

        // Composer, README, CHANGELOG, LICENSE & zero-leak checks
        $composer = json_decode((string) file_get_contents($root . '/composer.json'), true);
        assertSame('>=8.2', $composer['require']['php'] ?? null, 'composer.json must require PHP >=8.2.');
        assertSame('^1.12.0', $composer['require']['paymos/php-sdk'] ?? null, 'composer.json must require paymos/php-sdk ^1.12.0.');
        assertSame('https://github.com/Paymos-labs/paymenter', $composer['support']['source'] ?? null, 'composer.json source must point to Paymos-labs/paymenter.');

        $readme = (string) file_get_contents($root . '/README.md');
        assertTrue(str_contains($readme, '- PHP 8.2+'), 'README.md must declare "- PHP 8.2+".');
        assertTrue(str_contains($readme, 'https://github.com/Paymos-labs/paymenter'), 'README.md must link to Paymos-labs/paymenter.');
        assertTrue(!str_contains(strtolower($readme), 'instant settlement'), 'README.md must not claim "instant settlement".');
        assertTrue(preg_match('/github\.com\/(?!Paymos-labs\/)/i', $readme) !== 1, 'README.md must reference only Paymos-labs GitHub URLs.');

        $changelog = (string) file_get_contents($root . '/CHANGELOG.md');
        assertTrue(str_contains($changelog, '## [Unreleased]'), 'CHANGELOG.md must include ## [Unreleased].');

        $license = (string) file_get_contents($root . '/LICENSE');
        assertTrue(str_contains($license, 'MIT License'), 'LICENSE must be MIT.');

        // Only official Paymos-labs GitHub URLs are permitted across shipped plugin files
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root));
        foreach ($it as $fileInfo) {
            if (!$fileInfo->isFile()) {
                continue;
            }
            $path = $fileInfo->getPathname();
            if (str_contains($path, DIRECTORY_SEPARATOR . 'tests' . DIRECTORY_SEPARATOR)) {
                continue;
            }
            $content = (string) file_get_contents($path);
            assertTrue(preg_match('/github\.com\/(?!Paymos-labs\/)/i', $content) !== 1, 'Non-Paymos-labs GitHub URL detected in ' . $path);
        }
    }

    // ── 10. Paymenter v1.5.9 fallback refundLocally (no ExtensionHelper::refundLocally) ─
    function testPaymenterV15FallbackRefundProjection(): void
    {
        $root = dirname(__DIR__);
        $probe = <<<'PHP'
namespace App\Enums {
    enum InvoiceTransactionStatus: string {
        case Processing = 'processing';
        case Succeeded = 'succeeded';
        case Failed = 'failed';
    }
}
namespace App\Helpers {
    class ExtensionHelper {
        // Deliberately NO refundLocally() method (matches Paymenter v1.5.9)
    }
}
namespace App\Models {
    class InvoiceTransaction {
        public static array $records = [];
        public mixed $invoice_id;
        public mixed $gateway_id;
        public string $amount;
        public string $transaction_id;
        public mixed $status;
        public function __construct(array $data = []) {
            $this->invoice_id = $data['invoice_id'] ?? null;
            $this->gateway_id = $data['gateway_id'] ?? null;
            $this->amount = (string) ($data['amount'] ?? '0');
            $this->transaction_id = (string) ($data['transaction_id'] ?? '');
            $this->status = $data['status'] ?? 'succeeded';
        }
        public static function where(string $col, mixed $opOrVal, mixed $val = null): object {
            $target = func_num_args() === 3 ? $val : $opOrVal;
            $op = func_num_args() === 3 ? strtolower((string) $opOrVal) : '=';
            $matches = array_values(array_filter(self::$records, static function (self $r) use ($col, $op, $target): bool {
                $cur = (string) ($r->{$col} ?? '');
                if ($op === 'like') {
                    $prefix = rtrim((string) $target, '%');
                    return str_starts_with($cur, $prefix);
                }
                return $cur === (string) $target;
            }));
            return new class($matches) {
                private array $items;
                public function __construct(array $items) { $this->items = $items; }
                public function where(string $col, mixed $opOrVal, mixed $val = null): object {
                    $target = func_num_args() === 3 ? $val : $opOrVal;
                    $op = func_num_args() === 3 ? strtolower((string) $opOrVal) : '=';
                    $filtered = array_values(array_filter($this->items, static function ($r) use ($col, $op, $target): bool {
                        $cur = (string) ($r->{$col} ?? '');
                        if ($op === 'like') {
                            return str_starts_with($cur, rtrim((string) $target, '%'));
                        }
                        return $cur === (string) $target;
                    }));
                    return new self($filtered);
                }
                public function first(): mixed { return $this->items[0] ?? null; }
            };
        }
        public static function create(array $data): self {
            $tx = new self($data);
            self::$records[] = $tx;
            return $tx;
        }
    }
    class Invoice {
        public const STATUS_PENDING = 'pending';
        public const STATUS_PAID = 'paid';
        public const STATUS_CANCELLED = 'cancelled';
        public static array $store = [];
        public int $id;
        public string $status = 'paid';
        public string $total = '29.00';
        public string $currency_code = 'USD';
        public int $saveCount = 0;
        public function __construct(int $id) { $this->id = $id; }
        public static function find(mixed $id): ?self { return self::$store[(int) $id] ?? null; }
        public function save(): bool { $this->saveCount++; return true; }
    }
}
namespace {
    $root = $argv[1];
    require_once $root . '/src/Autoloader.php';
    \Paymenter\Extensions\Gateways\Paymos\Internal\Autoloader::register();

    $db = new class implements \Paymenter\Extensions\Gateways\Paymos\Internal\DbDriverInterface {
        private array $rows = [];
        private array $locks = [];
        private bool $tx = false;
        public function ensureSchema(): void {}
        public function insertUnique(string $t, array $r, string $pk): bool {
            $k = (string) ($r[$pk] ?? '');
            if (isset($this->rows[$t][$k])) return false;
            $this->rows[$t][$k] = $r;
            return true;
        }
        public function upsert(string $t, array $r, string $pk): void { $this->rows[$t][(string) ($r[$pk] ?? '')] = $r; }
        public function selectOne(string $t, array $w, ?string $o = null): ?array {
            $all = $this->selectAll($t, $w, $o, 1);
            return $all[0] ?? null;
        }
        public function selectAll(string $t, array $w, ?string $o = null, ?int $l = null, array $gte = [], array $lte = [], array $gt = [], array $notIn = [], ?array $keysetDesc = null): array {
            $out = [];
            foreach ($this->rows[$t] ?? [] as $r) {
                $match = true;
                foreach ($w as $k => $v) { if (($r[$k] ?? null) !== $v) { $match = false; break; } }
                if ($match) $out[] = $r;
            }
            return $l !== null ? array_slice($out, 0, $l) : $out;
        }
        public function updateWhere(string $t, array $v, array $w, array $lte = []): int {
            $n = 0;
            foreach ($this->rows[$t] ?? [] as $k => $r) {
                $match = true;
                foreach ($w as $wk => $wv) { if (($r[$wk] ?? null) !== $wv) { $match = false; break; } }
                if ($match) { $this->rows[$t][$k] = array_merge($r, $v); $n++; }
            }
            return $n;
        }
        public function deleteWhere(string $t, array $w, array $lt = [], ?int $l = null, array $lte = []): int { return 0; }
        public function acquireNamedLock(string $n, int $to = 10): bool { $this->locks[$n] = true; return true; }
        public function ownsNamedLock(string $n): bool { return !empty($this->locks[$n]); }
        public function releaseNamedLock(string $n): void { unset($this->locks[$n]); }
        public function inTransaction(): bool { return $this->tx; }
        public function beginTransaction(): void { $this->tx = true; }
        public function commit(): bool { $this->tx = false; return true; }
        public function rollBack(): void { $this->tx = false; }
    };
    $key = 'base64:' . base64_encode(str_repeat('k', 32));
    $credStore = new \Paymenter\Extensions\Gateways\Paymos\Internal\CredentialStore($db, static fn (): string => $key, static fn (): int => 1795640000);
    $credStore->saveCredentials([
        'sandbox' => [
            'project_id' => 'prj_v15',
            'api_key' => 'pk_test_v15_0000000001',
            'api_secret' => 'sk_test_v15_0000000001',
            'webhook_secret' => 'whsec_v15_0000000001',
            'base_url' => 'https://api.paymos.io',
            'capabilities' => ['invoice_refunds_v1'],
            'refund_contract_version' => 1,
        ],
    ]);
    $cfg = \Paymenter\Extensions\Gateways\Paymos\Internal\Config::forWebhook(['mode' => 'sandbox'], $credStore->loadCredentials());
    $snaps = new \Paymenter\Extensions\Gateways\Paymos\Internal\SnapshotStore($db, static fn (): int => 1795640000);
    $snaps->save([
        'external_order_id' => 'paymenter_77_0',
        'paymos_invoice_id' => 'inv_v15_77',
        'platform_ref' => '77',
        'amount' => '29.00',
        'currency' => 'USD',
        'environment' => 'sandbox',
        'project_id' => 'prj_v15',
        'payment_url' => 'https://checkout.paymos.io/inv_v15_77',
        'transaction_id' => 'inv_v15_77',
        'status' => 'paid',
        'final_status' => 'paid',
        'renewal_attempt' => 0,
        'created_at' => 1795640000,
    ]);
    $inv = new \App\Models\Invoice(77);
    \App\Models\Invoice::$store[77] = $inv;
    \App\Models\InvoiceTransaction::create([
        'invoice_id' => 77,
        'gateway_id' => 1,
        'amount' => '29.00',
        'transaction_id' => 'inv_v15_77',
        'status' => \App\Enums\InvoiceTransactionStatus::Succeeded,
    ]);
    $intentStore = new \Paymenter\Extensions\Gateways\Paymos\Internal\RefundIntentStore($db, $credStore, static fn (): int => 1795640000);
    $adapter = new \Paymenter\Extensions\Gateways\Paymos\Internal\RefundAdapter(
        $cfg, $credStore, $snaps, $intentStore, null, null, static function (): void {}, static fn (): int => 1795640000
    );

    $refMethod = new \ReflectionMethod($adapter, 'nativeCall');
    $res = $intentStore->withPaymentLock('77', function () use ($refMethod, $adapter): array {
        return $refMethod->invoke($adapter, 'refundLocally', [
            'invoice_id' => '77',
            'transaction' => \App\Models\InvoiceTransaction::$records[0],
            'amount' => '29.00',
            'withdrawal_id' => 'wdr_v15_001',
            'marker_id' => 'paymos_refund_wdr_v15_001',
        ]);
    });
    // Call a second time to verify idempotency (no duplicate negative transaction)
    $intentStore->withPaymentLock('77', function () use ($refMethod, $adapter): array {
        return $refMethod->invoke($adapter, 'refundLocally', [
            'invoice_id' => '77',
            'transaction' => \App\Models\InvoiceTransaction::$records[0],
            'amount' => '29.00',
            'withdrawal_id' => 'wdr_v15_001',
            'marker_id' => 'paymos_refund_wdr_v15_001',
        ]);
    });

    $ok = ($res['via'] ?? null) === 'paymenter_v1_transaction_reversal'
        && $inv->status === \App\Models\Invoice::STATUS_CANCELLED
        && count(\App\Models\InvoiceTransaction::$records) === 2
        && \App\Models\InvoiceTransaction::$records[1]->amount === '-29'
        && \App\Models\InvoiceTransaction::$records[1]->transaction_id === 'paymos_refund_wdr_v15_001'
        && \App\Models\InvoiceTransaction::$records[1]->status === \App\Enums\InvoiceTransactionStatus::Succeeded;
    echo $ok ? 'OK' : ('FAIL:' . json_encode(['res' => $res, 'status' => $inv->status, 'count' => count(\App\Models\InvoiceTransaction::$records), 'tx1' => \App\Models\InvoiceTransaction::$records[1] ?? null]));
    exit($ok ? 0 : 1);
}
PHP;
        $tmp = tempnam(sys_get_temp_dir(), 'paym15_probe_');
        file_put_contents($tmp, "<?php\n" . $probe);
        $out = [];
        $code = 0;
        exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($tmp) . ' ' . escapeshellarg($root) . ' 2>&1', $out, $code);
        @unlink($tmp);
        assertSame(0, $code, 'Paymenter v1.5.9 fallback refund probe failed: ' . implode("\n", $out));
        assertSame('OK', trim(implode('', $out)), 'Paymenter v1.5.9 fallback refund probe must return OK.');
    }

    // ── 11. Feature audit 2026-11-28 (CMSP-09..13, 21..23, 37, 41, 42, 48, 49) ─
    /**
     * @return array<string, mixed>
     */
    function auditSnapshot(string $invoiceId, string $paymosInvoiceId, string $amount, int $now, string $status = 'awaiting_payment'): array
    {
        return [
            'external_order_id' => 'paymenter_' . $invoiceId . '_0',
            'paymos_invoice_id' => $paymosInvoiceId,
            'platform_ref' => $invoiceId,
            'amount' => $amount,
            'currency' => 'USD',
            'environment' => 'live',
            'project_id' => 'prj_paymenter_live_001',
            'payment_url' => 'https://checkout.paymos.io/' . $paymosInvoiceId,
            'status' => $status,
            'renewal_attempt' => 0,
            'created_at' => $now - 60,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    function auditInvoiceApi(string $invoiceId, string $paymosInvoiceId, string $amount, string $status): array
    {
        return [
            'invoice_id' => $paymosInvoiceId,
            'project_id' => 'prj_paymenter_live_001',
            'status' => $status,
            'is_test' => false,
            'order' => ['external_id' => 'paymenter_' . $invoiceId . '_0', 'amount' => $amount, 'currency' => 'USD'],
            'payment' => ['transfers' => [['status' => 'confirmed', 'tx_hash' => '0xaudit_' . $invoiceId]]],
        ];
    }

    function auditSignedRequest(string $eventId, string $eventType, array $data, int $now): Request
    {
        $raw = json_encode([
            'event_id' => $eventId,
            'event_type' => $eventType,
            'version' => 1,
            'occurred_at' => $now,
            'data' => $data,
        ], JSON_UNESCAPED_SLASHES);

        return new Request((string) $raw, ['X-Webhook-Signature' => signWebhook('whsec_paymenter_live_001', $now, (string) $raw)]);
    }

    function auditProblem(int $status, string $code, string $detail): HttpResponse
    {
        return jsonResponse($status, [
            'type' => 'https://paymos.io/docs/errors/codes#' . $code,
            'title' => 'Bad Request',
            'status' => $status,
            'detail' => $detail,
            'code' => $code,
        ], ['content-type' => 'application/problem+json']);
    }

    function testAuditFinal4xxEndsCreatingIntent(): void
    {
        resetGlobals();
        $now = 1700500000;
        $clock = static function () use (&$now): int { return $now; };

        // CMSP-09: an intent for 0.50 USD stuck in `creating`; the invoice is now 15 USD.
        $db = new InMemoryDbDriver();
        $transport = new MockTransport([
            auditProblem(400, 'invoice_amount_below_minimum', 'Invoice amount is below the minimum.'),
            jsonResponse(201, ['invoice_id' => 'inv_970_1', 'payment_url' => 'https://checkout.paymos.io/inv_970_1', 'status' => 'awaiting_client', 'expires_at' => $now + 1800]),
        ]);
        $gateway = makeGateway(['mode' => 'live'], $db, $transport, $clock);
        $intent = auditSnapshot('970', 'pending:paymenter_970_0', '0.5', $now, 'creating');
        $intent['payment_url'] = '';
        $gateway->getSnapshotStore()->save($intent);
        $url = $gateway->pay(new Invoice(970, '15.00', 'USD', 'pending', 42), '15.00');
        assertSame('https://checkout.paymos.io/inv_970_1', (string) $url, 'A rejected intent must not block the next payment.');
        $bodies = array_map(static fn (array $r): array => json_decode((string) $r['body'], true), $transport->requests());
        assertSame('0.5', $bodies[0]['amount'], 'The stored intent is replayed once.');
        assertSame('paymenter_970_1', $bodies[1]['external_order_id'], 'The next attempt uses a new key.');
        assertSame('15', $bodies[1]['amount'], 'The next attempt uses the current amount.');

        // A fresh create rejected with 4xx ends its intent; the next payment is a new attempt, not a replay.
        $db2 = new InMemoryDbDriver();
        $transport2 = new MockTransport([
            auditProblem(400, 'invoice_amount_below_minimum', 'Invoice amount is below the minimum.'),
            jsonResponse(201, ['invoice_id' => 'inv_971_1', 'payment_url' => 'https://checkout.paymos.io/inv_971_1', 'status' => 'awaiting_client', 'expires_at' => $now + 1800]),
        ]);
        $gateway2 = makeGateway(['mode' => 'live'], $db2, $transport2, $clock);
        $inv971 = new Invoice(971, '0.40', 'USD', 'pending', 42);
        try {
            $gateway2->pay($inv971, '0.40');
        } catch (\Throwable $e) {
            // The buyer-facing shape of this error is covered by testAuditCheckoutErrorsReachTheBuyer.
        }
        $ended = $gateway2->getSnapshotStore()->findByExternalOrderId('paymenter_971_0');
        assertTrue(is_array($ended) && $ended['status'] !== 'creating', 'A definitive 4xx must end the creating intent.');
        $inv971->remaining = '12.00';
        $url2 = $gateway2->pay($inv971, '12.00');
        assertSame('https://checkout.paymos.io/inv_971_1', (string) $url2, 'The next attempt must create a new invoice.');
        $body2 = json_decode((string) $transport2->requests()[1]['body'], true);
        assertSame('paymenter_971_1', $body2['external_order_id'], 'The rejected attempt must not be replayed.');
    }

    function testAuditStaleExpiresAtReadsInvoiceBack(): void
    {
        resetGlobals();
        $now = 1700510000;
        $clock = static function () use (&$now): int { return $now; };
        $db = new InMemoryDbDriver();
        // CMSP-10: the buyer picked a network after create; the server moved the deadline without a webhook.
        $transport = new MockTransport([
            jsonResponse(200, ['invoice_id' => 'inv_980_0', 'status' => 'awaiting_payment', 'expires_at' => $now + 1140]),
        ]);
        $gateway = makeGateway(['mode' => 'live'], $db, $transport, $clock);
        $row = auditSnapshot('980', 'inv_980_0', '20', $now, 'awaiting_client');
        $row['expires_at'] = $now - 360;
        $gateway->getSnapshotStore()->save($row);
        $url = $gateway->pay(new Invoice(980, '20.00', 'USD', 'pending', 42), '20.00');
        assertSame('https://checkout.paymos.io/inv_980_0', (string) $url, 'A still payable invoice must be reused.');
        assertSame(1, count($transport->requests()), 'Exactly one read-back request is expected.');
        assertSame('GET', $transport->requests()[0]['method'], 'A stale local deadline must be read back from Paymos.');
    }

    function testAuditPaidElsewhereKeepsLaterPaymosPayment(): void
    {
        resetGlobals();
        $now = 1700520000;
        $clock = static function () use (&$now): int { return $now; };
        $db = new InMemoryDbDriver();
        // CMSP-11: the client paid invoice 965 by card while a crypto payment was confirming.
        $invoice = new Invoice(965, '25.00', 'USD', 'paid', 42);
        $invoice->remaining = '0';
        Invoice::put($invoice);
        $paidApi = auditInvoiceApi('965', 'inv_965', '25', 'paid');
        $transport = new MockTransport([jsonResponse(200, $paidApi)]);
        $gateway = makeGateway(['mode' => 'live'], $db, $transport, $clock);
        $gateway->getSnapshotStore()->save(auditSnapshot('965', 'inv_965', '25', $now));

        $confirming = $gateway->webhook(auditSignedRequest('evt_965_conf', 'invoice.confirming', auditInvoiceApi('965', 'inv_965', '25', 'confirming'), $now));
        assertSame(200, $confirming['status'], 'A confirming event on a paid invoice is acknowledged.');
        assertSame('confirming', $gateway->getSnapshotStore()->findByExternalOrderId('paymenter_965_0')['status'], 'A non-final event must not record paid.');

        $paid = $gateway->webhook(auditSignedRequest('evt_965_paid', 'invoice.paid', $paidApi, $now));
        assertSame(200, $paid['status'], 'The real Paymos payment is acknowledged.');
        $snap = $gateway->getSnapshotStore()->findByExternalOrderId('paymenter_965_0');
        assertSame('paid', $snap['status'], 'The Paymos payment must be recorded as paid.');
        assertSame('0xaudit_965', $snap['transaction_id'], 'The Paymos payment keeps its transaction for refunds.');
        assertSame(0, count(ExtensionHelper::$payments), 'An already paid invoice must never get a second payment.');
        $manual = array_filter($gateway->getRecordedNotes(), static fn (array $n): bool => str_contains($n['note'], 'Manual review'));
        assertSame(1, count($manual), 'The admin must get a manual review note for the second payment.');
    }

    function testAuditManualReviewIsLoggedAsWarning(): void
    {
        resetGlobals();
        $now = 1700530000;
        $clock = static function () use (&$now): int { return $now; };
        $db = new InMemoryDbDriver();
        // CMSP-12: paid_late and manual review must survive LOG_LEVEL=warning.
        Invoice::put(new Invoice(966, '30.00', 'USD', 'pending', 42));
        $lateApi = auditInvoiceApi('966', 'inv_966', '30', 'expired');
        $lateApi['paid_late_at'] = $now;
        $logs = [];
        $gateway = makeGateway(['mode' => 'live'], $db, new MockTransport([jsonResponse(200, $lateApi)]), $clock, true, true, $logs);
        $gateway->getSnapshotStore()->save(auditSnapshot('966', 'inv_966', '30', $now, 'expired'));
        $resp = $gateway->webhook(auditSignedRequest('evt_966_late', 'invoice.paid_late', $lateApi, $now));
        assertSame(200, $resp['status'], 'invoice.paid_late is acknowledged.');
        $warnings = array_filter($logs, static fn (array $l): bool => $l['level'] === 'warning' && str_contains($l['message'], 'paid_late'));
        assertSame(1, count($warnings), 'The paid_late note must be logged at warning level.');
    }

    function testAuditReviewNotesReachTheAdminBySystemEmail(): void
    {
        resetGlobals();
        $now = 1700530500;
        $clock = static function () use (&$now): int { return $now; };
        $db = new InMemoryDbDriver();
        // CMSP-12: Paymenter invoices have no notes; a review note reaches the admin through the
        // native system email (and its Email logs entry), not only the log file.
        Invoice::put(new Invoice(967, '30.00', 'USD', 'pending', 42));
        $lateApi = auditInvoiceApi('967', 'inv_967', '30', 'expired');
        $lateApi['paid_late_at'] = $now;
        $logs = [];
        $gateway = makeGateway(['mode' => 'live'], $db, new MockTransport([jsonResponse(200, $lateApi)]), $clock, true, true, $logs);
        $notified = [];
        $gateway->setAdminNotifier(static function (string $platformRef, string $note) use (&$notified): void {
            $notified[] = [$platformRef, $note];
        });
        $gateway->getSnapshotStore()->save(auditSnapshot('967', 'inv_967', '30', $now, 'expired'));
        $resp = $gateway->webhook(auditSignedRequest('evt_967_late', 'invoice.paid_late', $lateApi, $now));
        assertSame(200, $resp['status'], 'invoice.paid_late is acknowledged.');
        assertSame(1, count($notified), 'The paid_late review note reaches the admin once.');
        assertSame('967', $notified[0][0], 'The admin is told which invoice to review.');
        assertTrue(str_contains($notified[0][1], 'paid_late'), 'The admin reads the review note itself.');
    }

    function testAuditFreshCreateIgnoresForeignFinalInvoice(): void
    {
        resetGlobals();
        $now = 1700540000;
        $clock = static function () use (&$now): int { return $now; };
        $db = new InMemoryDbDriver();
        // CMSP-13: a reinstalled Paymenter reuses invoice id 990; Paymos answers the old, already paid invoice.
        $transport = new MockTransport([
            jsonResponse(200, ['invoice_id' => 'inv_old_990', 'payment_url' => 'https://checkout.paymos.io/inv_old_990', 'status' => 'paid']),
            jsonResponse(201, ['invoice_id' => 'inv_990_1', 'payment_url' => 'https://checkout.paymos.io/inv_990_1', 'status' => 'awaiting_client', 'expires_at' => $now + 1800]),
        ]);
        $gateway = makeGateway(['mode' => 'live'], $db, $transport, $clock);
        $url = $gateway->pay(new Invoice(990, '100.00', 'USD', 'pending', 42), '100.00');
        assertSame('https://checkout.paymos.io/inv_990_1', (string) $url, 'The foreign paid invoice must not become this checkout.');
        assertSame(null, $gateway->getSnapshotStore()->findByPaymosInvoiceId('inv_old_990'), 'The foreign invoice must not be bound.');
    }

    function testAuditRefundLocallyGetsFloatAndRefundedAmountBlocksRefund(): void
    {
        resetGlobals();
        $now = 1700550000;
        $clock = static function () use (&$now): int { return $now; };
        $db = new InMemoryDbDriver();
        // CMSP-21: Paymenter master records a refund in refunded_amount, the status stays succeeded.
        $invoice = new Invoice(707, '30.00', 'USD', 'paid', 42);
        $invoice->remaining = '0';
        $tx = new InvoiceTransaction(7, 707, '0xtx_707', '30.00');
        $tx->refunded_amount = '30.00';
        $invoice->transactions = [$tx];
        Invoice::put($invoice);
        $gateway = makeGateway(['mode' => 'live'], $db, new MockTransport([
            jsonResponse(200, ['items' => [], 'next_cursor' => null]),
            jsonResponse(200, ['items' => [], 'next_cursor' => null]),
        ]), $clock);
        $row = auditSnapshot('707', 'inv_707', '30', $now, 'paid');
        $row['transaction_id'] = '0xtx_707';
        $gateway->getSnapshotStore()->save($row);
        $admin = new UserStub(1, new RoleStub(['admin.invoices.update']));
        $panel = $gateway->refundPanel(new Request('', [], $admin), '707');
        assertSame(200, $panel['status'], 'Refund panel must load.');
        assertSame([], $panel['body']['available_modes'], 'A transaction already refunded in Paymenter must not offer another full refund.');
    }

    function testAuditCheckoutErrorsReachTheBuyer(): void
    {
        resetGlobals();
        $now = 1700560000;
        $clock = static function () use (&$now): int { return $now; };
        // CMSP-22: Paymenter shows pay()'s View/HTML in the payment modal; an exception becomes "Server Error".
        $db = new InMemoryDbDriver();
        $gateway = makeGateway(['mode' => 'live'], $db, new MockTransport([]), $clock);
        $row = auditSnapshot('960', 'inv_960', '25', $now, 'expired');
        $gateway->getSnapshotStore()->save($row);
        $gateway->getSnapshotStore()->markPaidLateNoted('paymenter_960_0', 'evt_late_960');
        $html = $gateway->pay(new Invoice(960, '25.00', 'USD', 'pending', 42), '25.00');
        assertTrue($html instanceof \Illuminate\Support\HtmlString, 'pay() must return buyer-facing HTML instead of throwing.');
        assertTrue(
            str_contains((string) $html, htmlspecialchars(Translation::text('replacement_blocked', 'en'), ENT_QUOTES, 'UTF-8')),
            'The buyer must see the localized replacement_blocked text.'
        );

        $ruDb = new InMemoryDbDriver();
        $ruGateway = makeGateway(['mode' => 'live'], $ruDb, new MockTransport([
            auditProblem(422, 'unsupported_currency', 'Currency XYZ is not supported.'),
        ]), $clock);
        $ruGateway->setLocaleOverride('ru');
        $ruHtml = $ruGateway->pay(new Invoice(961, '15.00', 'USD', 'pending', 42), '15.00');
        assertTrue($ruHtml instanceof \Illuminate\Support\HtmlString, 'API errors must also reach the buyer as HTML.');
        assertTrue(
            str_contains((string) $ruHtml, htmlspecialchars(Translation::text('payment_cannot_be_used', 'ru'), ENT_QUOTES, 'UTF-8')),
            'The buyer must see the Russian message.'
        );
    }

    function testAuditNativeRefundInsideHostTransactionSendsNothing(): void
    {
        resetGlobals();
        $now = 1700570000;
        $clock = static function () use (&$now): int { return $now; };
        $db = new InMemoryDbDriver();
        // CMSP-23: Paymenter master calls Gateway::refund() inside DB::transaction() and rolls it back on throw.
        $invoice = new Invoice(608, '49.90', 'USD', 'paid', 42);
        $invoice->remaining = '0';
        $tx = new InvoiceTransaction(8, 608, '0xtx_608', '49.90');
        $invoice->transactions = [$tx];
        Invoice::put($invoice);
        $transport = new class implements TransportInterface {
            public int $posts = 0;
            public function request($method, $url, array $headers, $body, $timeoutSeconds): HttpResponse
            {
                if ($method === 'POST') {
                    $this->posts++;
                }
                $path = (string) parse_url($url, PHP_URL_PATH);
                if ($method === 'GET' && str_starts_with($path, '/v1/invoices/')) {
                    return jsonResponse(200, [
                        'invoice_id' => 'inv_608',
                        'project_id' => 'prj_paymenter_live_001',
                        'status' => 'paid',
                        'is_test' => false,
                        'order' => ['external_id' => 'paymenter_608_0', 'amount' => '49.9', 'currency' => 'USD'],
                        'refund_summary' => ['can_refund_full' => true, 'can_refund_overpayment' => false, 'full_refund_amount' => '49.9'],
                    ]);
                }
                if ($method === 'POST' && $path === '/v1/refunds') {
                    return jsonResponse(201, ['withdrawal_id' => 'wd_608', 'status' => 'created']);
                }
                return jsonResponse(200, ['items' => [], 'next_cursor' => null]);
            }
        };
        $gateway = makeGateway(['mode' => 'live'], $db, $transport, $clock);
        $row = auditSnapshot('608', 'inv_608', '49.9', $now, 'paid');
        $row['transaction_id'] = '0xtx_608';
        $gateway->getSnapshotStore()->save($row);

        $db->beginTransaction();
        $message = '';
        try {
            ExtensionHelper::refund($gateway, $tx, '49.90');
        } catch (\RuntimeException $e) {
            $message = $e->getMessage();
        }
        $db->rollBack();
        assertSame(0, $transport->posts, 'No refund may be sent while the host transaction can still roll back its intent.');
        assertSame(Translation::text('refund_native_use_panel', 'en'), $message, 'The admin must be sent to the Paymos refunds panel.');
        assertSame('paid', $invoice->status, 'The invoice stays paid.');
    }

    function testAuditZeroPriceLineKeepsProducts(): void
    {
        resetGlobals();
        $now = 1700580000;
        $clock = static function () use (&$now): int { return $now; };
        // CMSP-37: a free domain or a 0.00 setup fee is a valid product line.
        $db = new InMemoryDbDriver();
        $transport = new MockTransport([
            jsonResponse(201, ['invoice_id' => 'inv_zero_1', 'payment_url' => 'https://checkout.paymos.io/inv_zero_1', 'status' => 'awaiting_client']),
            jsonResponse(201, ['invoice_id' => 'inv_neg_1', 'payment_url' => 'https://checkout.paymos.io/inv_neg_1', 'status' => 'awaiting_client']),
        ]);
        $gateway = makeGateway(['mode' => 'live'], $db, $transport, $clock);
        $gateway->pay(new Invoice(990, '10.00', 'USD', 'pending', 42, null, [
            new InvoiceItem('Free domain', '0.00', 1),
            new InvoiceItem('Hosting', '10.00', 1),
        ]), '10.00');
        $body = json_decode((string) $transport->requests()[0]['body'], true);
        assertSame(2, count($body['products'] ?? []), 'A zero-price line must not drop the product list.');
        assertSame('0', $body['products'][0]['unit_amount'], 'The free line is sent with unit_amount 0.');

        $gateway->pay(new Invoice(991, '10.00', 'USD', 'pending', 42, null, [
            new InvoiceItem('Refund adjustment', '-5.00', 1),
            new InvoiceItem('Hosting', '15.00', 1),
        ]), '10.00');
        $negBody = json_decode((string) $transport->requests()[1]['body'], true);
        assertTrue(!isset($negBody['products']), 'A negative line still falls back to amount-only.');
    }

    function testAuditButtonTextSettingIsGone(): void
    {
        resetGlobals();
        // CMSP-41: Paymenter shows the gateway name on the button; a button text setting changes nothing.
        $gateway = makeGateway(['mode' => 'sandbox']);
        $names = array_map(static fn (array $f): string => (string) $f['name'], $gateway->getConfig());
        assertSame(['paymos_connect', 'mode'], $names, 'Only Connect and mode are configurable.');
        foreach (Translation::supportedLocales() as $locale) {
            $catalog = require dirname(__DIR__) . '/lang/' . $locale . '.php';
            foreach (['pay_button', 'config_button_text_label', 'config_button_text_description'] as $dead) {
                assertTrue(!array_key_exists($dead, $catalog), "Dead key {$dead} must be gone from {$locale}.php.");
            }
        }
    }

    function testAuditReconcilerToleratesJitterAndPages(): void
    {
        resetGlobals();
        $now = 1700590000;
        $clock = static function () use (&$now): int { return $now; };
        $db = new InMemoryDbDriver();
        $transport = new class implements TransportInterface {
            /** @var list<string> */
            public array $invoiceGets = [];
            public function request($method, $url, array $headers, $body, $timeoutSeconds): HttpResponse
            {
                $path = (string) parse_url($url, PHP_URL_PATH);
                if ($method === 'GET' && str_starts_with($path, '/v1/invoices/')) {
                    $id = substr($path, strlen('/v1/invoices/'));
                    $this->invoiceGets[] = $id;
                    $platformRef = substr($id, strlen('inv_rp_'));
                    return jsonResponse(200, [
                        'invoice_id' => $id,
                        'project_id' => 'prj_paymenter_live_001',
                        'status' => 'awaiting_client',
                        'is_test' => false,
                        'order' => ['external_id' => 'paymenter_' . $platformRef . '_0', 'amount' => '5', 'currency' => 'USD'],
                    ]);
                }
                return jsonResponse(200, ['items' => [], 'next_cursor' => null]);
            }
        };
        $gateway = makeGateway(['mode' => 'live'], $db, $transport, $clock);
        $total = 51;
        for ($i = 1; $i <= $total; $i++) {
            $ref = (string) (2000 + $i);
            $row = auditSnapshot($ref, 'inv_rp_' . $ref, '5', $now, 'awaiting_client');
            $row['created_at'] = $now - 7200 + $i;
            $gateway->getSnapshotStore()->save($row);
        }

        // CMSP-42: Laravel's everyTenMinutes() start drifts by a second; a 599 s gap must not skip a run.
        $gateway->runScheduledReconciliation(false);
        $firstRun = count($transport->invoiceGets);
        assertSame(50, $firstRun, 'One run polls one batch of 50.');
        $now += 599;
        $gateway->runScheduledReconciliation(false);
        assertTrue(count($transport->invoiceGets) > $firstRun, 'A run 599 s later must not be throttled.');
        assertSame($total, count(array_unique($transport->invoiceGets)), 'The second run must reach invoices beyond the first 50.');
    }

    function testAuditRefundPanelGetIsReadOnly(): void
    {
        resetGlobals();
        $now = 1700600000;
        $clock = static function () use (&$now): int { return $now; };
        $db = new InMemoryDbDriver();
        // CMSP-48: GET without CSRF must not run RefundDiscovery or reconcile.
        $invoice = new Invoice(709, '20.00', 'USD', 'paid', 42);
        $invoice->remaining = '0';
        $invoice->transactions = [new InvoiceTransaction(9, 709, '0xtx_709', '20.00')];
        Invoice::put($invoice);
        $transport = new MockTransport([
            jsonResponse(200, ['items' => [], 'next_cursor' => null]),
            jsonResponse(200, ['items' => [], 'next_cursor' => null]),
        ]);
        $gateway = makeGateway(['mode' => 'live'], $db, $transport, $clock);
        $row = auditSnapshot('709', 'inv_709', '20', $now, 'paid');
        $row['transaction_id'] = '0xtx_709';
        $gateway->getSnapshotStore()->save($row);
        $admin = new UserStub(1, new RoleStub(['admin.invoices.update']));
        $panel = $gateway->refundPanel(new Request('', [], $admin), '709');
        assertSame(200, $panel['status'], 'The read-only panel still loads.');
        assertSame(0, count($transport->requests()), 'A GET of the refund panel must not call Paymos.');
    }

    function testAuditConnectShowsServerReason(): void
    {
        resetGlobals();
        // CMSP-49: APP_URL=http:// behind a TLS proxy passes the browser check but not the server one.
        $db = new InMemoryDbDriver();
        $gateway = makeGateway(['mode' => 'sandbox'], $db, new MockTransport([]), null, false);
        $gateway->setSourceUrlOverride('http://billing.example.com');
        $admin = new UserStub(3, new RoleStub(['admin.gateways.update']));
        $resp = $gateway->connectStart(new Request('{}', ['X-CSRF-TOKEN' => 'tok'], $admin, 'tok'));
        assertSame(400, $resp['status'], 'A non-HTTPS Paymenter URL is refused.');
        assertSame(Translation::text('connect_https_required', 'en'), $resp['body']['error'] ?? null, 'The refusal must name the HTTPS requirement.');

        $blade = (string) file_get_contents(dirname(__DIR__) . '/resources/views/connect.blade.php');
        assertTrue(!str_contains($blade, '<script'), 'connect.blade.php must use Alpine x-data (no raw <script> tags that break under Livewire morphing).');
        $uses = substr_count($blade, 'this.connectErrorText(err)') + substr_count($blade, 'self.connectErrorText(err)');
        assertTrue($uses >= 2, 'Connect start, poll, and disconnect failures must show the server reason.');
    }

    // ── 12. Real SQLite PDO tests (DDL, single-col upsert, prefix, savepoints, cross-process flock()) ─
    function testRealSqlitePdoDriverAndCrossProcessFlock(): void
    {
        $root = dirname(__DIR__);
        $sqliteRunner = static function () use ($root): void {
            $tmpDir = rtrim(sys_get_temp_dir(), '/\\') . DIRECTORY_SEPARATOR . 'paymos_sqlite_test_' . bin2hex(random_bytes(6));
            mkdir($tmpDir, 0775, true);
            $dbFile = $tmpDir . DIRECTORY_SEPARATOR . 'paymenter.sqlite';
            $lockDir = $tmpDir . DIRECTORY_SEPARATOR . 'locks';
            try {
                $pdo = new \PDO('sqlite:' . $dbFile);
                $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
                $driver = new PdoDbDriver($pdo, '', $lockDir);

                // Missing tables inside active tx -> throws RuntimeException
                $pdo->beginTransaction();
                $threwMissingInTx = false;
                try {
                    $driver->ensureSchema();
                } catch (\RuntimeException $e) {
                    $threwMissingInTx = true;
                }
                $pdo->rollBack();
                assertTrue($threwMissingInTx, 'SQLite: missing tables inside active tx must throw.');

                // Real DDL creation outside tx
                $driver->ensureSchema();
                // Idempotent re-check inside active tx (0 DDL)
                $driver2 = new PdoDbDriver($pdo, '', $lockDir);
                $pdo->beginTransaction();
                $driver2->ensureSchema();
                $pdo->commit();

                // CRUD + NOT IN + keysetDesc + atomic NULL predicate (Bugs #21, #22)
                $snaps = new SnapshotStore($driver, static fn (): int => 1700700000);
                for ($i = 1; $i <= 5; $i++) {
                    $snaps->save([
                        'external_order_id' => 'paymenter_sql_' . $i,
                        'paymos_invoice_id' => 'inv_sql_' . $i,
                        'platform_ref' => 'sql_' . $i,
                        'amount' => '10',
                        'currency' => 'USD',
                        'environment' => 'live',
                        'project_id' => 'prj_sql',
                        'payment_url' => 'https://checkout.paymos.io/inv_sql_' . $i,
                        'status' => $i === 3 ? 'paid' : 'awaiting_client',
                        'created_at' => 1700700000 + $i,
                        'updated_at' => 1700700000 + $i,
                    ]);
                }
                $page1 = $snaps->findUnpaidRecent(2, 1700700000);
                assertSame(2, count($page1), 'SQLite findUnpaidRecent must apply SQL LIMIT 2.');
                assertSame('paymenter_sql_5', $page1[0]['external_order_id'], 'Newest unpaid row first.');
                assertSame('paymenter_sql_4', $page1[1]['external_order_id'], 'Second newest unpaid row next (paid row #3 excluded in SQL).');

                $page2 = $snaps->findUnpaidRecent(2, 1700700000, [
                    'created_at' => (int) $page1[1]['created_at'],
                    'external_order_id' => (string) $page1[1]['external_order_id'],
                ]);
                assertSame(2, count($page2), 'SQLite keyset page 2 must return remaining 2 unpaid rows.');
                assertSame('paymenter_sql_2', $page2[0]['external_order_id'], 'SQLite keyset must skip paid row #3 cleanly.');
                assertSame('paymenter_sql_1', $page2[1]['external_order_id'], 'SQLite keyset must reach oldest row #1.');

                // Atomic markPaidLateNoted on real SQLite
                assertSame(true, $snaps->markPaidLateNoted('paymenter_sql_1', 'evt_1'), 'First SQLite markPaidLateNoted returns true.');
                assertSame(false, $snaps->markPaidLateNoted('paymenter_sql_1', 'evt_2'), 'Second SQLite markPaidLateNoted returns false.');

                // Bug #26: Single-column PK-only upsert must not generate invalid SQL
                $pdo->exec('CREATE TABLE IF NOT EXISTS tmp_verify (id INTEGER PRIMARY KEY)');
                // Also test PdoDbDriver::upsert() on a real allowed table with PK-only row via SQLite nullable columns?
                // paymos_settings requires setting_value NOT NULL, so verify SQL generation for single-column upsert via RecordingPdo too,
                // and verify full upsert update on real SQLite:
                $driver->upsert(CredentialStore::TABLE, ['setting_key' => 'k1', 'setting_value' => 'v1', 'updated_at' => 1], 'setting_key');
                $driver->upsert(CredentialStore::TABLE, ['setting_key' => 'k1', 'setting_value' => 'v2', 'updated_at' => 2], 'setting_key');
                assertSame('v2', $driver->selectOne(CredentialStore::TABLE, ['setting_key' => 'k1'])['setting_value'], 'SQLite upsert must update.');

                // Bug #26: Table prefix on real SQLite
                $prefixedDriver = new PdoDbDriver($pdo, 'pmx_', $lockDir);
                $prefixedDriver->ensureSchema();
                $prefixedDriver->upsert(CredentialStore::TABLE, ['setting_key' => 'pref_k', 'setting_value' => 'pref_v', 'updated_at' => 10], 'setting_key');
                assertSame('pref_v', $prefixedDriver->selectOne(CredentialStore::TABLE, ['setting_key' => 'pref_k'])['setting_value'], 'Prefixed table read/write must succeed.');
                assertSame(null, $driver->selectOne(CredentialStore::TABLE, ['setting_key' => 'pref_k']), 'Unprefixed table must remain isolated from prefixed table.');

                // Bug #17: Savepoint rollback inside outer transaction on real SQLite
                $driver->beginTransaction();
                $driver->upsert(CredentialStore::TABLE, ['setting_key' => 'outer_k', 'setting_value' => 'kept', 'updated_at' => 1], 'setting_key');
                $driver->beginTransaction(); // SAVEPOINT paymos_sp_1
                $driver->upsert(CredentialStore::TABLE, ['setting_key' => 'inner_k', 'setting_value' => 'rolled_back', 'updated_at' => 2], 'setting_key');
                $driver->rollBack(); // ROLLBACK TO SAVEPOINT paymos_sp_1
                assertTrue($driver->inTransaction(), 'Outer SQLite transaction must remain active after savepoint rollback.');
                $driver->commit();
                assertSame('kept', $driver->selectOne(CredentialStore::TABLE, ['setting_key' => 'outer_k'])['setting_value'], 'Outer write must persist.');
                assertSame(null, $driver->selectOne(CredentialStore::TABLE, ['setting_key' => 'inner_k']), 'Rolled-back savepoint write must be undone.');

                // Bug #13: Real cross-process flock() mutual exclusion on SQLite!
                $lockName = 'paymos-paymenter-invoice:sqlite-cross-proc-999';
                assertTrue($driver->acquireNamedLock($lockName, 1), 'Parent process acquires SQLite flock.');
                assertTrue($driver->ownsNamedLock($lockName), 'Parent process owns SQLite flock.');

                $childProbe = <<<'PHP'
<?php
declare(strict_types=1);
$root = $argv[1];
$dbFile = $argv[2];
$lockDir = $argv[3];
$lockName = $argv[4];
require_once $root . '/src/Autoloader.php';
\Paymenter\Extensions\Gateways\Paymos\Internal\Autoloader::register();
$pdo = new \PDO('sqlite:' . $dbFile);
$drv = new \Paymenter\Extensions\Gateways\Paymos\Internal\PdoDbDriver($pdo, '', $lockDir);
$got = $drv->acquireNamedLock($lockName, 0);
if ($got) {
    $drv->releaseNamedLock($lockName);
    echo 'ACQUIRED';
} else {
    echo 'BLOCKED';
}
PHP;
                $childScript = $tmpDir . DIRECTORY_SEPARATOR . 'child_lock.php';
                file_put_contents($childScript, $childProbe);
                $defaultHasSqlite = [];
                exec(escapeshellarg(PHP_BINARY) . ' -r "echo in_array(\'sqlite\', PDO::getAvailableDrivers(), true) ? \'1\' : \'0\';"', $defaultHasSqlite);
                $extArg = trim(implode('', $defaultHasSqlite)) === '1' ? '' : ' -d extension=pdo_sqlite';
                $cmd = escapeshellarg(PHP_BINARY) . $extArg . ' ' . escapeshellarg($childScript)
                    . ' ' . escapeshellarg($root) . ' ' . escapeshellarg($dbFile)
                    . ' ' . escapeshellarg($lockDir) . ' ' . escapeshellarg($lockName) . ' 2>&1';

                $out1 = [];
                $rc1 = 0;
                exec($cmd, $out1, $rc1);
                assertSame(0, $rc1, 'Child lock probe 1 failed: ' . implode("\n", $out1));
                assertSame('BLOCKED', trim(implode('', $out1)), 'Bug #13: Second OS process MUST be blocked while parent holds SQLite flock().');

                $driver->releaseNamedLock($lockName);
                assertSame(false, $driver->ownsNamedLock($lockName), 'Parent no longer owns lock after release.');

                $out2 = [];
                $rc2 = 0;
                exec($cmd, $out2, $rc2);
                assertSame(0, $rc2, 'Child lock probe 2 failed: ' . implode("\n", $out2));
                assertSame('ACQUIRED', trim(implode('', $out2)), 'Bug #13: Second OS process MUST acquire lock once parent releases.');
            } finally {
                if (isset($pdo)) {
                    $pdo = null;
                }
                if (isset($driver)) {
                    $driver = null;
                }
                if (isset($driver2)) {
                    $driver2 = null;
                }
                if (isset($prefixedDriver)) {
                    $prefixedDriver = null;
                }
                // Best-effort cleanup of temp directory
                if (is_dir($tmpDir)) {
                    $it = new \RecursiveIteratorIterator(
                        new \RecursiveDirectoryIterator($tmpDir, \FilesystemIterator::SKIP_DOTS),
                        \RecursiveIteratorIterator::CHILD_FIRST
                    );
                    foreach ($it as $entry) {
                        $entry->isDir() ? @rmdir($entry->getPathname()) : @unlink($entry->getPathname());
                    }
                    @rmdir($tmpDir);
                }
            }
        };

        if (in_array('sqlite', \PDO::getAvailableDrivers(), true)) {
            $sqliteRunner();
            return;
        }

        // Fallback when invoked directly via `php tests/run.php` without `-d extension=pdo_sqlite`:
        // re-exec this exact suite inside a child PHP process with pdo_sqlite enabled so real SQLite always runs.
        $out = [];
        $rc = 0;
        $childCmd = escapeshellarg(PHP_BINARY) . ' -d extension=pdo_sqlite ' . escapeshellarg(__FILE__) . ' --only=real_sqlite_pdo_driver_and_cross_process_flock 2>&1';
        exec($childCmd, $out, $rc);
        assertSame(0, $rc, 'Real SQLite PDO subprocess failed: ' . implode("\n", $out));
        assertTrue(str_contains(implode("\n", $out), '[PASS] real_sqlite_pdo_driver_and_cross_process_flock'), 'Real SQLite PDO subprocess must pass.');
    }

    // ── 13. Bugs #2, #20, #26: PostgreSQL non-negative int4/oid keys, MySQL 64-char lock limit, single-col upsert ─
    function testPostgresAdvisoryLockKeysAndMysql64CharLimit(): void
    {
        // Bug #2: Verify 250 lock names (including >=100 where raw bit 31 was set) ALWAYS yield non-negative 31-bit keys
        $hadHighBitRaw = 0;
        for ($i = 0; $i < 250; $i++) {
            $name = 'paymos-paymenter-invoice:' . $i;
            $rawParts = unpack('N2', substr(hash('sha256', $name, true), 0, 8));
            if (((int) $rawParts[1]) >= 0x80000000 || ((int) $rawParts[2]) >= 0x80000000) {
                $hadHighBitRaw++;
            }
            [$k1, $k2] = PdoDbDriver::pgAdvisoryKeys($name);
            assertTrue($k1 >= 0 && $k1 <= 0x7fffffff, "Bug #2: pgAdvisoryKeys k1 must be non-negative 31-bit int for {$name}, got {$k1}.");
            assertTrue($k2 >= 0 && $k2 <= 0x7fffffff, "Bug #2: pgAdvisoryKeys k2 must be non-negative 31-bit int for {$name}, got {$k2}.");
        }
        assertTrue($hadHighBitRaw > 100, 'Sanity check: >100 of 250 keys had raw high bit set (would have crashed Postgres oid before fix).');

        // Verify PostgreSQL ownsNamedLock SQL checks objsubid = 2, current_database(), and passes non-negative ints
        $pgPdo = new RecordingPdo('pgsql', true, false);
        $pgDriver = new PdoDbDriver($pgPdo);
        $problematicName = 'paymos-paymenter-invoice:1';
        assertTrue($pgDriver->acquireNamedLock($problematicName, 1), 'PgSQL acquireNamedLock succeeds.');
        assertTrue($pgDriver->ownsNamedLock($problematicName), 'PgSQL ownsNamedLock succeeds.');
        $pgDriver->releaseNamedLock($problematicName);

        $ownsCall = null;
        foreach ($pgPdo->preparedCalls as $call) {
            if (str_contains($call['sql'], 'pg_locks')) {
                $ownsCall = $call;
            }
        }
        assertTrue(is_array($ownsCall), 'PgSQL ownsNamedLock must query pg_locks.');
        assertTrue(str_contains($ownsCall['sql'], 'objsubid = 2'), 'Bug #2: pg_locks query must filter objsubid = 2.');
        assertTrue(str_contains($ownsCall['sql'], 'current_database()'), 'Bug #2: pg_locks query must filter current_database().');
        assertTrue($ownsCall['params'][0] >= 0 && $ownsCall['params'][1] >= 0, 'Bug #2: pg_locks classid/objid params must be non-negative.');

        // Bug #20: MySQL GET_LOCK / IS_USED_LOCK / RELEASE_LOCK enforce <= 64-char limit
        $longName = 'paymos-paymenter-invoice:' . str_repeat('a', 64); // 89 chars (> 64!)
        $mysqlPdo = new RecordingPdo('mysql', true, false);
        $mysqlDriver = new PdoDbDriver($mysqlPdo);
        assertTrue($mysqlDriver->acquireNamedLock($longName, 5), 'MySQL acquireNamedLock with 89-char name succeeds.');
        assertTrue($mysqlDriver->ownsNamedLock($longName), 'MySQL ownsNamedLock with 89-char name succeeds.');
        $mysqlDriver->releaseNamedLock($longName);

        $seenLockNames = [];
        foreach ($mysqlPdo->preparedCalls as $call) {
            if (str_contains($call['sql'], 'GET_LOCK') || str_contains($call['sql'], 'IS_USED_LOCK') || str_contains($call['sql'], 'RELEASE_LOCK')) {
                $arg = (string) ($call['params'][0] ?? '');
                assertTrue(strlen($arg) <= 64, 'Bug #20: MySQL lock name must never exceed 64 chars, got ' . strlen($arg));
                $seenLockNames[] = $arg;
            }
        }
        assertSame(3, count($seenLockNames), 'All 3 MySQL lock statements must execute.');
        assertSame($seenLockNames[0], $seenLockNames[1], 'acquireNamedLock and ownsNamedLock must use identical normalized lock name.');
        assertSame($seenLockNames[0], $seenLockNames[2], 'acquireNamedLock and releaseNamedLock must use identical normalized lock name.');

        // Bug #26: Single-column (PK-only) upsert falls back to INSERT IGNORE / ON CONFLICT DO NOTHING (never invalid SQL!)
        $singleColPdo = new RecordingPdo('mysql', true, false);
        $singleColDriver = new PdoDbDriver($singleColPdo, 'pfx_');
        $singleColDriver->upsert(CredentialStore::TABLE, ['setting_key' => 'only_pk'], 'setting_key');
        $lastSql = $singleColPdo->preparedCalls[count($singleColPdo->preparedCalls) - 1]['sql'] ?? '';
        assertTrue(str_contains($lastSql, 'INSERT IGNORE INTO pfx_paymos_settings'), 'Bug #26: Single-column MySQL upsert must fall back to INSERT IGNORE with prefix.');
        assertTrue(!str_contains($lastSql, 'ON DUPLICATE KEY UPDATE'), 'Bug #26: Single-column upsert must NEVER emit empty ON DUPLICATE KEY UPDATE.');
    }

    // ── 14. Bug #1: Cancelled & Draft Paymenter invoices MUST NEVER be reopened or provisioned ─
    function testBug01CancelledAndDraftInvoicesNeverReopened(): void
    {
        resetGlobals();
        $now = 1700800000;
        $clock = static function () use (&$now): int { return $now; };
        $db = new InMemoryDbDriver();

        // Case 1: Paymenter v1.5.9 cancelled invoice (positive remaining == total)
        $invCancelledV15 = new Invoice(801, '45.00', 'USD', 'cancelled', 12);
        $invCancelledV15->remaining = '45.00';
        Invoice::put($invCancelledV15);

        // Case 2: Paymenter master cancelled invoice (remaining == 0 due to credit note)
        $invCancelledMaster = new Invoice(802, '45.00', 'USD', 'cancelled', 12);
        $invCancelledMaster->remaining = '0';
        Invoice::put($invCancelledMaster);

        // Case 3: Draft invoice (positive remaining == total)
        $invDraft = new Invoice(803, '45.00', 'USD', 'draft', 12);
        $invDraft->remaining = '45.00';
        Invoice::put($invDraft);

        $api801 = auditInvoiceApi('801', 'inv_b1_801', '45', 'paid');
        $api802 = auditInvoiceApi('802', 'inv_b1_802', '45', 'paid');
        $api803 = auditInvoiceApi('803', 'inv_b1_803', '45', 'paid');
        $transport = new MockTransport([jsonResponse(200, $api801), jsonResponse(200, $api802), jsonResponse(200, $api803)]);
        $gateway = makeGateway(['mode' => 'live'], $db, $transport, $clock);
        $notified = [];
        $gateway->setAdminNotifier(static function (string $ref, string $note) use (&$notified): void {
            $notified[] = [$ref, $note];
        });

        foreach ([['801', 'inv_b1_801'], ['802', 'inv_b1_802'], ['803', 'inv_b1_803']] as [$ref, $pid]) {
            $gateway->getSnapshotStore()->save(auditSnapshot($ref, $pid, '45', $now));
        }

        foreach ([
            ['evt_b1_801', $api801, $invCancelledV15, 'cancelled', 'paymenter_801_0', '0xaudit_801'],
            ['evt_b1_802', $api802, $invCancelledMaster, 'cancelled', 'paymenter_802_0', '0xaudit_802'],
            ['evt_b1_803', $api803, $invDraft, 'draft', 'paymenter_803_0', '0xaudit_803'],
        ] as [$evtId, $apiData, $invObj, $expectedStatus, $extId, $expectedTx]) {
            $resp = $gateway->webhook(auditSignedRequest($evtId, 'invoice.paid', $apiData, $now));
            assertSame(200, $resp['status'], "Bug #1: {$evtId} must return HTTP 200 (no retry loop).");
            assertSame('invoice_not_payable', $resp['body']['reason'] ?? null, "Bug #1: {$evtId} must report invoice_not_payable.");
            assertSame($expectedStatus, $invObj->status, "Bug #1: {$evtId} must NEVER reopen or mark {$expectedStatus} invoice paid.");
            $snap = $gateway->getSnapshotStore()->findByExternalOrderId($extId);
            assertSame('paid', $snap['status'], "Bug #1: {$evtId} must persist completed snapshot for refunds.");
            assertSame($expectedTx, $snap['transaction_id'], "Bug #1: {$evtId} must persist transaction_id for refunds.");
        }

        assertSame(0, count(ExtensionHelper::$payments), 'Bug #1: ExtensionHelper::addPayment() must NEVER run for cancelled/draft invoices.');
        assertSame(3, count($notified), 'Bug #1: Admin must receive manual-review notifications for all 3 unpayable invoice payments.');
    }

    // ── 15. Bug #3: 409 Conflict preserves STATUS_CREATING & persisted products[] replay ─
    function testBug03Conflict409PreservesCreatingIntentAndProductsReplay(): void
    {
        resetGlobals();
        $now = 1700810000;
        $clock = static function () use (&$now): int { return $now; };
        $db = new InMemoryDbDriver();

        // Step 1: Initial create drops response (network error), leaving STATUS_CREATING with persisted products[]
        $dropTransport = new class implements TransportInterface {
            public int $calls = 0;
            /** @var list<array<string, mixed>> */
            public array $bodies = [];
            public function request($method, $url, array $headers, $body, $timeoutSeconds): HttpResponse
            {
                $this->calls++;
                $this->bodies[] = json_decode((string) $body, true) ?: [];
                if ($this->calls === 1) {
                    throw new \RuntimeException('Paymos HTTP error: Connection reset by peer');
                }
                if ($this->calls === 2) {
                    return jsonResponse(409, [
                        'type' => 'https://paymos.io/docs/errors/codes#idempotency_conflict',
                        'title' => 'Conflict',
                        'status' => 409,
                        'detail' => 'Idempotency conflict.',
                        'code' => 'idempotency_conflict',
                    ], ['content-type' => 'application/problem+json']);
                }
                return jsonResponse(201, [
                    'invoice_id' => 'inv_b3_recovered',
                    'payment_url' => 'https://checkout.paymos.io/inv_b3_recovered',
                    'status' => 'awaiting_client',
                    'expires_at' => 1700811800,
                ]);
            }
        };

        $gateway = makeGateway(['mode' => 'live'], $db, $dropTransport, $clock);
        $inv = new Invoice(810, '50.00', 'USD', 'pending', 77, null, [
            new InvoiceItem('Original Plan', '50.00', 1),
        ]);

        // Attempt 1: network drop leaves STATUS_CREATING (caught cleanly by Bug #11!)
        $html1 = $gateway->pay($inv, '50.00');
        assertTrue($html1 instanceof \Illuminate\Support\HtmlString, 'Dropped HTTP must return buyer-safe HTML.');
        $snapAfterDrop = $gateway->getSnapshotStore()->findByExternalOrderId('paymenter_810_0');
        assertSame('creating', $snapAfterDrop['status'], 'Intent stays in STATUS_CREATING after dropped response.');

        // Now modify invoice items BEFORE retry!
        $inv->items = [new InvoiceItem('Edited Plan Name', '50.00', 1)];

        // Attempt 2: Paymos returns 409 idempotency_conflict -> MUST NOT mark create_failed and MUST replay ORIGINAL products!
        $html2 = $gateway->pay($inv, '50.00');
        assertTrue($html2 instanceof \Illuminate\Support\HtmlString, '409 returns buyer-safe HTML.');
        assertSame('paymenter_810_0', $dropTransport->bodies[1]['external_order_id'], 'Replay must keep exact external_order_id.');
        assertSame('Original Plan', $dropTransport->bodies[1]['products'][0]['title'] ?? null, 'Bug #3: Replay MUST send originally persisted products[], not modified items.');

        $snapAfter409 = $gateway->getSnapshotStore()->findByExternalOrderId('paymenter_810_0');
        assertSame('creating', $snapAfter409['status'], 'Bug #3: 409 idempotency_conflict MUST NOT mark STATUS_CREATING as create_failed.');

        // Attempt 3: Recovery succeeds on the SAME external_order_id (no duplicate paymenter_810_1 minted!)
        $url3 = $gateway->pay($inv, '50.00');
        assertSame('https://checkout.paymos.io/inv_b3_recovered', $url3, 'Recovery succeeds without minting a duplicate.');
        assertSame('paymenter_810_0', $dropTransport->bodies[2]['external_order_id'], 'Bug #3: Still paymenter_810_0, ZERO duplicate live invoices.');
        assertSame(null, $gateway->getSnapshotStore()->findByExternalOrderId('paymenter_810_1'), 'No duplicate renewal attempt may exist.');
    }

    // ── 16. Bug #4: Verified tx_hash priority, snapshot non-downgrade, and per-invoice locking ─
    function testBug04PerInvoiceLockingVerifiedTxHashAndNoDowngrade(): void
    {
        resetGlobals();
        $now = 1700820000;
        $clock = static function () use (&$now): int { return $now; };
        $db = new InMemoryDbDriver();

        $inv = new Invoice(820, '35.00', 'USD', 'pending', 42);
        Invoice::put($inv);

        // Webhook omits payment.transfers, while reverse-verify GET returns confirmed tx_hash
        $webhookData = [
            'invoice_id' => 'inv_b4_820',
            'project_id' => 'prj_paymenter_live_001',
            'status' => 'paid',
            'is_test' => false,
            'order' => ['external_id' => 'paymenter_820_0', 'amount' => '35', 'currency' => 'USD'],
        ];
        $verifiedApiData = array_merge($webhookData, [
            'payment' => ['transfers' => [['status' => 'confirmed', 'tx_hash' => '0xverified_tx_820']]],
        ]);
        $transport = new MockTransport([jsonResponse(200, $verifiedApiData)]);
        $gateway = makeGateway(['mode' => 'live'], $db, $transport, $clock);
        $gateway->getSnapshotStore()->save(auditSnapshot('820', 'inv_b4_820', '35', $now));

        // Lock contention test: while another worker holds paymos-paymenter-order:820, webhook returns 409 & releases event!
        assertTrue($db->acquireNamedLock('paymos-paymenter-order:820', 0), 'Simulate competing worker holding invoice lock.');
        $reqBusy = auditSignedRequest('evt_b4_busy', 'invoice.paid', $webhookData, $now);
        $transportBusy = new MockTransport([jsonResponse(200, $verifiedApiData)]);
        $gwBusy = makeGateway(['mode' => 'live'], $db, $transportBusy, $clock);
        $busyResp = $gwBusy->webhook($reqBusy);
        assertSame(409, $busyResp['status'], 'Bug #4: Locked invoice webhook must return 409 event_in_progress.');
        assertSame(false, (new PdoEventStore($db, $clock))->isCommitted('evt_b4_busy'), 'Bug #4: 409 lock contention must release event reservation.');
        $db->releaseNamedLock('paymos-paymenter-order:820');

        // Normal webhook succeeds and uses verified GET's tx_hash (NOT fallback inv_b4_820)
        $okResp = $gateway->webhook(auditSignedRequest('evt_b4_paid', 'invoice.paid', $webhookData, $now));
        assertSame(200, $okResp['status'], 'Webhook succeeds once lock is free.');
        assertSame('0xverified_tx_820', ExtensionHelper::$payments[0]['transaction_id'], 'Bug #4: Must prefer confirmed tx_hash from reverse-verified invoice.');

        // Non-downgrade guard: late confirming / awaiting_payment calls must NEVER overwrite paid snapshot!
        $snaps = $gateway->getSnapshotStore();
        $snaps->updateStatusByExternalOrderId('paymenter_820_0', 'confirming');
        assertSame('paid', $snaps->findByExternalOrderId('paymenter_820_0')['status'], 'Bug #4: updateStatusByExternalOrderId must refuse downgrade from paid to confirming.');
        $snaps->updateStatus('inv_b4_820', 'awaiting_payment');
        assertSame('paid', $snaps->findByExternalOrderId('paymenter_820_0')['status'], 'Bug #4: updateStatus must refuse downgrade from paid to awaiting_payment.');
        $snaps->save(array_merge($snaps->findByExternalOrderId('paymenter_820_0'), ['status' => 'created']));
        assertSame('paid', $snaps->findByExternalOrderId('paymenter_820_0')['status'], 'Bug #4: save() must refuse downgrade from paid to created.');
        assertSame(1, count($snaps->findPaidByPlatformRef('820')), 'Paid snapshot remains visible to refunds.');
    }

    // ── 17. Bugs #5 & #12: Zero remaining / non-pending reject + Paymenter v1.5.9 float drift ─
    function testBug05And12ZeroRemainingNonPendingAndFloatDrift(): void
    {
        resetGlobals();
        $now = 1700830000;
        $clock = static function () use (&$now): int { return $now; };
        $db = new InMemoryDbDriver();
        $transport = new MockTransport([
            jsonResponse(201, ['invoice_id' => 'inv_drift_1', 'payment_url' => 'https://checkout.paymos.io/inv_drift_1', 'status' => 'awaiting_client']),
            jsonResponse(201, ['invoice_id' => 'inv_drift_2', 'payment_url' => 'https://checkout.paymos.io/inv_drift_2', 'status' => 'awaiting_client']),
        ]);
        $gateway = makeGateway(['mode' => 'live'], $db, $transport, $clock);

        // Bug #5: $invoice->remaining === 0 with positive $invoice->total must NEVER fall through and charge full total!
        foreach ([0, 0.0, '0', '0.00', 100.00 - 100.00, 1.0E-5] as $zeroRemaining) {
            $invZero = new Invoice(830, '99.00', 'USD', 'pending', 10);
            $invZero->remaining = $zeroRemaining;
            $res = $gateway->pay($invZero, $zeroRemaining);
            assertTrue($res instanceof \Illuminate\Support\HtmlString, 'Bug #5: Zero remaining must return error HTML, never a checkout URL.');
        }

        // Bug #5: Non-pending invoices (paid, cancelled, draft) must be rejected with 0 HTTP calls!
        foreach (['paid', 'cancelled', 'draft'] as $nonPendingStatus) {
            $invNonPending = new Invoice(831, '99.00', 'USD', $nonPendingStatus, 10);
            $invNonPending->remaining = '99.00';
            $res = $gateway->pay($invNonPending, '99.00');
            assertTrue($res instanceof \Illuminate\Support\HtmlString, "Bug #5: {$nonPendingStatus} invoice must return error HTML.");
        }
        assertSame(0, count($transport->requests()), 'Bug #5: Zero HTTP calls allowed for zero-remaining or non-pending invoices.');

        // Bug #12: Paymenter v1.5.9 PHP float subtraction drift (100.10 - 100.00 = 0.099999999999994; 1000.10 - 1000.00 = 0.10000000000002)
        $invDrift1 = new Invoice(832, 100.10, 'USD', 'pending', 10);
        $invDrift1->remaining = 100.10 - 100.00;
        $url1 = $gateway->pay($invDrift1, $invDrift1->remaining);
        assertSame('https://checkout.paymos.io/inv_drift_1', $url1, 'Bug #12: Float drift 100.10 - 100.00 must produce clean checkout.');
        $body1 = json_decode((string) $transport->requests()[0]['body'], true);
        assertSame('0.1', $body1['amount'], 'Bug #12: 100.10 - 100.00 must normalize to "0.1", not 0.099999999999994.');

        $invDrift2 = new Invoice(833, 1000.10, 'USD', 'pending', 10);
        $invDrift2->remaining = 1000.10 - 1000.00;
        $url2 = $gateway->pay($invDrift2, $invDrift2->remaining);
        assertSame('https://checkout.paymos.io/inv_drift_2', $url2, 'Bug #12: Float drift 1000.10 - 1000.00 must produce clean checkout.');
        $body2 = json_decode((string) $transport->requests()[1]['body'], true);
        assertSame('0.1', $body2['amount'], 'Bug #12: 1000.10 - 1000.00 must normalize to "0.1", not 0.10000000000002.');
    }

    // ── 18. Bugs #7, #8, #24: CreateGateway fresh install, subdir URLs, Blade/Alpine, Livewire update, slow_down & poll reason ─
    function testBug07_08_24CreateGatewaySubdirBladeLivewireAndSlowDown(): void
    {
        resetGlobals();
        $now = 1700840000;
        $clock = static function () use (&$now): int { return $now; };
        $db = new InMemoryDbDriver();

        // Bug #7: Fresh install (/admin/gateways/create): Gateway NOT saved yet, View namespace NOT booted yet
        GatewayModel::$existsOverride = false;
        Route::$hasOverride = false;
        \PaymosTestGlobalState::$baseUrl = 'https://example.com/billing';
        $freshGw = makeGateway(['mode' => 'sandbox'], $db, new MockTransport([]), $clock, false);
        $cfgFields = $freshGw->getConfig();
        assertTrue(isset(View::$namespaces['paymos']), 'Bug #7: getConfig() must register paymos view namespace even before boot().');
        $connectHtml = (string) $cfgFields[0]['label'];
        assertTrue(str_contains($connectHtml, 'paymos-connect-save-first'), 'Bug #7: Unsaved gateway must show save-first guidance.');
        assertTrue(str_contains($connectHtml, 'https://example.com/billing/extensions/gateways/paymos/admin/connect/start'), 'Bug #7: Connect startUrl must preserve subdirectory APP_URL.');

        // Verify both Blade templates execute their @php blocks cleanly, use Alpine x-data, ZERO <script>, and RFC 8628 slow_down
        foreach (['connect.blade.php', 'refunds-panel.blade.php'] as $tplName) {
            $tpl = (string) file_get_contents(dirname(__DIR__) . '/resources/views/' . $tplName);
            assertTrue(!str_contains($tpl, '<script'), "Bug #7: {$tplName} must NOT contain raw <script> tags (breaks Livewire morphing/SPA).");
            assertTrue(str_contains($tpl, 'x-data='), "Bug #7: {$tplName} must use Alpine x-data.");
            assertTrue(str_contains($tpl, 'x-on:click='), "Bug #7: {$tplName} must use Alpine x-on:click.");
            assertTrue(str_contains($tpl, 'data-paymos-config='), "Bug #7: {$tplName} must pass JSON safely via data-paymos-config attribute.");

            // Actually execute the @php ... @endphp block in PHP to verify runtime safety and valid JSON config!
            assertTrue(preg_match('/@php\b(.*?)@endphp/s', $tpl, $m) === 1, "{$tplName} must contain a @php block.");
            $execClosure = static function (string $code, array $vars): array {
                extract($vars, EXTR_SKIP);
                eval($code);
                return get_defined_vars();
            };
            if ($tplName === 'connect.blade.php') {
                $outVars = $execClosure($m[1], [
                    'connected' => true,
                    'gatewaySaved' => false,
                    'labels' => Translation::all('tr'), // Turkish quotes test escaping safety!
                    'webhookUrl' => 'https://example.com/billing/extensions/gateways/paymos/webhook',
                    'startUrl' => 'https://example.com/billing/extensions/gateways/paymos/admin/connect/start',
                    'pollUrl' => 'https://example.com/billing/extensions/gateways/paymos/admin/connect/poll',
                    'disconnectUrl' => 'https://example.com/billing/extensions/gateways/paymos/admin/connect/disconnect',
                    'csrfToken' => 'csrf_123',
                ]);
                $decodedCfg = json_decode((string) ($outVars['encodedConfig'] ?? ''), true);
                assertTrue(is_array($decodedCfg), 'connect.blade.php @php block must emit valid JSON config.');
                assertSame('https://example.com/billing/extensions/gateways/paymos/admin/connect/start', $decodedCfg['startUrl'] ?? null, 'connect.blade.php must preserve subdir startUrl.');
                assertSame(false, $decodedCfg['gatewaySaved'] ?? null, 'connect.blade.php must propagate gatewaySaved=false.');
            } else {
                $outVars = $execClosure($m[1], [
                    'panel' => [
                        'invoice_id' => '840',
                        'labels' => Translation::all('de'),
                        'intents' => [],
                        'external' => [],
                        'available_modes' => ['full'],
                        'tokens' => ['full' => RefundIntentStore::uuid()],
                        'reconnect_required' => false,
                    ],
                    'submitUrl' => 'https://example.com/billing/extensions/gateways/paymos/admin/refunds/submit',
                    'checkUrl' => 'https://example.com/billing/extensions/gateways/paymos/admin/refunds/check',
                    'csrfToken' => 'csrf_456',
                ]);
                $decodedCfg = json_decode((string) ($outVars['encodedConfig'] ?? ''), true);
                assertTrue(is_array($decodedCfg), 'refunds-panel.blade.php @php block must emit valid JSON config.');
                assertSame('https://example.com/billing/extensions/gateways/paymos/admin/refunds/submit', $decodedCfg['submitUrl'] ?? null, 'refunds-panel.blade.php must preserve subdir submitUrl.');
            }
        }
        $connectBlade = (string) file_get_contents(dirname(__DIR__) . '/resources/views/connect.blade.php');
        assertTrue(str_contains($connectBlade, 'intervalMs += 5000'), 'Bug #24: connect.blade.php must permanently increase intervalMs += 5000 on slow_down (RFC 8628).');

        // Bug #8: Filament refunds panel survives Livewire POST /paymenter/update (route name = paymenter.livewire.update)
        GatewayModel::$existsOverride = true;
        Route::$hasOverride = true;
        $inv840 = new Invoice(840, '30.00', 'USD', 'paid', 10);
        $inv840->remaining = '0';
        $inv840->transactions = [new InvoiceTransaction(1, 840, '0xtx_840', '30.00')];
        Invoice::put($inv840);
        $gw = makeGateway(['mode' => 'live'], $db, new MockTransport([]), $clock);
        $row840 = auditSnapshot('840', 'inv_lw_840', '30', $now, 'paid');
        $row840['transaction_id'] = '0xtx_840';
        $gw->getSnapshotStore()->save($row840);
        FilamentView::reset();
        $gw->boot();
        $hookFn = FilamentView::$hooks[1]['hook'];
        $adminUser = new PaymenterUserStub(1, ['admin.invoices.update']);

        $makeRoute = static function (?string $name, mixed $record, string $action = ''): object {
            return new class($name, $record, $action) {
                private ?string $name;
                private mixed $record;
                private string $action;
                public function __construct(?string $name, mixed $record, string $action) {
                    $this->name = $name; $this->record = $record; $this->action = $action;
                }
                public function getName(): ?string { return $this->name; }
                public function getActionName(): string { return $this->action; }
                public function parameter(string $key): mixed { return $key === 'record' ? $this->record : null; }
            };
        };

        Route::$matcher = static function (Request $req) use ($makeRoute): ?object {
            if (str_contains($req->requestUri, '/admin/invoices/840/edit')) {
                return $makeRoute('filament.admin.resources.invoices.edit', '840', 'App\\Admin\\Resources\\InvoiceResource\\Pages\\EditInvoice');
            }
            if (str_contains($req->requestUri, '/admin/users/840/edit')) {
                return $makeRoute('filament.admin.resources.users.edit', '840', 'App\\Admin\\Resources\\UserResource\\Pages\\EditUser');
            }
            return null;
        };

        // Livewire update from EditInvoice #840 MUST render panel with subdirectory submitUrl!
        $lwInvoiceReq = new Request(
            '',
            ['X-Livewire' => 'true'],
            $adminUser,
            'tok',
            [],
            'https://example.com',
            $makeRoute('paymenter.livewire.update', null, ''),
            'https://example.com/billing/admin/invoices/840/edit'
        );
        \PaymosTestGlobalState::$currentRequest = $lwInvoiceReq;
        $lwRendered = (string) $hookFn();
        assertTrue(str_contains($lwRendered, 'paymos-refunds-panel'), 'Bug #8: Refunds panel must survive Livewire POST /paymenter/update on EditInvoice.');
        assertTrue(str_contains($lwRendered, 'https://example.com/billing/extensions/gateways/paymos/admin/refunds/submit'), 'Bug #7: Refund submitUrl must preserve subdirectory APP_URL.');

        // Livewire update from EditUser #840 MUST still return ''!
        $lwUserReq = new Request(
            '',
            ['X-Livewire' => 'true'],
            $adminUser,
            'tok',
            [],
            'https://example.com',
            $makeRoute('paymenter.livewire.update', null, ''),
            'https://example.com/billing/admin/users/840/edit'
        );
        \PaymosTestGlobalState::$currentRequest = $lwUserReq;
        assertSame('', (string) $hookFn(), 'Bug #8 / R4: Livewire update from EditUser MUST NOT render Invoice #840 refunds panel.');

        // Livewire snapshot fallback (when Route::getRoutes()->match() returns null)
        Route::$matcher = null;
        $lwSnapBody = json_encode([
            'components' => [
                ['snapshot' => json_encode(['memo' => ['name' => 'app.admin.resources.invoice-resource.pages.edit-invoice', 'path' => 'admin/invoices/840/edit']])],
            ],
        ]);
        \PaymosTestGlobalState::$currentRequest = new Request(
            (string) $lwSnapBody,
            ['X-Livewire' => 'true'],
            $adminUser,
            'tok',
            [],
            'https://example.com',
            $makeRoute('paymenter.livewire.update', null, '')
        );
        assertTrue(str_contains((string) $hookFn(), 'paymos-refunds-panel'), 'Bug #8: Livewire snapshot fallback must keep refunds panel visible.');

        // Bug #24: connectPoll() surfaces actionable server error description (e.g. max 10 webhook endpoints)
        $pollErrTransport = new MockTransport([
            jsonResponse(200, [
                'device_code' => 'dc_limit',
                'user_code' => 'LIMT-0001',
                'verification_uri_complete' => 'https://app.paymos.io/connect/approve?code=LIMT-0001',
                'expires_in' => 600,
                'interval' => 5,
            ]),
            jsonResponse(400, [
                'error' => 'webhook_limit_reached',
                'error_description' => 'Maximum 10 webhook endpoints per environment reached.',
            ]),
        ]);
        $pollDb = new InMemoryDbDriver();
        $pollGw = makeGateway(['mode' => 'sandbox'], $pollDb, $pollErrTransport, $clock, false);
        $gwAdmin = new PaymenterUserStub(2, ['admin.gateways.update']);
        assertSame(200, $pollGw->connectStart(new Request('{}', ['X-CSRF-TOKEN' => 't'], $gwAdmin, 't'))['status'], 'Start succeeds.');
        $pollErr = $pollGw->connectPoll(new Request('{}', ['X-CSRF-TOKEN' => 't'], $gwAdmin, 't'));
        assertSame(400, $pollErr['status'], 'Bug #24: Poll failure returns 400.');
        assertSame(
            'Maximum 10 webhook endpoints per environment reached.',
            $pollErr['body']['error'] ?? null,
            'Bug #24: connectPoll() must surface actionable server error description.'
        );
    }

    // ── 19. Bug #9: Full refund of CMSP-11 (paid another way) & cancelled late-paid invoice ─
    function testBug09Cmsp11AndCancelledUnrecordedRefundProjection(): void
    {
        resetGlobals();
        $now = 1700850000;
        $clock = static function () use (&$now): int { return $now; };
        $db = new InMemoryDbDriver();
        $admin = new PaymenterUserStub(1, ['admin.invoices.update']);

        // Invoice #901: Paid via Stripe (InvoiceTransaction has Stripe's tx_id, NOT Paymos's 0xpaymos_901!)
        $inv901 = new Invoice(901, '60.00', 'USD', 'paid', 42);
        $inv901->remaining = '0';
        $inv901->transactions = [new InvoiceTransaction(1, 901, 'ch_stripe_901', '60.00')];
        Invoice::put($inv901);

        // Invoice #902: Cancelled invoice that received a late Paymos payment (Bug #1 -> invoice_not_payable, 0 InvoiceTransactions)
        $inv902 = new Invoice(902, '40.00', 'USD', 'cancelled', 42);
        $inv902->remaining = '40.00';
        Invoice::put($inv902);

        $refundTransport = new class implements TransportInterface {
            /** @var array<string, string> */
            private array $extByInv = [];
            public function request($method, $url, array $headers, $body, $timeoutSeconds): HttpResponse
            {
                $path = (string) parse_url($url, PHP_URL_PATH);
                if ($method === 'POST' && $path === '/v1/refunds') {
                    $decoded = json_decode((string) $body, true);
                    $invId = (string) $decoded['invoice_id'];
                    $this->extByInv[$invId] = (string) $decoded['external_order_id'];
                    $wdId = 'wd_' . $invId;
                    return jsonResponse(201, ['withdrawal_id' => $wdId, 'status' => 'completed']);
                }
                if ($method === 'GET' && str_starts_with($path, '/v1/refunds/wd_')) {
                    $invId = substr($path, strlen('/v1/refunds/wd_'));
                    $amount = $invId === 'inv_901' ? '60' : '40';
                    return jsonResponse(200, [
                        'withdrawal_id' => 'wd_' . $invId,
                        'invoice_id' => $invId,
                        'project_id' => 'prj_paymenter_live_001',
                        'mode' => 'full',
                        'external_order_id' => $this->extByInv[$invId] ?? '',
                        'status' => 'completed',
                        'amount' => $amount,
                        'currency' => 'USDT',
                        'network' => 'TRON',
                        'first_sender' => 'TFirstSender901902000000000000000000',
                        'is_test' => false,
                    ]);
                }
                if ($method === 'GET' && ($path === '/v1/invoices/inv_901' || $path === '/v1/invoices/inv_902')) {
                    $num = $path === '/v1/invoices/inv_901' ? '901' : '902';
                    $amount = $num === '901' ? '60' : '40';
                    return jsonResponse(200, [
                        'invoice_id' => 'inv_' . $num,
                        'project_id' => 'prj_paymenter_live_001',
                        'status' => 'paid',
                        'is_test' => false,
                        'order' => ['external_id' => 'paymenter_' . $num . '_0', 'amount' => $amount, 'currency' => 'USD'],
                        'refund_summary' => [
                            'can_refund_full' => true,
                            'can_refund_overpayment' => false,
                            'full_refund_amount' => $amount,
                            'overpayment_refund_amount' => null,
                        ],
                    ]);
                }
                return jsonResponse(200, ['items' => [], 'next_cursor' => null]);
            }
        };

        $gateway = makeGateway(['mode' => 'live'], $db, $refundTransport, $clock);
        $snap901 = auditSnapshot('901', 'inv_901', '60', $now, 'paid');
        $snap901['transaction_id'] = '0xpaymos_901';
        $gateway->getSnapshotStore()->save($snap901);

        $snap902 = auditSnapshot('902', 'inv_902', '40', $now, 'paid');
        $snap902['transaction_id'] = '0xpaymos_902';
        $gateway->getSnapshotStore()->save($snap902);

        // CMSP-11 invoice #901: panel offers full refund, submit completes cleanly WITHOUT crashing or cancelling Stripe-paid invoice!
        $panel901 = $gateway->refundPanel(new Request('', [], $admin), '901');
        assertSame(['full'], $panel901['body']['available_modes'], 'Bug #9: CMSP-11 duplicate-paid invoice must offer full refund.');
        $sub901 = $gateway->refundSubmit(new Request(
            json_encode(['invoice_id' => '901', 'mode' => 'full', 'request_token' => RefundIntentStore::uuid()]),
            ['X-CSRF-TOKEN' => 'tok'],
            $admin,
            'tok'
        ));
        assertSame(200, $sub901['status'], 'Bug #9: CMSP-11 full refund must succeed.');
        assertSame('completed', $sub901['body']['cash_state'], 'Bug #9: CMSP-11 cash_state must be completed.');
        assertSame('applied', $sub901['body']['projection_state'], 'Bug #9: CMSP-11 projection_state must be applied (NOT native_review crash!).');
        assertSame('paid', $inv901->status, 'Bug #9: Stripe-paid invoice #901 MUST remain paid!');
        assertSame(0, count(ExtensionHelper::$refundLocallyCalls), 'Bug #9: Must NOT debit Paymenter ledger for unrecorded duplicate Paymos payment.');

        // Cancelled invoice #902 with late Paymos payment: also refunds cleanly without touching cancelled Paymenter invoice!
        $panel902 = $gateway->refundPanel(new Request('', [], $admin), '902');
        assertSame(['full'], $panel902['body']['available_modes'], 'Bug #9/#1: Cancelled invoice with late Paymos payment must offer full refund.');
        $sub902 = $gateway->refundSubmit(new Request(
            json_encode(['invoice_id' => '902', 'mode' => 'full', 'request_token' => RefundIntentStore::uuid()]),
            ['X-CSRF-TOKEN' => 'tok'],
            $admin,
            'tok'
        ));
        assertSame(200, $sub902['status'], 'Bug #9/#1: Cancelled invoice refund must succeed.');
        assertSame('applied', $sub902['body']['projection_state'], 'Bug #9/#1: Projection must reach applied cleanly.');
        assertSame('cancelled', $inv902->status, 'Bug #9/#1: Cancelled invoice remains cancelled.');
    }

    // ── 20. Bugs #10 & #11: Webhook transient 503 + zero SQL leak, and pay() catching \Throwable ─
    function testBug10And11WebhookTransient503AndPayThrowableCatch(): void
    {
        resetGlobals();
        $now = 1700860000;
        $clock = static function () use (&$now): int { return $now; };
        $db = new InMemoryDbDriver();

        $inv = new Invoice(860, '20.00', 'USD', 'pending', 42);
        Invoice::put($inv);
        $apiData = auditInvoiceApi('860', 'inv_860', '20', 'paid');

        // 1. PDOException leaking SQL query -> HTTP 503 with static temporary_failure (ZERO SQL leaked!)
        $gwPdo = makeGateway(['mode' => 'live'], $db, new MockTransport([jsonResponse(200, $apiData)]), $clock);
        $gwPdo->getSnapshotStore()->save(auditSnapshot('860', 'inv_860', '20', $now));
        ExtensionHelper::$throwOnNextPayment = new \PDOException('SQLSTATE[42S02]: Base table paymos_settings SELECT secret_col failed');
        $pdoResp = $gwPdo->webhook(auditSignedRequest('evt_860_pdo', 'invoice.paid', $apiData, $now));
        assertSame(503, $pdoResp['status'], 'Bug #10: PDOException must return HTTP 503.');
        assertSame(['error' => 'temporary_failure'], $pdoResp['body'], 'Bug #10: 503 response must NEVER leak SQL or PDO error message.');
        assertSame(false, (new PdoEventStore($db, $clock))->isCommitted('evt_860_pdo'), 'Event reservation released on 503.');

        // 2. Upstream 503 UnavailableException during reverse verify -> HTTP 503
        $gw503 = makeGateway(['mode' => 'live'], $db, new MockTransport([
            jsonResponse(503, ['type' => 'https://paymos.io/docs/errors/codes#unavailable', 'title' => 'Unavailable', 'status' => 503, 'detail' => 'db down', 'code' => 'unavailable']),
            jsonResponse(503, ['type' => 'https://paymos.io/docs/errors/codes#unavailable', 'title' => 'Unavailable', 'status' => 503, 'detail' => 'db down', 'code' => 'unavailable']),
            jsonResponse(503, ['type' => 'https://paymos.io/docs/errors/codes#unavailable', 'title' => 'Unavailable', 'status' => 503, 'detail' => 'db down', 'code' => 'unavailable']),
        ]), $clock);
        $resp503 = $gw503->webhook(auditSignedRequest('evt_860_503', 'invoice.paid', $apiData, $now));
        assertSame(503, $resp503['status'], 'Bug #10: Upstream 503 must return HTTP 503.');
        assertSame(['error' => 'temporary_failure'], $resp503['body'], 'Bug #10: Upstream 503 must return static temporary_failure.');

        // 3. CurlTransport network timeout (\RuntimeException) -> HTTP 503
        $timeoutTransport = new class implements TransportInterface {
            public function request($method, $url, array $headers, $body, $timeoutSeconds): HttpResponse
            {
                throw new \RuntimeException('Paymos HTTP error: Operation timed out after 30000 milliseconds');
            }
        };
        $gwTimeout = makeGateway(['mode' => 'live'], $db, $timeoutTransport, $clock);
        $respTimeout = $gwTimeout->webhook(auditSignedRequest('evt_860_to', 'invoice.paid', $apiData, $now));
        assertSame(503, $respTimeout['status'], 'Bug #10: CurlTransport timeout must return HTTP 503.');
        assertSame(['error' => 'temporary_failure'], $respTimeout['body'], 'Bug #10: Timeout must not leak internal curl message.');

        // 4. Bug #11: Paymos::pay() catches network timeouts, missing config, and missing currency -> safe HtmlString!
        $htmlTimeout = $gwTimeout->pay(new Invoice(861, '20.00', 'USD', 'pending', 10), '20.00');
        assertTrue($htmlTimeout instanceof \Illuminate\Support\HtmlString, 'Bug #11: CurlTransport timeout in pay() must return HtmlString.');
        assertTrue(!str_contains((string) $htmlTimeout, 'timed out'), 'Bug #11: Raw curl error must not leak to buyer.');

        $unconfiguredDb = new InMemoryDbDriver();
        $unconfiguredGw = makeGateway(['mode' => 'live'], $unconfiguredDb, new MockTransport([]), $clock, false);
        $htmlNoCfg = $unconfiguredGw->pay(new Invoice(862, '20.00', 'USD', 'pending', 10), '20.00');
        assertTrue($htmlNoCfg instanceof \Illuminate\Support\HtmlString, 'Bug #11: Unconfigured credentials in pay() must return HtmlString.');

        $missingCurrencyInv = new Invoice(863, '20.00', '', 'pending', 10);
        $htmlNoCur = $gwPdo->pay($missingCurrencyInv, '20.00');
        assertTrue($htmlNoCur instanceof \Illuminate\Support\HtmlString, 'Bug #11: Missing currency in pay() must return HtmlString.');
    }

    // ── 21. Bug #14: CredentialStore APP_PREVIOUS_KEYS rotation & transparent re-seal ─
    function testBug14CredentialStoreAppPreviousKeysRotation(): void
    {
        resetGlobals();
        $db = new InMemoryDbDriver();
        $oldKey = 'base64:' . base64_encode(str_repeat('A', 32));
        $newKey = 'base64:' . base64_encode(str_repeat('B', 32));
        $wrongKey = 'base64:' . base64_encode(str_repeat('C', 32));

        $oldStore = new CredentialStore($db, static fn (): string => $oldKey, static fn (): int => 1700870000);
        $oldStore->saveCredentials(connectedEnvironments(true));
        $oldStore->saveState(['device_code' => 'dc_rotate_1', 'expires_in' => 600]);
        $cipherBefore = (string) $db->selectOne(CredentialStore::TABLE, ['setting_key' => 'credentials_v1'])['setting_value'];

        // Rotate APP_KEY to $newKey with $oldKey in APP_PREVIOUS_KEYS -> decrypts AND transparently re-seals!
        $rotatedStore = new CredentialStore(
            $db,
            static fn (): string => $newKey,
            static fn (): int => 1700870010,
            static fn (): array => [$wrongKey, $oldKey]
        );
        $loaded = $rotatedStore->loadCredentials();
        assertSame('prj_paymenter_live_001', $loaded['live']['project_id'], 'Bug #14: Credentials must decrypt via APP_PREVIOUS_KEYS.');
        assertSame('dc_rotate_1', $rotatedStore->loadState()['device_code'], 'Bug #14: Connect state must decrypt via APP_PREVIOUS_KEYS.');

        $cipherAfter = (string) $db->selectOne(CredentialStore::TABLE, ['setting_key' => 'credentials_v1'])['setting_value'];
        assertTrue($cipherBefore !== $cipherAfter, 'Bug #14: Envelope must be transparently re-sealed under the new app.key.');

        // Now remove APP_PREVIOUS_KEYS entirely -> reads directly under $newKey!
        $newOnlyStore = new CredentialStore($db, static fn (): string => $newKey, static fn (): int => 1700870020);
        assertSame('prj_paymenter_live_001', $newOnlyStore->loadCredentials()['live']['project_id'], 'Bug #14: Re-sealed envelope decrypts with new key alone.');

        // Unrelated key still fails closed!
        $badStore = new CredentialStore($db, static fn (): string => $wrongKey, static fn (): int => 1700870020, static fn (): array => []);
        $threw = false;
        try {
            $badStore->loadCredentials();
        } catch (\RuntimeException $e) {
            $threw = true;
        }
        assertTrue($threw, 'Bug #14: Unrelated key must still fail closed.');
    }

    // ── 22. Bug #15: Paymos::refund() & hasValidCsrfToken() fail-closed + real Paymenter User ─
    function testBug15FailClosedRefundAndCsrfAndRealPaymenterUser(): void
    {
        resetGlobals();
        $now = 1700880000;
        $clock = static function () use (&$now): int { return $now; };
        $db = new InMemoryDbDriver();
        $transport = new MockTransport([]);
        $gateway = makeGateway(['mode' => 'live'], $db, $transport, $clock);

        $inv = new Invoice(880, '25.00', 'USD', 'paid', 10);
        $tx = new InvoiceTransaction(1, 880, '0xtx_880', '25.00');
        $inv->transactions = [$tx];
        Invoice::put($inv);
        $snap = auditSnapshot('880', 'inv_880', '25', $now, 'paid');
        $snap['transaction_id'] = '0xtx_880';
        $gateway->getSnapshotStore()->save($snap);

        // 1. Unauthenticated Paymos::refund() (Auth::user() === null) MUST throw refund_admin_access_denied!
        Auth::$currentUser = null;
        $deniedNull = '';
        try {
            $gateway->refund($tx, '25.00');
        } catch (\RuntimeException $e) {
            $deniedNull = $e->getMessage();
        }
        assertSame('refund_admin_access_denied', $deniedNull, 'Bug #15: Unauthenticated Paymos::refund() must fail closed.');

        // 2. Customer without admin.invoices.update MUST also be denied!
        Auth::$currentUser = new PaymenterUserStub(99, ['client.invoices.view']);
        $deniedCust = '';
        try {
            $gateway->refund($tx, '25.00');
        } catch (\RuntimeException $e) {
            $deniedCust = $e->getMessage();
        }
        assertSame('refund_admin_access_denied', $deniedCust, 'Bug #15: Customer Paymos::refund() must fail closed.');
        assertSame(0, count($transport->requests()), 'Bug #15: 0 HTTP calls on unauthorized refund().');

        // 3. Missing session ($sessionCsrfToken = null) on POST admin route MUST fail closed with HTTP 419!
        $realAdmin = new PaymenterUserStub(1, ['admin.gateways.update', 'admin.invoices.update']);
        $noSessionReq = new Request('{}', ['X-CSRF-TOKEN' => 'any'], $realAdmin, null);
        assertSame(419, $gateway->connectStart($noSessionReq)['status'], 'Bug #15: Absent session CSRF token must return 419 (fail closed).');
        assertSame(419, $gateway->refundSubmit($noSessionReq)['status'], 'Bug #15: Absent session CSRF token on refundSubmit must return 419.');
        assertSame(0, count($transport->requests()), 'Bug #15: 0 HTTP calls when session token is absent.');

        // 4. Real Paymenter User::hasPermission() (with Role having NO hasPermission) passes admin auth!
        $panelResp = $gateway->refundPanel(new Request('', [], $realAdmin), '880');
        assertSame(200, $panelResp['status'], 'Realistic PaymenterUserStub::hasPermission() must authorize refundPanel.');
    }

    // ── 23. Bug #16: RefundAdapter::callback() refund_mode, strict bool is_test, shared-project 200 ─
    function testBug16RefundCallbackRefundModeStrictBoolAndSharedProject(): void
    {
        resetGlobals();
        $now = 1700890000;
        $clock = static function () use (&$now): int { return $now; };
        $db = new InMemoryDbDriver();

        $inv = new Invoice(890, '50.00', 'USD', 'paid', 42);
        $inv->remaining = '0';
        $tx = new InvoiceTransaction(1, 890, '0xtx_890', '50.00');
        $inv->transactions = [$tx];
        Invoice::put($inv);

        $transport = new MockTransport([
            jsonResponse(200, [
                'withdrawal_id' => 'wd_rm_890',
                'invoice_id' => 'inv_890',
                'project_id' => 'prj_paymenter_live_001',
                'mode' => 'full',
                'external_order_id' => 'dash_rm_890',
                'status' => 'completed',
                'amount' => '50',
                'currency' => 'USDT',
                'network' => 'TRON',
                'first_sender' => 'TFirstSender890000000000000000000000',
                'is_test' => false,
            ]),
            jsonResponse(200, [
                'invoice_id' => 'inv_890',
                'project_id' => 'prj_paymenter_live_001',
                'status' => 'paid',
                'is_test' => false,
                'order' => ['external_id' => 'paymenter_890_0', 'amount' => '50', 'currency' => 'USD'],
            ]),
        ]);

        $gateway = makeGateway(['mode' => 'live'], $db, $transport, $clock);
        $snap = auditSnapshot('890', 'inv_890', '50', $now, 'paid');
        $snap['transaction_id'] = '0xtx_890';
        $gateway->getSnapshotStore()->save($snap);

        // 1. Shared-project external refund (invoice NOT belonging to this Paymenter install) -> HTTP 200 (NO 409 storm!)
        $sharedResp = $gateway->webhook(auditSignedRequest('evt_890_shared', 'withdrawal.completed', [
            'type' => 'refund',
            'withdrawal_id' => 'wd_other_store_1',
            'invoice_id' => 'inv_other_store_1',
            'project_id' => 'prj_paymenter_live_001',
            'refund_mode' => 'full',
            'external_order_id' => 'woocommerce_999',
            'is_test' => false,
        ], $now));
        assertSame(200, $sharedResp['status'], 'Bug #16: Shared-project unknown refund must return HTTP 200, not 409 retry storm.');

        // 2. Non-boolean is_test ("false" string) MUST be rejected strictly!
        $badBoolResp = $gateway->webhook(auditSignedRequest('evt_890_badbool', 'withdrawal.completed', [
            'type' => 'refund',
            'withdrawal_id' => 'wd_rm_890',
            'invoice_id' => 'inv_890',
            'project_id' => 'prj_paymenter_live_001',
            'refund_mode' => 'full',
            'external_order_id' => 'dash_rm_890',
            'is_test' => 'false',
        ], $now));
        assertSame(400, $badBoolResp['status'], 'Bug #16: String is_test="false" must be rejected strictly.');

        // 3. Dashboard webhook with refund_mode (without mode) MUST sync and project cleanly!
        $rmResp = $gateway->webhook(auditSignedRequest('evt_890_rm', 'withdrawal.completed', [
            'type' => 'refund',
            'withdrawal_id' => 'wd_rm_890',
            'invoice_id' => 'inv_890',
            'project_id' => 'prj_paymenter_live_001',
            'refund_mode' => 'full',
            'external_order_id' => 'dash_rm_890',
            'is_test' => false,
        ], $now));
        assertSame(200, $rmResp['status'], 'Bug #16: refund_mode-only Dashboard refund webhook must succeed.');
        assertSame('refunded', $inv->status, 'Bug #16: refund_mode-only Dashboard refund must project locally.');
    }

    // ── 24. Bug #17: Laravel connection transaction delegation, reconnect survival, console schedule guard ─
    function testBug17LaravelConnectionTransactionsReconnectAndConsoleSchedule(): void
    {
        resetGlobals();

        // 1. Verify PdoDbDriver::fromLaravel() delegates transactions to Laravel connection & survives PDO reconnect!
        $pdo1 = new RecordingPdo('mysql', true, false);
        $pdo2 = new RecordingPdo('mysql', true, false);
        $conn = new class($pdo1) {
            public \PDO $currentPdo;
            public int $txLevel = 0;
            public int $begins = 0;
            public int $commits = 0;
            public int $rollbacks = 0;
            public string $prefix = 'bill_';

            public function __construct(\PDO $pdo) { $this->currentPdo = $pdo; }
            public function getPdo(): \PDO { return $this->currentPdo; }
            public function getTablePrefix(): string { return $this->prefix; }
            public function transactionLevel(): int { return $this->txLevel; }
            public function beginTransaction(): void { $this->begins++; $this->txLevel++; }
            public function commit(): void { $this->commits++; $this->txLevel = max(0, $this->txLevel - 1); }
            public function rollBack(): void { $this->rollbacks++; $this->txLevel = max(0, $this->txLevel - 1); }
        };

        $driver = PdoDbDriver::fromLaravel(static fn (): object => $conn);
        assertSame('bill_', $driver->tablePrefix(), 'Bug #26: fromLaravel() must read getTablePrefix().');

        $driver->beginTransaction();
        assertSame(true, $driver->inTransaction(), 'Bug #17: inTransaction() delegates to Laravel transactionLevel().');
        assertSame(1, $conn->begins, 'Bug #17: beginTransaction() delegates to Laravel Connection.');
        $driver->commit();
        assertSame(1, $conn->commits, 'Bug #17: commit() delegates to Laravel Connection.');
        assertSame(false, $driver->inTransaction(), 'Transaction level returns to 0.');

        // Simulate MySQL idle timeout reconnect swapping underlying PDO object!
        $conn->currentPdo = $pdo2;
        $driver->selectOne(CredentialStore::TABLE, ['setting_key' => 'k']);
        assertSame(1, count($pdo2->preparedCalls), 'Bug #17: PdoDbDriver must dynamically use fresh reconnected PDO.');
        assertTrue(str_contains($pdo2->preparedCalls[0]['sql'], 'bill_paymos_settings'), 'Bug #26: Reconnected query preserves table prefix.');

        // 2. Paymos::boot() skips Schedule::call() on web HTTP requests (runningInConsole = false)!
        \PaymosTestGlobalState::$runningInConsole = false;
        Schedule::reset();
        $webGw = makeGateway(['mode' => 'live']);
        $webGw->boot();
        assertSame(0, count(Schedule::$events), 'Bug #17: Web HTTP requests must NOT eagerly register Schedule::call().');

        \PaymosTestGlobalState::$runningInConsole = true;
        $cliGw = makeGateway(['mode' => 'live']);
        $cliGw->boot();
        assertSame(1, count(Schedule::$events), 'Bug #17: Console/schedule:work MUST register Schedule::call().');
    }

    // ── 25. Bugs #18, #19, #21, #22, #25: Autoloader prepend, defer backoff, cursor safety, lifecycle/disconnect, admin notifier retry ─
    function testBug18_19_21_22_25LifecycleDeferCursorAtomicAndNotifier(): void
    {
        resetGlobals();
        $now = 1700900000;
        $clock = static function () use (&$now): int { return $now; };

        // Bug #18: Autoloader must be registered with prepend=true (appears at front of spl_autoload_functions)
        $loaders = spl_autoload_functions();
        assertTrue(is_array($loaders) && count($loaders) >= 1, 'Autoloader must be registered.');
        $autoloadSource = (string) file_get_contents(dirname(__DIR__) . '/src/Autoloader.php');
        assertTrue(str_contains($autoloadSource, '}, true, true);'), 'Bug #18: Autoloader::register() must pass $prepend = true.');

        // Bug #19: RefundIntentStore::defer() short backoff for recoverable refund_read_unavailable & unprojected completed
        $db19 = new InMemoryDbDriver();
        $store19 = new RefundIntentStore($db19, null, $clock);
        $installId = $store19->installationId();

        // Case A: refund_read_unavailable with candidateWithdrawalId and readRetryCount = 1 (< 6) -> 60s, NOT 86400s!
        $opCand = RefundIntentStore::uuid();
        $store19->withPaymentLock('910', function () use ($store19, $installId, $opCand, $now): void {
            $intent = new \Paymos\Plugin\RefundIntent([
                'operation_id' => $opCand,
                'request_token' => RefundIntentStore::uuid(),
                'installation_id' => $installId,
                'platform' => 'paymenter',
                'native_payment_key' => '910',
                'invoice_id' => 'inv_910',
                'project_id' => 'prj_paymenter_live_001',
                'environment' => 'live',
                'mode' => RefundStates::OVERPAYMENT,
            ]);
            $store19->createIntent($intent);
            $store19->recordReadCandidate($opCand, 'wd_cand_910', 1);
            $store19->recordState($opCand, RefundStates::REVIEW, RefundStates::NATIVE_REVIEW, 'refund_read_unavailable');
            $store19->defer($opCand, $now);
        });
        $rowCand = $db19->selectOne(RefundIntentStore::TABLE, ['operation_id' => $opCand]);
        assertSame($now + 60, (int) $rowCand['next_check'], 'Bug #19: Recoverable refund_read_unavailable must back off 60s, NOT 86400s.');

        // Once retries reach MAX_READ_RETRIES (6), defer switches to 86400s
        $store19->withPaymentLock('910', function () use ($store19, $opCand, $now): void {
            $store19->recordReadCandidate($opCand, 'wd_cand_910', 6);
            $store19->defer($opCand, $now);
        });
        $rowExhausted = $db19->selectOne(RefundIntentStore::TABLE, ['operation_id' => $opCand]);
        assertSame($now + 86400, (int) $rowExhausted['next_check'], 'Bug #19: Exhausted read retries must fall back to 86400s.');

        // Case B: cash_state = completed with projection_state = pending -> 60s, NOT 86400s!
        $opUnproj = RefundIntentStore::uuid();
        $store19->withPaymentLock('911', function () use ($store19, $installId, $opUnproj, $now): void {
            $intent = new \Paymos\Plugin\RefundIntent([
                'operation_id' => $opUnproj,
                'request_token' => RefundIntentStore::uuid(),
                'installation_id' => $installId,
                'platform' => 'paymenter',
                'native_payment_key' => '911',
                'invoice_id' => 'inv_911',
                'project_id' => 'prj_paymenter_live_001',
                'environment' => 'live',
                'mode' => RefundStates::OVERPAYMENT,
            ]);
            $store19->createIntent($intent);
            $store19->recordState($opUnproj, RefundStates::COMPLETED, RefundStates::PROJECTION_PENDING, null);
            $store19->defer($opUnproj, $now);
        });
        $rowUnproj = $db19->selectOne(RefundIntentStore::TABLE, ['operation_id' => $opUnproj]);
        assertSame($now + 60, (int) $rowUnproj['next_check'], 'Bug #19: Unprojected completed refund must back off 60s, NOT 86400s.');

        // Once projection_state = applied, defer uses 86400s
        $store19->withPaymentLock('911', function () use ($store19, $opUnproj, $now): void {
            $store19->recordState($opUnproj, RefundStates::COMPLETED, RefundStates::PROJECTION_APPLIED, null);
            $store19->defer($opUnproj, $now);
        });
        $rowApplied = $db19->selectOne(RefundIntentStore::TABLE, ['operation_id' => $opUnproj]);
        assertSame($now + 86400, (int) $rowApplied['next_check'], 'Bug #19: Applied completed refund backs off 86400s.');

        // Bug #21: Reconciler does NOT prematurely advance reconcile_cursor past unprocessed rows
        $db21 = new InMemoryDbDriver();
        $cursorSnapshotsDuringRun = [];
        $gw21 = null;
        $transport21 = new class($cursorSnapshotsDuringRun, $gw21) implements TransportInterface {
            public int $calls = 0;
            private array $snapshots;
            private ?Paymos $gw;
            public function __construct(array &$snapshots, ?Paymos &$gw) { $this->snapshots = &$snapshots; $this->gw = &$gw; }
            public function request($method, $url, array $headers, $body, $timeoutSeconds): HttpResponse
            {
                $path = (string) parse_url($url, PHP_URL_PATH);
                if ($method === 'GET' && str_starts_with($path, '/v1/invoices/')) {
                    $this->calls++;
                    if ($this->calls === 1 && $this->gw !== null) {
                        // On row 1 (before row 1 finishes), reconcile_cursor MUST NOT already be at row 50!
                        $this->snapshots[] = $this->gw->getCredentialStore()->getSetting('reconcile_cursor');
                    }
                    $id = substr($path, strlen('/v1/invoices/'));
                    $ref = substr($id, strlen('inv_c21_'));
                    return jsonResponse(200, [
                        'invoice_id' => $id,
                        'project_id' => 'prj_paymenter_live_001',
                        'status' => 'awaiting_client',
                        'is_test' => false,
                        'order' => ['external_id' => 'paymenter_' . $ref . '_0', 'amount' => '5', 'currency' => 'USD'],
                    ]);
                }
                return jsonResponse(200, ['items' => [], 'next_cursor' => null]);
            }
        };
        $gw21 = makeGateway(['mode' => 'live'], $db21, $transport21, $clock);
        for ($i = 1; $i <= 52; $i++) {
            $ref = (string) (3000 + $i);
            $r = auditSnapshot($ref, 'inv_c21_' . $ref, '5', $now, 'awaiting_client');
            $r['created_at'] = $now - 500 + $i;
            $gw21->getSnapshotStore()->save($r);
        }
        $gw21->runScheduledReconciliation(true);
        assertSame(1, count($cursorSnapshotsDuringRun), 'Bug #21: Callback must observe cursor state on row 1.');
        assertSame(null, $cursorSnapshotsDuringRun[0], 'Bug #21: reconcile_cursor must NOT be advanced to row 50 before processing row 1.');
        assertTrue($gw21->getCredentialStore()->getSetting('reconcile_cursor') !== null, 'Bug #21: Cursor is persisted after completing batch of 50.');

        // Bug #22: Gateway lifecycle hooks enabled() / disabled() / connectDisconnect() / uninstalled()
        $db22 = new InMemoryDbDriver();
        $gw22 = makeGateway(['mode' => 'live'], $db22, new MockTransport([]), $clock);
        $gw22->enabled();
        assertTrue($db22->schemaEnsured, 'Bug #22: enabled() must ensure schema.');
        $gw22->getCredentialStore()->saveState(['device_code' => 'ephemeral_dc', 'expires_in' => 600]);
        $gw22->disabled();
        assertSame([], $gw22->getCredentialStore()->loadState(), 'Bug #22: disabled() clears ephemeral connect state.');
        assertTrue($gw22->getCredentialStore()->loadCredentials() !== [], 'Bug #22: disabled() preserves credentials for in-flight webhooks/refunds.');

        $gwAdmin = new PaymenterUserStub(1, ['admin.gateways.update']);
        $cust = new PaymenterUserStub(2, []);
        assertSame(403, $gw22->connectDisconnect(new Request('{}', ['X-CSRF-TOKEN' => 't'], $cust, 't'))['status'], 'Bug #22: Disconnect rejects non-admin.');
        assertSame(419, $gw22->connectDisconnect(new Request('{}', ['X-CSRF-TOKEN' => 'bad'], $gwAdmin, 't'))['status'], 'Bug #22: Disconnect enforces CSRF.');
        $discResp = $gw22->connectDisconnect(new Request('{}', ['X-CSRF-TOKEN' => 't'], $gwAdmin, 't'));
        assertSame(200, $discResp['status'], 'Bug #22: Authorized admin disconnect succeeds.');
        assertSame([], $gw22->getCredentialStore()->loadCredentials(), 'Bug #22: Disconnect removes encrypted credentials.');

        $gw22->getCredentialStore()->saveCredentials(connectedEnvironments(true));
        $gw22->uninstalled();
        assertSame([], $gw22->getCredentialStore()->loadCredentials(), 'Bug #22: uninstalled() clears credentials.');

        // Bug #25 (Part 1): Admin notifier must NOT cache on mail failure -> retries cleanly, then caches for 24h after success!
        $db25 = new InMemoryDbDriver();
        $inv950 = new Invoice(950, '30.00', 'USD', 'pending', 42);
        Invoice::put($inv950);
        $late950 = auditInvoiceApi('950', 'inv_950', '30', 'expired');
        $late950['paid_late_at'] = $now;
        $gw25 = makeGateway(['mode' => 'live'], $db25, new MockTransport([jsonResponse(200, $late950)]), $clock);
        $gw25->getSnapshotStore()->save(auditSnapshot('950', 'inv_950', '30', $now, 'expired'));

        NotificationHelper::$throwOnNext = new \RuntimeException('SMTP connection refused');
        $refNotify = new \ReflectionMethod($gw25, 'notifyAdmin');
        $refNotify->invoke($gw25, '950', 'Manual review: test note');
        assertSame(0, count(NotificationHelper::$sent), 'First attempt failed in SMTP.');
        assertSame([], Cache::$store, 'Bug #25: Failed email send MUST NOT persist 24h cache key.');

        $refNotify->invoke($gw25, '950', 'Manual review: test note');
        assertSame(1, count(NotificationHelper::$sent), 'Bug #25: Retry after SMTP failure MUST send email.');
        $refNotify->invoke($gw25, '950', 'Manual review: test note');
        assertSame(1, count(NotificationHelper::$sent), 'Bug #25: Duplicate within 24h after success is deduplicated.');

        // Bug #25 (Part 2): Failed InvoiceTransaction must NOT suppress CMSP-11 manual-review warning!
        $inv951 = new Invoice(951, '30.00', 'USD', 'paid', 42);
        $inv951->remaining = '0';
        $failedTx = new InvoiceTransaction(1, 951, '0xaudit_951', '30.00');
        $failedTx->status = 'failed';
        $inv951->transactions = [$failedTx];
        Invoice::put($inv951);
        $paid951 = auditInvoiceApi('951', 'inv_951', '30', 'paid');
        $gw951 = makeGateway(['mode' => 'live'], $db25, new MockTransport([jsonResponse(200, $paid951)]), $clock);
        $gw951->getSnapshotStore()->save(auditSnapshot('951', 'inv_951', '30', $now));
        $gw951->webhook(auditSignedRequest('evt_951_paid', 'invoice.paid', $paid951, $now));
        $manual951 = array_filter($gw951->getRecordedNotes(), static fn (array $n): bool => str_contains($n['note'], 'Manual review'));
        assertSame(1, count($manual951), 'Bug #25: Failed transaction with matching ID must NOT suppress CMSP-11 manual-review warning.');
        // Conformance contract check when PAYMOS_CONFORMANCE_CONTRACT is provided (e.g. publish-plugins.sh / test-plugin-paymenter.ps1)
        $contractPath = getenv('PAYMOS_CONFORMANCE_CONTRACT');
        if (is_string($contractPath) && trim($contractPath) !== '' && is_file($contractPath)) {
            $contract = json_decode((string) file_get_contents($contractPath), true);
            assertTrue(is_array($contract) && ($contract['schema'] ?? null) === 1, 'PAYMOS_CONFORMANCE_CONTRACT must parse cleanly.');
            assertSame($contract['base_url'] ?? null, Config::DEFAULT_BASE_URL, 'Config::DEFAULT_BASE_URL must match conformance contract base_url.');
        }
    }

    function testEnvironmentIsolationAndExternalSandboxRefund(): void
    {
        resetGlobals();
        $now = 1700950000;
        $clock = static function () use (&$now): int {
            return $now;
        };

        $db = new InMemoryDbDriver();
        $failTransport = new class implements TransportInterface {
            public int $calls = 0;
            public function request($method, $url, array $headers, $body, $timeoutSeconds): HttpResponse
            {
                $this->calls++;
                throw new \RuntimeException('Unexpected HTTP request for mismatched environment: ' . $url);
            }
        };

        // 1. Sandbox invoice created in sandbox, then gateway switched to LIVE.
        $inv740 = new Invoice(740, '100.00', 'USD', 'pending', 42);
        Invoice::put($inv740);
        $liveGw = makeGateway(['mode' => 'live'], $db, $failTransport, $clock);
        $liveGw->getSnapshotStore()->save([
            'external_order_id' => 'paymenter_740_0',
            'paymos_invoice_id' => 'inv_sbx_740',
            'platform_ref' => '740',
            'amount' => '100',
            'currency' => 'USD',
            'environment' => 'sandbox',
            'project_id' => 'prj_paymenter_sandbox_001',
            'payment_url' => 'https://checkout.paymos.io/inv_sbx_740',
            'status' => 'awaiting_payment',
            'renewal_attempt' => 0,
            'created_at' => $now - 120,
        ]);

        // Non-terminal sandbox webhook while live -> HTTP 200 environment_mismatch, no status mutation, no payment
        $confPayload = json_encode([
            'event_id' => 'evt_sbx_live_conf_740',
            'event_type' => 'invoice.confirming',
            'version' => 1,
            'occurred_at' => $now,
            'data' => [
                'invoice_id' => 'inv_sbx_740',
                'project_id' => 'prj_paymenter_sandbox_001',
                'status' => 'confirming',
                'is_test' => true,
                'order' => ['external_id' => 'paymenter_740_0', 'amount' => '100', 'currency' => 'USD'],
            ],
        ], JSON_UNESCAPED_SLASHES);
        $confResp = $liveGw->webhook(new Request($confPayload, ['X-Webhook-Signature' => signWebhook('whsec_paymenter_sandbox_001', $now, $confPayload)]));
        assertSame(200, $confResp['status'], 'Non-terminal cross-env webhook must return non-5xx 200.');
        assertSame('environment_mismatch', $confResp['body']['reason'] ?? null, 'Non-terminal cross-env webhook reason must be environment_mismatch.');
        assertSame('pending', $inv740->status, 'Invoice 740 must remain pending after non-terminal cross-env webhook.');
        assertSame(0, count(ExtensionHelper::$payments), 'No payment must be recorded for non-terminal cross-env webhook.');
        assertSame('awaiting_payment', $liveGw->getSnapshotStore()->findByExternalOrderId('paymenter_740_0')['status'], 'Snapshot status must stay awaiting_payment on non-terminal mismatch.');
        assertSame(0, count($liveGw->getRecordedNotes()), 'Non-terminal cross-env webhook must not spam manual-review notes.');

        // Paid sandbox webhook while live -> HTTP 200 environment_mismatch, NO addPayment, idempotent manual-review note
        $paidSbxPayload = json_encode([
            'event_id' => 'evt_sbx_live_paid_740',
            'event_type' => 'invoice.paid',
            'version' => 1,
            'occurred_at' => $now,
            'data' => [
                'invoice_id' => 'inv_sbx_740',
                'project_id' => 'prj_paymenter_sandbox_001',
                'status' => 'paid',
                'is_test' => true,
                'order' => ['external_id' => 'paymenter_740_0', 'amount' => '100', 'currency' => 'USD'],
                'payment' => ['transfers' => [['status' => 'confirmed', 'tx_hash' => '0xsbx_740']]],
            ],
        ], JSON_UNESCAPED_SLASHES);
        $paidSbxResp = $liveGw->webhook(new Request($paidSbxPayload, ['X-Webhook-Signature' => signWebhook('whsec_paymenter_sandbox_001', $now, $paidSbxPayload)]));
        assertSame(200, $paidSbxResp['status'], 'Paid cross-env webhook must return non-5xx 200.');
        assertSame('environment_mismatch', $paidSbxResp['body']['reason'] ?? null, 'Paid cross-env webhook reason must be environment_mismatch.');
        assertSame(false, $paidSbxResp['body']['applied'] ?? null, 'Paid cross-env webhook must not mark applied=true.');
        assertSame('pending', $inv740->status, 'Sandbox paid webhook in live mode must NOT mark live invoice paid.');
        assertSame(0, count(ExtensionHelper::$payments), 'ExtensionHelper::addPayment must NEVER be called for sandbox in live.');
        assertSame(true, (new PdoEventStore($db, $clock))->isCommitted('evt_sbx_live_paid_740'), 'Mismatch commits dedup to avoid retry storm.');
        assertSame(1, count($liveGw->getRecordedNotes()), 'Paid cross-env mismatch must record one manual-review note.');
        assertTrue(str_contains($liveGw->getRecordedNotes()[0]['note'], 'inv_sbx_740'), 'Manual-review note must include invoice_id.');
        assertTrue(str_contains($liveGw->getRecordedNotes()[0]['note'], 'sandbox'), 'Manual-review note must include attempt environment.');
        assertTrue(str_contains($liveGw->getRecordedNotes()[0]['note'], 'live'), 'Manual-review note must include active environment.');

        // Repeat with another paid event_id (paid_over) must keep manual-review note idempotent
        $paidOverPayload = json_encode([
            'event_id' => 'evt_sbx_live_paid_over_740',
            'event_type' => 'invoice.paid_over',
            'version' => 1,
            'occurred_at' => $now,
            'data' => [
                'invoice_id' => 'inv_sbx_740',
                'project_id' => 'prj_paymenter_sandbox_001',
                'status' => 'paid_over',
                'is_test' => true,
                'order' => ['external_id' => 'paymenter_740_0', 'amount' => '100', 'currency' => 'USD'],
            ],
        ], JSON_UNESCAPED_SLASHES);
        $paidOverResp = $liveGw->webhook(new Request($paidOverPayload, ['X-Webhook-Signature' => signWebhook('whsec_paymenter_sandbox_001', $now, $paidOverPayload)]));
        assertSame(200, $paidOverResp['status'], 'Repeat paid_over mismatch must return 200.');
        assertSame(0, count(ExtensionHelper::$payments), 'Repeat paid_over mismatch must not add payment.');
        assertSame(1, count($liveGw->getRecordedNotes()), 'Manual-review mismatch note must stay idempotent.');

        // Reconciler in live mode MUST skip sandbox open row without API call or settlement
        $recLiveGw = makeGateway(['mode' => 'live'], $db, new class implements TransportInterface {
            public int $invoiceCalls = 0;
            public function request($method, $url, array $headers, $body, $timeoutSeconds): HttpResponse
            {
                if (str_contains($url, '/v1/invoices/')) {
                    $this->invoiceCalls++;
                    throw new \RuntimeException('Reconciler must not poll inactive-env invoice: ' . $url);
                }
                return jsonResponse(200, ['items' => [], 'next_cursor' => null]);
            }
        }, $clock);
        $recRes = $recLiveGw->runScheduledReconciliation(true);
        assertSame(0, $recRes['invoices'], 'Reconciler in live mode must not settle sandbox invoice.');
        assertSame('pending', $inv740->status, 'Invoice 740 must remain pending after reconciler sweep.');
        assertSame(0, count(ExtensionHelper::$payments), 'Reconciler must not add payments for sandbox row.');

        // 2. Live invoice paid while gateway temporarily in SANDBOX -> held, never auto-completed or failed/cancelled
        $inv741 = new Invoice(741, '80.00', 'USD', 'pending', 42);
        Invoice::put($inv741);
        $sbxGw = makeGateway(['mode' => 'sandbox'], $db, $failTransport, $clock);
        $sbxGw->getSnapshotStore()->save([
            'external_order_id' => 'paymenter_741_0',
            'paymos_invoice_id' => 'inv_live_741',
            'platform_ref' => '741',
            'amount' => '80',
            'currency' => 'USD',
            'environment' => 'live',
            'project_id' => 'prj_paymenter_live_001',
            'payment_url' => 'https://checkout.paymos.io/inv_live_741',
            'status' => 'awaiting_payment',
            'renewal_attempt' => 0,
            'created_at' => $now - 60,
        ]);
        $liveInSbxPayload = json_encode([
            'event_id' => 'evt_live_sbx_paid_741',
            'event_type' => 'invoice.paid',
            'version' => 1,
            'occurred_at' => $now,
            'data' => [
                'invoice_id' => 'inv_live_741',
                'project_id' => 'prj_paymenter_live_001',
                'status' => 'paid',
                'is_test' => false,
                'order' => ['external_id' => 'paymenter_741_0', 'amount' => '80', 'currency' => 'USD'],
            ],
        ], JSON_UNESCAPED_SLASHES);
        $liveInSbxResp = $sbxGw->webhook(new Request($liveInSbxPayload, ['X-Webhook-Signature' => signWebhook('whsec_paymenter_live_001', $now, $liveInSbxPayload)]));
        assertSame(200, $liveInSbxResp['status'], 'Live-in-sandbox webhook must return 200.');
        assertSame('environment_mismatch', $liveInSbxResp['body']['reason'] ?? null, 'Live-in-sandbox webhook reason must be environment_mismatch.');
        assertSame('pending', $inv741->status, 'Live invoice must stay pending (not paid or cancelled) while active mode is sandbox.');
        assertSame(0, count(ExtensionHelper::$payments), 'Live-in-sandbox must not auto-add payment.');
        assertSame(1, count($sbxGw->getRecordedNotes()), 'Live-in-sandbox must record one manual-review note.');

        // 3. Strict boolean is_test: null, omitted, string, int -> HTTP 400 fail-closed
        foreach (['null' => ['is_test' => null], 'omitted' => [], 'str' => ['is_test' => 'false'], 'int' => ['is_test' => 0]] as $label => $override) {
            $data = [
                'invoice_id' => 'inv_live_741',
                'project_id' => 'prj_paymenter_live_001',
                'status' => 'paid',
                'order' => ['external_id' => 'paymenter_741_0', 'amount' => '80', 'currency' => 'USD'],
            ];
            if (array_key_exists('is_test', $override)) {
                $data['is_test'] = $override['is_test'];
            }
            $badPayload = json_encode([
                'event_id' => 'evt_bad_istest_' . $label,
                'event_type' => 'invoice.paid',
                'version' => 1,
                'occurred_at' => $now,
                'data' => $data,
            ], JSON_UNESCAPED_SLASHES);
            $badResp = $liveGw->webhook(new Request($badPayload, ['X-Webhook-Signature' => signWebhook('whsec_paymenter_live_001', $now, $badPayload)]));
            assertSame(400, $badResp['status'], 'Strict boolean is_test must reject ' . $label);
            assertSame(0, count(ExtensionHelper::$payments), 'Rejected is_test must not record payments.');
            assertSame(false, (new PdoEventStore($db, $clock))->isCommitted('evt_bad_istest_' . $label), 'Rejected is_test must not commit dedup event.');
        }

        // 4. External sandbox full-refund isolation (Contract 3):
        //    Paymenter invoice #750 has BOTH an earlier sandbox paid snapshot AND a live paid snapshot + live InvoiceTransaction.
        $inv750 = new Invoice(750, '120.00', 'USD', 'paid', 42);
        $inv750->remaining = '0';
        $liveTx750 = new InvoiceTransaction(7501, 750, '0xlive_tx_750', '120.00');
        $inv750->transactions = [$liveTx750];
        Invoice::put($inv750);

        $extDb = new InMemoryDbDriver();
        $extTransport = new class implements TransportInterface {
            public function request($method, $url, array $headers, $body, $timeoutSeconds): HttpResponse
            {
                $path = (string) parse_url($url, PHP_URL_PATH);
                if ($method === 'GET' && $path === '/v1/refunds/wd_sbx_ext_750') {
                    return jsonResponse(200, [
                        'withdrawal_id' => 'wd_sbx_ext_750',
                        'invoice_id' => 'inv_sbx_750',
                        'project_id' => 'prj_paymenter_sandbox_001',
                        'mode' => 'full',
                        'external_order_id' => 'dash_sbx_750',
                        'status' => 'completed',
                        'amount' => '120',
                        'currency' => 'USDT',
                        'network' => 'TRON',
                        'first_sender' => 'TSbxSender750',
                        'is_test' => true,
                    ]);
                }
                if ($method === 'GET' && $path === '/v1/invoices/inv_sbx_750') {
                    return jsonResponse(200, [
                        'invoice_id' => 'inv_sbx_750',
                        'project_id' => 'prj_paymenter_sandbox_001',
                        'status' => 'paid',
                        'is_test' => true,
                        'order' => ['external_id' => 'paymenter_750_0', 'amount' => '120', 'currency' => 'USD'],
                    ]);
                }
                if ($method === 'GET' && $path === '/v1/refunds') {
                    return jsonResponse(200, [
                        'items' => [[
                            'withdrawal_id' => 'wd_sbx_ext_750',
                            'invoice_id' => 'inv_sbx_750',
                            'project_id' => 'prj_paymenter_sandbox_001',
                            'mode' => 'full',
                            'external_order_id' => 'dash_sbx_750',
                            'is_test' => true,
                        ]],
                        'next_cursor' => null,
                    ]);
                }
                return jsonResponse(404, ['error' => 'not_found']);
            }
        };

        $extLiveGw = makeGateway(['mode' => 'live'], $extDb, $extTransport, $clock);
        $extLiveGw->getSnapshotStore()->save([
            'external_order_id' => 'paymenter_750_0',
            'paymos_invoice_id' => 'inv_sbx_750',
            'platform_ref' => '750',
            'amount' => '120',
            'currency' => 'USD',
            'environment' => 'sandbox',
            'project_id' => 'prj_paymenter_sandbox_001',
            'payment_url' => 'https://checkout.paymos.io/inv_sbx_750',
            'transaction_id' => '0xsbx_tx_750',
            'status' => 'paid',
            'renewal_attempt' => 0,
            'created_at' => $now - 600,
        ]);
        $extLiveGw->getSnapshotStore()->save([
            'external_order_id' => 'paymenter_750_1',
            'paymos_invoice_id' => 'inv_live_750',
            'platform_ref' => '750',
            'amount' => '120',
            'currency' => 'USD',
            'environment' => 'live',
            'project_id' => 'prj_paymenter_live_001',
            'payment_url' => 'https://checkout.paymos.io/inv_live_750',
            'transaction_id' => '0xlive_tx_750',
            'status' => 'paid',
            'renewal_attempt' => 1,
            'created_at' => $now - 300,
        ]);

        // Condition 1 (webhook withdrawal.completed while active mode is LIVE): live invoice #750 MUST NOT be refunded/cancelled!
        $wdrSbxPayload = json_encode([
            'event_id' => 'evt_wdr_sbx_750',
            'event_type' => 'withdrawal.completed',
            'version' => 1,
            'occurred_at' => $now,
            'data' => [
                'type' => 'refund',
                'withdrawal_id' => 'wd_sbx_ext_750',
                'invoice_id' => 'inv_sbx_750',
                'project_id' => 'prj_paymenter_sandbox_001',
                'mode' => 'full',
                'external_order_id' => 'dash_sbx_750',
                'is_test' => true,
            ],
        ], JSON_UNESCAPED_SLASHES);
        $wdrResp = $extLiveGw->webhook(new Request($wdrSbxPayload, ['X-Webhook-Signature' => signWebhook('whsec_paymenter_sandbox_001', $now, $wdrSbxPayload)]));
        assertSame(200, $wdrResp['status'], 'External sandbox refund webhook in LIVE mode must return 200.');
        assertSame('paid', $inv750->status, 'Sandbox external refund in LIVE mode MUST NOT refund/cancel live invoice #750.');
        assertSame(0, count(ExtensionHelper::$refundLocallyCalls), 'ExtensionHelper::refundLocally must NEVER be called for sandbox external refund onto live invoice.');
        // O1 regression: blocked cross-env sandbox external refund observation MUST NOT disable legitimate live full refund in panel()
        $panelAdmin750 = new UserStub(1, new RoleStub(['admin.invoices.update']));
        $panel750 = $extLiveGw->refundPanel(new Request('', [], $panelAdmin750), '750');
        assertSame(200, $panel750['status'], 'Refund panel on live invoice #750 must succeed.');
        assertTrue(in_array(RefundStates::FULL, $panel750['body']['available_modes'] ?? [], true), 'Blocked cross-env sandbox external refund must not block live full refund in panel().');

        // Condition 3 (discoverExternal even if gateway temporarily switched back to SANDBOX): opposite-env live paid snapshot still blocks projection!
        $extSbxGw = makeGateway(['mode' => 'sandbox'], $extDb, $extTransport, $clock);
        $extSbxGw->runScheduledReconciliation(true);
        assertSame('paid', $inv750->status, 'Presence of live paid snapshot on #750 MUST block sandbox external refund even in sandbox mode.');
        assertSame(0, count(ExtensionHelper::$refundLocallyCalls), 'discoverExternal must not refundLocally when live paid snapshot exists.');

        // Condition 4: single sandbox snapshot on #751, active mode sandbox, BUT native InvoiceTransaction holds a DIFFERENT transaction_id -> blocked!
        $inv751 = new Invoice(751, '90.00', 'USD', 'paid', 42);
        $inv751->remaining = '0';
        $wrongTx751 = new InvoiceTransaction(7511, 751, '0xother_gateway_tx', '90.00');
        $inv751->transactions = [$wrongTx751];
        Invoice::put($inv751);

        $db751 = new InMemoryDbDriver();
        $refundLocally751 = false;
        $transport751 = new class implements TransportInterface {
            public function request($method, $url, array $headers, $body, $timeoutSeconds): HttpResponse
            {
                $path = (string) parse_url($url, PHP_URL_PATH);
                if ($method === 'GET' && $path === '/v1/refunds/wd_sbx_ext_751') {
                    return jsonResponse(200, [
                        'withdrawal_id' => 'wd_sbx_ext_751',
                        'invoice_id' => 'inv_sbx_751',
                        'project_id' => 'prj_paymenter_sandbox_001',
                        'mode' => 'full',
                        'external_order_id' => 'dash_sbx_751',
                        'status' => 'completed',
                        'amount' => '90',
                        'currency' => 'USDT',
                        'network' => 'TRON',
                        'first_sender' => 'TSbxSender751',
                        'is_test' => true,
                    ]);
                }
                if ($method === 'GET' && $path === '/v1/invoices/inv_sbx_751') {
                    return jsonResponse(200, [
                        'invoice_id' => 'inv_sbx_751',
                        'project_id' => 'prj_paymenter_sandbox_001',
                        'status' => 'paid',
                        'is_test' => true,
                        'order' => ['external_id' => 'paymenter_751_0', 'amount' => '90', 'currency' => 'USD'],
                    ]);
                }
                return jsonResponse(404, ['error' => 'not_found']);
            }
        };
        $gw751 = makeGateway(['mode' => 'sandbox'], $db751, $transport751, $clock);
        $snap751 = [
            'external_order_id' => 'paymenter_751_0',
            'paymos_invoice_id' => 'inv_sbx_751',
            'platform_ref' => '751',
            'amount' => '90',
            'currency' => 'USD',
            'environment' => 'sandbox',
            'project_id' => 'prj_paymenter_sandbox_001',
            'payment_url' => 'https://checkout.paymos.io/inv_sbx_751',
            'transaction_id' => '0xsbx_tx_751',
            'status' => 'paid',
            'renewal_attempt' => 0,
            'created_at' => $now - 200,
        ];
        $gw751->getSnapshotStore()->save($snap751);

        $adapter751 = new \Paymenter\Extensions\Gateways\Paymos\Internal\RefundAdapter(
            Config::fromSettings(['mode' => 'sandbox'], $gw751->getCredentialStore()->loadCredentials()),
            $gw751->getCredentialStore(),
            $gw751->getSnapshotStore(),
            new RefundIntentStore($db751, $gw751->getCredentialStore(), $clock),
            static fn (string $env, Config $cfg): \Paymos\Client => new \Paymos\Client($cfg->clientConfig($env), $transport751),
            static function (string $cmd, array $in) use ($snap751, $wrongTx751, &$refundLocally751): array {
                if ($cmd === 'snapshot') {
                    return [
                        'invoice' => ['id' => '751', 'status' => 'paid', 'amount' => '90.00', 'currency' => 'USD'],
                        'mapping' => $snap751,
                        'transaction' => $wrongTx751,
                        'unrecorded_paymos_payment' => false,
                    ];
                }
                if ($cmd === 'refundLocally') {
                    $refundLocally751 = true;
                    return ['ok' => true];
                }
                return ['ok' => true];
            },
            static function (): void {},
            $clock
        );
        $adapter751->observeExternal([
            'withdrawal_id' => 'wd_sbx_ext_751',
            'invoice_id' => 'inv_sbx_751',
            'project_id' => 'prj_paymenter_sandbox_001',
            'mode' => 'full',
            'external_order_id' => 'dash_sbx_751',
            'is_test' => true,
        ], 'sandbox');
        assertSame(false, $refundLocally751, 'Mismatched native InvoiceTransaction MUST block refundLocally.');
        assertSame('paid', $inv751->status, 'Invoice 751 must remain paid when native InvoiceTransaction mismatches.');
    }

    function testB903CrossEnvCheckoutAndD804StaleRefundsEnabled(): void
    {
        resetGlobals();
        $now = 1700960000;
        $clock = static fn (): int => $now;

        $db = new InMemoryDbDriver();
        $transport = new MockTransport([
            jsonResponse(201, [
                'invoice_id' => 'inv_live_810_1',
                'project_id' => 'prj_paymenter_live_001',
                'status' => 'awaiting_client',
                'is_test' => false,
                'payment_url' => 'https://checkout.paymos.io/inv_live_810_1',
            ]),
            jsonResponse(201, [
                'invoice_id' => 'inv_live_811_1',
                'project_id' => 'prj_paymenter_live_001',
                'status' => 'awaiting_client',
                'is_test' => false,
                'payment_url' => 'https://checkout.paymos.io/inv_live_811_1',
            ]),
        ]);

        $liveGw = makeGateway(['mode' => 'live'], $db, $transport, $clock, true, true);

        // B9-03 Case 1: Sandbox paid_late_noted snapshot must NOT block LIVE checkout
        $liveGw->getSnapshotStore()->save([
            'external_order_id' => 'paymenter_810_0',
            'paymos_invoice_id' => 'inv_sbx_late_810',
            'platform_ref' => '810',
            'amount' => '35',
            'currency' => 'USD',
            'environment' => 'sandbox',
            'project_id' => 'prj_paymenter_sandbox_001',
            'payment_url' => 'https://checkout.paymos.io/inv_sbx_late_810',
            'status' => 'expired',
            'paid_late_noted' => 'evt_sbx_late_810',
            'renewal_attempt' => 0,
            'created_at' => $now - 60,
        ]);
        // B9-03 Case 2: Open sandbox snapshot must NOT invoke closeBeforeReplacing or block LIVE checkout
        $liveGw->getSnapshotStore()->save([
            'external_order_id' => 'paymenter_811_0',
            'paymos_invoice_id' => 'inv_sbx_open_811',
            'platform_ref' => '811',
            'amount' => '45',
            'currency' => 'USD',
            'environment' => 'sandbox',
            'project_id' => 'prj_paymenter_sandbox_001',
            'payment_url' => 'https://checkout.paymos.io/inv_sbx_open_811',
            'status' => 'awaiting_payment',
            'renewal_attempt' => 0,
            'created_at' => $now - 60,
        ]);

        $inv810 = new Invoice(810, '35.00', 'USD', 'pending', 42);
        Invoice::put($inv810);
        $inv811 = new Invoice(811, '45.00', 'USD', 'pending', 42);
        Invoice::put($inv811);

        $url810 = $liveGw->pay($inv810, '35.00');
        assertSame('https://checkout.paymos.io/inv_live_810_1', $url810, 'B9-03: Sandbox paid_late_noted must not block LIVE checkout.');

        $url811 = $liveGw->pay($inv811, '45.00');
        assertSame('https://checkout.paymos.io/inv_live_811_1', $url811, 'B9-03: Open sandbox invoice must not block LIVE checkout.');
        assertSame(2, count($transport->requests()), 'B9-03: Only LIVE create POSTs should be sent (zero sandbox cancel calls).');

        // D8-04: paymentSection() and refundSubmit() must succeed when cached refunds_enabled=false but contract v1 is valid
        $inv812 = new Invoice(812, '60.00', 'USD', 'paid', 42);
        $inv812->remaining = '0';
        $inv812->transactions = [new InvoiceTransaction(812, 812, '0xtx_812', '60.00')];
        Invoice::put($inv812);

        $rfPosts = 0;
        $rfTransport = new class($rfPosts) implements TransportInterface {
            public int $posts;
            public string $extId = '';
            public function __construct(int &$posts) { $this->posts = &$posts; }
            public function request($method, $url, array $headers, $body, $timeoutSeconds): HttpResponse
            {
                $path = (string) parse_url($url, PHP_URL_PATH);
                if ($method === 'GET' && $path === '/v1/invoices/inv_live_rf_812') {
                    return jsonResponse(200, [
                        'invoice_id' => 'inv_live_rf_812',
                        'project_id' => 'prj_paymenter_live_001',
                        'status' => 'paid_over',
                        'is_test' => false,
                        'order' => ['external_id' => 'paymenter_812_0', 'amount' => '60', 'currency' => 'USD'],
                        'refund_summary' => [
                            'can_refund_full' => true,
                            'can_refund_overpayment' => true,
                            'full_refund_amount' => '60',
                            'overpayment_refund_amount' => '2',
                        ],
                    ]);
                }
                if ($method === 'POST' && $path === '/v1/refunds') {
                    $this->posts++;
                    $decoded = json_decode((string) $body, true);
                    $this->extId = (string) ($decoded['external_order_id'] ?? '');
                    return jsonResponse(201, ['withdrawal_id' => 'wd_live_812', 'status' => 'created']);
                }
                if ($method === 'GET' && $path === '/v1/refunds/wd_live_812') {
                    return jsonResponse(200, [
                        'withdrawal_id' => 'wd_live_812',
                        'invoice_id' => 'inv_live_rf_812',
                        'project_id' => 'prj_paymenter_live_001',
                        'mode' => 'full',
                        'external_order_id' => $this->extId,
                        'status' => 'created',
                        'amount' => '60',
                        'currency' => 'USDT',
                        'network' => 'TRON',
                        'first_sender' => 'TSender812',
                        'is_test' => false,
                    ]);
                }
                return jsonResponse(404, ['error' => 'not_found']);
            }
        };
        $rfDb = new InMemoryDbDriver();
        $rfGw = makeGateway(['mode' => 'live'], $rfDb, $rfTransport, $clock, false, false);
        $staleDisabledCreds = connectedEnvironments(true);
        $staleDisabledCreds['sandbox']['refunds_enabled'] = false;
        $staleDisabledCreds['live']['refunds_enabled'] = false;
        $rfGw->getCredentialStore()->saveCredentials($staleDisabledCreds);
        $rfGw->getSnapshotStore()->save([
            'external_order_id' => 'paymenter_812_0',
            'paymos_invoice_id' => 'inv_live_rf_812',
            'platform_ref' => '812',
            'amount' => '60',
            'currency' => 'USD',
            'environment' => 'live',
            'project_id' => 'prj_paymenter_live_001',
            'payment_url' => 'https://checkout.paymos.io/inv_live_rf_812',
            'transaction_id' => '0xtx_812',
            'status' => 'paid_over',
            'renewal_attempt' => 0,
            'created_at' => $now - 60,
        ]);

        $admin = new PaymenterUserStub(1, ['admin.invoices.update']);
        $panelResp = $rfGw->refundPanel(new Request('', [], $admin), '812');
        assertSame(200, $panelResp['status'], 'D8-04: refundPanel must return 200.');
        $section = $panelResp['body'];
        assertSame(false, $section['reconnect_required'], 'D8-04: cached refunds_enabled=false must NOT set reconnect_required=true.');
        assertTrue(in_array(RefundStates::FULL, $section['available_modes'], true), 'D8-04: full refund mode must remain available.');
        assertTrue(in_array(RefundStates::OVERPAYMENT, $section['available_modes'], true), 'D8-04: overpayment refund mode must remain available.');

        $submitResp = $rfGw->refundSubmit(new Request(
            json_encode(['invoice_id' => '812', 'mode' => 'full', 'request_token' => RefundIntentStore::uuid()]),
            ['X-CSRF-TOKEN' => 'tok812'],
            $admin,
            'tok812'
        ));
        assertSame(200, $submitResp['status'], 'D8-04: refundSubmit must succeed despite cached refunds_enabled=false.');
        assertSame(1, $rfPosts, 'D8-04: POST /v1/refunds must execute.');
    }

    function testR10A408NonTransient4xxForeignInvoiceAndDashboardRefundMissingFields(): void
    {
        resetGlobals();
        $now = 1700970000;
        $clock = static fn (): int => $now;
        $db = new InMemoryDbDriver();
        $eventStore = new PdoEventStore($db, $clock);

        // 1. Foreign invoice.* missing local snapshot -> HTTP 200 ignored_foreign_invoice, 0 API calls, dedup committed.
        $zeroTransport = new MockTransport([]);
        $gwForeign = makeGateway(['mode' => 'live'], $db, $zeroTransport, $clock);
        $foreignReq = auditSignedRequest('evt_r10_foreign_inv_1', 'invoice.paid', [
            'invoice_id' => 'inv_foreign_paymenter_1',
            'project_id' => 'prj_other_store_999',
            'status' => 'paid',
            'is_test' => false,
            'order' => ['external_id' => 'other_store_order_1', 'amount' => '45', 'currency' => 'USD'],
        ], $now);
        $foreignResp = $gwForeign->webhook($foreignReq);
        assertSame(200, $foreignResp['status'], 'R10-A4-08: Foreign invoice.* must return HTTP 200.');
        assertSame('ignored_foreign_invoice', $foreignResp['body']['reason'] ?? null, 'R10-A4-08: Foreign invoice.* reason must be ignored_foreign_invoice.');
        assertSame(0, count($zeroTransport->requests()), 'R10-A4-08: Foreign invoice.* must make 0 outbound API calls.');
        assertSame(true, $eventStore->isCommitted('evt_r10_foreign_inv_1'), 'R10-A4-08: Foreign invoice.* must commit dedup.');
        $foreignDup = $gwForeign->webhook($foreignReq);
        assertSame(200, $foreignDup['status'], 'R10-A4-08: Duplicate foreign invoice.* must return HTTP 200.');
        assertSame(true, $foreignDup['body']['duplicate'] ?? false, 'R10-A4-08: Duplicate foreign invoice.* must report duplicate=true.');

        // 2. Local Dashboard refund webhook MISSING external_order_id and mode -> fetches via GET, projects, HTTP 200 + dedup (NO 409 storm!).
        $inv920 = new Invoice(920, '55.00', 'USD', 'paid', 42);
        $inv920->remaining = '0';
        $tx920 = new InvoiceTransaction(9201, 920, '0xtx_920', '55.00');
        $inv920->transactions = [$tx920];
        Invoice::put($inv920);
        $dashTransport = new MockTransport([
            jsonResponse(200, [
                'withdrawal_id' => 'wd_dash_minimal_920',
                'invoice_id' => 'inv_dash_920',
                'project_id' => 'prj_paymenter_live_001',
                'mode' => 'full',
                'external_order_id' => 'dash_api_ext_920',
                'status' => 'completed',
                'amount' => '55',
                'currency' => 'USDT',
                'network' => 'TRON',
                'first_sender' => 'TSender920000000000000000000000000',
                'is_test' => false,
            ]),
            jsonResponse(200, [
                'invoice_id' => 'inv_dash_920',
                'project_id' => 'prj_paymenter_live_001',
                'status' => 'paid',
                'is_test' => false,
                'order' => ['external_id' => 'paymenter_920_0', 'amount' => '55', 'currency' => 'USD'],
            ]),
        ]);
        $gwDash = makeGateway(['mode' => 'live'], $db, $dashTransport, $clock);
        $snap920 = auditSnapshot('920', 'inv_dash_920', '55', $now, 'paid');
        $snap920['transaction_id'] = '0xtx_920';
        $gwDash->getSnapshotStore()->save($snap920);
        $dashReq = auditSignedRequest('evt_r10_dash_minimal_920', 'withdrawal.completed', [
            'type' => 'refund',
            'withdrawal_id' => 'wd_dash_minimal_920',
            'invoice_id' => 'inv_dash_920',
            'project_id' => 'prj_paymenter_live_001',
            'is_test' => false,
        ], $now);
        $dashResp = $gwDash->webhook($dashReq);
        assertSame(200, $dashResp['status'], 'R10-A4-08: Local Dashboard refund missing external_order_id/mode must return HTTP 200 (not 409).');
        assertSame(true, $eventStore->isCommitted('evt_r10_dash_minimal_920'), 'R10-A4-08: Dashboard refund must commit dedup.');
        assertSame('refunded', $inv920->status, 'R10-A4-08: Dashboard refund verified via GET must project locally.');

        // 3. Non-transient 4xx ApiException (400, 403, 404, 410, 422) -> HTTP 200 manual_review + note + dedup commit.
        $inv921 = new Invoice(921, '30.00', 'USD', 'pending', 42);
        Invoice::put($inv921);
        $gwDash->getSnapshotStore()->save(auditSnapshot('921', 'inv_r10_921', '30', $now, 'awaiting_payment'));
        foreach ([400, 403, 404, 410, 422] as $code) {
            $evId = 'evt_r10_4xx_' . $code;
            $t4xx = new MockTransport([
                jsonResponse($code, [
                    'type' => 'https://paymos.io/docs/errors/codes#not_found',
                    'title' => 'Client Error',
                    'status' => $code,
                    'detail' => 'Permanent error ' . $code,
                    'code' => 'not_found',
                ]),
            ]);
            $gw4xx = makeGateway(['mode' => 'live'], $db, $t4xx, $clock);
            $req4xx = auditSignedRequest($evId, 'invoice.paid', auditInvoiceApi('921', 'inv_r10_921', '30', 'paid'), $now);
            $resp4xx = $gw4xx->webhook($req4xx);
            assertSame(200, $resp4xx['status'], "R10-A4-08: Non-transient HTTP {$code} must return HTTP 200.");
            assertSame(true, $resp4xx['body']['manual_review'] ?? false, "R10-A4-08: Non-transient HTTP {$code} must flag manual_review.");
            assertSame(true, $eventStore->isCommitted($evId), "R10-A4-08: Non-transient HTTP {$code} must commit dedup.");
            assertSame('pending', $inv921->status, "R10-A4-08: Non-transient HTTP {$code} must not pay invoice.");
            assertTrue(count($gw4xx->getRecordedNotes()) >= 1, "R10-A4-08: Non-transient HTTP {$code} must record manual-review note.");
        }

        // 4. Permanent reverse-verification mismatch -> HTTP 200 manual_review + note + dedup commit.
        $tMismatch = new MockTransport([
            jsonResponse(200, array_merge(auditInvoiceApi('921', 'inv_r10_921', '30', 'paid'), ['project_id' => 'prj_wrong_remote'])),
        ]);
        $gwMismatch = makeGateway(['mode' => 'live'], $db, $tMismatch, $clock);
        $mismatchReq = auditSignedRequest('evt_r10_mismatch_921', 'invoice.paid', auditInvoiceApi('921', 'inv_r10_921', '30', 'paid'), $now);
        $mismatchResp = $gwMismatch->webhook($mismatchReq);
        assertSame(200, $mismatchResp['status'], 'R10-A4-08: Permanent reverse-verify mismatch must return HTTP 200.');
        assertSame('reverse_verification_failed', $mismatchResp['body']['reason'] ?? null, 'R10-A4-08: Permanent mismatch must report reverse_verification_failed.');
        assertSame(true, $eventStore->isCommitted('evt_r10_mismatch_921'), 'R10-A4-08: Permanent mismatch must commit dedup.');
        assertSame('pending', $inv921->status, 'R10-A4-08: Permanent mismatch must keep invoice pending.');

        // 5. Transient 408 / 429 / 503 preserve HTTP 503 without committing dedup.
        foreach ([408, 429, 503] as $transientCode) {
            $evId = 'evt_r10_transient_' . $transientCode;
            $tTr = new MockTransport([
                jsonResponse($transientCode, ['code' => 'unavailable'], ['retry-after' => '0']),
                jsonResponse($transientCode, ['code' => 'unavailable'], ['retry-after' => '0']),
                jsonResponse($transientCode, ['code' => 'unavailable'], ['retry-after' => '0']),
                jsonResponse($transientCode, ['code' => 'unavailable'], ['retry-after' => '0']),
            ]);
            $gwTr = makeGateway(['mode' => 'live'], $db, $tTr, $clock);
            $respTr = $gwTr->webhook(auditSignedRequest($evId, 'invoice.paid', auditInvoiceApi('921', 'inv_r10_921', '30', 'paid'), $now));
            assertSame(503, $respTr['status'], "R10-A4-08: Transient HTTP {$transientCode} must preserve HTTP 503.");
            assertSame(false, $eventStore->isCommitted($evId), "R10-A4-08: Transient HTTP {$transientCode} must NOT commit dedup.");
        }
    }

    $onlyFilter = null;
    foreach ($argv ?? [] as $arg) {
        if (is_string($arg) && str_starts_with($arg, '--only=')) {
            $onlyFilter = substr($arg, strlen('--only='));
        }
    }

    $tests = [
        'audit_final_4xx_ends_creating_intent' => __NAMESPACE__ . '\\testAuditFinal4xxEndsCreatingIntent',
        'audit_stale_expires_at_reads_invoice_back' => __NAMESPACE__ . '\\testAuditStaleExpiresAtReadsInvoiceBack',
        'audit_paid_elsewhere_keeps_later_paymos_payment' => __NAMESPACE__ . '\\testAuditPaidElsewhereKeepsLaterPaymosPayment',
        'audit_manual_review_is_logged_as_warning' => __NAMESPACE__ . '\\testAuditManualReviewIsLoggedAsWarning',
        'audit_review_notes_reach_the_admin_by_system_email' => __NAMESPACE__ . '\\testAuditReviewNotesReachTheAdminBySystemEmail',
        'audit_fresh_create_ignores_foreign_final_invoice' => __NAMESPACE__ . '\\testAuditFreshCreateIgnoresForeignFinalInvoice',
        'audit_refund_locally_float_and_refunded_amount' => __NAMESPACE__ . '\\testAuditRefundLocallyGetsFloatAndRefundedAmountBlocksRefund',
        'audit_checkout_errors_reach_the_buyer' => __NAMESPACE__ . '\\testAuditCheckoutErrorsReachTheBuyer',
        'audit_native_refund_inside_host_transaction' => __NAMESPACE__ . '\\testAuditNativeRefundInsideHostTransactionSendsNothing',
        'audit_zero_price_line_keeps_products' => __NAMESPACE__ . '\\testAuditZeroPriceLineKeepsProducts',
        'audit_button_text_setting_is_gone' => __NAMESPACE__ . '\\testAuditButtonTextSettingIsGone',
        'audit_reconciler_tolerates_jitter_and_pages' => __NAMESPACE__ . '\\testAuditReconcilerToleratesJitterAndPages',
        'audit_refund_panel_get_is_read_only' => __NAMESPACE__ . '\\testAuditRefundPanelGetIsReadOnly',
        'audit_connect_shows_server_reason' => __NAMESPACE__ . '\\testAuditConnectShowsServerReason',
        'metadata_boot_and_config_locality' => __NAMESPACE__ . '\\testMetadataBootAndConfigLocality',
        'credential_store_encryption_and_validation' => __NAMESPACE__ . '\\testCredentialStoreEncryptionAndValidation',
        'connect_flow_and_admin_authorization_403' => __NAMESPACE__ . '\\testConnectFlowAndAdminAuthorization403',
        'checkout_lifecycle_and_safe_api_problems' => __NAMESPACE__ . '\\testCheckoutLifecycleAndSafeApiProblems',
        'webhook_security_guards_and_dedup' => __NAMESPACE__ . '\\testWebhookSecurityGuardsAndDedup',
        'reconciler_24h_sweep_and_600s_throttle' => __NAMESPACE__ . '\\testReconciler24hSweepAnd600sThrottle',
        'refunds_async_safe_projection_discovery_and_rejects' => __NAMESPACE__ . '\\testRefundsAsyncSafeProjectionDiscoveryAndRejects',
        'pdo_db_driver_transaction_and_dialect_safety' => __NAMESPACE__ . '\\testPdoDbDriverTransactionAndDialectSafety',
        'native_locales_and_package_conformance' => __NAMESPACE__ . '\\testNativeLocalesAndPackageConformance',
        'paymenter_v15_fallback_refund_projection' => __NAMESPACE__ . '\\testPaymenterV15FallbackRefundProjection',
        'real_sqlite_pdo_driver_and_cross_process_flock' => __NAMESPACE__ . '\\testRealSqlitePdoDriverAndCrossProcessFlock',
        'postgres_advisory_lock_keys_and_mysql_64_char_limit' => __NAMESPACE__ . '\\testPostgresAdvisoryLockKeysAndMysql64CharLimit',
        'bug01_cancelled_and_draft_invoices_never_reopened' => __NAMESPACE__ . '\\testBug01CancelledAndDraftInvoicesNeverReopened',
        'bug03_conflict_409_preserves_creating_intent_and_products' => __NAMESPACE__ . '\\testBug03Conflict409PreservesCreatingIntentAndProductsReplay',
        'bug04_per_invoice_locking_verified_tx_hash_and_no_downgrade' => __NAMESPACE__ . '\\testBug04PerInvoiceLockingVerifiedTxHashAndNoDowngrade',
        'bug05_and_12_zero_remaining_non_pending_and_float_drift' => __NAMESPACE__ . '\\testBug05And12ZeroRemainingNonPendingAndFloatDrift',
        'bug07_08_24_create_gateway_subdir_blade_livewire_and_slow_down' => __NAMESPACE__ . '\\testBug07_08_24CreateGatewaySubdirBladeLivewireAndSlowDown',
        'bug09_cmsp11_and_cancelled_unrecorded_refund_projection' => __NAMESPACE__ . '\\testBug09Cmsp11AndCancelledUnrecordedRefundProjection',
        'bug10_and_11_webhook_transient_503_and_pay_throwable_catch' => __NAMESPACE__ . '\\testBug10And11WebhookTransient503AndPayThrowableCatch',
        'bug14_credential_store_app_previous_keys_rotation' => __NAMESPACE__ . '\\testBug14CredentialStoreAppPreviousKeysRotation',
        'bug15_fail_closed_refund_and_csrf_and_real_paymenter_user' => __NAMESPACE__ . '\\testBug15FailClosedRefundAndCsrfAndRealPaymenterUser',
        'bug16_refund_callback_refund_mode_strict_bool_and_shared_project' => __NAMESPACE__ . '\\testBug16RefundCallbackRefundModeStrictBoolAndSharedProject',
        'bug17_laravel_connection_transactions_reconnect_and_console_schedule' => __NAMESPACE__ . '\\testBug17LaravelConnectionTransactionsReconnectAndConsoleSchedule',
        'bug18_19_21_22_25_lifecycle_defer_cursor_atomic_and_notifier' => __NAMESPACE__ . '\\testBug18_19_21_22_25LifecycleDeferCursorAtomicAndNotifier',
        'environment_isolation_and_external_sandbox_refund' => __NAMESPACE__ . '\\testEnvironmentIsolationAndExternalSandboxRefund',
        'b903_cross_env_checkout_and_d804_stale_refunds_enabled' => __NAMESPACE__ . '\\testB903CrossEnvCheckoutAndD804StaleRefundsEnabled',
        'r10_a4_08_non_transient_4xx_foreign_invoice_and_dashboard_refund' => __NAMESPACE__ . '\\testR10A408NonTransient4xxForeignInvoiceAndDashboardRefundMissingFields',
    ];

    $passed = 0;
    $failed = 0;
    foreach ($tests as $name => $fn) {
        if ($onlyFilter !== null && $name !== $onlyFilter) {
            continue;
        }
        try {
            $fn();
            $passed++;
            fwrite(STDOUT, "[PASS] {$name}\n");
        } catch (\Throwable $e) {
            $failed++;
            fwrite(STDERR, "[FAIL] {$name}: {$e->getMessage()} ({$e->getFile()}:{$e->getLine()})\n");
        }
    }

    if ($failed > 0) {
        fwrite(STDERR, "\n{$failed} Paymenter Paymos test suite(s) failed, {$passed} passed.\n");
        exit(1);
    }

    fwrite(STDOUT, "\nAll {$passed} Paymenter Paymos test suites passed.\n");
}
