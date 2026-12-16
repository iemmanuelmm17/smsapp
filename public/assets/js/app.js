(() => {
    'use strict';

    const root = document.documentElement;
    const themeKey = 'smsapp-theme';
    const themeButtons = document.querySelectorAll('[data-theme-toggle]');
    const systemTheme = () => window.matchMedia?.('(prefers-color-scheme: dark)').matches ? 'dark' : 'light';
    const currentTheme = () => root.dataset.theme === 'dark' || root.dataset.theme === 'light'
        ? root.dataset.theme
        : systemTheme();
    const updateThemeControls = () => {
        const nextTheme = currentTheme() === 'dark' ? 'light' : 'dark';
        themeButtons.forEach((button) => {
            button.setAttribute('aria-label', `Switch to ${nextTheme} theme`);
            button.setAttribute('title', `Switch to ${nextTheme} theme`);
            button.setAttribute('aria-pressed', String(currentTheme() === 'dark'));
        });
    };
    try {
        const savedTheme = window.localStorage.getItem(themeKey);
        if (savedTheme === 'light' || savedTheme === 'dark') {
            root.dataset.theme = savedTheme;
        }
    } catch (_) {
        // Theme preference is optional; the operating-system preference remains in effect.
    }
    updateThemeControls();

    themeButtons.forEach((button) => {
        button.addEventListener('click', () => {
            const next = currentTheme() === 'dark' ? 'light' : 'dark';
            root.dataset.theme = next;
            try {
                window.localStorage.setItem(themeKey, next);
            } catch (_) {
                // The UI still updates for this page when storage is unavailable.
            }
            updateThemeControls();
        });
    });

    const contactScope = document.querySelector('[data-contact-scope]');
    const contactTagsField = document.querySelector('[data-contact-tags-field]');
    const contactTagsInput = contactTagsField?.querySelector('input[name="tags"]');
    if (contactScope instanceof HTMLSelectElement && contactTagsField instanceof HTMLElement) {
        const updateContactFields = () => {
            const appOnly = contactScope.value === 'app_shared';
            contactTagsField.hidden = !appOnly;
            if (!appOnly && contactTagsInput instanceof HTMLInputElement) contactTagsInput.value = '';
        };
        contactScope.addEventListener('change', updateContactFields);
        updateContactFields();
    }

    document.querySelectorAll('form[method="post"], form[method="POST"]').forEach((form) => {
        form.addEventListener('submit', () => {
            document.body.classList.add('is-busy');
            document.body.setAttribute('aria-busy', 'true');
        });
    });

    const inbox = document.querySelector('[data-inbox]');
    if (inbox) {
        document.addEventListener('keydown', (event) => {
            if (event.altKey || event.ctrlKey || event.metaKey) return;
            const target = event.target instanceof Element ? event.target : null;
            if (!target) return;
            if (target.closest('input, textarea, select, [contenteditable="true"], button, summary')) return;
            if (event.key === '/') {
                const search = document.getElementById('inbox-search');
                if (search instanceof HTMLInputElement) {
                    event.preventDefault();
                    search.focus();
                }
                return;
            }

            const focusedLink = target.closest('a[href]');
            if (focusedLink && !focusedLink.matches('[data-inbox-thread]')) return;

            const direction = ['j', 'ArrowDown'].includes(event.key) ? 1
                : ['k', 'ArrowUp'].includes(event.key) ? -1 : 0;
            if (direction === 0) return;
            const links = Array.from(inbox.querySelectorAll('[data-inbox-thread]'))
                .filter((link) => link.getClientRects().length > 0);
            if (links.length === 0) return;
            const current = links.indexOf(document.activeElement);
            const next = current < 0
                ? (direction > 0 ? 0 : links.length - 1)
                : Math.max(0, Math.min(links.length - 1, current + direction));
            event.preventDefault();
            links[next].focus();
            links[next].scrollIntoView({ block: 'nearest' });
        });
    }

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

    const MAX_IMAGE_BYTES = 2_500_000;
    document.querySelectorAll('[data-image-compress]').forEach((input) => {
        input.addEventListener('change', async () => {
            if (!(input instanceof HTMLInputElement) || !input.files || input.files.length === 0) return;
            const file = input.files[0];
            const container = input.closest('.image-upload-field')?.querySelector('[data-image-preview-container]');
            const preview = document.getElementById(input.dataset.previewTarget || '');
            const status = container?.querySelector('[data-image-preview-status]');
            if (!(container instanceof HTMLElement) || !(preview instanceof HTMLImageElement) || !(status instanceof HTMLElement)) return;
            container.hidden = false;
            status.textContent = 'Preparing a private image preview…';
            const oldPreview = input.dataset.previewUrl;
            if (oldPreview) URL.revokeObjectURL(oldPreview);
            delete input.dataset.previewUrl;
            preview.removeAttribute('src');
            if (file.size < 1 || file.size > 10 * 1024 * 1024) {
                status.textContent = 'Choose an image no larger than 10 MiB. The server rejects larger uploads.';
                return;
            }

            try {
                if (!['image/jpeg', 'image/png', 'image/webp'].includes(file.type)) {
                    throw new Error('unsupported_image');
                }
                const originalUrl = URL.createObjectURL(file);
                const image = new Image();
                image.src = originalUrl;
                try {
                    await new Promise((resolve, reject) => {
                        image.onload = resolve;
                        image.onerror = () => reject(new Error('image_decode_failed'));
                    });
                } finally {
                    URL.revokeObjectURL(originalUrl);
                }
                if (!image.naturalWidth || !image.naturalHeight || image.naturalWidth > 16000 || image.naturalHeight > 16000 || image.naturalWidth * image.naturalHeight > 16000000) {
                    throw new Error('image_dimensions_invalid');
                }

                let compressed = null;
                for (const maxEdge of [1600, 1400, 1200]) {
                    const scale = Math.min(1, maxEdge / Math.max(image.naturalWidth, image.naturalHeight));
                    const canvas = document.createElement('canvas');
                    canvas.width = Math.max(1, Math.round(image.naturalWidth * scale));
                    canvas.height = Math.max(1, Math.round(image.naturalHeight * scale));
                    const context = canvas.getContext('2d', { alpha: false });
                    if (!context) throw new Error('canvas_unavailable');
                    context.fillStyle = getComputedStyle(root).getPropertyValue('--media-canvas').trim();
                    context.fillRect(0, 0, canvas.width, canvas.height);
                    context.drawImage(image, 0, 0, canvas.width, canvas.height);
                    for (const quality of [0.82, 0.74, 0.66, 0.58]) {
                        const blob = await new Promise((resolve) => canvas.toBlob(resolve, 'image/jpeg', quality));
                        if (!blob) continue;
                        compressed = blob;
                        if (blob.size <= MAX_IMAGE_BYTES) break;
                    }
                    if (compressed && compressed.size <= MAX_IMAGE_BYTES) break;
                }
                if (!compressed || compressed.size > MAX_IMAGE_BYTES) throw new Error('compressed_image_too_large');

                const previewUrl = URL.createObjectURL(compressed);
                input.dataset.previewUrl = previewUrl;
                preview.src = previewUrl;
                if (typeof DataTransfer === 'function' && typeof File === 'function') {
                    const transfer = new DataTransfer();
                    const baseName = file.name.replace(/\.[^.]+$/, '').replace(/[^A-Za-z0-9_-]/g, '_').slice(0, 80) || 'image';
                    transfer.items.add(new File([compressed], `${baseName}.jpg`, { type: 'image/jpeg' }));
                    input.files = transfer.files;
                }
                status.textContent = `Compressed ${Math.max(1, Math.round(file.size / 1024))} KiB to ${Math.max(1, Math.round(compressed.size / 1024))} KiB. Server-side validation and compression will run before storage.`;
            } catch (_) {
                status.textContent = 'The browser could not prepare a preview. The server will validate the selected file before storing it.';
            }
        });
    });
})();
