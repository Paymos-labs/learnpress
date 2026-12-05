(() => {
    'use strict';

    const root = document.getElementById('paymos-lp-refunds');
    const config = window.PaymosLearnPressRefunds;
    if (!root || !config) {
        return;
    }

    const notice = document.getElementById('paymos-lp-refund-notice');
    const noticeText = notice ? notice.querySelector('p') : null;
    let busy = false;

    function showNotice(message, type) {
        if (!notice || !noticeText) {
            return;
        }
        notice.className = 'notice ' + (type === 'error' ? 'notice-error' : 'notice-info');
        noticeText.textContent = message;
        notice.hidden = false;
    }

    async function postJson(rawUrl, payload) {
        const endpoint = new URL(rawUrl, window.location.href);
        if (endpoint.origin !== window.location.origin) {
            throw new Error(config.failed);
        }

        const response = await window.fetch(endpoint.toString(), {
            method: 'POST',
            credentials: 'same-origin',
            cache: 'no-store',
            redirect: 'error',
            headers: {
                'Content-Type': 'application/json',
                'X-WP-Nonce': config.nonce || '',
            },
            body: JSON.stringify(payload),
        });

        let data = null;
        try {
            data = await response.json();
        } catch (parseError) {
            data = null;
        }

        if (!response.ok) {
            const msg = data && typeof data.message === 'string' && data.message !== ''
                ? data.message
                : (data && typeof data.error === 'string' ? data.error : config.failed);
            throw new Error(msg);
        }

        return data;
    }

    root.addEventListener('click', async (event) => {
        const target = event.target;
        if (!(target instanceof HTMLElement)) {
            return;
        }

        const createButton = target.closest('.paymos-lp-refund-create');
        if (createButton instanceof HTMLButtonElement) {
            if (busy || createButton.disabled) {
                return;
            }
            const orderId = Number(createButton.dataset.orderId);
            const mode = createButton.dataset.mode === 'overpayment' ? 'overpayment' : 'full';
            if (!Number.isSafeInteger(orderId) || orderId <= 0) {
                return;
            }

            const promptText = mode === 'overpayment' ? config.confirmOverpayment : config.confirmFull;
            if (!window.confirm(promptText)) {
                return;
            }

            busy = true;
            createButton.disabled = true;
            showNotice(config.working, 'info');
            try {
                await postJson(config.createUrl, { order_id: orderId, mode: mode });
                showNotice(config.succeeded, 'info');
                window.location.reload();
            } catch (error) {
                showNotice(error && error.message ? error.message : config.failed, 'error');
                createButton.disabled = false;
                busy = false;
            }
            return;
        }

        const syncButton = target.closest('.paymos-lp-refund-sync');
        if (syncButton instanceof HTMLButtonElement) {
            if (busy || syncButton.disabled) {
                return;
            }
            const refundId = Number(syncButton.dataset.refundId);
            if (!Number.isSafeInteger(refundId) || refundId <= 0) {
                return;
            }

            busy = true;
            syncButton.disabled = true;
            showNotice(config.working, 'info');
            try {
                await postJson(config.syncUrl, { refund_id: refundId });
                showNotice(config.succeeded, 'info');
                window.location.reload();
            } catch (error) {
                showNotice(error && error.message ? error.message : config.failed, 'error');
                syncButton.disabled = false;
                busy = false;
            }
        }
    });
})();
