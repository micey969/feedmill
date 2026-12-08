(function () {
    const publicUrl = window.feedmillPublicUrl || '';
    const warningTime = 120000;
    const syncInterval = 5000;
    let deadline = window.feedmillSessionDeadline;
    let nextSync = 0;
    let pendingActivity = false;
    let confirmationPending = false;
    let inFlight = false;
    let redirecting = false;
    let connectionError = false;
    let retryAt = 0;
    let pageActive = true;
    let pageGeneration = 0;
    let activeController = null;

    const dialog = document.createElement('dialog');
    dialog.className = 'rounded-2xl bg-white p-8 text-center text-slate-800 shadow-xl';
    dialog.style.margin = 'auto';
    dialog.setAttribute('aria-labelledby', 'session-warning-title');
    dialog.setAttribute('aria-describedby', 'session-warning-description');
    dialog.innerHTML = `
        <h2 id="session-warning-title" class="text-lg font-bold">Session about to expire</h2>
        <p id="session-warning-description" class="mt-2 text-sm">You're about to be signed out due to inactivity. Select "Stay signed in" to remain signed in.</p>
        <p class="mt-3 text-lg font-bold">Time remaining: <span id="session-countdown"></span></p>
        <p id="session-error" class="mt-2 text-sm text-red-600" role="alert" hidden></p>
        <button type="button" class="mx-auto mt-4 block rounded-xl bg-red-600 px-4 py-2 text-sm font-bold text-white">Stay signed in</button>
    `;
    document.body.appendChild(dialog);
    const countdown = dialog.querySelector('#session-countdown');
    const error = dialog.querySelector('#session-error');
    dialog.addEventListener('cancel', (event) => event.preventDefault());
    dialog.querySelector('button').addEventListener('click', () => {
        confirmationPending = true;
        if (!inFlight) confirmSession();
    });

    function render() {
        const remaining = Math.max(0, Math.ceil((deadline - Date.now()) / 1000));
        countdown.textContent = `${Math.floor(remaining / 60)}:${String(remaining % 60).padStart(2, '0')}`;
        error.hidden = !connectionError;
        error.textContent = connectionError
            ? 'Unable to reach the server. Your session may expire; check your connection and try again.'
            : '';
        if (deadline - Date.now() <= warningTime) {
            if (!dialog.open) {
                pendingActivity = false;
                dialog.showModal();
            }
        }
    }

    function confirmSession() {
        confirmationPending = false;
        syncSession(true, true);
    }

    async function syncSession(activity, confirmed = false) {
        inFlight = true;
        if (activity) {
            pendingActivity = false;
            nextSync = Date.now() + syncInterval;
        }
        const startedAt = Date.now();
        const controller = new AbortController();
        const requestGeneration = pageGeneration;
        activeController = controller;
        const requestTimeout = setTimeout(() => controller.abort(), 10000);
        try {
            const response = await fetch(`${publicUrl}/session_activity.php`, {
                method: activity ? 'POST' : 'GET',
                headers: {
                    'X-Requested-With': 'XMLHttpRequest',
                    'X-CSRF-Token': window.feedmillCsrfToken
                },
                cache: 'no-store',
                signal: controller.signal
            });
            if (requestGeneration !== pageGeneration) return;
            if (response.status === 401) {
                redirecting = true;
                window.location.href = `${publicUrl}/login.php?timeout=1`;
                return;
            }
            if (!response.ok) throw new Error(`Session check failed (${response.status})`);
            const result = await response.json();
            if (requestGeneration !== pageGeneration) return;
            if (!Number.isFinite(result.remainingMs) || result.remainingMs < 0) {
                throw new Error('Invalid session response');
            }
            deadline = startedAt + result.remainingMs;
            connectionError = false;
            retryAt = 0;
            if (confirmed) dialog.close();
        } catch (error) {
            if (requestGeneration === pageGeneration) {
                console.error('Unable to synchronize the session:', error);
                connectionError = true;
                retryAt = Date.now() + syncInterval;
            }
        } finally {
            clearTimeout(requestTimeout);
            activeController = null;
            inFlight = false;
            if (pageActive && !redirecting) {
                if (requestGeneration !== pageGeneration) {
                    syncSession(false);
                } else {
                    render();
                    if (confirmationPending) confirmSession();
                }
            }
        }
    }

    function recordActivity() {
        if (!pageActive || dialog.open) return;
        pendingActivity = true;
        if (!inFlight && Date.now() >= nextSync) syncSession(true);
    }

    function tick() {
        if (!pageActive || redirecting) return;
        render();
        if (inFlight) return;
        if (pendingActivity && Date.now() >= nextSync) {
            syncSession(true);
        } else if (Date.now() >= retryAt && (connectionError || Date.now() >= deadline)) {
            syncSession(false);
        }
    }

    ['mousemove', 'keydown', 'click', 'touchstart', 'touchmove'].forEach((event) => {
        window.addEventListener(event, recordActivity, { passive: true });
    });
    window.addEventListener('scroll', recordActivity, { passive: true, capture: true });
    window.addEventListener('pagehide', () => {
        pageActive = false;
        pageGeneration++;
        if (activeController) activeController.abort();
    });
    window.addEventListener('pageshow', (event) => {
        if (!event.persisted) return;
        pageActive = true;
        if (!inFlight) syncSession(false);
    });
    document.addEventListener('visibilitychange', () => {
        if (pageActive && !document.hidden && !inFlight) syncSession(false);
    });
    render();
    window.setInterval(tick, 1000);
})();
