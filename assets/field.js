(() => {
    'use strict';

    const records = new WeakMap();
    const buttonLabels = new WeakMap();
    const cooldowns = new Map();
    const digits = new Intl.NumberFormat('fa-IR', { useGrouping: false });
    const forwardButton = [
        '[data-submission-type="submit"]',
        '[data-submission-type="next"]',
        '.gform_button:not(.gform_previous_button):not(.gform_save_link)',
        '.gform_next_button',
        'button[type="submit"]:not(.gform_previous_button):not(.gform_save_link)',
        'input[type="submit"]:not(.gform_previous_button):not(.gform_save_link)'
    ].join(', ');
    const colorProperties = ['--elingfk-button-background', '--elingfk-button-text'];
    let filterRegistered = false;
    let jqueryBound = false;

    function state(widget) {
        if (!records.has(widget)) {
            records.set(widget, {
                challenge: '',
                busy: false,
                until: 0,
                revision: 0,
                lastPhone: null,
                controller: null,
                nonceFresh: false,
                noncePromise: null,
                noncePrewarmed: false,
                suppressReplayUntil: 0,
                busyButton: null
            });
        }
        return records.get(widget);
    }

    function namedInput(form, name) {
        if (!form || !name) {
            return null;
        }
        const direct = form.elements.namedItem(name);
        if (direct && !(direct instanceof RadioNodeList)) {
            return direct;
        }
        if (direct instanceof RadioNodeList && direct.length) {
            return direct[0];
        }
        // PHP flattens dots to underscores in $_POST, but Gravity Forms
        // Name field inputs keep their dotted name in the DOM (input_1.3).
        const dotted = name.replace(/^input_(\d+)_(\d+)$/, 'input_$1.$2');
        if (dotted === name) {
            return null;
        }
        const found = form.elements.namedItem(dotted);
        return found instanceof RadioNodeList ? (found[0] || null) : found;
    }

    function phoneValue(input) {
        const value = input?.value?.trim() || '';
        if (value.startsWith('{')) {
            try {
                const parsed = JSON.parse(value);
                for (const key of ['e164', 'formatted', 'national']) {
                    if (typeof parsed?.[key] === 'string' && parsed[key].trim()) {
                        return parsed[key].trim();
                    }
                }
            } catch {
                // Fall back to the raw value.
            }
        }
        if (!value && input?.type === 'hidden' && input.dataset.phoneFormat === 'formatted') {
            const visible = input.closest('.ginput_container_phone')?.querySelector('.gform-phone__input');
            if (visible?.value?.trim()) {
                return visible.value.trim();
            }
        }
        return value;
    }

    function normalizePhone(raw) {
        const cleaned = (raw || '')
            .replace(/[۰-۹٠-٩]/g, digit => String(digit.charCodeAt(0) & 15))
            .replace(/[\s\u00a0\u200c\u200e\u200f\u202f()-]+/g, '');
        const match = cleaned.match(/^(?:0|\+98|0098|98)?(9[0-9]{9})$/);
        return match ? `0${match[1]}` : '';
    }

    function cooldownKey(widget, normalized) {
        return `${widget.dataset.elingfkForm || ''}:${widget.dataset.field || ''}:${normalized}`;
    }

    function remainingCooldown(widget, record, normalized) {
        const until = Math.max(record.until, normalized ? (cooldowns.get(cooldownKey(widget, normalized)) || 0) : 0);
        return Math.max(0, Math.ceil((until - Date.now()) / 1000));
    }

    function formatWait(seconds) {
        if (seconds > 90) {
            return `${digits.format(Math.ceil(seconds / 60))} دقیقه`;
        }
        return `${digits.format(seconds)} ثانیه`;
    }

    function fields(widget) {
        const form = widget.closest('form');
        const codeRow = widget.querySelector('.elingfk__code');
        let status = widget.querySelector('.elingfk__status');
        if (!status) {
            status = document.createElement('div');
            status.className = 'elingfk__status';
            status.setAttribute('role', 'status');
            status.setAttribute('aria-live', 'polite');
            status.tabIndex = -1;
            if (widget.dataset.statusId) {
                status.id = widget.dataset.statusId;
            }
            widget.append(status);
        }
        const rawProof = form?.elements.namedItem('elingfk_mobile_proof') || null;
        return {
            phone: widget.dataset.phoneInput
                ? namedInput(form, widget.dataset.phoneInput)
                : widget.querySelector('input[type="tel"]'),
            names: widget.dataset.nameInputs
                ? widget.dataset.nameInputs.split(',').filter(Boolean).map(name => namedInput(form, name))
                : [],
            code: codeRow?.querySelector('input'),
            codeRow,
            codeTemplate: widget.querySelector('template.elingfk__code-template'),
            status,
            proof: rawProof instanceof RadioNodeList ? (rawProof[0] || null) : rawProof
        };
    }

    function syncVisibility(widget, ui) {
        const hasCode = Boolean(ui.codeRow && !ui.codeRow.hidden);
        const hasStatus = Boolean(ui.status?.textContent?.trim());
        const isVerified = widget.dataset.verified === '1';
        const visible = hasCode || hasStatus || isVerified;

        if (ui.status) {
            ui.status.classList.toggle('elingfk__status--visible', hasStatus);
        }

        if (widget.dataset.phoneInput) {
            widget.hidden = !visible;
            const gfield = widget.closest('.gfield');
            if (gfield) {
                gfield.classList.toggle('elingfk-field--hidden', !visible);
            }
        }
    }

    function setStatus(widget, ui, text, isError = false) {
        if (!ui.status) {
            return;
        }
        ui.status.textContent = text;
        ui.status.classList.toggle('elingfk__status--error', Boolean(isError));
        syncVisibility(widget, ui);
    }

    function syncLinked(widget, ui) {
        const normalized = normalizePhone(phoneValue(ui.phone));
        const ready = Boolean(ui.phone) && !ui.phone.disabled && Boolean(normalized)
            && ui.names.every(input => input && !input.disabled && input.value.trim());
        syncVisibility(widget, ui);
        return ready;
    }

    function primaryButton(widget) {
        const scope = widget?.closest('.gform_page') || widget?.closest('form');
        return scope?.querySelector(forwardButton) || null;
    }

    function updateActionColor(widget, ui, ready) {
        const button = primaryButton(widget);
        if (!button) {
            return;
        }
        const custom = ready && !ui.proof?.value && widget.classList.contains('elingfk--custom-color');
        button.classList.toggle('elingfk--primary-action', custom);
        for (const property of colorProperties) {
            if (custom) {
                button.style.setProperty(property, widget.style.getPropertyValue(property));
            } else {
                button.style.removeProperty(property);
            }
        }
    }

    function setBusy(widget, record, busy, intent) {
        record.busy = busy;
        widget.setAttribute('aria-busy', busy ? 'true' : 'false');
        const button = busy ? primaryButton(widget) : (record.busyButton || primaryButton(widget));
        if (!button) {
            if (!busy) {
                record.busyButton = null;
            }
            return;
        }
        const isInput = button.tagName === 'INPUT';
        if (busy) {
            record.busyButton = button;
            if (!buttonLabels.has(button)) {
                buttonLabels.set(button, isInput ? button.value : button.textContent);
            }
            button.disabled = true;
            button.classList.add('elingfk--busy');
            button.setAttribute('aria-busy', 'true');
            const label = intent === 'verify' ? 'در حال بررسی…' : 'در حال ارسال کد…';
            if (isInput) {
                button.value = label;
            } else {
                button.textContent = label;
            }
            return;
        }
        record.busyButton = null;
        button.disabled = false;
        button.classList.remove('elingfk--busy');
        button.removeAttribute('aria-busy');
        if (buttonLabels.has(button)) {
            const original = buttonLabels.get(button);
            buttonLabels.delete(button);
            if (isInput) {
                button.value = original;
            } else {
                button.textContent = original;
            }
        }
    }

    function showCode(widget, ui) {
        const row = ui.codeRow || ui.codeTemplate?.content.firstElementChild.cloneNode(true);
        if (!row) {
            return;
        }
        if (!ui.codeRow) {
            ui.codeTemplate.after(row);
            ui.codeRow = row;
            ui.code = row.querySelector('input');
        }
        row.hidden = false;
        syncVisibility(widget, ui);
        if (ui.code) {
            ui.code.value = '';
            ui.code.focus();
        }
    }

    function hideCode(widget, ui) {
        if (ui.codeTemplate) {
            ui.codeRow?.remove();
            ui.codeRow = null;
            ui.code = null;
        } else if (ui.codeRow) {
            // Handle form markup cached before the template was introduced.
            if (ui.code) {
                ui.code.value = '';
            }
            ui.codeRow.hidden = true;
        }
        syncVisibility(widget, ui);
    }

    function stale(widget, ui, record, normalized, revision) {
        return normalizePhone(phoneValue(ui.phone)) !== normalized || record.revision !== revision || !widget.isConnected;
    }

    async function postAjax(endpoint, body, timeoutMs, signal) {
        const controller = new AbortController();
        const abortFromParent = () => controller.abort();
        if (signal) {
            if (signal.aborted) {
                controller.abort();
            } else {
                signal.addEventListener('abort', abortFromParent, { once: true });
            }
        }
        const timeout = setTimeout(() => controller.abort(), timeoutMs);
        try {
            const response = await fetch(endpoint, {
                method: 'POST',
                credentials: 'same-origin',
                body,
                signal: controller.signal
            });
            const payload = await response.json().catch(() => null);
            return { response, payload };
        } finally {
            clearTimeout(timeout);
            if (signal) {
                signal.removeEventListener('abort', abortFromParent);
            }
        }
    }

    async function refreshNonce(widget, signal) {
        const body = new URLSearchParams({
            action: 'elingfk_nonce',
            form_id: widget.dataset.elingfkForm,
            field_id: widget.dataset.field
        });
        const { response, payload } = await postAjax(widget.dataset.endpoint, body, 10000, signal);
        if (!response.ok || !payload?.success || !payload?.data?.nonce) {
            if (payload?.data?.message) {
                throw new Error(payload.data.message);
            }
            if (response.status === 400 && payload === 0) {
                throw new Error('سرویس پیامک فعال نیست.');
            }
            throw new Error('صفحه را تازه‌سازی کنید.');
        }
        widget.dataset.nonce = payload.data.nonce;
        state(widget).nonceFresh = true;
    }

    function prewarmNonce(widget) {
        const record = state(widget);
        if (record.nonceFresh || record.noncePromise || !widget.isConnected || !widget.dataset.endpoint) {
            return;
        }
        record.noncePromise = refreshNonce(widget)
            .catch(() => {
                // Keep any cached nonce; perform() will refresh on 403 if needed.
            })
            .finally(() => {
                record.noncePromise = null;
            });
    }

    async function perform(widget, ui, record, intent) {
        const rawPhone = phoneValue(ui.phone);
        const normalized = normalizePhone(rawPhone);
        const revision = record.revision;

        record.controller?.abort();
        const controller = new AbortController();
        record.controller = controller;

        setBusy(widget, record, true, intent);
        setStatus(widget, ui, intent === 'send' ? 'در حال ارسال کد…' : 'در حال بررسی…');

        try {
            const sendRequest = () => {
                const body = new URLSearchParams({
                    action: `elingfk_${intent}`,
                    form_id: widget.dataset.elingfkForm,
                    field_id: widget.dataset.field,
                    nonce: widget.dataset.nonce || '',
                    phone: normalized || rawPhone,
                    challenge: record.challenge || ui.proof.value
                });
                if (intent === 'verify') {
                    body.set('code', ui.code?.value || '');
                }
                return postAjax(widget.dataset.endpoint, body, 20000, controller.signal);
            };

            if (record.noncePromise) {
                await record.noncePromise.catch(() => {});
                if (stale(widget, ui, record, normalized, revision)) {
                    return false;
                }
            }

            if (!widget.dataset.nonce) {
                await refreshNonce(widget, controller.signal);
                if (stale(widget, ui, record, normalized, revision)) {
                    return false;
                }
            }

            let { response, payload } = await sendRequest();
            if (stale(widget, ui, record, normalized, revision)) {
                return false;
            }

            // Retry once with a fresh nonce on JSON invalid_nonce or non-JSON/WordPress -1 403.
            if (response.status === 403 && (payload?.data?.code === 'invalid_nonce' || payload === -1 || payload === null)) {
                await refreshNonce(widget, controller.signal);
                if (stale(widget, ui, record, normalized, revision)) {
                    return false;
                }
                ({ response, payload } = await sendRequest());
                if (stale(widget, ui, record, normalized, revision)) {
                    return false;
                }
            }

            if (payload?.data?.retry > 0) {
                const until = Date.now() + payload.data.retry * 1000;
                record.until = until;
                if (normalized) {
                    cooldowns.set(cooldownKey(widget, normalized), until);
                }
            }
            if (!response.ok || !payload?.success) {
                const fallbackMessage = response.status === 400 && payload === 0
                    ? 'سرویس پیامک فعال نیست.'
                    : (intent === 'send'
                        ? 'ارسال پیامک ناموفق بود؛ یک دقیقه بعد تلاش کنید.'
                        : 'خطا در ارتباط؛ دوباره تلاش کنید.');
                setStatus(widget, ui, payload?.data?.message || fallbackMessage, true);
                if (intent === 'verify') {
                    ui.code?.focus();
                }
                return false;
            }
            if (intent === 'send') {
                widget.dataset.verified = '0';
                record.challenge = payload.data.challenge;
                setStatus(widget, ui, 'کد پیامک شد؛ کد را وارد و «ارسال» را بزنید.');
                showCode(widget, ui);
                return false;
            }
            ui.proof.value = record.challenge;
            hideCode(widget, ui);
            widget.dataset.verified = '1';
            setStatus(widget, ui, payload.data.message || 'شماره تأیید شد.');
            const ready = syncLinked(widget, ui);
            updateActionColor(widget, ui, ready);
            return ready;
        } catch (error) {
            if (!stale(widget, ui, record, normalized, revision)) {
                const message = error instanceof Error && error.name !== 'AbortError' && error.name !== 'TypeError' && error.message
                    ? error.message
                    : 'خطا در ارتباط؛ دوباره تلاش کنید.';
                setStatus(widget, ui, message, true);
            }
            return false;
        } finally {
            if (record.controller === controller) {
                record.controller = null;
                setBusy(widget, record, false);
            }
        }
    }

    async function handleWidgetSubmit(widget, ui) {
        const record = state(widget);
        if (record.busy) {
            return false;
        }
        const rawCode = ui.code?.value.trim() || '';
        const normalizedCode = rawCode.replace(/[۰-۹٠-٩]/g, digit => String(digit.charCodeAt(0) & 15));
        if (record.challenge && rawCode) {
            if (!/^[0-9]{6}$/.test(normalizedCode)) {
                setStatus(widget, ui, 'کد ۶ رقمی را وارد کنید.', true);
                ui.code?.focus();
                return false;
            }
            return await perform(widget, ui, record, 'verify');
        }
        const normalized = normalizePhone(phoneValue(ui.phone));
        const remaining = remainingCooldown(widget, record, normalized);
        if (remaining > 0) {
            setStatus(
                widget,
                ui,
                record.challenge
                    ? 'کد ۶ رقمی را وارد کنید.'
                    : `برای ارسال دوباره، ${formatWait(remaining)} صبر کنید.`,
                true
            );
            if (record.challenge) {
                ui.code?.focus();
            }
            return false;
        }
        await perform(widget, ui, record, 'send');
        return false;
    }

    function pageWidget(form, scopeElement) {
        if (!form) {
            return null;
        }
        const formId = Number(form.dataset.formid);
        const pageNumber = Number(form.elements.namedItem(`gform_source_page_number_${formId}`)?.value) || 1;
        const page = scopeElement?.closest?.('.gform_page')
            || form.querySelector(`#gform_page_${formId}_${pageNumber}`)
            || form;
        return page.querySelector('.elingfk');
    }

    async function beforeSubmission(data) {
        if (data.abort || !['submit', 'next'].includes(data.submissionType)) {
            return data;
        }
        const widget = pageWidget(data.form);
        if (!widget) {
            return data;
        }
        const ui = fields(widget);
        if (!ui.proof || ui.proof.value) {
            return data;
        }
        const record = state(widget);
        if (record.suppressReplayUntil) {
            if (Date.now() < record.suppressReplayUntil && (record.challenge || record.busy) && !ui.code?.value.trim()) {
                record.suppressReplayUntil = 0;
                data.abort = true;
                return data;
            }
            if (Date.now() >= record.suppressReplayUntil) {
                record.suppressReplayUntil = 0;
            }
        }
        if (!syncLinked(widget, ui)) {
            if (!widget.dataset.phoneInput) {
                data.abort = true;
                setStatus(widget, ui, 'شماره موبایل معتبر وارد کنید.', true);
                ui.phone?.focus();
            }
            return data;
        }

        data.abort = true;
        const verified = await handleWidgetSubmit(widget, ui);
        data.abort = !verified;
        return data;
    }

    function registerFilter() {
        if (!filterRegistered && window.gform?.utils?.addAsyncFilter) {
            window.gform.utils.addAsyncFilter('gform/submission/pre_submission', beforeSubmission, 5);
            filterRegistered = true;
        }
        if (!jqueryBound && window.jQuery) {
            jqueryBound = true;
            window.jQuery(document).on('gform_post_render.elingfk gform_page_loaded.elingfk', (_event, formId) => {
                initFields(formId);
            });
        }
    }

    function triggerButton(button) {
        if (!button) {
            return;
        }
        if (window.gform?.submission?.handleButtonClick && button.matches('[data-submission-type], .gform_button, .gform_next_button')) {
            window.gform.submission.handleButtonClick(button);
            return;
        }
        button.click();
    }

    document.addEventListener('keydown', (event) => {
        if (event.key !== 'Enter' || event.isComposing) {
            return;
        }
        const code = event.target.closest('.elingfk__code input');
        if (code) {
            event.preventDefault();
            event.stopImmediatePropagation();
            triggerButton(primaryButton(code.closest('.elingfk')));
            return;
        }
        // On multi-page forms (Next button is type="button") or when GF submission
        // filter has not registered yet, route Enter on linked inputs safely.
        const input = event.target.closest('input');
        const form = input?.form;
        if (!form || !input || input.type === 'submit' || input.type === 'button') {
            return;
        }
        const widget = (input.closest('.gform_page') || form).querySelector('.elingfk');
        if (!widget) {
            return;
        }
        const ui = fields(widget);
        const isLinkedInput = input === ui.phone || ui.names.includes(input) || Boolean(input.closest('.ginput_container_phone'));
        if (!isLinkedInput || ui.proof?.value) {
            return;
        }
        const button = primaryButton(widget);
        if (button && (button.type === 'button' || !filterRegistered)) {
            if (syncLinked(widget, ui)) {
                event.preventDefault();
                event.stopImmediatePropagation();
                triggerButton(button);
            }
        }
    }, true);

    // Fallback guard if a custom submit button or delayed script triggers a native submit
    // before Gravity Forms' gform/submission/pre_submission filter is active.
    document.addEventListener('submit', (event) => {
        if (filterRegistered) {
            return;
        }
        const form = event.target;
        if (!(form instanceof HTMLFormElement)) {
            return;
        }
        const widget = pageWidget(form);
        if (!widget) {
            return;
        }
        const ui = fields(widget);
        if (!ui.proof || ui.proof.value || !syncLinked(widget, ui)) {
            return;
        }
        event.preventDefault();
        event.stopImmediatePropagation();
        handleWidgetSubmit(widget, ui).then(verified => {
            if (verified) {
                form.requestSubmit ? form.requestSubmit(primaryButton(widget) || undefined) : form.submit();
            }
        });
    }, true);

    // WP Rocket Delay JS intercepts userEvents (including click/touch/mouse) and sets
    // onclick="return false" + data-rocket-onclick until delayed scripts finish.
    // pointerup is not in userEvents, so we rescue the first tap/click immediately.
    document.addEventListener('pointerup', (event) => {
        if (filterRegistered || (event.pointerType === 'mouse' && event.button !== 0)) {
            return;
        }
        const button = event.target instanceof Element ? event.target.closest(forwardButton) : null;
        if (!button || button.disabled) {
            return;
        }
        const rocketGated = button.hasAttribute('data-rocket-onclick')
            || /return\s+false/i.test(button.getAttribute('onclick') || '');
        if (!rocketGated) {
            return;
        }
        const form = button.closest('form');
        const widget = pageWidget(form, button);
        if (!widget) {
            return;
        }
        const ui = fields(widget);
        if (!ui.proof || ui.proof.value) {
            return;
        }
        if (!syncLinked(widget, ui)) {
            if (!widget.dataset.phoneInput) {
                setStatus(widget, ui, 'شماره موبایل معتبر وارد کنید.', true);
                ui.phone?.focus();
            }
            return;
        }
        const record = state(widget);
        if (record.busy) {
            return;
        }
        record.suppressReplayUntil = Date.now() + 15000;
        handleWidgetSubmit(widget, ui).then(verified => {
            if (verified) {
                form.requestSubmit ? form.requestSubmit(button) : form.submit();
            }
        });
    });

    function isVisibleFormattedPhone(ui, target) {
        return Boolean(
            target?.classList?.contains('gform-phone__input') &&
            ui.phone?.closest?.('.ginput_container_phone')?.contains(target)
        );
    }

    function isSourceInput(widget, ui, target) {
        if (!target || !(target instanceof Element)) {
            return false;
        }
        if (widget.dataset.phoneInput) {
            return target === ui.phone || isVisibleFormattedPhone(ui, target) || ui.names.includes(target);
        }
        return target === ui.phone;
    }

    function maybePrewarm(event) {
        const target = event.target;
        const form = target?.form || target?.closest?.('form');
        if (!form) {
            return;
        }
        form.querySelectorAll('.elingfk').forEach(widget => {
            const record = state(widget);
            if (record.noncePrewarmed || record.nonceFresh || record.noncePromise) {
                return;
            }
            const ui = fields(widget);
            if (!ui.proof || ui.proof.value) {
                return;
            }
            if (isSourceInput(widget, ui, target)) {
                record.noncePrewarmed = true;
                prewarmNonce(widget);
            }
        });
    }

    function sourceChanged(event) {
        const target = event.target;
        if (event.type === 'input' && target?.matches?.('.elingfk__code input')) {
            const codeWidget = target.closest('.elingfk');
            if (codeWidget) {
                state(codeWidget).suppressReplayUntil = 0;
            }
            return;
        }
        const form = target?.form || target?.closest?.('form');
        if (!form) {
            return;
        }
        form.querySelectorAll('.elingfk').forEach(widget => {
            const ui = fields(widget);
            const isPhone = target === ui.phone || isVisibleFormattedPhone(ui, target);
            if (!ui.proof || (!isPhone && !ui.names.includes(target))) {
                return;
            }
            const ready = syncLinked(widget, ui);
            const record = state(widget);
            if (event.type === 'input' && !record.noncePrewarmed && !record.nonceFresh && !record.noncePromise && !ui.proof.value) {
                record.noncePrewarmed = true;
                prewarmNonce(widget);
            }
            const rawPhone = phoneValue(ui.phone);
            const normalized = normalizePhone(rawPhone);
            const phoneKey = normalized || rawPhone;
            if (!isPhone || record.lastPhone === phoneKey) {
                updateActionColor(widget, ui, ready);
                return;
            }
            record.lastPhone = phoneKey;
            record.revision += 1;
            record.suppressReplayUntil = 0;
            record.controller?.abort();
            record.controller = null;
            if (record.busy) {
                setBusy(widget, record, false);
            }
            record.challenge = '';
            record.until = normalized ? (cooldowns.get(cooldownKey(widget, normalized)) || 0) : 0;
            ui.proof.value = '';
            hideCode(widget, ui);
            widget.dataset.verified = '0';
            setStatus(widget, ui, '');
            updateActionColor(widget, ui, ready);
        });
    }

    function initFields(targetFormId) {
        registerFilter();
        const numericId = typeof targetFormId === 'number' || typeof targetFormId === 'string'
            ? Number(targetFormId)
            : Number(targetFormId?.detail?.formId || 0);
        const root = numericId > 0 ? (document.getElementById(`gform_${numericId}`) || document) : document;

        root.querySelectorAll('.elingfk').forEach(widget => {
            const ui = fields(widget);
            const record = state(widget);
            if (record.lastPhone === null && ui.phone) {
                const rawPhone = phoneValue(ui.phone);
                record.lastPhone = normalizePhone(rawPhone) || rawPhone;
            }
            const ready = syncLinked(widget, ui);
            updateActionColor(widget, ui, ready);
        });
    }

    document.addEventListener('focusin', maybePrewarm);
    document.addEventListener('input', sourceChanged);
    document.addEventListener('change', sourceChanged);
    document.addEventListener('gform/theme/scripts_loaded', registerFilter);
    document.addEventListener('gform_main_scripts_loaded', registerFilter);
    window.addEventListener('rocket-allScriptsLoaded', () => initFields());
    document.addEventListener('gform/post_render', initFields);
    window.addEventListener('pageshow', () => initFields());
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', () => initFields(), { once: true });
    } else {
        initFields();
    }
})();
