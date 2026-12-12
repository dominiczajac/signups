(() => {
    'use strict';
    let turnstileScript;
    function loadTurnstile() {
        if (window.turnstile) return Promise.resolve(window.turnstile);
        if (!turnstileScript) {
            turnstileScript = new Promise((resolve, reject) => {
                const script = document.createElement('script');
                script.src = 'https://challenges.cloudflare.com/turnstile/v0/api.js?render=explicit';
                script.async = true;
                script.onload = () => window.turnstile ? resolve(window.turnstile) : reject(new Error('Verification unavailable'));
                script.onerror = () => reject(new Error('Verification unavailable'));
                document.head.append(script);
            }).catch(error => {
                turnstileScript = null;
                throw error;
            });
        }
        return turnstileScript;
    }
    function pageUrl() {
        let href = location.href;
        try {
            if (window.parent !== window && parent.location.origin === location.origin) href = parent.location.href;
        } catch { /* The embedding page has a different origin. */ }
        const url = new URL(href);
        return url.origin + url.pathname;
    }
    function sourceOf(form) {
        const value = form.closest('[data-tickloom-source]')?.dataset.tickloomSource || form.dataset.source;
        const match = /^(popup|bar|shortcode|block|auto):([0-9]{1,16})$/.exec(value || '');
        return match ? {type: match[1], id: Number(match[2]) || 0} : {type: 'shortcode', id: 0};
    }
    const subscriberKey = 'tickloom.subscriber';
    const subscriberLifetime = 30 * 24 * 60 * 60 * 1000;
    function cleanSubscriber(enabled = true) {
        try {
            const value = localStorage.getItem(subscriberKey);
            if (value && (!enabled || !(JSON.parse(value)?.until > Date.now()))) localStorage.removeItem(subscriberKey);
        } catch { /* Storage is optional. */ }
    }
    function markSubscriber(id) {
        try {
            localStorage.setItem(subscriberKey, JSON.stringify({v: 1, until: Date.now() + subscriberLifetime, forms: [id]}));
        } catch { /* Storage is optional. */ }
    }
    function pageWindow() {
        try {
            if (parent.location.origin === location.origin) return parent;
        } catch { /* Cross-origin frames keep signup events in their own document. */ }
        return window;
    }
    function submissionId() {
        if (crypto.randomUUID) return crypto.randomUUID();
        const bytes = crypto.getRandomValues(new Uint8Array(16));
        bytes[6] = (bytes[6] & 15) | 64;
        bytes[8] = (bytes[8] & 63) | 128;
        const hex = [...bytes].map(value => value.toString(16).padStart(2, '0')).join('');
        return hex.slice(0, 8) + '-' + hex.slice(8, 12) + '-' + hex.slice(12, 16) + '-' + hex.slice(16, 20) + '-' + hex.slice(20);
    }
    async function json(url, options = {}) {
        const res = await fetch(url, {credentials: 'omit', cache: 'no-store', redirect: 'error', referrerPolicy: 'no-referrer', ...options});
        return res.json();
    }
    function init(form) {
        const id = Number(form.dataset.form);
        const status = form.querySelector('.tickloom-signup__status');
        const button = form.querySelector('.tickloom-signup__submit');
        const verification = form.querySelector('.tickloom-signup__challenge');
        const source = sourceOf(form);
        const awaitingSiteConfirmation = form.dataset.confirmBeforeDelivery === '1';
        cleanSubscriber(form.dataset.rememberSubscriber === '1');
        let tokenPromise, start, widget, challenge = '', busy = false, delivered = false, uuid, attempt = '';

        function prime() {
            if (!tokenPromise) {
                const url = new URL(form.dataset.tokenUrl, location.href);
                url.searchParams.set('form', String(id));
                url.searchParams.set('revision', form.elements.revision.value);
                tokenPromise = json(url).then(result => {
                    start = performance.now();
                    return result;
                }).catch(() => {
                    tokenPromise = null;
                    return {};
                });
            }
            if (verification && widget === undefined && verification.dataset.sitekey) {
                widget = null;
                loadTurnstile().then(api => {
                    widget = api.render(verification, {
                        sitekey: verification.dataset.sitekey, action: 'tickloom_signup',
                        callback: token => { challenge = token; },
                        'expired-callback': () => { challenge = ''; },
                        'error-callback': () => { challenge = ''; },
                    });
                }).catch(() => { widget = undefined; });
            }
            return tokenPromise;
        }

        function message(text, action) {
            status.replaceChildren();
            const p = document.createElement('p');
            p.textContent = text || form.dataset.error;
            status.append(p);
            if (action?.type === 'download' && action.url) {
                const link = document.createElement('a');
                const url = new URL(action.url, location.href);
                if (['https:', 'http:'].includes(url.protocol)) {
                    link.href = url.href;
                    link.textContent = form.dataset.download;
                    status.append(link);
                }
            } else if (action?.type === 'coupon' && typeof action.coupon === 'string') {
                const code = document.createElement('code');
                code.textContent = action.coupon;
                status.append(code);
            }
            status.focus({preventScroll: true});
        }

        form.addEventListener('focusin', prime);
        form.addEventListener('pointerdown', prime);
        form.addEventListener('submit', async event => {
            if (!window.crypto?.getRandomValues) return;
            event.preventDefault();
            if (busy || delivered) return;
            busy = true;
            button.disabled = true;
            button.setAttribute('aria-busy', 'true');
            try {
                const ticket = await prime();
                if (typeof ticket.token !== 'string') {
                    tokenPromise = null;
                    message(ticket.message);
                    return;
                }
                if (verification && !challenge) {
                    message(form.dataset.verification);
                    return;
                }
                const wait = Number(ticket.min_seconds) * 1000 - (performance.now() - start);
                if (wait > 0) await new Promise(resolve => setTimeout(resolve, Math.min(wait + 80, 31000)));
                const values = new FormData(form);
                const email = String(values.get('email') || '');
                if (!uuid || attempt !== email) uuid = submissionId();
                attempt = email;
                const consents = Object.create(null);
                for (const [key] of values) {
                    const match = /^consents\[([a-z][a-z0-9_]{0,31})\]$/.exec(key);
                    if (match) consents[match[1]] = true;
                }
                const response = await json(form.dataset.submitUrl, {
                    method: 'POST',
                    headers: {'Content-Type': 'application/json'},
                    body: JSON.stringify({
                        form_id: id, token: ticket.token, submission_id: uuid, email,
                        ...(values.has('first_name') ? {first_name: values.get('first_name')} : {}),
                        ...(ticket.page_context === true ? {page_url: pageUrl()} : {}),
                        consents, source,
                        hp: values.get('hp') || '', turnstile: challenge, source_ticket: values.get('source_ticket') || '',
                    }),
                });
                message(response.message, response.action);
                if (!['ok', 'pending_confirmation'].includes(response.status)) {
                    if (response.code === 'expired_token') tokenPromise = null;
                    if (response.code !== 'in_progress' && response.code !== 'expired_token') uuid = null;
                    return;
                }
                delivered = true;
                form.reset();
                form.dataset.complete = response.status;
                cleanSubscriber(response.remember_subscriber === true);
                if (!awaitingSiteConfirmation && response.status === 'ok' && response.remember_subscriber === true) markSubscriber(id);
                const target = response.action?.type === 'redirect' && response.action.url
                    ? new URL(response.action.url, location.href) : null;
                const redirectUrl = target?.origin === location.origin ? target.href : '';
                const detail = {
                    formId: id, status: response.status, code: response.code, source,
                    closeContainer: response.close_container === true,
                    message: typeof response.message === 'string' ? response.message : '',
                    hasAction: ['download','coupon','redirect'].includes(response.action?.type),
                    redirectUrl,
                };
                if (!awaitingSiteConfirmation && response.data_layer === true) {
                    const target = pageWindow();
                    target.dataLayer = target.dataLayer || [];
                    if (Array.isArray(target.dataLayer)) target.dataLayer.push({
                        event: 'tickloom_signup', tickloom_form_id: id,
                        tickloom_source_type: source.type, tickloom_source_id: source.id, tickloom_status: response.status,
                    });
                }
                document.dispatchEvent(new CustomEvent('tickloom:signup', {detail}));
                const companionFrame = parent !== window && ['popup', 'bar'].includes(source.type);
                if (redirectUrl && !companionFrame) location.assign(redirectUrl);
            } catch {
                message(form.dataset.error);
            } finally {
                button.removeAttribute('aria-busy');
                button.disabled = delivered;
                busy = false;
                challenge = '';
                if (widget !== undefined && widget !== null && window.turnstile && !delivered) {
                    window.turnstile.reset(widget);
                }
            }
        });
        if (form.dataset.complete === 'ok' && !awaitingSiteConfirmation && form.dataset.rememberSubscriber === '1') markSubscriber(id);
    }
    cleanSubscriber();
    document.querySelectorAll('form.tickloom-signup').forEach(init);
    const confirmed = document.querySelector('[data-tickloom-confirmed-form]');
    if (confirmed) {
        const remember = confirmed.dataset.rememberSubscriber === '1';
        cleanSubscriber(remember);
        if (remember) markSubscriber(Number(confirmed.dataset.tickloomConfirmedForm));
        if (confirmed.dataset.redirectTo) {
            const destination = new URL(confirmed.dataset.redirectTo, location.href);
            if (destination.origin === location.origin) location.replace(destination.href);
        }
    }
})();
