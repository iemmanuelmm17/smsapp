(() => {
    'use strict';

    const userSearch = document.querySelector('[data-user-search]');
    if (userSearch) {
        const rows = [...document.querySelectorAll('[data-user-row]')];
        const empty = document.querySelector('[data-user-search-empty]');
        const filter = () => {
            const query = userSearch.value.trim().toLocaleLowerCase();
            let visible = 0;
            rows.forEach((row) => {
                const matches = (row.dataset.userSearchText || '').toLocaleLowerCase().includes(query);
                row.hidden = !matches;
                if (matches) visible++;
            });
            if (empty) empty.hidden = visible !== 0;
        };
        userSearch.addEventListener('input', filter);
    }
    const password = document.getElementById('new_password');
    const confirmation = document.getElementById('new_password_confirmation');
    const feedback = document.querySelector('[data-password-feedback]');
    if (password && confirmation && feedback) {
        const updatePasswordFeedback = () => {
            const longEnough = Array.from(password.value).length >= 14;
            const matches = password.value !== '' && password.value === confirmation.value;
            feedback.querySelector('[data-password-length]').textContent = `${longEnough ? '✓' : '○'} At least 14 characters`;
            feedback.querySelector('[data-password-match]').textContent = `${matches ? '✓' : '○'} Passwords match`;
        };
        feedback.hidden = false;
        password.addEventListener('input', updatePasswordFeedback);
        confirmation.addEventListener('input', updatePasswordFeedback);
        updatePasswordFeedback();
    }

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

    const liveInbox = document.querySelector('[data-inbox-notifications]');
    if (liveInbox instanceof HTMLElement && liveInbox.dataset.endpoint) {
        const badge = liveInbox.querySelector('[data-inbox-unread]');
        const notice = liveInbox.querySelector('[data-inbox-notice]');
        let newestId = null;
        let pending = false;
        const refresh = async () => {
            if (pending || document.hidden) return;
            pending = true;
            try {
                const url = new URL(liveInbox.dataset.endpoint, window.location.href);
                if (newestId !== null) url.searchParams.set('after', String(newestId));
                const response = await fetch(url, { credentials: 'same-origin', cache: 'no-store', headers: { Accept: 'application/json' } });
                if (!response.ok) return;
                const state = await response.json();
                if (badge instanceof HTMLElement) {
                    const count = Number(state.unread_count) || 0;
                    badge.textContent = count > 99 ? '99+' : String(count);
                    badge.hidden = count < 1;
                }
                if (newestId !== null && Number(state.new_count) > 0 && notice instanceof HTMLElement) notice.hidden = false;
                newestId = Math.max(newestId ?? 0, Number(state.newest_id) || 0);
            } catch (_) {
                // A later poll retries without disclosing message content.
            } finally { pending = false; }
        };
        liveInbox.querySelector('[data-inbox-notice-dismiss]')?.addEventListener('click', () => { if (notice instanceof HTMLElement) notice.hidden = true; });
        document.addEventListener('visibilitychange', () => { if (!document.hidden) refresh(); });
        refresh();
        window.setInterval(refresh, 15000);
    }

    const bindContactForm = (form) => {
        if (!(form instanceof HTMLFormElement)) return;
        const scopeSelect = form.querySelector('[data-contact-scope]');
        const fixedScope = form.dataset.contactScopeFixed || 'app_shared';
        const tagsField = form.querySelector('[data-contact-tags-field]');
        const tagsInput = tagsField?.querySelector('input[name="tags"]');
        const firstName = form.querySelector('[data-contact-first-name]');
        const lastName = form.querySelector('[data-contact-last-name]');
        const updateContactFields = () => {
            const scope = scopeSelect instanceof HTMLSelectElement ? scopeSelect.value : fixedScope;
            const appOnly = scope === 'app_shared';
            const providerContact = scope === 'personal' || scope === 'shared';
            if (tagsField instanceof HTMLElement) tagsField.hidden = !appOnly;
            if (tagsInput instanceof HTMLInputElement) tagsInput.disabled = !appOnly;
            if (firstName instanceof HTMLInputElement) firstName.required = providerContact;
            if (lastName instanceof HTMLInputElement) lastName.required = providerContact;
        };
        if (scopeSelect instanceof HTMLSelectElement) scopeSelect.addEventListener('change', updateContactFields);
        updateContactFields();
    };
    document.querySelectorAll('[data-contact-form]').forEach(bindContactForm);

    const contactsWorkspace = document.querySelector('[data-contacts-workspace]');
    if (contactsWorkspace instanceof HTMLElement) {
        const contactDrawer = contactsWorkspace.querySelector('[data-contact-drawer]');
        const drawerTitle = contactDrawer?.querySelector('[data-contact-drawer-title]');
        const drawerContent = contactDrawer?.querySelector('[data-contact-drawer-content]');
        let contactDrawerTrigger = null;

        const openContactDrawer = (template, title, trigger, focusSelector = '[name="first_name"]') => {
            if (!(contactDrawer instanceof HTMLDialogElement)
                || !(drawerTitle instanceof HTMLElement)
                || !(drawerContent instanceof HTMLElement)
                || !(template instanceof HTMLTemplateElement)) return;
            contactDrawerTrigger = trigger instanceof HTMLElement ? trigger : null;
            drawerTitle.textContent = title;
            drawerContent.replaceChildren(template.content.cloneNode(true));
            bindContactForm(drawerContent.querySelector('[data-contact-form]'));
            if (!contactDrawer.open) {
                if (typeof contactDrawer.showModal === 'function') contactDrawer.showModal();
                else contactDrawer.setAttribute('open', '');
            }
            window.requestAnimationFrame(() => {
                const focusTarget = drawerContent.querySelector(focusSelector);
                if (focusTarget instanceof HTMLElement) focusTarget.focus();
            });
        };

        if (contactDrawer instanceof HTMLDialogElement) {
            contactDrawer.addEventListener('close', () => {
                if (contactDrawerTrigger instanceof HTMLElement && contactDrawerTrigger.isConnected) {
                    contactDrawerTrigger.focus();
                }
                contactDrawerTrigger = null;
            });
            contactDrawer.addEventListener('click', (event) => {
                if (event.target === contactDrawer && contactDrawer.open) contactDrawer.close();
            });
        }

        contactsWorkspace.addEventListener('click', (event) => {
            const target = event.target instanceof Element ? event.target : null;
            if (!target) return;
            const closeButton = target.closest('[data-contact-drawer-close]');
            if (closeButton && contactDrawer instanceof HTMLDialogElement && contactDrawer.open) {
                contactDrawer.close();
                return;
            }
            const addButton = target.closest('[data-contact-open-add]');
            if (addButton) {
                const template = contactsWorkspace.querySelector('[data-contact-add-template]');
                openContactDrawer(template, 'Add a contact', addButton);
                return;
            }
            const editButton = target.closest('[data-contact-edit-trigger]');
            if (editButton) {
                const row = editButton.closest('[data-contact-row]');
                const template = row?.querySelector('[data-contact-edit-template]');
                const name = row?.querySelector('.contact-person-name')?.textContent?.trim() || 'contact';
                openContactDrawer(template, `Edit ${name}`, editButton);
                row?.querySelector('[data-contact-actions-menu]')?.removeAttribute('open');
                return;
            }
            const browseButton = target.closest('[data-contact-csv-browse]');
            if (browseButton) {
                const fileInput = contactsWorkspace.querySelector('[data-contact-csv-input]');
                if (fileInput instanceof HTMLInputElement) fileInput.click();
            }
        });

        const autoEditId = contactDrawer?.dataset.autoEdit || '';
        if (autoEditId !== '' && /^\d+$/.test(autoEditId)) {
            const template = contactsWorkspace.querySelector(`[data-contact-edit-template="${autoEditId}"]`);
            const row = template?.closest('[data-contact-row]');
            const trigger = row?.querySelector('[data-contact-edit-trigger]');
            const name = row?.querySelector('.contact-person-name')?.textContent?.trim() || 'contact';
            openContactDrawer(template, `Edit ${name}`, trigger);
        } else if (contactDrawer?.dataset.autoOpen === 'add') {
            openContactDrawer(contactsWorkspace.querySelector('[data-contact-add-template]'), 'Add a contact', null);
        }

        const csvInput = contactsWorkspace.querySelector('[data-contact-csv-input]');
        const csvDropzone = contactsWorkspace.querySelector('[data-contact-csv-dropzone]');
        const csvStatus = contactsWorkspace.querySelector('[data-contact-csv-status]');
        const setCsvStatus = (message, state = '') => {
            if (csvStatus instanceof HTMLElement) {
                csvStatus.textContent = message;
                if (state) csvStatus.dataset.state = state;
                else delete csvStatus.dataset.state;
            }
        };
        if (csvInput instanceof HTMLInputElement && csvDropzone instanceof HTMLElement) {
            const defaultStatus = 'CSV only · Up to 1 MB · Maximum 1,000 rows';
            const checkCsvFile = (file) => {
                csvInput.setCustomValidity('');
                csvDropzone.classList.remove('has-error');
                if (!file.name.toLowerCase().endsWith('.csv')) {
                    csvInput.setCustomValidity('Choose a .csv file.');
                    csvDropzone.classList.add('has-error');
                    setCsvStatus('Choose a file with the .csv extension.', 'error');
                    return false;
                }
                if (file.size < 1 || file.size > 1_048_576) {
                    csvInput.setCustomValidity('Choose a non-empty CSV file no larger than 1 MB.');
                    csvDropzone.classList.add('has-error');
                    setCsvStatus('CSV files must be non-empty and 1 MB or smaller.', 'error');
                    return false;
                }
                const size = file.size < 1024 ? `${file.size} B` : `${(file.size / 1024).toFixed(0)} KB`;
                setCsvStatus(`${file.name} · ${size} · Ready to import.`, 'success');
                return true;
            };
            csvInput.addEventListener('change', () => {
                const file = csvInput.files?.[0];
                if (file instanceof File) checkCsvFile(file);
                else {
                    csvInput.setCustomValidity('');
                    setCsvStatus(defaultStatus);
                }
            });
            csvDropzone.addEventListener('keydown', (event) => {
                if (!['Enter', ' '].includes(event.key) || event.target instanceof HTMLButtonElement) return;
                event.preventDefault();
                csvInput.click();
            });
            ['dragenter', 'dragover'].forEach((eventName) => csvDropzone.addEventListener(eventName, (event) => {
                event.preventDefault();
                csvDropzone.classList.add('is-dragging');
            }));
            ['dragleave', 'dragend'].forEach((eventName) => csvDropzone.addEventListener(eventName, (event) => {
                if (eventName === 'dragleave' && event.relatedTarget instanceof Node && csvDropzone.contains(event.relatedTarget)) return;
                csvDropzone.classList.remove('is-dragging');
            }));
            csvDropzone.addEventListener('drop', (event) => {
                event.preventDefault();
                csvDropzone.classList.remove('is-dragging');
                const file = event.dataTransfer?.files?.[0];
                if (!(file instanceof File)) return;
                try {
                    const transfer = new DataTransfer();
                    transfer.items.add(file);
                    csvInput.files = transfer.files;
                    csvInput.dispatchEvent(new Event('change', { bubbles: true }));
                } catch (_) {
                    setCsvStatus('Drag and drop is unavailable in this browser. Use Browse files instead.', 'error');
                }
            });
        }
    }

    document.addEventListener('submit', (event) => {
        const form = event.target;
        if (!(form instanceof HTMLFormElement) || form.method.toLowerCase() !== 'post') return;
        const confirmation = form.dataset.contactConfirm;
        if (confirmation && !window.confirm(confirmation)) {
            event.preventDefault();
            event.stopImmediatePropagation();
            return;
        }
        document.body.classList.add('is-busy');
        document.body.setAttribute('aria-busy', 'true');
    }, true);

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

            // Rebuild date separators after prepending cached pages so the boundary
            // between pages never produces duplicate dates.
            const rebuildMessageDates = () => {
                messageList.querySelectorAll(':scope > [data-message-date-divider]').forEach((item) => item.remove());
                let previous = null;
                directMessages(messageList).forEach((item) => {
                    const date = item.dataset.messageDate || 'unknown';
                    if (date === previous) return;
                    const divider = document.createElement('li');
                    divider.className = 'message-date-divider';
                    divider.dataset.messageDateDivider = '';
                    const label = document.createElement('span');
                    label.textContent = item.dataset.messageDateLabel || 'Date unavailable';
                    divider.appendChild(label);
                    messageList.insertBefore(divider, item);
                    previous = date;
                });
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

                    rebuildMessageDates();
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

    const outboundTabs = [...document.querySelectorAll('[data-outbound-mode-trigger]')];
    const outboundPanels = [...document.querySelectorAll('[data-outbound-mode-panel]')];
    const activateOutboundMode = (mode, moveFocus = false) => {
        outboundTabs.forEach((tab) => {
            const active = tab.dataset.outboundModeTrigger === mode;
            tab.setAttribute('aria-selected', String(active));
            tab.tabIndex = active ? 0 : -1;
            if (active && moveFocus) tab.focus();
        });
        outboundPanels.forEach((panel) => {
            panel.hidden = panel.dataset.outboundModePanel !== mode;
        });
    };
    outboundTabs.forEach((tab, index) => {
        tab.addEventListener('click', () => activateOutboundMode(tab.dataset.outboundModeTrigger || 'single'));
        tab.addEventListener('keydown', (event) => {
            let targetIndex = index;
            if (event.key === 'ArrowRight') targetIndex = (index + 1) % outboundTabs.length;
            else if (event.key === 'ArrowLeft') targetIndex = (index - 1 + outboundTabs.length) % outboundTabs.length;
            else if (event.key === 'Home') targetIndex = 0;
            else if (event.key === 'End') targetIndex = outboundTabs.length - 1;
            else return;
            event.preventDefault();
            activateOutboundMode(outboundTabs[targetIndex]?.dataset.outboundModeTrigger || 'single', true);
        });
    });
    if (outboundTabs.length > 0) {
        const selectedTab = outboundTabs.find((tab) => tab.getAttribute('aria-selected') === 'true');
        activateOutboundMode(selectedTab?.dataset.outboundModeTrigger || 'single');
    }

    const normalizeRecipient = (value) => {
        let digits = value.trim().replace(/[\s().-]/g, '');
        if (digits.startsWith('+')) digits = digits.slice(1);
        return /^\d{7,15}$/.test(digits) && /[1-9]/.test(digits) ? digits : null;
    };
    const renderRecipientField = (field) => {
        const input = field.querySelector('[data-recipient-input]');
        const chips = field.querySelector('[data-recipient-chips]');
        const counter = field.querySelector('[data-recipient-count]');
        if (!(input instanceof HTMLTextAreaElement) || !(chips instanceof HTMLElement) || !(counter instanceof HTMLElement)) return;

        const limit = Number(input.dataset.recipientLimit || field.dataset.recipientLimit || 100);
        const entries = input.value.split(/[,;\r\n]+/);
        const seen = new Set();
        let valid = 0;
        let invalid = 0;
        let duplicate = 0;
        const fragment = document.createDocumentFragment();

        entries.forEach((raw, index) => {
            const value = raw.trim();
            if (!value) return;
            const normalized = normalizeRecipient(value);
            let state = 'invalid';
            if (normalized === null) {
                invalid += 1;
            } else if (seen.has(normalized)) {
                state = 'duplicate';
                duplicate += 1;
            } else {
                state = 'valid';
                seen.add(normalized);
                valid += 1;
            }

            const chip = document.createElement('span');
            chip.className = `recipient-chip is-${state}`;
            chip.setAttribute('role', 'listitem');
            chip.title = state === 'valid' ? `Valid number · ${normalized}` : state === 'duplicate' ? 'Duplicate number; it will be sent once.' : 'Enter 7 to 15 digits, optionally with +, spaces, parentheses, periods, or hyphens.';
            const text = document.createElement('span');
            text.className = 'recipient-chip-text';
            text.textContent = value;
            chip.append(text);
            if (!input.readOnly) {
                const remove = document.createElement('button');
                remove.type = 'button';
                remove.className = 'recipient-chip-remove';
                remove.setAttribute('aria-label', `Remove recipient ${value}`);
                remove.textContent = '×';
                remove.addEventListener('click', () => {
                    const chunks = input.value.split(/[,;\r\n]+/);
                    chunks.splice(index, 1);
                    input.value = chunks.filter((part) => part.trim() !== '').join('\n');
                    input.dispatchEvent(new Event('input', { bubbles: true }));
                });
                chip.append(remove);
            }
            fragment.append(chip);
        });

        chips.replaceChildren(fragment);
        chips.hidden = valid + invalid + duplicate === 0;
        const pieces = [`${valid} valid ${valid === 1 ? 'recipient' : 'recipients'}`];
        if (invalid > 0) pieces.push(`${invalid} invalid`);
        if (duplicate > 0) pieces.push(`${duplicate} duplicate${duplicate === 1 ? '' : 's'} ignored`);
        if (valid > limit) pieces.push(`over the ${limit}-recipient limit`);
        counter.textContent = valid + invalid + duplicate === 0 ? 'No recipients yet' : pieces.join(' · ');
        input.setCustomValidity(invalid > 0
            ? 'Correct or remove invalid phone numbers before sending.'
            : valid > limit ? `The recipient limit is ${limit}.` : '');
        field.classList.toggle('has-invalid-recipient', invalid > 0 || valid > limit);
        field.classList.toggle('has-valid-recipient', valid > 0 && invalid === 0 && valid <= limit);
    };

    document.querySelectorAll('[data-recipient-field]').forEach((field) => {
        const input = field.querySelector('[data-recipient-input]');
        const csvInput = field.querySelector('[data-recipient-csv]');
        const csvStatus = field.querySelector('[data-recipient-csv-status]');
        if (!(input instanceof HTMLTextAreaElement)) return;
        input.addEventListener('input', () => renderRecipientField(field));
        renderRecipientField(field);
        if (!(csvInput instanceof HTMLInputElement)) return;

        const parseCsv = (text) => {
            const rows = [];
            let row = [];
            let value = '';
            let quoted = false;
            for (let index = 0; index < text.length; index += 1) {
                const character = text[index];
                if (quoted) {
                    if (character === '"' && text[index + 1] === '"') {
                        value += '"';
                        index += 1;
                    } else if (character === '"') {
                        quoted = false;
                    } else {
                        value += character;
                    }
                } else if (character === '"' && value === '') {
                    quoted = true;
                } else if (character === ',') {
                    row.push(value);
                    value = '';
                } else if (character === '\n' || character === '\r') {
                    if (character === '\r' && text[index + 1] === '\n') index += 1;
                    row.push(value);
                    if (row.some((cell) => cell.trim() !== '')) rows.push(row);
                    row = [];
                    value = '';
                } else {
                    value += character;
                }
            }
            row.push(value);
            if (row.some((cell) => cell.trim() !== '')) rows.push(row);
            return rows;
        };

        csvInput.addEventListener('change', async () => {
            const file = csvInput.files?.[0];
            if (!(file instanceof File)) return;
            if (file.size > 1_000_000) {
                if (csvStatus instanceof HTMLElement) csvStatus.textContent = 'CSV files must be 1 MiB or smaller.';
                csvInput.value = '';
                return;
            }
            try {
                const rows = parseCsv(await file.text());
                if (rows.length === 0) throw new Error('empty_csv');
                const headerNames = rows[0].map((cell) => cell.trim().toLowerCase().replace(/[^a-z0-9]/g, ''));
                const phoneColumns = headerNames
                    .map((name, index) => ['phone', 'phonenumber', 'mobile', 'mobilenumber', 'number', 'recipient', 'recipientnumber', 'cell', 'cellphone', 'telephone'].includes(name) ? index : -1)
                    .filter((index) => index >= 0);
                let imported = [];
                if (phoneColumns.length > 0) {
                    rows.slice(1).forEach((csvRow) => phoneColumns.forEach((column) => {
                        const value = csvRow[column];
                        if (typeof value === 'string' && value.trim() !== '') imported.push(value.trim());
                    }));
                } else {
                    imported = rows.map((csvRow) => (csvRow[0] || '').trim()).filter(Boolean);
                }
                if (imported.length === 0) throw new Error('no_recipient_rows');
                input.value = [input.value.trim(), ...imported].filter(Boolean).join('\n');
                input.dispatchEvent(new Event('input', { bubbles: true }));
                if (csvStatus instanceof HTMLElement) {
                    csvStatus.textContent = `Added ${imported.length} CSV row${imported.length === 1 ? '' : 's'}. Review the validation chips before sending.`;
                }
            } catch (_) {
                if (csvStatus instanceof HTMLElement) csvStatus.textContent = 'Could not read recipient rows. Use a phone/number column or one phone number per row.';
            } finally {
                csvInput.value = '';
            }
        });
    });

    const MAX_IMAGE_BYTES = 5_000_000;
    document.querySelectorAll('[data-image-compress]').forEach((input) => {
        input.addEventListener('change', async () => {
            if (!(input instanceof HTMLInputElement)) return;
            const imageRevision = String((Number(input.dataset.imageRevision) || 0) + 1);
            input.dataset.imageRevision = imageRevision;
            if (!input.files || input.files.length === 0) return;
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
                if (input.dataset.imageRevision !== imageRevision) return;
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
                        if (input.dataset.imageRevision !== imageRevision) return;
                        if (!blob) continue;
                        compressed = blob;
                        if (blob.size <= MAX_IMAGE_BYTES) break;
                    }
                    if (compressed && compressed.size <= MAX_IMAGE_BYTES) break;
                }
                if (input.dataset.imageRevision !== imageRevision) return;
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
                if (input.dataset.imageRevision !== imageRevision) return;
                status.textContent = 'The browser could not prepare a preview. The server will validate the selected file before storing it.';
            }
        });
    });

    document.querySelectorAll('[data-image-compress]').forEach((input) => {
        if (!(input instanceof HTMLInputElement)) return;
        const field = input.closest('.image-upload-field');
        const dropzone = field?.querySelector('[data-image-dropzone]');
        const container = field?.querySelector('[data-image-preview-container]');
        const preview = document.getElementById(input.dataset.previewTarget || '');
        const status = container?.querySelector('[data-image-preview-status]');
        const clearButton = container?.querySelector('[data-image-clear]');
        const dropzoneStatus = dropzone?.querySelector('[data-image-dropzone-status]');
        const restoreDropzone = () => {
            dropzone?.classList.remove('is-dragging', 'has-error');
            if (dropzoneStatus instanceof HTMLElement) dropzoneStatus.textContent = 'JPG · PNG · WebP · Up to 10 MiB';
        };

        input.addEventListener('change', () => {
            input.setCustomValidity('');
            dropzone?.classList.remove('has-error');
            const file = input.files?.[0];
            if (!(file instanceof File)) return;
            if (dropzoneStatus instanceof HTMLElement) dropzoneStatus.textContent = `${file.name} · ${Math.max(1, Math.round(file.size / 1024))} KiB`;
            if (!['image/jpeg', 'image/png', 'image/webp'].includes(file.type)) {
                input.setCustomValidity('Choose a JPG, PNG, or WebP image.');
                dropzone?.classList.add('has-error');
                if (status instanceof HTMLElement) status.textContent = 'Choose a JPG, PNG, or WebP image.';
            } else if (file.size < 1 || file.size > 10 * 1024 * 1024) {
                input.setCustomValidity('Choose an image no larger than 10 MiB.');
                dropzone?.classList.add('has-error');
                if (status instanceof HTMLElement) status.textContent = 'Choose an image no larger than 10 MiB.';
            }
        });

        if (dropzone instanceof HTMLElement) {
            ['dragenter', 'dragover'].forEach((eventName) => dropzone.addEventListener(eventName, (event) => {
                event.preventDefault();
                if (!input.disabled) dropzone.classList.add('is-dragging');
            }));
            ['dragleave', 'dragend'].forEach((eventName) => dropzone.addEventListener(eventName, (event) => {
                if (eventName === 'dragleave' && event.relatedTarget instanceof Node && dropzone.contains(event.relatedTarget)) return;
                dropzone.classList.remove('is-dragging');
            }));
            dropzone.addEventListener('drop', (event) => {
                event.preventDefault();
                dropzone.classList.remove('is-dragging');
                const file = event.dataTransfer?.files?.[0];
                if (!file || input.disabled) return;
                try {
                    const transfer = new DataTransfer();
                    transfer.items.add(file);
                    input.files = transfer.files;
                    input.dispatchEvent(new Event('change', { bubbles: true }));
                } catch (_) {
                    if (status instanceof HTMLElement) status.textContent = 'Drag and drop is not supported in this browser. Use the browse files control instead.';
                    if (container instanceof HTMLElement) container.hidden = false;
                }
            });
        }

        clearButton?.addEventListener('click', () => {
            input.dataset.imageRevision = String((Number(input.dataset.imageRevision) || 0) + 1);
            input.value = '';
            input.setCustomValidity('');
            const oldPreview = input.dataset.previewUrl;
            if (oldPreview) URL.revokeObjectURL(oldPreview);
            delete input.dataset.previewUrl;
            if (preview instanceof HTMLImageElement) preview.removeAttribute('src');
            if (status instanceof HTMLElement) status.textContent = '';
            if (container instanceof HTMLElement) container.hidden = true;
            restoreDropzone();
            input.focus();
        });
    });
})();
