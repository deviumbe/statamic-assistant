/* Devium Assistant: one chat, shown as a bubble on every page and as a full screen. No build step needed. */
(function () {
    'use strict';

    let cfg, T;
    const KEY = 'devium-assistant';
    const memory = {
        get(k) { try { return sessionStorage.getItem(KEY + k); } catch (e) { return null; } },
        set(k, v) { try { v ? sessionStorage.setItem(KEY + k, v) : sessionStorage.removeItem(KEY + k); } catch (e) { /* private mode */ } },
    };
    const ICON = {
        chat: '<path d="M12 3.5c-5 0-9 3.3-9 7.5 0 2.3 1.2 4.3 3 5.7V21l4-2.6c.6.1 1.3.1 2 .1 5 0 9-3.3 9-7.5S17 3.5 12 3.5Z"/><path d="M12 7.5l.9 2.6 2.6.9-2.6.9-.9 2.6-.9-2.6-2.6-.9 2.6-.9z"/>',
        close: '<path d="M6 6l12 12M18 6L6 18"/>',
        full: '<path d="M14 4h6v6M20 4l-7 7M10 20H4v-6M4 20l7-7"/>',
        plus: '<path d="M12 5v14M5 12h14"/>',
        clip: '<path d="M20 11.5l-8 8a5 5 0 0 1-7-7l8.5-8.5a3.3 3.3 0 0 1 4.7 4.7L9.7 17.2a1.7 1.7 0 0 1-2.4-2.4l7.7-7.7"/>',
        send: '<path d="M12 19V5M6 11l6-6 6 6"/>',
        stop: '<rect x="7" y="7" width="10" height="10" rx="1.5"/>',
        bin: '<path d="M4 7h16M9 7V4h6v3M6 7l1 13h10l1-13"/>',
    };
    const svg = (n) => `<svg viewBox="0 0 24 24" aria-hidden="true">${ICON[n]}</svg>`;

    function el(tag, attrs, ...kids) {
        const node = document.createElement(tag);
        for (const [k, v] of Object.entries(attrs || {})) {
            if (v === undefined || v === null || v === false) continue;
            if (k === 'html') node.innerHTML = v; // only used with the fixed icons and rendered markdown below
            else if (k.startsWith('on')) node.addEventListener(k.slice(2), v);
            else node.setAttribute(k, v === true ? '' : v);
        }
        node.append(...kids.flat().filter((k) => k !== null && k !== undefined && k !== false));
        return node;
    }
    const iconButton = (icon, label, onclick, cls = '') => el('button', { type: 'button', class: 'da-icon ' + cls, 'aria-label': label, title: label, html: svg(icon), onclick });

    // Small, safe markdown: everything is escaped first.
    function markdown(text) {
        const esc = (s) => s.replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
        const inline = (s) => esc(s)
            .replace(/`([^`]+)`/g, '<code>$1</code>')
            .replace(/\*\*([^*]+)\*\*/g, '<strong>$1</strong>')
            .replace(/(^|[\s(])\*([^*\n]+)\*/g, '$1<em>$2</em>')
            .replace(/\[([^\]]+)\]\((https?:\/\/[^\s)]+|\/[^\s)]*)\)/g, '<a href="$2" target="_blank" rel="noopener">$1</a>');
        let out = '', list = null, para = [];
        const flush = () => { if (para.length) out += '<p>' + para.map(inline).join('<br>') + '</p>'; para = []; };
        const end = () => { if (list) out += `</${list}>`; list = null; };
        for (const line of text.split('\n')) {
            const ul = line.match(/^\s*[-*•]\s+(.*)/), ol = line.match(/^\s*\d+[.)]\s+(.*)/), h = line.match(/^#{1,6}\s+(.*)/);
            if (ul || ol) {
                flush();
                const kind = ul ? 'ul' : 'ol';
                if (list !== kind) { end(); out += `<${kind}>`; list = kind; }
                out += '<li>' + inline((ul || ol)[1]) + '</li>';
            } else if (h) { flush(); end(); out += '<p><strong>' + inline(h[1]) + '</strong></p>'; }
            else if (!line.trim()) { flush(); end(); }
            else { end(); para.push(line); }
        }
        flush(); end();
        return out;
    }

    const headers = () => ({ 'X-CSRF-TOKEN': Statamic.$config.get('csrfToken'), 'X-Requested-With': 'XMLHttpRequest', Accept: 'application/json' });
    async function api(method, path) {
        const r = await fetch(cfg.url + path, { method, headers: headers() });
        const data = await r.json().catch(() => ({}));
        if (!r.ok) throw new Error(data.message || T.failed);
        return data;
    }

    class Chat {
        constructor(root, options) {
            this.options = options;
            this.busy = false;
            this.pdf = null;
            this.id = memory.get('-id');

            this.messages = el('div', { class: 'da-messages', role: 'log', 'aria-live': 'polite' });
            this.input = el('textarea', { rows: 1, placeholder: T.placeholder, 'aria-label': T.placeholder, maxlength: 50000 });
            this.file = el('input', { type: 'file', accept: 'application/pdf', hidden: true, onchange: () => this.attach(this.file.files[0]) });
            this.chip = el('div', { class: 'da-chip', hidden: true });
            this.button = iconButton('send', T.send, () => (this.busy ? this.stop() : this.send()), 'da-send');
            this.form = el('div', { class: 'da-form' }, this.chip,
                el('div', { class: 'da-row' }, iconButton('clip', T.attach, () => this.file.click()), this.input, this.button), this.file);
            root.append(this.messages, this.form, el('p', { class: 'da-privacy' }, T.privacy));

            this.input.addEventListener('input', () => this.grow());
            this.input.addEventListener('keydown', (e) => {
                e.stopPropagation(); // keep control panel shortcuts away
                if (e.key === 'Escape' && options.onEscape) options.onEscape();
                if (e.key === 'Enter' && !e.shiftKey && !e.isComposing) { e.preventDefault(); if (!this.busy) this.send(); }
            });
            root.addEventListener('dragover', (e) => { e.preventDefault(); root.classList.add('da-drop'); });
            root.addEventListener('dragleave', (e) => { if (!root.contains(e.relatedTarget)) root.classList.remove('da-drop'); });
            root.addEventListener('drop', (e) => { e.preventDefault(); e.stopPropagation(); root.classList.remove('da-drop'); this.attach(e.dataTransfer.files[0]); });
            root.dataset.drop = T.drop;

            this.load(this.id);
        }

        grow() { this.input.style.height = 'auto'; this.input.style.height = Math.min(this.input.scrollHeight, 180) + 'px'; }
        near() { const m = this.messages; return m.scrollHeight - m.scrollTop - m.clientHeight < 120; }
        bottom(force) { if (force || this.stick) this.messages.scrollTop = this.messages.scrollHeight; }
        setId(id) { this.id = id; memory.set('-id', id); if (this.options.onChange) this.options.onChange(id); }

        async load(id) {
            if (this.busy) return;
            this.messages.replaceChildren();
            if (id) {
                try {
                    const data = await api('GET', '/conversations/' + id);
                    this.setId(id);
                    data.log.forEach((line) => {
                        if (line.role === 'user') this.mine(line.text, line.pdf);
                        else {
                            const box = this.theirs();
                            box.text.innerHTML = markdown(line.text);
                            line.changes.forEach((c) => box.changes.append(this.card(c)));
                        }
                    });
                    this.bottom(true);
                    return;
                } catch (e) { /* removed or expired */ }
            }
            this.setId(null);
            this.messages.append(el('div', { class: 'da-welcome' },
                el('h2', {}, T.welcome), el('p', {}, T.welcome_text),
                el('div', { class: 'da-examples' }, T.examples.map((x, i) => el('button', { type: 'button', onclick: () => {
                    this.input.value = x; this.grow(); this.input.focus();
                    if (i === T.examples.length - 1) this.file.click();
                } }, x)))));
        }

        attach(file) {
            this.file.value = '';
            if (!file) return;
            if (!/\.pdf$/i.test(file.name) || file.size > cfg.pdfMaxMb * 1048576) return this.error(T.too_big.replace(':mb', cfg.pdfMaxMb));
            this.pdf = file;
            this.chip.hidden = false;
            this.chip.replaceChildren(el('span', {}, file.name), iconButton('close', T.remove, () => this.detach()));
            this.input.focus();
        }
        detach() { this.pdf = null; this.chip.hidden = true; }

        mine(text, pdf) {
            this.messages.append(el('div', { class: 'da-mine' }, pdf ? el('span', { class: 'da-pdf' }, pdf) : null, text || null));
        }
        theirs() {
            const box = { text: el('div', { class: 'da-text' }), changes: el('div'), status: el('div', { class: 'da-status', hidden: true }) };
            this.messages.append(el('div', { class: 'da-theirs' }, box.text, box.changes, box.status));
            return box;
        }
        error(message) { this.stick = true; this.messages.append(el('div', { class: 'da-error', role: 'alert' }, message)); this.bottom(); }

        setBusy(busy) {
            this.busy = busy;
            this.button.innerHTML = svg(busy ? 'stop' : 'send');
            this.button.setAttribute('aria-label', busy ? T.stop : T.send);
            this.button.title = busy ? T.stop : T.send;
            if (this.options.onBusy) this.options.onBusy(busy);
        }
        stop() { if (this.abort) this.abort.abort(); }

        async send() {
            const text = this.input.value.trim(), pdf = this.pdf;
            if (!text && !pdf) return;
            const body = new FormData();
            body.append('message', text);
            body.append('path', location.pathname);
            if (this.id) body.append('conversation', this.id);
            if (pdf) body.append('pdf', pdf);

            const welcome = this.messages.querySelector('.da-welcome');
            if (welcome) welcome.remove();
            this.mine(text, pdf && pdf.name);
            this.input.value = ''; this.grow(); this.detach();
            const box = this.theirs();
            const status = (s) => { box.status.hidden = !s; box.status.textContent = s || ''; };
            status(T.thinking);
            this.setBusy(true); this.bottom(true);
            this.abort = new AbortController();
            let answer = '', touched = [], finished = false;

            try {
                const response = await fetch(cfg.url + '/send', { method: 'POST', headers: headers(), body, signal: this.abort.signal });
                if (!response.ok || !response.body) {
                    const data = await response.json().catch(() => ({}));
                    // Not accepted, so give the text back.
                    this.input.value = text; this.grow(); if (pdf) this.attach(pdf);
                    throw new Error((data.errors && Object.values(data.errors)[0][0]) || data.message || T.failed);
                }
                const reader = response.body.getReader(), decoder = new TextDecoder();
                let buffer = '';
                for (;;) {
                    const { done, value } = await reader.read();
                    if (done) break;
                    buffer += decoder.decode(value, { stream: true });
                    const lines = buffer.split('\n');
                    buffer = lines.pop();
                    for (const line of lines.filter(Boolean)) {
                        const event = JSON.parse(line);
                        this.stick = this.near();
                        if (event.type === 'start') this.setId(event.value);
                        if (event.type === 'text') { answer += event.value; box.text.innerHTML = markdown(answer); status(''); }
                        if (event.type === 'tick' && box.status.hidden) status(T.thinking);
                        if (event.type === 'status') status(T.status[event.value] || T.thinking);
                        if (event.type === 'change') { box.changes.append(this.card(event.value)); touched.push(event.value); }
                        if (event.type === 'error') { finished = true; this.error(event.value); }
                        if (event.type === 'done') finished = true;
                        this.bottom();
                    }
                }
                if (!finished) this.error(T.failed);
            } catch (e) {
                if (e.name !== 'AbortError') this.error(e instanceof TypeError || e instanceof SyntaxError ? T.failed : e.message);
            }
            status('');
            this.setBusy(false);
            touched.filter((c) => c.status === 'applied').forEach((c) => this.stale(c));
            if (this.options.onDone) this.options.onDone();
        }

        /** The form on screen still holds the old text; saving it would overwrite the change. */
        stale(change) {
            const here = decodeURIComponent(location.pathname);
            const open = change.kind === 'entry' ? here.includes('/entries/' + change.target) : here.endsWith('/globals/' + change.target);
            if (!open || this.messages.querySelector('.da-stale')) return;
            const dirty = Statamic.$dirty.count() > 0;
            if (!dirty) { memory.set('-open', this.options.bubble ? '1' : null); location.reload(); return; }
            this.stick = true;
            this.messages.append(el('div', { class: 'da-stale', role: 'alert' }, el('p', {}, T.reload_dirty),
                el('button', { type: 'button', class: 'da-btn', onclick: () => { memory.set('-open', '1'); location.reload(); } }, T.reload)));
            this.bottom();
        }

        card(change) {
            const node = el('section', { class: 'da-card' });
            const draw = () => {
                const open = change.status === 'open';
                const live = change.mode === 'proposal';
                const label = open ? T.mode.proposal : (change.status === 'applied' && !live ? T.mode[change.mode] : T.state[change.status]);
                const act = (action, text, cls) => el('button', { type: 'button', class: 'da-btn ' + (cls || ''), onclick: async (e) => {
                    e.target.disabled = true;
                    try {
                        change = await api('POST', `/conversations/${this.id}/changes/${change.id}/${action}`);
                        draw();
                        if (action !== 'dismiss') this.stale(change);
                    } catch (err) { e.target.disabled = false; this.error(err.message); }
                } }, text);
                const rows = change.diff.map((row) => el('div', { class: 'da-diff' },
                    el('div', { class: 'da-label' }, row.label, row.kind ? el('span', {}, ' · ' + T.kind[row.kind]) : null),
                    row.kind === 'moved' ? el('div', { class: 'da-new' }, row.new) : [
                        change.mode !== 'created' && row.kind !== 'added' && !['hidden', 'shown'].includes(row.kind) ? el('div', { class: 'da-old' }, el('b', {}, T.old), row.old || T.empty) : null,
                        !['removed', 'hidden', 'shown'].includes(row.kind) ? el('div', { class: 'da-new' }, change.mode === 'created' ? null : el('b', {}, T.new_text), row.new || T.empty) : null,
                    ]));
                if (change.more) rows.push(el('p', { class: 'da-label' }, T.more.replace(':count', change.more)));

                node.className = 'da-card da-' + change.status;
                node.replaceChildren(...[
                    el('header', {}, el('strong', {}, change.title), el('span', { class: 'da-badge' }, label)),
                    el('details', { open: rows.length <= 4 && change.status !== 'undone' && change.status !== 'dismissed' }, el('summary', {}, change.summary || change.title), ...rows),
                    el('footer', {},
                        open ? act('apply', T.apply, 'da-primary') : null,
                        open ? act('dismiss', T.dismiss) : null,
                        open ? el('small', {}, T.apply_help) : null,
                        !open && change.status === 'applied' ? el('a', { class: 'da-btn ' + (live ? '' : 'da-primary'), href: change.edit_url }, live ? T.view_plain : T.view) : null,
                        !open && change.status === 'applied' && change.mode !== 'created' ? act('undo', T.undo) : null),
                ]);
            };
            draw();
            return node;
        }
    }

    // ------------------------------------------------------------ full screen
    function registerPage() {
        const { h, onMounted, ref } = window.Vue;
        Statamic.$inertia.register('devium-assistant::Chat', {
            props: ['title'],
            setup() {
                const root = ref(null);
                onMounted(() => {
                    document.title = document.title.includes(T.title) ? document.title : T.title + ' ‹ ' + document.title;
                    const list = el('ul');
                    const main = el('div', { class: 'da-chat' });
                    const apps = el('div', { class: 'da-apps' });
                    let chat;
                    const showApps = ({ channels }) => apps.replaceChildren(...(channels.length ? [el('h2', {}, T.channels)] : []), ...channels.map((c) => {
                        const info = el('p', { hidden: true });
                        return el('div', {}, el('button', { type: 'button', class: 'da-btn da-wide', onclick: async () => {
                            if (c.linked) return showApps(await api('DELETE', '/links/' + c.name));
                            const { help, url } = await api('POST', '/links/' + c.name);
                            info.hidden = false;
                            info.replaceChildren(help, url ? el('a', { href: url, target: '_blank', rel: 'noopener' }, ' ' + T.open_app) : '');
                        } }, (c.linked ? T.unlink : T.link).replace(':name', c.label)), info);
                    }));
                    api('GET', '/links').then(showApps);
                    const refresh = async () => {
                        const { conversations } = await api('GET', '/conversations');
                        list.replaceChildren(...(conversations.length ? conversations.map((c) => el('li', { class: c.id === chat.id ? 'da-current' : '' },
                            el('button', { type: 'button', onclick: async () => { await chat.load(c.id); refresh(); } }, c.title),
                            iconButton('bin', T.delete, async () => {
                                if (!confirm(T.confirm_delete)) return;
                                await api('DELETE', '/conversations/' + c.id);
                                if (c.id === chat.id) await chat.load(null);
                                refresh();
                            }))) : [el('li', { class: 'da-none' }, T.none)]));
                    };
                    root.value.append(
                        el('aside', {}, el('button', { type: 'button', class: 'da-btn da-wide', onclick: async () => { await chat.load(null); refresh(); chat.input.focus(); } }, T.new), el('h2', {}, T.history), list, apps),
                        main);
                    chat = new Chat(main, { onDone: refresh });
                    refresh();
                    chat.input.focus();
                });
                return () => h('div', { ref: root, class: 'da da-page' });
            },
        });
    }

    // ----------------------------------------------------------------- bubble
    function bubble() {
        const panel = el('div', { class: 'da da-panel', role: 'dialog', 'aria-label': T.title, hidden: true });
        const toggle = el('button', { type: 'button', class: 'da-bubble', 'aria-label': T.open, title: T.open, html: svg('chat') });
        let chat;
        const show = (open) => {
            panel.hidden = !open;
            toggle.setAttribute('aria-expanded', open);
            toggle.classList.toggle('da-on', open);
            memory.set('-open', open ? '1' : null);
            if (open && !chat) {
                const body = el('div', { class: 'da-chat' });
                panel.append(el('header', { class: 'da-head' }, el('strong', {}, T.title),
                    iconButton('plus', T.new, () => { chat.load(null); chat.input.focus(); }),
                    el('a', { class: 'da-icon', href: cfg.url, 'aria-label': T.full, title: T.full, html: svg('full') }),
                    iconButton('close', T.close, () => { show(false); toggle.focus(); })), body);
                chat = new Chat(body, { bubble: true, onEscape: () => { show(false); toggle.focus(); }, onBusy: (b) => toggle.classList.toggle('da-busy', b) });
            } else if (open && chat && !chat.busy && memory.get('-id') !== chat.id) {
                chat.load(memory.get('-id'));
            }
            if (open) { chat.input.focus(); requestAnimationFrame(() => chat.bottom(true)); }
        };
        toggle.addEventListener('click', () => show(panel.hidden));
        document.body.append(toggle, panel);

        const onPage = () => location.pathname.replace(/\/$/, '') === new URL(cfg.url, location.href).pathname;
        const place = () => {
            toggle.hidden = onPage();
            if (onPage()) panel.hidden = true;
            else if (panel.hidden && memory.get('-open')) show(true);
        };
        place();
        // The control panel changes pages without reloading.
        document.addEventListener('inertia:navigate', () => setTimeout(place));
    }

    // -------------------------------------------------- connection settings
    function connectionForm(root) {
        const c = Statamic.$config.get('deviumAssistantConnection'), t = c.text;
        if (!c.url) { root.append(el('p', {}, t.super)); return; }

        const call = (...args) => secure(c.url, t.failed, ...args);

        const draw = (state, note) => {
            let current = state.providers.find((p) => p.name === state.provider);
            const provider = el('select', { id: 'da-provider', disabled: state.providerFixed }, state.providers.map((p) => el('option', { value: p.name, selected: p.name === state.provider }, p.label)));
            const model = el('input', { id: 'da-model', type: 'text', list: 'da-models', autocomplete: 'off', spellcheck: 'false', disabled: state.modelFixed });
            const models = el('datalist', { id: 'da-models' });
            // Never filled in by us; "new-password" keeps browsers from storing or suggesting it.
            const key = el('input', { id: 'da-key', type: 'password', autocomplete: 'new-password', spellcheck: 'false' });
            const keyInfo = el('p', { class: 'da-hint' });
            const remove = el('button', { type: 'button', class: 'da-btn' }, t.remove);
            const save = el('button', { type: 'button', class: 'da-btn da-primary' }, t.save);
            const result = el('p', { class: 'da-result', role: 'status' });
            const tell = (text, ok) => { result.textContent = text || ''; result.className = 'da-result ' + (ok ? 'da-good' : 'da-bad'); };

            const fill = () => {
                current = state.providers.find((p) => p.name === provider.value);
                model.value = current.model || '';
                models.replaceChildren(...current.models.map((m) => el('option', { value: m })));
                key.value = '';
                key.hidden = current.key === 'env';
                remove.hidden = current.key !== 'saved';
                keyInfo.replaceChildren(t[current.key] + ' ', current.site && current.key !== 'env' ? el('a', { href: current.site, target: '_blank', rel: 'noopener noreferrer' }, t.get) : '');
            };
            const work = async (what) => {
                save.disabled = remove.disabled = true;
                try { await what(); } catch (e) { tell(e && e.message ? e.message : ''); }
                save.disabled = remove.disabled = false;
            };
            provider.addEventListener('change', () => { fill(); tell(''); });
            save.addEventListener('click', () => work(async () => {
                const secret = key.value.trim();
                const answer = await (async () => {
                    tell(t.busy, true);
                    return call('POST', '', { provider: provider.value, model: model.value.trim() || null, key: secret || null });
                })();
                draw(answer.state, answer.message);
            }));
            remove.addEventListener('click', () => work(async () => {
                if (confirm(t.confirm)) draw(await call('DELETE', '/' + provider.value));
            }));
            [model, key].forEach((i) => i.addEventListener('keydown', (e) => e.stopPropagation()));

            root.replaceChildren(
                el('label', { for: 'da-provider' }, t.provider), provider,
                el('label', { for: 'da-model' }, t.model), model, models, state.modelFixed ? el('p', { class: 'da-hint' }, t.fixed) : '',
                el('label', { for: 'da-key' }, t.key), key, keyInfo,
                el('div', { class: 'da-actions' }, save, remove), result);
            fill();
            if (note) tell(note, true);
        };
        fetch(c.url, { headers: headers() }).then((r) => (r.ok ? r.json() : Promise.reject())).then((state) => draw(state)).catch(() => root.append(t.failed));
    }

    /** Sends something to a settings route, after the password was confirmed. */
    async function secure(base, failed, method, path, body) {
        await window.__STATAMIC__.core.requireElevatedSession();
        const r = await fetch(base + path, { method, headers: { ...headers(), 'Content-Type': 'application/json' }, body: body && JSON.stringify(body) });
        const data = await r.json().catch(() => ({}));
        if (!r.ok) throw new Error((data.errors && Object.values(data.errors)[0][0]) || data.message || failed);
        return data;
    }

    function chatAppsForm(root) {
        const c = Statamic.$config.get('deviumAssistantChatApps'), t = c.text;
        if (!c.url) { root.append(el('p', {}, t.super)); return; }

        const block = (state, note) => {
            const { app } = state, busy = [];
            const node = el('section', { class: 'da-app' });
            const result = el('p', { class: 'da-result ' + (note ? 'da-good' : ''), role: 'status' }, note || '');
            const tell = (text, ok) => { result.textContent = text || ''; result.className = 'da-result ' + (ok ? 'da-good' : 'da-bad'); };
            const field = (name, label) => {
                const input = el('input', { id: `da-${app}-${name}`, type: 'password', autocomplete: 'new-password', spellcheck: 'false', 'data-name': name });
                input.addEventListener('keydown', (e) => e.stopPropagation());
                return [el('label', { for: input.id }, label), input];
            };
            const work = (what) => async () => {
                busy.forEach((b) => { b.disabled = true; });
                try { await what(); } catch (e) { tell(e && e.message ? e.message : ''); }
                busy.forEach((b) => { b.disabled = false; });
            };
            const redraw = (data, message) => node.replaceWith(block(data.apps.find((a) => a.app === app), message));

            const connect = el('button', { type: 'button', class: 'da-btn da-primary', onclick: work(async () => {
                const body = {};
                node.querySelectorAll('input').forEach((i) => { if (i.value.trim()) body[i.dataset.name] = i.value.trim(); });
                tell(t.busy, true);
                const answer = await secure(c.url, t.failed, 'POST', '/' + app, body);
                redraw(answer.state, answer.message);
            }) }, state.status === 'none' ? t.connect : t.again);
            const disconnect = state.status === 'saved' ? el('button', { type: 'button', class: 'da-btn', onclick: work(async () => {
                if (confirm(t.confirm)) redraw(await secure(c.url, t.failed, 'DELETE', '/' + app));
            }) }, t.disconnect) : null;
            busy.push(connect, ...(disconnect ? [disconnect] : []));

            const help = app === 'telegram' ? ['https://t.me/BotFather', t.botfather] : [state.create, t.create];
            node.append(
                el('header', {}, el('strong', {}, t[app]), el('span', { class: 'da-badge' + (state.status === 'none' ? '' : ' da-on') }, t[state.status] + (state.name ? ' · ' + (app === 'telegram' ? '@' : '') + state.name : ''))),
                ...(!state.public ? [el('p', { class: 'da-hint' }, t.not_public)] : [
                    state.status === 'none' ? el('ol', {}, t[app + '_steps'].map((s) => el('li', {}, s))) : null,
                    state.status === 'none' && help[0] ? el('a', { class: 'da-btn', href: help[0], target: '_blank', rel: 'noopener noreferrer' }, help[1]) : null,
                    ...(state.status === 'env' ? [] : [...field('token', t['token_' + app]), ...(app === 'slack' ? field('signing_secret', t.secret_slack) : [])]),
                    state.status === 'saved' ? el('p', { class: 'da-hint' }, t.keep) : null,
                    el('div', { class: 'da-actions' }, connect, disconnect || ''),
                ].filter(Boolean)), result);
            return node;
        };
        fetch(c.url, { headers: headers() }).then((r) => (r.ok ? r.json() : Promise.reject())).then((s) => root.replaceChildren(...s.apps.map((a) => block(a)))).catch(() => root.append(t.failed));
    }

    function registerFieldtype(name, form) {
        const { h, onMounted, ref } = window.Vue;
        Statamic.$components.register(name + '-fieldtype', {
            inheritAttrs: false,
            setup() {
                const root = ref(null);
                onMounted(() => form(root.value));
                return () => h('div', { ref: root, class: 'da da-connection' });
            },
        });
    }

    Statamic.booting(() => {
        if (Statamic.$config.get('deviumAssistantConnection')) {
            registerFieldtype('devium_assistant_connection', connectionForm);
            registerFieldtype('devium_assistant_chat_apps', chatAppsForm);
        }
        cfg = Statamic.$config.get('deviumAssistant');
        if (!cfg) return;
        T = cfg.text;
        registerPage();
    });
    Statamic.booted(() => { if (cfg) bubble(); });
})();
