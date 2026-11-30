@php
    $connected = !empty($connected);
    $gatewaySaved = !isset($gatewaySaved) || !empty($gatewaySaved);
    $statusText = $connected
        ? ($labels['config_connection_connected'] ?? 'Connected')
        : ($labels['config_connection_disconnected'] ?? 'Not connected');
    $buttonLabel = $connected
        ? ($labels['connect_reconnect_button'] ?? $labels['connect_button'] ?? 'Reconnect Paymos')
        : ($labels['connect_button'] ?? 'Connect Paymos');
    $disconnectLabel = $labels['connect_disconnect_button'] ?? 'Disconnect Paymos';
    $saveFirstNotice = $labels['connect_save_first'] ?? 'Save this gateway first, then open it again to click Connect Paymos.';
    $webhookUrl = $webhookUrl ?? '/extensions/gateways/paymos/webhook';
    $startUrl = $startUrl ?? '/extensions/gateways/paymos/admin/connect/start';
    $pollUrl = $pollUrl ?? '/extensions/gateways/paymos/admin/connect/poll';
    $disconnectUrl = $disconnectUrl ?? '/extensions/gateways/paymos/admin/connect/disconnect';
    $csrfToken = $csrfToken ?? (function_exists('csrf_token') ? (string) csrf_token() : '');
    $jsConfig = [
        'startUrl' => $startUrl,
        'pollUrl' => $pollUrl,
        'disconnectUrl' => $disconnectUrl,
        'csrfToken' => $csrfToken,
        'gatewaySaved' => $gatewaySaved,
        'labels' => [
            'starting' => $labels['connect_starting'] ?? 'Starting…',
            'disconnecting' => $labels['connect_disconnecting'] ?? 'Disconnecting…',
            'waiting' => $labels['connect_waiting'] ?? 'Waiting for approval.',
            'open' => $labels['connect_open'] ?? 'Open the approval page',
            'blocked' => $labels['connect_blocked'] ?? 'Your browser blocked the approval tab.',
            'code' => $labels['connect_code'] ?? 'Code:',
            'failed' => $labels['connect_failed'] ?? 'Could not connect Paymos. Please try again.',
            'httpsRequired' => $labels['connect_https_required'] ?? 'Paymenter panel URL must start with https://.',
            'saveFirst' => $saveFirstNotice,
        ],
    ];
    $encodedConfig = json_encode($jsConfig, JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT);
@endphp
<div
    id="paymos-connect-panel"
    wire:key="paymos-connect-panel"
    data-paymos-config="{{ $encodedConfig }}"
    x-data="{
        cfg: {},
        busy: false,
        manual: false,
        pollTimer: null,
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
                body: JSON.stringify(payload || {})
            }).then(function (resp) {
                return resp.json().catch(function () {
                    return null;
                }).then(function (data) {
                    if (!resp.ok) {
                        var error = new Error((self.cfg.labels && self.cfg.labels.failed) || 'Connect failed');
                        if (resp.status === 400 && data && typeof data.error === 'string' && data.error.trim() !== '') {
                            error.serverMessage = data.error;
                        }
                        throw error;
                    }
                    return data;
                });
            });
        },
        connectErrorText(err) {
            return (err && err.serverMessage) ? err.serverMessage : ((this.cfg.labels && this.cfg.labels.failed) || 'Connect failed');
        },
        setStatus(text) {
            if (this.$refs.statusEl) {
                this.$refs.statusEl.textContent = text;
            }
        },
        say(text) {
            if (!this.manual) {
                this.setStatus(text);
            }
        },
        startConnect() {
            var self = this;
            if (!self.cfg.gatewaySaved) {
                self.setStatus((self.cfg.labels && self.cfg.labels.saveFirst) || '');
                return;
            }
            if (window.location.protocol !== 'https:') {
                self.setStatus((self.cfg.labels && self.cfg.labels.httpsRequired) || '');
                return;
            }
            if (self.pollTimer) {
                window.clearTimeout(self.pollTimer);
                self.pollTimer = null;
            }
            self.busy = true;
            self.manual = false;
            self.setStatus((self.cfg.labels && self.cfg.labels.starting) || '');

            var tab = window.open('', '_blank');
            if (tab) {
                try { tab.opener = null; } catch (e) {}
            }

            self.postJson(self.cfg.startUrl, { return_url: window.location.href }).then(function (data) {
                if (!data || !data.verification_url) {
                    throw new Error((self.cfg.labels && self.cfg.labels.failed) || '');
                }
                if (tab && !tab.closed) {
                    tab.location = data.verification_url;
                    self.setStatus(self.cfg.labels.waiting + ' ' + self.cfg.labels.code + ' ' + String(data.user_code || ''));
                } else {
                    self.manual = true;
                    if (self.$refs.statusEl) {
                        self.$refs.statusEl.textContent = '';
                        var link = document.createElement('a');
                        link.href = data.verification_url;
                        link.target = '_blank';
                        link.rel = 'noopener noreferrer';
                        link.textContent = self.cfg.labels.open;
                        self.$refs.statusEl.appendChild(document.createTextNode(self.cfg.labels.blocked + ' '));
                        self.$refs.statusEl.appendChild(link);
                        self.$refs.statusEl.appendChild(document.createTextNode(' ' + self.cfg.labels.code + ' ' + String(data.user_code || '')));
                    }
                }

                var intervalMs = Math.max(1, Number(data.interval || 5)) * 1000;
                function poll() {
                    self.postJson(self.cfg.pollUrl, {}).then(function (res) {
                        if (res && res.status === 'connected') {
                            window.location.reload();
                            return;
                        }
                        if (res && res.status === 'slow_down') {
                            intervalMs += 5000;
                        }
                        self.pollTimer = window.setTimeout(poll, intervalMs);
                    }).catch(function (err) {
                        self.say(self.connectErrorText(err));
                        self.busy = false;
                    });
                }
                self.pollTimer = window.setTimeout(poll, intervalMs);
            }).catch(function (err) {
                if (tab && !tab.closed) {
                    tab.close();
                }
                self.setStatus(self.connectErrorText(err));
                self.busy = false;
            });
        },
        disconnect() {
            var self = this;
            if (!self.cfg.gatewaySaved || !self.cfg.disconnectUrl) {
                return;
            }
            self.busy = true;
            self.manual = false;
            self.setStatus((self.cfg.labels && self.cfg.labels.disconnecting) || '');
            self.postJson(self.cfg.disconnectUrl, {}).then(function () {
                window.location.reload();
            }).catch(function (err) {
                self.setStatus(self.connectErrorText(err));
                self.busy = false;
            });
        }
    }"
    class="rounded-lg border border-gray-200 dark:border-gray-700 p-4 space-y-3"
>
    <div class="flex flex-wrap items-center justify-between gap-3">
        <div>
            <p class="text-sm font-medium">{{ $statusText }}</p>
            <p class="text-xs text-gray-500 dark:text-gray-400">
                {{ $labels['connect_callback_label'] ?? 'Webhook endpoint:' }}
                <code>{{ $webhookUrl }}</code>
            </p>
        </div>
        <div class="flex flex-wrap items-center gap-2">
            <button
                type="button"
                id="paymos-connect-button"
                x-on:click="startConnect()"
                x-bind:disabled="busy || !cfg.gatewaySaved"
                @if (!$gatewaySaved) disabled @endif
                class="inline-flex items-center rounded-md bg-primary-600 px-3 py-2 text-sm font-semibold text-white shadow-sm hover:bg-primary-500 disabled:opacity-50"
            >
                {{ $buttonLabel }}
            </button>
            @if ($connected && $gatewaySaved)
                <button
                    type="button"
                    id="paymos-disconnect-button"
                    x-on:click="disconnect()"
                    x-bind:disabled="busy"
                    class="inline-flex items-center rounded-md border border-gray-300 dark:border-gray-600 px-3 py-2 text-sm font-medium text-gray-700 dark:text-gray-200 hover:bg-gray-50 dark:hover:bg-gray-800 disabled:opacity-50"
                >
                    {{ $disconnectLabel }}
                </button>
            @endif
        </div>
    </div>
    @if (!$gatewaySaved)
        <div id="paymos-connect-save-first" class="rounded-md bg-amber-50 dark:bg-amber-900/20 p-3 text-sm text-amber-800 dark:text-amber-200">
            {{ $saveFirstNotice }}
        </div>
    @endif
    <div id="paymos-connect-status" x-ref="statusEl" class="text-sm text-gray-600 dark:text-gray-300" aria-live="polite"></div>
</div>
