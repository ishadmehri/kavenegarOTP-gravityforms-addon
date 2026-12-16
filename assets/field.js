(() => {
    'use strict';

    const records = new WeakMap();
    const digits = new Intl.NumberFormat('fa-IR', { useGrouping: false });
    const forwardButton = '[data-submission-type="submit"], [data-submission-type="next"], .gform_button, .gform_next_button';
    const colorProperties = ['--elingfk-button-background', '--elingfk-button-text'];
    let filterRegistered = false;

    function state(widget) {
        if (!records.has(widget)) {
            records.set(widget, { challenge: '', busy: false, until: 0, revision: 0, lastPhone: null });
        }
        return records.get(widget);
    }

    function namedInput(form, name) {
        if (!form || !name) {
            return null;
        }
        const direct = form.elements.namedItem(name);
        if (direct) {
            return direct;
        }
        // PHP flattens dots to underscores in $_POST, but Gravity Forms
        // Name field inputs keep their dotted name in the DOM (input_1.3).
        const dotted = name.replace(/^input_(\d+)_(\d+)$/, 'input_$1.$2');
        return dotted === name ? null : form.elements.namedItem(dotted);
    }

    function phoneValue(input) {
        const value = input?.value?.trim() || '';
        if (value.startsWith('{')) {
            try {
                const parsed = JSON.parse(value);
                for (const key of ['e164', 'formatted', 'national']) {
                    if (typeof parsed?.[key] === 'string' && parsed[key].trim()) {
                        return parsed[key];
                    }
                }
            } catch {
                // Fall back to the raw value.
            }
        }
        return value;
    }

    function fields(widget) {
        const form = widget.closest('form');
        const codeRow = widget.querySelector('.elingfk__code');
        let status = widget.querySelector('.elingfk__status');
        if (!status) {
            status = document.createElement('p');
            status.className = 'elingfk__status';
            status.setAttribute('role', 'status');
            status.tabIndex = -1;
            widget.append(status);
        }
        return {
            phone: widget.dataset.phoneInput
                ? namedInput(form, widget.dataset.phoneInput)
                : widget.querySelector('input[type="tel"]'),
            names: widget.dataset.nameInputs?.split(',').map(name => namedInput(form, name)) || [],
            code: codeRow?.querySelector('input'),
            codeRow,
            codeTemplate: widget.querySelector('template.elingfk__code-template'),
            status,
            proof: form?.elements.namedItem('elingfk_mobile_proof')
        };
    }

    function syncLinked(widget, ui) {
        const mobile = phoneValue(ui.phone).replace(/[۰-۹٠-٩]/g, digit => String(digit.charCodeAt(0) & 15))
            .replace(/[\s\u200e\u200f-]/g, '') || '';
        const ready = !!ui.phone && !ui.phone.disabled && /^(?:0|\+98|0098)?9[0-9]{9}$/.test(mobile)
            && ui.names.every(input => input && !input.disabled && input.value.trim());
        if (widget.dataset.phoneInput) {
            widget.hidden = !ready;
        }
        return ready;
    }

    function primaryButton(widget) {
        return (widget.closest('.gform_page') || widget.closest('form'))?.querySelector(forwardButton);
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

    function showCode(ui) {
        const row = ui.codeRow || ui.codeTemplate?.content.firstElementChild.cloneNode(true);
        if (!row) {
            return;
        }
        if (!ui.codeRow) {
            ui.codeTemplate.after(row);
        }
        row.hidden = false;
        const input = row.querySelector('input');
        input.value = '';
        input.focus();
    }

    function hideCode(ui) {
        if (ui.codeTemplate) {
            ui.codeRow?.remove();
        } else if (ui.codeRow) {
            // Handle form markup cached before the template was introduced.
            ui.code.value = '';
            ui.codeRow.hidden = true;
        }
    }

    function stale(widget, ui, record, phone, revision) {
        return phoneValue(ui.phone) !== phone || record.revision !== revision || !widget.isConnected;
    }

    async function postAjax(endpoint, body, timeoutMs) {
        const controller = new AbortController();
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
        }
    }

    async function refreshNonce(widget) {
        const body = new URLSearchParams({
            action: 'elingfk_nonce',
            form_id: widget.dataset.elingfkForm,
            field_id: widget.dataset.field
        });
        const { response, payload } = await postAjax(widget.dataset.endpoint, body, 8000);
        if (!response.ok || !payload?.success || !payload?.data?.nonce) {
            throw new Error(payload?.data?.message || '');
        }
        widget.dataset.nonce = payload.data.nonce;
    }

    async function perform(widget, ui, record, intent) {
        const phone = phoneValue(ui.phone);
        const revision = record.revision;
        record.busy = true;
        ui.status.textContent = intent === 'send' ? 'در حال ارسال کد…' : 'در حال بررسی کد…';
        widget.setAttribute('aria-busy', 'true');
        try {
            const sendRequest = () => {
                const body = new URLSearchParams({
                    action: `elingfk_${intent}`,
                    form_id: widget.dataset.elingfkForm,
                    field_id: widget.dataset.field,
                    nonce: widget.dataset.nonce || '',
                    phone,
                    challenge: record.challenge || ui.proof.value
                });
                if (intent === 'verify') {
                    body.set('code', ui.code.value);
                }
                return postAjax(widget.dataset.endpoint, body, 16000);
            };

            if (!widget.dataset.nonce) {
                await refreshNonce(widget);
                if (stale(widget, ui, record, phone, revision)) {
                    return;
                }
            }

            let { response, payload } = await sendRequest();
            if (stale(widget, ui, record, phone, revision)) {
                return;
            }

            if (response.status === 403 && payload?.data?.code === 'invalid_nonce') {
                await refreshNonce(widget);
                if (stale(widget, ui, record, phone, revision)) {
                    return;
                }
                ({ response, payload } = await sendRequest());
                if (stale(widget, ui, record, phone, revision)) {
                    return;
                }
            }

            if (payload?.data?.retry > 0) {
                record.until = Date.now() + Math.min(payload.data.retry, 60) * 1000;
            }
            if (!response.ok || !payload?.success) {
                ui.status.textContent = payload?.data?.message || 'درخواست انجام نشد. دوباره تلاش کنید.';
                if (intent === 'verify') {
                    ui.code?.focus();
                }
                return;
            }
            if (intent === 'send') {
                widget.dataset.verified = '0';
                record.challenge = payload.data.challenge;
                ui.status.textContent = 'کد پیامک شد. کد را وارد کنید و دوباره همان دکمهٔ فرم را بزنید.';
                showCode(ui);
            } else {
                ui.proof.value = record.challenge;
                hideCode(ui);
                widget.dataset.verified = '1';
                ui.status.textContent = payload.data.message;
                ui.status.focus();
                const ready = syncLinked(widget, ui);
                updateActionColor(widget, ui, ready);
                return ready;
            }
        } catch (error) {
            if (!stale(widget, ui, record, phone, revision)) {
                const message = error instanceof Error && error.name !== 'AbortError' && error.name !== 'TypeError' && error.message
                    ? error.message
                    : 'ارتباط با سایت برقرار نشد. دوباره تلاش کنید.';
                ui.status.textContent = message;
            }
        } finally {
            record.busy = false;
            widget.setAttribute('aria-busy', 'false');
        }
    }

    async function beforeSubmission(data) {
        if (data.abort || !['submit', 'next'].includes(data.submissionType)) {
            return data;
        }
        const form = data.form;
        const formId = Number(form.dataset.formid);
        const pageNumber = Number(form.elements.namedItem(`gform_source_page_number_${formId}`)?.value) || 1;
        const page = form.querySelector(`#gform_page_${formId}_${pageNumber}`) || form;
        const widget = page.querySelector('.elingfk');
        if (!widget) {
            return data;
        }
        const ui = fields(widget);
        if (!ui.proof || ui.proof.value || !syncLinked(widget, ui)) {
            return data;
        }

        data.abort = true;
        const record = state(widget);
        if (record.busy) {
            return data;
        }
        if (record.challenge && ui.code?.value.trim()) {
            data.abort = !(await perform(widget, ui, record, 'verify'));
        } else {
            const remaining = Math.max(0, Math.ceil((record.until - Date.now()) / 1000));
            if (remaining > 0) {
                ui.status.textContent = `کد را وارد کنید. برای ارسال دوباره، ${digits.format(remaining)} ثانیه صبر کنید.`;
                ui.code?.focus();
            } else {
                await perform(widget, ui, record, 'send');
            }
        }
        return data;
    }

    function registerFilter() {
        if (!filterRegistered && window.gform?.utils?.addAsyncFilter) {
            window.gform.utils.addAsyncFilter('gform/submission/pre_submission', beforeSubmission, 5);
            filterRegistered = true;
        }
    }

    document.addEventListener('keydown', (event) => {
        const code = event.target.closest('.elingfk__code input');
        if (code && event.key === 'Enter' && !event.isComposing) {
            event.preventDefault();
            event.stopImmediatePropagation();
            primaryButton(code.closest('.elingfk'))?.click();
        }
    }, true);

    function sourceChanged(event) {
        const input = event.target;
        input.form?.querySelectorAll('.elingfk').forEach(widget => {
            const ui = fields(widget);
            if (!ui.proof || (input !== ui.phone && !ui.names.includes(input))) {
                return;
            }
            const ready = syncLinked(widget, ui);
            const record = state(widget);
            const phone = phoneValue(ui.phone);
            if (input !== ui.phone || record.lastPhone === phone) {
                updateActionColor(widget, ui, ready);
                return;
            }
            record.lastPhone = phone;
            record.revision += 1;
            record.challenge = '';
            record.until = 0;
            ui.proof.value = '';
            hideCode(ui);
            ui.status.textContent = '';
            widget.dataset.verified = '0';
            updateActionColor(widget, ui, ready);
        });
    }

    function initFields() {
        registerFilter();
        document.querySelectorAll('.elingfk').forEach(widget => {
            const ui = fields(widget);
            const record = state(widget);
            if (record.lastPhone === null && ui.phone) {
                record.lastPhone = phoneValue(ui.phone);
            }
            updateActionColor(widget, ui, syncLinked(widget, ui));
        });
    }

    document.addEventListener('input', sourceChanged);
    document.addEventListener('change', sourceChanged);
    document.addEventListener('gform/theme/scripts_loaded', registerFilter);
    document.addEventListener('gform/post_render', initFields);
    window.addEventListener('pageshow', initFields);
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', initFields, { once: true });
    } else {
        initFields();
    }
})();
