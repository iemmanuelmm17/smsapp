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
        const inboxFilterForm = inbox.querySelector('[data-inbox-filter-form]');
        const inboxSearchInput = inbox.querySelector('#inbox-search');
        if (inboxFilterForm instanceof HTMLFormElement) {
            let searchTimer = 0;
            const submitInboxFilters = () => {
                window.clearTimeout(searchTimer);
                inboxFilterForm.requestSubmit();
            };
            if (inboxSearchInput instanceof HTMLInputElement) {
                inboxSearchInput.addEventListener('input', () => {
                    window.clearTimeout(searchTimer);
                    searchTimer = window.setTimeout(submitInboxFilters, 400);
                });
                inboxSearchInput.addEventListener('keydown', (event) => {
                    if (event.key !== 'Enter') return;
                    event.preventDefault();
                    submitInboxFilters();
                });
            }
            inboxFilterForm.querySelectorAll('[data-inbox-auto-filter]').forEach((select) => {
                select.addEventListener('change', submitInboxFilters);
            });
        }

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

        const messageList = inbox.querySelector('[data-message-list]');
        if (messageList instanceof HTMLElement) {
            const isLatestPage = messageList.dataset.messageListLatest === 'true';
            const scrollToLatest = () => {
                messageList.scrollTop = messageList.scrollHeight;
            };
            if (isLatestPage) {
                requestAnimationFrame(() => requestAnimationFrame(scrollToLatest));
                messageList.addEventListener('load', (event) => {
                    const image = event.target;
                    if (!(image instanceof HTMLImageElement) || !image.matches('[data-message-preview]')) return;
                    const distanceFromBottom = messageList.scrollHeight - messageList.scrollTop - messageList.clientHeight;
                    if (distanceFromBottom < 96) scrollToLatest();
                }, true);
            }

            const fetchMessagePage = async (url) => {
                const response = await fetch(url, {
                    credentials: 'same-origin',
                    cache: 'no-store',
                    headers: { 'Accept': 'text/html' },
                });
                if (!response.ok) throw new Error('message_page_failed');
                const html = await response.text();
                const documentPage = new DOMParser().parseFromString(html, 'text/html');
                const pageList = documentPage.querySelector('[data-message-list]');
                if (!(pageList instanceof HTMLElement)) throw new Error('message_page_missing');
                return pageList;
            };

            const observeOlderLink = (link) => {
                if (olderObserver && link instanceof Element) olderObserver.observe(link);
            };

            const loadOlderCached = async (link) => {
                if (!(link instanceof HTMLAnchorElement) || link.dataset.loading === 'true') return false;
                const oldLabel = link.textContent || 'Load older cached messages';
                const beforeHeight = messageList.scrollHeight;
                const beforeTop = messageList.scrollTop;
                link.dataset.loading = 'true';
                link.setAttribute('aria-busy', 'true');
                link.textContent = 'Loading older messages…';
                try {
                    const olderPage = await fetchMessagePage(link.href);
                    const currentLoader = link.closest('.message-history-loader-cached');
                    const nextLink = olderPage.querySelector('[data-inbox-load-older]');
                    if (currentLoader instanceof HTMLElement) {
                        if (nextLink instanceof HTMLAnchorElement) {
                            link.href = nextLink.href;
                            link.textContent = nextLink.textContent || oldLabel;
                            link.removeAttribute('aria-busy');
                            delete link.dataset.loading;
                        } else {
                            currentLoader.remove();
                        }
                    }

                    messageList.querySelector(':scope > .thread-empty-item')?.remove();
                    const existingItems = directMessages(messageList);
                    const existingById = new Map(existingItems
                        .map((item) => [item.dataset.messageId || '', item])
                        .filter(([id]) => id !== '' && id !== '0'));
                    let insertionAnchor = existingItems[0] || null;
                    let inserted = 0;
                    directMessages(olderPage).forEach((item) => {
                        const id = item.dataset.messageId || '';
                        const existing = id !== '' && id !== '0' ? existingById.get(id) : null;
                        if (existing instanceof HTMLElement && existing.isConnected) {
                            existing.replaceWith(item);
                            existingById.set(id, item);
                            if (insertionAnchor === existing) insertionAnchor = item;
                            return;
                        }
                        const anchor = insertionAnchor instanceof HTMLElement && insertionAnchor.isConnected ? insertionAnchor : null;
                        messageList.insertBefore(item, anchor);
                        if (id !== '' && id !== '0') existingById.set(id, item);
                        inserted += 1;
                    });

                    const cachedStatus = currentLoader?.querySelector('[data-cached-history-status]');
                    if (cachedStatus instanceof HTMLElement) {
                        cachedStatus.textContent = inserted > 0 ? `${inserted} older cached message(s) loaded.` : '';
                    }
                    requestAnimationFrame(() => {
                        messageList.scrollTop = Math.max(0, beforeTop + (messageList.scrollHeight - beforeHeight));
                    });
                    if (currentLoader instanceof HTMLElement && currentLoader.isConnected) observeOlderLink(link);
                    return true;
                } catch (_) {
                    link.textContent = 'Could not load. Retry older messages';
                    link.removeAttribute('aria-busy');
                    delete link.dataset.loading;
                    return false;
                }
            };

            const directMessages = (list) => Array.from(list.children).filter((child) => child.matches('.message-item'));
            let olderObserver = null;
            if ('IntersectionObserver' in window) {
                olderObserver = new IntersectionObserver((entries) => {
                    entries.forEach((entry) => {
                        if (entry.isIntersecting && entry.target instanceof HTMLAnchorElement) {
                            loadOlderCached(entry.target);
                        }
                    });
                }, { root: messageList, rootMargin: '180px 0px 0px 0px' });
            }
            const initialOlderLink = messageList.querySelector('[data-inbox-load-older]');
            if (initialOlderLink) observeOlderLink(initialOlderLink);

            messageList.addEventListener('click', (event) => {
                const link = event.target instanceof Element ? event.target.closest('[data-inbox-load-older]') : null;
                if (!(link instanceof HTMLAnchorElement)) return;
                event.preventDefault();
                loadOlderCached(link);
            });

            const refreshLatestMessages = async () => {
                const latestPage = await fetchMessagePage(window.location.href);
                const beforeHeight = messageList.scrollHeight;
                const beforeTop = messageList.scrollTop;
                const children = Array.from(latestPage.children).map((child) => child.cloneNode(true));
                const currentProviderLoader = messageList.querySelector('.message-history-loader-provider');
                const providerIndex = children.findIndex((child) => child instanceof Element && child.matches('.message-history-loader-provider'));
                if (currentProviderLoader instanceof HTMLElement && providerIndex >= 0) {
                    children[providerIndex] = currentProviderLoader.cloneNode(true);
                }
                messageList.replaceChildren(...children);
                messageList.dataset.messageListLatest = 'true';
                requestAnimationFrame(() => {
                    messageList.scrollTop = Math.max(0, beforeTop + (messageList.scrollHeight - beforeHeight));
                });
                const nextOlderLink = messageList.querySelector('[data-inbox-load-older]');
                if (nextOlderLink) {
                    observeOlderLink(nextOlderLink);
                    await loadOlderCached(nextOlderLink);
                }
            };

            messageList.addEventListener('click', async (event) => {
                const button = event.target instanceof Element ? event.target.closest('[data-inbox-load-provider-history]') : null;
                if (!(button instanceof HTMLButtonElement) || button.disabled) return;
                const endpoint = button.dataset.endpoint || '';
                const sessionId = button.dataset.sessionId || '';
                const start = Number.parseInt(button.dataset.start || '1', 10);
                const csrf = document.querySelector('meta[name="csrf-token"]')?.content || '';
                const status = button.closest('.message-history-loader-provider')?.querySelector('[data-provider-history-status]');
                if (!endpoint || !sessionId || !Number.isInteger(start) || start < 1) return;
                event.preventDefault();
                button.disabled = true;
                button.setAttribute('aria-busy', 'true');
                if (status instanceof HTMLElement) status.textContent = 'Loading older provider history…';
                try {
                    const body = new URLSearchParams({ session_id: sessionId, start: String(start) });
                    const response = await fetch(endpoint, {
                        method: 'POST',
                        credentials: 'same-origin',
                        cache: 'no-store',
                        headers: {
                            'Accept': 'application/json',
                            'Content-Type': 'application/x-www-form-urlencoded;charset=UTF-8',
                            'X-CSRF-Token': csrf,
                        },
                        body: body.toString(),
                    });
                    const result = await response.json();
                    if (!response.ok || !result?.ok || !result?.data) {
                        throw new Error(result?.error?.message || 'Older provider history could not be loaded.');
                    }
                    const history = result.data;
                    const providerCount = Number(history.provider_count);
                    const appliedCount = Number(history.applied_count);
                    if (!Number.isFinite(providerCount) || providerCount < 0) throw new Error('The provider returned an invalid history page.');
                    const providerLoader = button.closest('.message-history-loader-provider');
                    if (providerCount === 0) {
                        if (status instanceof HTMLElement) status.textContent = 'No additional provider history was found.';
                        button.remove();
                        return;
                    }
                    if (history.has_more) {
                        button.dataset.start = String(history.next_start);
                    } else {
                        button.remove();
                    }
                    if (status instanceof HTMLElement) {
                        status.textContent = history.has_more
                            ? `${providerCount} provider message(s) checked; ${Number.isFinite(appliedCount) ? appliedCount : 0} cached or refreshed.`
                            : `${providerCount} provider message(s) checked. This is the oldest provider history available.`;
                    }
                    const cachedLink = messageList.querySelector('[data-inbox-load-older]');
                    if (cachedLink instanceof HTMLAnchorElement) {
                        await loadOlderCached(cachedLink);
                    } else {
                        await refreshLatestMessages();
                    }
                    if (providerLoader instanceof HTMLElement && providerLoader.isConnected) {
                        const currentStatus = providerLoader.querySelector('[data-provider-history-status]');
                        if (currentStatus instanceof HTMLElement && status instanceof HTMLElement) currentStatus.textContent = status.textContent;
                    }
                } catch (error) {
                    if (status instanceof HTMLElement) {
                        status.textContent = error instanceof Error ? error.message : 'Older provider history could not be loaded. Try again.';
                    }
                } finally {
                    const currentButton = messageList.querySelector('[data-inbox-load-provider-history]');
                    if (currentButton instanceof HTMLButtonElement) {
                        currentButton.disabled = false;
                        currentButton.removeAttribute('aria-busy');
                    }
                }
            });

            const replyBody = inbox.querySelector('[data-reply-body]');
            const replyCounter = inbox.querySelector('[data-reply-counter]');
            if (replyBody instanceof HTMLTextAreaElement && replyCounter instanceof HTMLElement) {
                const updateReplyCount = () => {
                    const count = Array.from(replyBody.value).length;
                    replyCounter.textContent = `${count.toLocaleString()} / 5,000`;
                };
                replyBody.addEventListener('input', updateReplyCount);
                updateReplyCount();
            }
        }

        inbox.querySelectorAll('[data-focus-reply]').forEach((link) => {
            link.addEventListener('click', () => {
                window.setTimeout(() => inbox.querySelector('[data-reply-body]')?.focus(), 0);
            });
        });
    }

    document.querySelectorAll('[data-insert-emoji]').forEach((button) => {
        button.addEventListener('click', () => {
            const targetId = button.dataset.target || '';
            const textarea = document.getElementById(targetId);
            if (!(textarea instanceof HTMLTextAreaElement)) return;
            const emoji = button.textContent || '';
            const start = textarea.selectionStart;
            const end = textarea.selectionEnd;
            textarea.setRangeText(emoji, start, end, 'end');
            textarea.focus();
            textarea.dispatchEvent(new Event('input', { bubbles: true }));
            button.closest('details')?.removeAttribute('open');
        });
    });

    document.querySelectorAll('[data-open-attachment]').forEach((button) => {
        button.addEventListener('click', () => {
            const input = document.getElementById(button.dataset.openAttachment || '');
            if (input instanceof HTMLInputElement && !input.disabled) input.click();
        });
    });

    document.addEventListener('error', (event) => {
        const image = event.target;
        if (!(image instanceof HTMLImageElement) || !image.matches('[data-message-preview]')) return;
        const preview = image.closest('.message-attachment-preview');
        if (!(preview instanceof HTMLElement) || preview.dataset.previewFailed === 'true') return;
        preview.dataset.previewFailed = 'true';
        image.remove();
        const fallback = document.createElement('span');
        fallback.className = 'message-preview-error';
        fallback.textContent = 'Preview unavailable';
        preview.append(fallback);
    }, true);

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
