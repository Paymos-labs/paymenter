@php
    $panel = is_array($panel ?? null) ? $panel : [];
    $labels = is_array($panel['labels'] ?? null) ? $panel['labels'] : [];
    $intents = is_array($panel['intents'] ?? null) ? $panel['intents'] : [];
    $external = is_array($panel['external'] ?? null) ? $panel['external'] : [];
    $availableModes = is_array($panel['available_modes'] ?? null) ? $panel['available_modes'] : [];
    $tokens = is_array($panel['tokens'] ?? null) ? $panel['tokens'] : [];
    $invoiceId = (string) ($panel['invoice_id'] ?? '');
    $reconnectRequired = !empty($panel['reconnect_required']);
    $submitUrl = $submitUrl ?? '/extensions/gateways/paymos/admin/refunds/submit';
    $checkUrl = $checkUrl ?? '/extensions/gateways/paymos/admin/refunds/check';
    $csrfToken = $csrfToken ?? (function_exists('csrf_token') ? (string) csrf_token() : '');
    $jsConfig = [
        'invoiceId' => $invoiceId,
        'submitUrl' => $submitUrl,
        'checkUrl' => $checkUrl,
        'csrfToken' => $csrfToken,
        'fallbackError' => $labels['refund_failed'] ?? 'Refund request failed.',
    ];
    $encodedConfig = json_encode($jsConfig, JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT);
@endphp
<div
    id="paymos-refunds"
    wire:key="paymos-refunds-{{ $invoiceId }}"
    data-paymos-config="{{ $encodedConfig }}"
    x-data="{
        cfg: {},
        busy: false,
        errorText: '',
        init() {
            try {
                this.cfg = JSON.parse(this.$el.dataset.paymosConfig || '{}');
            } catch (e) {
                this.cfg = {};
            }
        },
        csrfToken() {
            var metas = document.getElementsByTagName('meta');
            for (var i = 0; i < metas.length; i++) {
                if (metas[i].getAttribute('name') === 'csrf-token' && metas[i].getAttribute('content')) {
                    return metas[i].getAttribute('content');
                }
            }
            return this.cfg.csrfToken || '';
        },
        postJson(url, payload) {
            var self = this;
            return fetch(url, {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    'Accept': 'application/json',
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': self.csrfToken()
                },
                body: JSON.stringify(payload)
            }).then(function (resp) {
                return resp.json().catch(function () {
                    return null;
                }).then(function (data) {
                    if (!resp.ok) {
                        var msg = (data && data.message) ? String(data.message) : (self.cfg.fallbackError || 'Refund request failed.');
                        if (data && data.reason) {
                            msg += ' (' + String(data.reason) + ')';
                        }
                        return { ok: false, errorText: msg };
                    }
                    return { ok: true, data: data };
                });
            }).catch(function () {
                return { ok: false, errorText: self.cfg.fallbackError || 'Refund request failed.' };
            });
        },
        submitRefund(button) {
            var self = this;
            var mode = button.getAttribute('data-mode');
            var token = button.getAttribute('data-token');
            if (!mode || !token || self.busy) {
                return;
            }
            self.busy = true;
            self.errorText = '';
            self.postJson(self.cfg.submitUrl, {
                invoice_id: self.cfg.invoiceId,
                mode: mode,
                request_token: token
            }).then(function (result) {
                if (result && result.ok) {
                    window.location.reload();
                    return;
                }
                self.errorText = (result && result.errorText) ? result.errorText : (self.cfg.fallbackError || 'Refund request failed.');
                self.busy = false;
            });
        },
        checkRefund(button) {
            var self = this;
            var operationId = button.getAttribute('data-operation');
            if (!operationId || self.busy) {
                return;
            }
            self.busy = true;
            self.errorText = '';
            self.postJson(self.cfg.checkUrl, {
                operation_id: operationId
            }).then(function (result) {
                if (result && result.ok) {
                    window.location.reload();
                    return;
                }
                self.errorText = (result && result.errorText) ? result.errorText : (self.cfg.fallbackError || 'Refund request failed.');
                self.busy = false;
            });
        }
    }"
    class="mt-6 rounded-xl border border-gray-200 dark:border-gray-700 bg-white dark:bg-gray-900 p-5 space-y-4"
>
    <div class="flex items-center justify-between">
        <h3 class="text-base font-semibold">{{ $labels['refund_panel_title'] ?? 'Paymos refunds' }}</h3>
    </div>

    @if ($reconnectRequired)
        <div class="rounded-md bg-amber-50 dark:bg-amber-900/20 p-3 text-sm text-amber-800 dark:text-amber-200">
            {{ $labels['refund_reconnect_hint'] ?? 'Reconnect Paymos in Gateways settings to enable refunds.' }}
        </div>
    @endif

    @if (count($intents) === 0 && count($external) === 0)
        <p class="text-sm text-gray-500 dark:text-gray-400">
            {{ $labels['refund_empty'] ?? 'No Paymos refunds have been requested for this invoice yet.' }}
        </p>
    @endif

    @foreach ($intents as $intent)
        <div class="rounded-lg border border-gray-200 dark:border-gray-800 p-3 text-sm space-y-1">
            <div><strong>{{ $labels['refund_label_operation'] ?? 'Operation' }}:</strong> <code>{{ $intent['operation_id'] ?? '' }}</code></div>
            <div><strong>{{ $labels['refund_label_type'] ?? 'Type' }}:</strong> <code>{{ $intent['mode'] ?? '' }}</code></div>
            <div><strong>{{ $labels['refund_label_cash_status'] ?? 'Cash status' }}:</strong> <code>{{ $intent['cash_state'] ?? '' }}</code></div>
            <div><strong>{{ $labels['refund_label_paymenter_record'] ?? 'Paymenter record' }}:</strong> <code>{{ $intent['projection_state'] ?? '' }}</code></div>
            @if (!empty($intent['amount_display']))
                <div><strong>{{ $labels['refund_label_amount'] ?? 'Amount' }}:</strong> <code>{{ $intent['amount_display'] }}</code></div>
            @endif
            @if (!empty($intent['review_reason']))
                <div><strong>{{ $labels['refund_label_review_reason'] ?? 'Review reason' }}:</strong> <code>{{ $intent['review_reason'] }}</code></div>
            @endif
            @if (!empty($intent['status_copy']))
                <p class="text-xs text-gray-600 dark:text-gray-300 pt-1">{{ $intent['status_copy'] }}</p>
            @endif
            @if (!in_array($intent['cash_state'] ?? '', ['completed', 'failed', 'cancelled'], true) || (($intent['cash_state'] ?? '') === 'completed' && ($intent['projection_state'] ?? '') !== 'applied'))
                <div class="pt-2">
                    <button
                        type="button"
                        x-on:click="checkRefund($el)"
                        x-bind:disabled="busy"
                        class="paymos-refund-check inline-flex items-center rounded-md border border-gray-300 dark:border-gray-600 px-2.5 py-1 text-xs font-medium hover:bg-gray-50 dark:hover:bg-gray-800 disabled:opacity-50"
                        data-operation="{{ $intent['operation_id'] ?? '' }}"
                    >
                        {{ $labels['refund_button_check'] ?? 'Check status' }}
                    </button>
                </div>
            @endif
        </div>
    @endforeach

    @foreach ($external as $ext)
        <div class="rounded-lg border border-gray-200 dark:border-gray-800 p-3 text-sm space-y-1">
            <div class="text-xs font-medium text-gray-500 dark:text-gray-400">
                {{ $labels['refund_external_badge'] ?? 'Created in Paymos Dashboard' }}
            </div>
            <div><strong>{{ $labels['refund_label_operation'] ?? 'Operation' }}:</strong> <code>{{ $ext['withdrawal_id'] ?? '' }}</code></div>
            <div><strong>{{ $labels['refund_label_type'] ?? 'Type' }}:</strong> <code>{{ $ext['mode'] ?? '' }}</code></div>
            <div><strong>{{ $labels['refund_label_cash_status'] ?? 'Cash status' }}:</strong> <code>{{ $ext['status'] ?? '' }}</code></div>
            @if (!empty($ext['amount_display']))
                <div><strong>{{ $labels['refund_label_amount'] ?? 'Amount' }}:</strong> <code>{{ $ext['amount_display'] }}</code></div>
            @endif
            @if (!empty($ext['review_reason']))
                <div><strong>{{ $labels['refund_label_review_reason'] ?? 'Review reason' }}:</strong> <code>{{ $ext['review_reason'] }}</code></div>
            @endif
        </div>
    @endforeach

    @if (count($availableModes) > 0)
        <div class="flex flex-wrap gap-2 pt-1">
            @foreach ($availableModes as $mode)
                @if (!empty($tokens[$mode]))
                    <button
                        type="button"
                        x-on:click="submitRefund($el)"
                        x-bind:disabled="busy"
                        class="paymos-refund-submit inline-flex items-center rounded-md bg-danger-600 px-3 py-2 text-sm font-semibold text-white shadow-sm hover:bg-danger-500 disabled:opacity-50"
                        data-mode="{{ $mode }}"
                        data-token="{{ $tokens[$mode] }}"
                    >
                        {{ $mode === 'full' ? ($labels['refund_button_full'] ?? 'Refund in full') : ($labels['refund_button_overpayment'] ?? 'Refund overpayment') }}
                    </button>
                @endif
            @endforeach
        </div>
    @endif

    <div
        class="paymos-refund-error rounded-md bg-red-50 dark:bg-red-900/20 p-3 text-sm text-red-700 dark:text-red-200"
        role="alert"
        x-show="errorText !== ''"
        x-text="errorText"
        style="display: none;"
    ></div>
</div>
