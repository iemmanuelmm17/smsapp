(() => {
    'use strict';

    const root = document.documentElement;
    const themeKey = 'smsapp-theme';
    try {
        const savedTheme = window.localStorage.getItem(themeKey);
        if (savedTheme === 'light' || savedTheme === 'dark') {
            root.dataset.theme = savedTheme;
        }
    } catch (_) {
        // Theme preference is optional; the operating-system preference remains in effect.
    }

    document.querySelectorAll('[data-theme-toggle]').forEach((button) => {
        button.addEventListener('click', () => {
            const next = root.dataset.theme === 'dark' ? 'light' : 'dark';
            root.dataset.theme = next;
            try {
                window.localStorage.setItem(themeKey, next);
            } catch (_) {
                // The UI still updates for this page when storage is unavailable.
            }
        });
    });

    document.querySelectorAll('form[method="post"], form[method="POST"]').forEach((form) => {
        form.addEventListener('submit', () => {
            document.body.classList.add('is-busy');
            document.body.setAttribute('aria-busy', 'true');
        });
    });

    document.querySelectorAll('[data-api-action]').forEach((button) => {
        button.addEventListener('click', async () => {
            const endpoint = button.dataset.apiAction;
            const output = document.getElementById(button.dataset.output || '');
            const csrf = document.querySelector('meta[name="csrf-token"]')?.content || '';
            if (!endpoint || !output) return;

            button.disabled = true;
            button.setAttribute('aria-busy', 'true');
            document.body.classList.add('is-busy');
            document.body.setAttribute('aria-busy', 'true');
            output.dataset.state = 'pending';
            output.textContent = 'Checking the saved configuration…';

            try {
                const response = await fetch(endpoint, {
                    method: 'POST',
                    headers: {
                        'Accept': 'application/json',
                        'X-CSRF-Token': csrf,
                    },
                    credentials: 'same-origin',
                    cache: 'no-store',
                });
                const result = await response.json();
                if (response.ok && result.ok && result.data) {
                    output.dataset.state = 'success';
                    const extra = Number.isFinite(result.data.elapsed_ms) ? ` (${result.data.elapsed_ms} ms)` : '';
                    const expires = result.data.expires_at ? ` Expires ${result.data.expires_at}.` : '';
                    output.textContent = `${result.data.message || 'Check completed.'}${extra}${expires}`;
                } else {
                    output.dataset.state = 'error';
                    const message = result?.error?.message || 'The check could not be completed.';
                    const reference = result?.reference_id ? ` Reference: ${result.reference_id}.` : '';
                    output.textContent = `${message}${reference}`;
                }
            } catch (_) {
                output.dataset.state = 'error';
                output.textContent = 'The check could not be completed. Check the application log using the request reference shown by the server.';
            } finally {
                button.disabled = false;
                button.removeAttribute('aria-busy');
                document.body.classList.remove('is-busy');
                document.body.removeAttribute('aria-busy');
            }
        });
    });
})();
