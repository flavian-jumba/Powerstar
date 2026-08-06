<!DOCTYPE html>
<html lang="en" class="h-full">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>M-Pesa Payment</title>

    {{--
        No CSRF meta tag is needed here. The endpoints this page calls live in
        routes/api.php, which is registered through withRouting(api: ...) and is
        therefore stateless: no session, no PreventRequestForgery middleware.
        Sending an X-CSRF-TOKEN header would be inert.
    --}}

    <script src="https://cdn.tailwindcss.com"></script>
</head>
<body class="h-full bg-slate-100 text-slate-800 antialiased">

<div class="mx-auto flex min-h-full max-w-lg flex-col justify-center px-4 py-10">

    <div class="mb-6 text-center">
        <h1 class="text-2xl font-bold tracking-tight text-slate-900">M-Pesa Payment</h1>
        <p class="mt-1 text-sm text-slate-500">Lipa na M-Pesa &middot; STK Push</p>
    </div>

    <div class="overflow-hidden rounded-2xl bg-white shadow-lg ring-1 ring-slate-900/5">

        {{-- Network / general error banner --}}
        <div id="errorBanner" class="hidden border-b border-red-200 bg-red-50 px-6 py-4">
            <p class="flex items-start gap-2 text-sm font-medium text-red-800">
                <span aria-hidden="true">&#9888;</span>
                <span id="errorBannerText"></span>
            </p>
        </div>

        {{-- ============================ FORM ============================ --}}
        <div id="formPanel" class="p-6">
            <form id="payForm" novalidate>
                <div class="space-y-4">
                    <div>
                        <label for="phone" class="block text-sm font-medium text-slate-700">Phone number</label>
                        <input type="tel" id="phone" name="phone" placeholder="0712345678" autocomplete="tel"
                               class="mt-1 block w-full rounded-lg border-slate-300 bg-white px-3 py-2 text-slate-900 shadow-sm ring-1 ring-inset ring-slate-300 placeholder:text-slate-400 focus:ring-2 focus:ring-inset focus:ring-emerald-600 focus:outline-none sm:text-sm">
                        <p class="mt-1 text-xs text-slate-500">Accepts 07XX&hellip;, 2547XX&hellip; or +2547XX&hellip;</p>
                        <p class="error-for-phone mt-1 hidden text-sm text-red-600"></p>
                    </div>

                    <div>
                        <label for="amount" class="block text-sm font-medium text-slate-700">Amount (KES)</label>
                        <input type="number" id="amount" name="amount" min="1" step="1" value="1"
                               class="mt-1 block w-full rounded-lg border-slate-300 bg-white px-3 py-2 text-slate-900 shadow-sm ring-1 ring-inset ring-slate-300 focus:ring-2 focus:ring-inset focus:ring-emerald-600 focus:outline-none sm:text-sm">
                        <p class="error-for-amount mt-1 hidden text-sm text-red-600"></p>
                    </div>

                    <div>
                        <label for="account_reference" class="block text-sm font-medium text-slate-700">
                            Account reference <span class="font-normal text-slate-400">(optional)</span>
                        </label>
                        <input type="text" id="account_reference" name="account_reference" maxlength="12" placeholder="INV-001"
                               class="mt-1 block w-full rounded-lg border-slate-300 bg-white px-3 py-2 text-slate-900 shadow-sm ring-1 ring-inset ring-slate-300 placeholder:text-slate-400 focus:ring-2 focus:ring-inset focus:ring-emerald-600 focus:outline-none sm:text-sm">
                        <p class="mt-1 text-xs text-slate-500">Maximum 12 characters.</p>
                        <p class="error-for-account_reference mt-1 hidden text-sm text-red-600"></p>
                    </div>
                </div>

                <button type="submit" id="payButton"
                        class="mt-6 flex w-full items-center justify-center gap-2 rounded-lg bg-emerald-600 px-4 py-2.5 text-sm font-semibold text-white shadow-sm transition hover:bg-emerald-500 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-emerald-600 disabled:cursor-not-allowed disabled:opacity-50">
                    <span id="payButtonSpinner" class="hidden h-4 w-4 animate-spin rounded-full border-2 border-white/40 border-t-white"></span>
                    <span id="payButtonLabel">Pay Now</span>
                </button>
            </form>

            @if (config('mpesa.env') === 'sandbox')
                <div class="mt-4 rounded-lg bg-amber-50 px-3 py-2 text-center text-xs text-amber-800 ring-1 ring-inset ring-amber-200">
                    Sandbox test number: <span class="font-mono font-semibold">254708374149</span>
                </div>
            @endif
        </div>

        {{-- =========================== PENDING =========================== --}}
        <div id="pendingPanel" class="hidden p-6 text-center">
            <div id="pendingSpinner" class="mx-auto h-10 w-10 animate-spin rounded-full border-4 border-emerald-100 border-t-emerald-600"></div>

            <p id="pendingMessage" class="mt-4 text-sm font-medium text-slate-800">
                Request sent &mdash; check your phone and enter your M-Pesa PIN
            </p>

            <p id="pendingElapsed" class="mt-2 text-xs tabular-nums text-slate-500">0s elapsed</p>

            <button type="button" id="recheckButton"
                    class="mt-5 hidden w-full rounded-lg bg-slate-800 px-4 py-2.5 text-sm font-semibold text-white shadow-sm transition hover:bg-slate-700 disabled:cursor-not-allowed disabled:opacity-50">
                Check status again
            </button>

            <button type="button" id="pendingResetButton"
                    class="mt-2 hidden w-full rounded-lg bg-white px-4 py-2.5 text-sm font-semibold text-slate-700 ring-1 ring-inset ring-slate-300 transition hover:bg-slate-50">
                Make another payment
            </button>
        </div>

        {{-- =========================== SUCCESS =========================== --}}
        <div id="successPanel" class="hidden p-6 text-center">
            <div class="mx-auto flex h-12 w-12 items-center justify-center rounded-full bg-emerald-100">
                <span class="text-2xl font-bold text-emerald-600" aria-hidden="true">&check;</span>
            </div>
            <h2 class="mt-4 text-lg font-semibold text-emerald-800">Payment received</h2>

            <div class="mt-4 rounded-xl bg-emerald-50 p-4 ring-1 ring-inset ring-emerald-200">
                <p class="text-xs font-medium uppercase tracking-wide text-emerald-700">M-Pesa receipt</p>
                <p id="successReceipt" class="mt-1 font-mono text-xl font-bold tracking-wider text-emerald-900">&mdash;</p>

                <dl class="mt-4 space-y-1.5 border-t border-emerald-200 pt-3 text-left text-sm">
                    <div class="flex justify-between gap-4">
                        <dt class="text-emerald-700">Amount</dt>
                        <dd id="successAmount" class="font-semibold text-emerald-900">&mdash;</dd>
                    </div>
                    <div class="flex justify-between gap-4">
                        <dt class="text-emerald-700">Phone</dt>
                        <dd id="successPhone" class="font-mono text-emerald-900">&mdash;</dd>
                    </div>
                    <div class="flex justify-between gap-4">
                        <dt class="text-emerald-700">Time</dt>
                        <dd id="successTime" class="text-emerald-900">&mdash;</dd>
                    </div>
                </dl>
            </div>

            <button type="button" class="reset-button mt-5 w-full rounded-lg bg-emerald-600 px-4 py-2.5 text-sm font-semibold text-white shadow-sm transition hover:bg-emerald-500">
                Make another payment
            </button>
        </div>

        {{-- ========================== CANCELLED ========================== --}}
        <div id="cancelledPanel" class="hidden p-6 text-center">
            <div class="mx-auto flex h-12 w-12 items-center justify-center rounded-full bg-amber-100">
                <span class="text-2xl font-bold text-amber-600" aria-hidden="true">&#10005;</span>
            </div>
            <h2 class="mt-4 text-lg font-semibold text-amber-800">Request cancelled</h2>
            <p class="mt-2 rounded-xl bg-amber-50 p-4 text-sm text-amber-800 ring-1 ring-inset ring-amber-200">
                You cancelled the request on your phone
            </p>
            <button type="button" class="reset-button mt-5 w-full rounded-lg bg-amber-600 px-4 py-2.5 text-sm font-semibold text-white shadow-sm transition hover:bg-amber-500">
                Make another payment
            </button>
        </div>

        {{-- =========================== FAILED ============================ --}}
        <div id="failedPanel" class="hidden p-6 text-center">
            <div class="mx-auto flex h-12 w-12 items-center justify-center rounded-full bg-red-100">
                <span class="text-2xl font-bold text-red-600" aria-hidden="true">!</span>
            </div>
            <h2 class="mt-4 text-lg font-semibold text-red-800">Payment failed</h2>
            <p id="failedReason" class="mt-2 rounded-xl bg-red-50 p-4 text-sm text-red-800 ring-1 ring-inset ring-red-200">
                The payment could not be completed.
            </p>
            <button type="button" class="reset-button mt-5 w-full rounded-lg bg-red-600 px-4 py-2.5 text-sm font-semibold text-white shadow-sm transition hover:bg-red-500">
                Make another payment
            </button>
        </div>

    </div>

    <p class="mt-6 text-center text-xs text-slate-400">
        Powered by Safaricom Daraja &middot; {{ config('mpesa.env') }}
    </p>
</div>

<script>
(function () {
    'use strict';

    var POLL_INTERVAL_MS = 3000;
    var HARD_TIMEOUT_SECONDS = 90;
    var MAX_CONSECUTIVE_POLL_FAILURES = 3;

    var FIELDS = ['phone', 'amount', 'account_reference'];

    var els = {
        form: document.getElementById('payForm'),
        formPanel: document.getElementById('formPanel'),
        payButton: document.getElementById('payButton'),
        payButtonLabel: document.getElementById('payButtonLabel'),
        payButtonSpinner: document.getElementById('payButtonSpinner'),
        errorBanner: document.getElementById('errorBanner'),
        errorBannerText: document.getElementById('errorBannerText'),
        pendingPanel: document.getElementById('pendingPanel'),
        pendingSpinner: document.getElementById('pendingSpinner'),
        pendingMessage: document.getElementById('pendingMessage'),
        pendingElapsed: document.getElementById('pendingElapsed'),
        recheckButton: document.getElementById('recheckButton'),
        pendingResetButton: document.getElementById('pendingResetButton'),
        successPanel: document.getElementById('successPanel'),
        cancelledPanel: document.getElementById('cancelledPanel'),
        failedPanel: document.getElementById('failedPanel')
    };

    // --- Mutable run state. Reset by resetAll(). ---------------------------
    var pollTimer = null;
    var countdownTimer = null;
    var checkoutRequestId = null;
    var elapsedSeconds = 0;
    var consecutivePollFailures = 0;
    var inFlight = false;

    /**
     * Kill both timers. Safe to call repeatedly, and called on every exit path
     * so a second submission can never inherit an orphaned timer.
     */
    function stopTimers() {
        if (pollTimer !== null) {
            clearInterval(pollTimer);
            pollTimer = null;
        }
        if (countdownTimer !== null) {
            clearInterval(countdownTimer);
            countdownTimer = null;
        }
    }

    function show(el) { el.classList.remove('hidden'); }
    function hide(el) { el.classList.add('hidden'); }

    function showOnlyPanel(panel) {
        [els.formPanel, els.pendingPanel, els.successPanel, els.cancelledPanel, els.failedPanel]
            .forEach(function (p) { hide(p); });
        show(panel);
    }

    function setBusy(busy) {
        inFlight = busy;
        els.payButton.disabled = busy;
        FIELDS.forEach(function (name) {
            document.getElementById(name).disabled = busy;
        });
        els.payButtonLabel.textContent = busy ? 'Sending…' : 'Pay Now';
        busy ? show(els.payButtonSpinner) : hide(els.payButtonSpinner);
    }

    function showBanner(message) {
        els.errorBannerText.textContent = message;
        show(els.errorBanner);
    }

    function clearBanner() {
        hide(els.errorBanner);
        els.errorBannerText.textContent = '';
    }

    function clearFieldErrors() {
        FIELDS.forEach(function (name) {
            var el = document.querySelector('.error-for-' + name);
            if (el) {
                el.textContent = '';
                hide(el);
            }
        });
    }

    /**
     * Render Laravel's 422 error bag underneath the matching inputs.
     */
    function showFieldErrors(errors) {
        Object.keys(errors).forEach(function (field) {
            var el = document.querySelector('.error-for-' + field);
            var message = Array.isArray(errors[field]) ? errors[field][0] : errors[field];
            if (el) {
                el.textContent = message;
                show(el);
            } else {
                showBanner(message);
            }
        });
    }

    function updateElapsedLabel() {
        els.pendingElapsed.textContent = elapsedSeconds + 's elapsed';
    }

    // --- Terminal states ---------------------------------------------------

    function renderSuccess(data) {
        stopTimers();
        document.getElementById('successReceipt').textContent = data.mpesa_receipt_number || '—';
        document.getElementById('successAmount').textContent = data.amount !== null && data.amount !== undefined
            ? 'KES ' + data.amount
            : '—';
        document.getElementById('successPhone').textContent = data.phone_number || '—';
        document.getElementById('successTime').textContent = formatTimestamp(data.updated_at);
        showOnlyPanel(els.successPanel);
    }

    function renderCancelled() {
        stopTimers();
        showOnlyPanel(els.cancelledPanel);
    }

    function renderFailed(reason) {
        stopTimers();
        document.getElementById('failedReason').textContent =
            reason || 'The payment could not be completed.';
        showOnlyPanel(els.failedPanel);
    }

    function formatTimestamp(value) {
        if (!value) {
            return '—';
        }
        var date = new Date(value);
        return isNaN(date.getTime()) ? String(value) : date.toLocaleString();
    }

    /**
     * Route a terminal local status onto its panel. Returns true if the status
     * was terminal and polling should stop.
     */
    function renderTerminalStatus(data) {
        if (data.status === 'success') {
            renderSuccess(data);
            return true;
        }
        if (data.status === 'cancelled') {
            renderCancelled();
            return true;
        }
        if (data.status === 'failed') {
            renderFailed(data.result_description);
            return true;
        }
        return false;
    }

    /**
     * Stop polling but stay on the pending panel, offering a manual re-check.
     */
    function haltPolling(message) {
        stopTimers();
        hide(els.pendingSpinner);
        els.pendingMessage.textContent = message;
        show(els.recheckButton);
        show(els.pendingResetButton);
    }

    // --- Polling -----------------------------------------------------------

    function startPolling() {
        stopTimers();
        elapsedSeconds = 0;
        consecutivePollFailures = 0;
        updateElapsedLabel();

        countdownTimer = setInterval(function () {
            elapsedSeconds += 1;
            updateElapsedLabel();

            if (elapsedSeconds >= HARD_TIMEOUT_SECONDS) {
                haltPolling('No response yet — the request may have timed out on the phone.');
            }
        }, 1000);

        pollTimer = setInterval(poll, POLL_INTERVAL_MS);
    }

    function poll() {
        fetch('/api/mpesa/status/' + encodeURIComponent(checkoutRequestId), {
            headers: { 'Accept': 'application/json' }
        })
            .then(function (response) {
                if (!response.ok) {
                    throw new Error('HTTP ' + response.status);
                }
                return response.json();
            })
            .then(function (data) {
                // A good read clears the transient-failure streak.
                consecutivePollFailures = 0;
                renderTerminalStatus(data);
            })
            .catch(function () {
                // Blips are common behind a tunnel, so only give up after a
                // sustained run of failures rather than on the first one.
                consecutivePollFailures += 1;
                if (consecutivePollFailures >= MAX_CONSECUTIVE_POLL_FAILURES) {
                    haltPolling('Lost connection while checking the payment status.');
                }
            });
    }

    // --- Manual re-check (hits Daraja once, not the local table) -----------

    function recheck() {
        els.recheckButton.disabled = true;
        els.recheckButton.textContent = 'Checking…';

        fetch('/api/mpesa/stk-query/' + encodeURIComponent(checkoutRequestId), {
            headers: { 'Accept': 'application/json' }
        })
            .then(function (response) { return response.json(); })
            .then(function (queryData) {
                // The query only reconciles the local row; read that row back so
                // a success renders with its receipt, amount and phone number.
                return fetch('/api/mpesa/status/' + encodeURIComponent(checkoutRequestId), {
                    headers: { 'Accept': 'application/json' }
                })
                    .then(function (response) { return response.json(); })
                    .then(function (statusData) {
                        if (renderTerminalStatus(statusData)) {
                            return;
                        }
                        els.pendingMessage.textContent = queryData.result_description
                            || 'Still no confirmation from M-Pesa.';
                    });
            })
            .catch(function () {
                showBanner('Could not reach the server to check the status.');
            })
            .finally(function () {
                els.recheckButton.disabled = false;
                els.recheckButton.textContent = 'Check status again';
            });
    }

    // --- Submit ------------------------------------------------------------

    function submit(event) {
        event.preventDefault();

        if (inFlight) {
            return;
        }

        // Guarantee no timer from a previous attempt survives.
        stopTimers();
        clearBanner();
        clearFieldErrors();
        setBusy(true);

        var payload = {
            phone: document.getElementById('phone').value.trim(),
            amount: document.getElementById('amount').value,
            account_reference: document.getElementById('account_reference').value.trim()
        };

        if (payload.account_reference === '') {
            delete payload.account_reference;
        }

        fetch('/api/mpesa/stk-push', {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'Accept': 'application/json'
            },
            body: JSON.stringify(payload)
        })
            .then(function (response) {
                return response.json()
                    .catch(function () { return {}; })
                    .then(function (data) {
                        return { ok: response.ok, status: response.status, data: data };
                    });
            })
            .then(function (result) {
                if (result.status === 422) {
                    setBusy(false);
                    if (result.data.errors) {
                        showFieldErrors(result.data.errors);
                    } else {
                        showBanner(result.data.message || 'The request was rejected.');
                    }
                    return;
                }

                if (!result.ok || !result.data.success) {
                    setBusy(false);
                    showBanner(result.data.message || 'Unable to initiate payment. Please try again.');
                    return;
                }

                checkoutRequestId = result.data.checkout_request_id;

                els.pendingMessage.textContent =
                    'Request sent — check your phone and enter your M-Pesa PIN';
                show(els.pendingSpinner);
                hide(els.recheckButton);
                hide(els.pendingResetButton);
                showOnlyPanel(els.pendingPanel);

                startPolling();
            })
            .catch(function () {
                // Network-level failure on the initial POST.
                setBusy(false);
                showBanner('Network error — could not reach the server. Please try again.');
            });
    }

    // --- Reset -------------------------------------------------------------

    function resetAll() {
        stopTimers();
        checkoutRequestId = null;
        elapsedSeconds = 0;
        consecutivePollFailures = 0;

        clearBanner();
        clearFieldErrors();
        setBusy(false);

        els.form.reset();
        document.getElementById('amount').value = 1;

        els.pendingElapsed.textContent = '0s elapsed';
        els.recheckButton.disabled = false;
        els.recheckButton.textContent = 'Check status again';
        hide(els.recheckButton);
        hide(els.pendingResetButton);
        show(els.pendingSpinner);

        showOnlyPanel(els.formPanel);
        document.getElementById('phone').focus();
    }

    // --- Wiring ------------------------------------------------------------

    els.form.addEventListener('submit', submit);
    els.recheckButton.addEventListener('click', recheck);
    els.pendingResetButton.addEventListener('click', resetAll);

    Array.prototype.forEach.call(document.querySelectorAll('.reset-button'), function (button) {
        button.addEventListener('click', resetAll);
    });

    // Never leave a timer running behind a navigation.
    window.addEventListener('beforeunload', stopTimers);
})();
</script>

</body>
</html>
