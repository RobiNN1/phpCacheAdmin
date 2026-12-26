/* global echarts */

const ajax = (endpoint, callback, data = null, send_json = true) => {
    let url = window.location.href;
    url += url.includes('?') ? '&' : '?';
    url += !url.includes('dashboard=') ? `dashboard=${document.body.dataset.dashboard}&` : '';

    const request = new XMLHttpRequest();
    request.open((data === null ? 'GET' : 'POST'), `${url}ajax&${endpoint}`, true);

    if (data !== null) {
        request.setRequestHeader('Content-type', 'application/x-www-form-urlencoded');
        const csrf_meta = document.querySelector('meta[name="csrf-token"]');
        const csrf_token = csrf_meta ? encodeURIComponent(csrf_meta.content) : '';

        if (send_json) {
            data = `${endpoint}=${encodeURIComponent(JSON.stringify(data))}&csrf_token=${csrf_token}`;
        } else {
            data = Object.keys(data).map(key => encodeURIComponent(key) + '=' + encodeURIComponent(data[key])).join('&');
            data += `&csrf_token=${csrf_token}`;
        }
    }

    request.onload = () => callback(request);
    request.send(data);
};

const ajax_ok = (request) => request.status >= 200 && request.status < 400;

const parse_json = (request) => {
    try {
        return JSON.parse(request.response);
    } catch {
        return null;
    }
};

const set_alerts = (html) => {
    document.getElementById('alerts').innerHTML = html;
};

// Shows the reply to delete. False when it was refused, e.g. after the session expired, the keys then have to stay in the list.
const delete_ok = (request) => {
    const ok = ajax_ok(request);
    set_alerts(ok || request.status === 403 ? request.response : `Server responded with status ${request.status}`);

    return ok;
};

document.addEventListener('click', (e) => {
    const dismiss = e.target.closest('[data-alert-dismiss]');

    if (dismiss) {
        const alert = dismiss.parentElement;
        alert.classList.add('opacity-0');
        setTimeout(() => alert.remove(), 200);
        return;
    }

    const confirmable = e.target.closest('[data-confirm]');

    if (confirmable && !confirm(confirmable.dataset.confirm)) {
        e.preventDefault();
    }
});

const query_params = (params) => {
    const url = new URL(location.href);
    const search_params = new URLSearchParams(url.search);

    if (typeof params === 'object') {
        Object.entries(params).forEach(([key, value]) => {
            if (value === null) {
                search_params.delete(key);
            } else {
                search_params.set(key, String(value));
            }
        });
    }

    url.search = search_params.toString();
    location.href = url.toString();
};

const select_and_redirect = (id, param, reset = {}) => {
    const select = document.getElementById(id);

    if (select) {
        select.addEventListener('change', e => {
            query_params({[param]: e.target.value, ...reset});
        });
    }
};

function number_format(number, decimals = 0) {
    let parts = parseFloat(number).toFixed(decimals).split('.');
    parts[0] = parts[0].replace(/\B(?=(\d{3})+(?!\d))/g, thousandssep);
    return parts.join(decimalsep);
}

function format_bytes(bytes, decimals = 2) {
    if (bytes >= 1099511627776) {
        return number_format(bytes / 1099511627776, decimals) + 'TB';
    }

    if (bytes >= 1073741824) {
        return number_format(bytes / 1073741824, decimals) + 'GB';
    }

    if (bytes >= 1048576) {
        return number_format(bytes / 1048576, decimals) + 'MB';
    }

    if (bytes >= 1024) {
        return number_format(bytes / 1024, decimals) + 'KB';
    }

    return number_format(bytes, 0) + 'B';
}

// The same as Format::seconds() in PHP.
const format_duration = (seconds, units = 4) => {
    const parts = [];

    for (const [name, size] of [['day', 86400], ['hour', 3600], ['minute', 60], ['second', 1]]) {
        const value = Math.floor(seconds / size);
        seconds %= size;

        if (value > 0) {
            parts.push(`${value} ${name}${value === 1 ? '' : 's'}`);
        }
    }

    return parts.slice(0, units).join(' ');
};

const ttl_countdown = () => {
    const cells = document.querySelectorAll('[data-ttl]');

    if (cells.length === 0) {
        return;
    }

    const start = Date.now();

    setInterval(() => {
        const elapsed = Math.floor((Date.now() - start) / 1000);

        cells.forEach(cell => {
            const left = parseInt(cell.dataset.ttl, 10) - elapsed;
            cell.textContent = left > 0 ? format_duration(left, 1) : 'Expired';
            cell.title = left > 0 ? format_duration(left) : 'Expired';
        });
    }, 1000);
};

class TreeView {
    constructor(element) {
        this.element = element;
        this.is_expanded = false;
        this.expand_toggle = element.querySelector('.expand-toggle');

        // Folder state is stored per dashboard/server/database.
        const url_params = new URLSearchParams(window.location.search);
        this.storage_key = 'open_folders_' + [
            document.body.dataset.dashboard || '',
            url_params.get('server') || '0',
            url_params.get('db') || '0',
        ].join(':');

        this.expand_toggle.addEventListener('click', () => this.#toggle_all());
        this.element.addEventListener('click', e => this.#handle_toggle_click(e));

        this.#init_expand_state();
        this.update_counts();
    }

    #open_folders() {
        return JSON.parse(localStorage.getItem(this.storage_key) || '[]');
    }

    #save_open_folders(paths) {
        localStorage.setItem(this.storage_key, JSON.stringify(paths));
    }

    #toggle_all() {
        this.is_expanded = !this.is_expanded;
        this.expand_toggle.textContent = this.is_expanded ? 'Collapse all' : 'Expand all';

        const folders = this.element.querySelectorAll('.tree-toggle');
        folders.forEach(button => this.#toggle_folder(button, this.is_expanded));

        const paths = [...folders].map(f => f.dataset.path).filter(Boolean);
        this.#save_open_folders(this.is_expanded ? paths : []);
    }

    #toggle_folder(button, show = null) {
        const children = button.closest('div').parentElement.querySelector('.tree-children');
        if (!children) return false;

        const chevron = button.querySelector('svg');
        const will_show = show !== null ? show : children.classList.contains('hidden');

        children.classList.toggle('hidden', !will_show);
        chevron.style.transform = will_show ? 'rotate(90deg)' : '';

        return will_show;
    }

    #handle_toggle_click(e) {
        const toggle_btn = e.target.closest('.tree-toggle');
        if (!toggle_btn) {
            return;
        }

        e.preventDefault();
        e.stopPropagation();

        const is_open = this.#toggle_folder(toggle_btn);
        const path = toggle_btn.dataset.path;

        if (path) {
            const open_folders = this.#open_folders();

            if (is_open) {
                if (!open_folders.includes(path)) open_folders.push(path);
            } else {
                const index = open_folders.indexOf(path);
                if (index > -1) open_folders.splice(index, 1);
            }

            this.#save_open_folders(open_folders);
        }
    }

    #init_expand_state() {
        const open_folders = this.#open_folders();

        if (open_folders.length > 0) {
            this.is_expanded = true;
            this.expand_toggle.textContent = 'Collapse all';
        }

        open_folders.forEach(path => {
            const button = this.element.querySelector(`.tree-toggle[data-path="${CSS.escape(path)}"]`);
            if (button) this.#toggle_folder(button, true);
        });
    }

    update_counts() {
        this.element.querySelectorAll('.tree-toggle').forEach(folder => {
            const children_wrapper = folder.closest('.tree-group').querySelector('.tree-children');

            if (children_wrapper) {
                const total_items = children_wrapper.querySelectorAll('.keywrapper').length;
                let total_bytes = 0;
                children_wrapper.querySelectorAll('.file-size').forEach(el => {
                    total_bytes += parseFloat(el.getAttribute('data-bytes')) || 0;
                });

                const items_count_span = folder.parentElement.querySelector('.items-count');
                if (items_count_span) {
                    items_count_span.textContent = `(${total_items} items, ${format_bytes(total_bytes)})`;
                }
            }
        });
    }
}

class KeyList {
    constructor(tree_view = null) {
        this.tree_view = tree_view;
        this.keys = document.querySelectorAll('[data-key]');
        this.delete_selected = document.getElementById('delete_selected');

        this.#init_delete_selected();
        this.#init_key_rows();
        this.#init_delete_all();
        this.#init_check_all();
        this.#init_shift_select();
        this.#init_search();
        this.#init_sorting();
    }

    #remove_key_element(element) {
        if (this.tree_view) {
            element.closest('.keywrapper').remove();
        } else {
            element.remove();
        }
    }

    #update_counters(removed) {
        const total = document.querySelector('[data-shown-total]');
        const to = document.querySelector('[data-shown-to]');
        const from = document.querySelector('[data-shown-from]');

        [total, to].forEach(el => {
            if (el) {
                const value = parseInt(el.textContent.replace(/\D/g, ''), 10) - removed;
                el.textContent = number_format(Math.max(0, value));
            }
        });

        const left = document.querySelectorAll('[data-key]').length;

        if (from && left === 0) {
            from.textContent = '0';
        }

        const no_keys = document.getElementById('table-no-keys');

        if (no_keys !== null) {
            no_keys.classList.toggle('hidden', left > 0);
        }
    }

    #init_delete_selected() {
        if (!this.delete_selected) {
            return;
        }

        this.delete_selected.disabled = true;

        this.delete_selected.addEventListener('click', () => {
            if (!window.confirm('Are you sure you want to remove selected items?')) {
                return;
            }

            const selected = [...document.querySelectorAll('.check-key:checked')].map(checkbox => checkbox.parentElement.parentElement);

            this.delete_selected.disabled = true;

            ajax('delete', (request) => {
                if (!delete_ok(request)) {
                    this.delete_selected.disabled = false;
                    return;
                }

                selected.forEach(element => this.#remove_key_element(element));
                this.tree_view?.update_counts();
                this.#update_counters(selected.length);
            }, selected.map(element => element.dataset.key));
        });
    }

    #init_key_rows() {
        this.keys.forEach(key => {
            const check_key = key.querySelector('.check-key');
            if (check_key && this.delete_selected) {
                check_key.addEventListener('change', () => {
                    this.delete_selected.disabled = document.querySelectorAll('.check-key:checked').length < 1;
                });
            }

            const delete_key = key.querySelector('.delete-key');
            if (delete_key) {
                delete_key.addEventListener('click', () => {
                    if (!window.confirm('Are you sure you want to remove this item?')) {
                        return;
                    }

                    ajax('delete', (request) => {
                        if (delete_ok(request)) {
                            this.#remove_key_element(key);
                            this.tree_view?.update_counts();
                            this.#update_counters(1);
                        }
                    }, key.dataset.key);
                });
            }
        });
    }

    #init_delete_all() {
        const delete_all = document.getElementById('delete_all');
        if (!delete_all) {
            return;
        }

        const form = document.getElementById('delete_all_form');
        const name = document.getElementById('delete_all_name');
        const confirm_button = document.getElementById('delete_all_confirm');

        // The modal opens by itself (data-modal-target), the name has to be typed again each time.
        delete_all.addEventListener('click', () => {
            name.value = '';
            confirm_button.disabled = true;
            setTimeout(() => name.focus(), 50);
        });

        name.addEventListener('input', () => {
            confirm_button.disabled = name.value.trim() !== name.dataset.expected;
        });

        form.addEventListener('submit', (e) => {
            e.preventDefault();

            if (confirm_button.disabled) {
                return;
            }

            confirm_button.disabled = true;

            ajax('deleteall', (request) => {
                form.querySelector('[data-modal-dismiss]').click();

                if (delete_ok(request)) {
                    if (this.tree_view) {
                        document.querySelector('.tree-content').remove();
                    } else {
                        this.keys.forEach(key => {
                            key.remove();
                        });
                    }

                    document.querySelector('.namespaceview')?.remove();
                    document.getElementById('table-no-keys').classList.remove('hidden');
                }
            }, {});
        });
    }

    // Check all keys in a table or a tree view group.
    #init_check_all() {
        document.addEventListener('change', (e) => {
            if (!e.target.matches('input[type="checkbox"].check-all')) {
                return;
            }

            let scope;

            if (e.target.closest('.tree-group')) {
                const tree_group = e.target.closest('.tree-group');
                const children = tree_group.querySelector(':scope > .tree-children');
                scope = children || tree_group;
            } else {
                scope = e.target.closest('table') || e.target.closest('.treeview');
            }

            if (!scope) {
                return;
            }

            scope.querySelectorAll('input[type="checkbox"]:not(.check-all)').forEach(cb => {
                cb.checked = e.target.checked;
                cb.dispatchEvent(new Event('change', {bubbles: true}));
            });
        });
    }

    // Shift-click multi-select.
    #init_shift_select() {
        let last_checked = null;

        document.addEventListener('click', (e) => {
            if (!e.target.matches('input[type="checkbox"]') || e.target.classList.contains('check-all')) {
                return;
            }

            const tree = e.target.closest('.treeview');
            const table = e.target.closest('table');
            let checkboxes;

            if (tree) {
                checkboxes = Array.from(tree.querySelectorAll('.keywrapper input[type="checkbox"]:not(.check-all)'));
            } else if (table) {
                checkboxes = Array.from(table.querySelectorAll('input[type="checkbox"]:not(.check-all)'));
            } else {
                return;
            }

            if (e.shiftKey && last_checked) {
                const start = checkboxes.indexOf(last_checked);
                const end = checkboxes.indexOf(e.target);

                if (start !== -1 && end !== -1) {
                    for (let i = Math.min(start, end); i <= Math.max(start, end); i++) {
                        checkboxes[i].checked = e.target.checked;
                        checkboxes[i].dispatchEvent(new Event('change', {bubbles: true}));
                    }
                }
            }

            last_checked = e.target;
        });
    }

    #init_search() {
        const search_form = document.getElementById('search_form');
        if (!search_form) {
            return;
        }

        const submit_search = document.getElementById('submit_search');
        submit_search.addEventListener('click', () => {
            query_params({p: null, s: document.getElementById('search_key').value || null});
        });

        document.getElementById('search_key').addEventListener('keypress', e => {
            if (e.key === 'Enter') {
                submit_search.click();
            }
        });
    }

    #init_sorting() {
        document.querySelectorAll('[data-sortcol]').forEach(element => {
            element.addEventListener('click', () => {
                const sort_col = element.getAttribute('data-sortcol');
                const search_params = new URLSearchParams(window.location.search);
                const current_sort_dir = search_params.get('sortcol') === sort_col ? search_params.get('sortdir') || 'none' : 'none';

                const sort_dir_cycle = ['none', 'asc', 'desc'];
                const current_index = sort_dir_cycle.indexOf(current_sort_dir);
                const new_sort_dir = sort_dir_cycle[(current_index + 1) % sort_dir_cycle.length];
                element.setAttribute('data-sortdir', new_sort_dir);

                if (new_sort_dir === 'none') {
                    query_params({sortdir: null, sortcol: null});
                } else {
                    query_params({sortdir: new_sort_dir, sortcol: sort_col});
                }
            });
        });
    }
}

class Panels {
    constructor(refresh_interval) {
        this.refresh();
        setInterval(() => this.refresh(), refresh_interval);
    }

    refresh() {
        ajax('panels', (request) => {
            const data = ajax_ok(request) ? parse_json(request) : null;

            if (data === null) {
                console.error('Error fetching panel data.');
                return;
            }

            for (const section_key in data) {
                const panel_element = document.getElementById(section_key + '_panel');

                if (panel_element) {
                    const section_data = data[section_key];
                    for (const item_key in section_data) {
                        this.#update_panel(panel_element, item_key, section_data[item_key]);
                    }
                }
            }
        });
    }

    #update_panel(panel_element, key, value) {
        const element = panel_element.querySelector(`[data-value="${key}"]`);

        if (!element) return;

        if (Array.isArray(value)) {
            element.textContent = value[0];
            const progress_element = panel_element.querySelector(`[data-progress="${key}"]`);
            if (progress_element) {
                this.#update_progress_bar(progress_element, value[1]);
            }
        } else {
            element.textContent = value;
        }
    }

    #update_progress_bar(progress_element, percentage) {
        let color_class;

        if (progress_element.dataset.type === 'higher') {
            if (percentage >= 80) {
                color_class = 'bg-green-600';
            } else if (percentage >= 50) {
                color_class = 'bg-orange-600';
            } else {
                color_class = 'bg-red-600';
            }
        } else {
            if (percentage <= 50) {
                color_class = 'bg-green-600';
            } else if (percentage <= 80) {
                color_class = 'bg-orange-600';
            } else {
                color_class = 'bg-red-600';
            }
        }

        progress_element.classList.remove('bg-red-600', 'bg-orange-600', 'bg-green-600');
        progress_element.classList.add(color_class);
        progress_element.style.width = percentage + '%';
    }
}

class ThemeSwitcher {
    constructor() {
        if (!('theme' in localStorage)) {
            localStorage.theme = 'system';
        }

        this.update();
        this.#init_buttons();

        window.matchMedia('(prefers-color-scheme: dark)').addEventListener('change', () => {
            if (localStorage.getItem('theme') === 'system') {
                this.update();
            }
        });
    }

    update() {
        const theme = localStorage.getItem('theme');
        let current_theme = theme;

        document.documentElement.classList.add('no-transitions');
        requestAnimationFrame(() => requestAnimationFrame(() => document.documentElement.classList.remove('no-transitions')));

        if (theme === 'system') {
            current_theme = window.matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light';
            document.documentElement.setAttribute('color-theme', 'system');
        } else {
            document.documentElement.setAttribute('color-theme', theme);
        }

        document.documentElement.classList.toggle('dark', current_theme === 'dark');

        const theme_colors = {light: '#fff', dark: '#1f2937'};
        const theme_color_meta = document.querySelector("meta[name='theme-color']");
        if (theme_color_meta) {
            theme_color_meta.content = theme_colors[current_theme];
        }
    }

    #init_buttons() {
        const theme_switchers = document.querySelectorAll('[data-theme]');

        theme_switchers.forEach(button => {
            const theme = button.getAttribute('data-theme');

            button.addEventListener('click', () => {
                localStorage.setItem('theme', theme);
                this.update();
                theme_switchers.forEach(btn => btn.classList.remove('active'));
                button.classList.add('active');
            });

            if (theme === localStorage.getItem('theme')) {
                button.classList.add('active');
            }
        });
    }
}

class Modal {
    static #open_count = 0;

    static #lock_body_scroll() {
        if (Modal.#open_count === 0) {
            const scrollbar_width = window.innerWidth - document.documentElement.clientWidth;
            if (scrollbar_width > 0) {
                document.body.style.paddingRight = scrollbar_width + 'px';
            }
            document.body.classList.add('overflow-hidden');
        }
        Modal.#open_count++;
    }

    static #unlock_body_scroll() {
        Modal.#open_count = Math.max(0, Modal.#open_count - 1);
        if (Modal.#open_count === 0) {
            document.body.classList.remove('overflow-hidden');
            document.body.style.paddingRight = '';
        }
    }

    constructor(element) {
        this.element = element;
        this.is_open = false;
        this.open_buttons = document.querySelectorAll(`[data-modal-target='#${element.id}']`);
        this.close_buttons = element.querySelectorAll('[data-modal-dismiss]');
        this.backdrop = element.querySelector('.modal-backdrop');

        this.open_buttons.forEach(btn => {
            btn.addEventListener('click', () => this.open());
        });

        this.close_buttons.forEach(btn => {
            btn.addEventListener('click', () => this.close());
        });

        this.backdrop.addEventListener('click', (event) => {
            if (event.target === this.backdrop) this.close();
        });
    }

    open() {
        if (this.is_open) {
            return;
        }

        this.is_open = true;
        this.previously_focused = document.activeElement;
        this.element.classList.remove('pointer-events-none', 'opacity-0');
        this.element.removeAttribute('inert');
        this.element.removeAttribute('aria-hidden');
        Modal.#lock_body_scroll();
        document.addEventListener('keydown', this.escapeHandler);

        const focusable = this.element.querySelector(
            'a[href], button:not([disabled]), input:not([disabled]), select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"])'
        );
        (focusable ?? this.element).focus();
    }

    close() {
        if (!this.is_open) {
            return;
        }

        this.is_open = false;
        this.element.classList.add('pointer-events-none', 'opacity-0');
        this.element.setAttribute('inert', '');
        this.element.setAttribute('aria-hidden', 'true');
        Modal.#unlock_body_scroll();
        document.removeEventListener('keydown', this.escapeHandler);

        if (this.previously_focused instanceof HTMLElement) {
            this.previously_focused.focus();
        }

        this.element.dispatchEvent(new CustomEvent('modal:close'));
    }

    escapeHandler = (event) => {
        if (event.key === 'Escape') this.close();
    };
}

/**
 * Notice that no authentication is configured, closing it hides the modal for a month.
 */
const auth_warning = (modal) => {
    const storage_key = 'pca_auth_warning_hidden_until';
    const hide_for = 30 * 24 * 60 * 60 * 1000;

    if (Number(localStorage.getItem(storage_key)) > Date.now()) {
        return;
    }

    modal.open();
    modal.element.addEventListener('modal:close', () => {
        localStorage.setItem(storage_key, String(Date.now() + hide_for));
    }, {once: true});
};

/**
 * The reply of the auth setup endpoint.
 *
 * @typedef {Object} AuthSetupResponse
 * @property {string} [error]
 * @property {string} [snippet] The config.php line to add by hand when the file is not writable.
 * @property {string} [message]
 */

/**
 * Sets the first user from the notice, then reloads the page.
 */
const auth_setup = () => {
    const form = document.getElementById('auth_setup_form');

    if (form === null) {
        return;
    }

    const result = document.getElementById('auth_setup_result');
    const button = document.getElementById('save_auth_user');

    const show = (message, snippet = null, error = true) => {
        result.textContent = message;
        result.className = `mt-3 text-sm ${error ? 'text-red-600 dark:text-red-400' : 'text-green-600 dark:text-green-400'}`;

        if (snippet) {
            const pre = document.createElement('pre');
            pre.className = 'overflow-x-auto p-3 mt-2 text-xs text-gray-700 whitespace-pre-wrap bg-gray-50 rounded border border-gray-200 dark:text-gray-300 dark:bg-white/5 dark:border-gray-700';
            pre.textContent = snippet;
            result.append(pre);
        }
    };

    form.addEventListener('submit', (event) => {
        event.preventDefault();
        button.disabled = true;
        result.textContent = '';
        result.className = 'hidden';

        ajax('authsetup', request => {
            /** @type {AuthSetupResponse|null} */
            const data = ajax_ok(request) ? parse_json(request) : null;

            if (data === null) {
                button.disabled = false;
                show(`Server responded with status ${request.status}`);
                return;
            }

            if (data.error) {
                button.disabled = false;
                show(data.error, data.snippet);
                return;
            }

            show(data.message, null, false);
            setTimeout(() => window.location.reload(), 1500);
        }, {
            authuser: form.authuser.value,
            authpassword: form.authpassword.value,
            authpassword2: form.authpassword2.value,
        }, false);
    });
};

/**
 * View key in a modal: loads the key detail over ajax and handles navigation inside the modal.
 */
class ViewKeyModal {
    static instance = null;

    constructor(modal) {
        this.modal = modal;
        this.content = document.getElementById('view-key-modal-content');
        this.title = document.getElementById('view-key-modal-title');
        this.loading_template = document.getElementById('view-key-loading');
        this.error_template = document.getElementById('view-key-error');
        this.current_url = null;

        // Links inside the modal are loaded via ajax instead of navigating away.
        this.content.addEventListener('click', (e) => {
            const link = e.target.closest('a[href]');
            if (!link) {
                return;
            }

            const params = new URL(link.href, location.href).searchParams;

            if (params.get('view') === 'key' && !params.has('export')) {
                e.preventDefault();
                this.load(link.getAttribute('href'));
            }
        });

        this.content.addEventListener('change', (e) => {
            if (e.target.id === 'per_page' && this.current_url) {
                const url = new URL(this.current_url, location.href);
                url.searchParams.set('pp', e.target.value);
                url.searchParams.delete('p');
                this.load(url.search);
            }
        });

        document.addEventListener('click', (e) => {
            const link = e.target.closest('[data-view-key]');
            if (!link) {
                return;
            }

            e.preventDefault();
            this.load(link.getAttribute('href'));
        });

        ViewKeyModal.instance = this;
    }

    load(href) {
        this.current_url = href;
        this.title.textContent = '';
        this.content.innerHTML = this.loading_template.innerHTML;
        this.modal.open();

        fetch(href + (href.includes('?') ? '&' : '?') + 'ajax')
            .then(response => response.text())
            .then(html => {
                this.content.innerHTML = html;

                // Move the key name into the modal header.
                const name = this.content.querySelector('.view-key-name');
                if (name) {
                    this.title.textContent = name.textContent;
                    name.remove();
                }
            })
            .catch(() => {
                this.content.innerHTML = this.error_template.innerHTML;
            });
    }

    contains(element) {
        return this.content.contains(element);
    }
}

/**
 * Sub-item search in a key view, delegated so it also works in the modal.
 */
const submit_subsearch = () => {
    const form = document.getElementById('subsearch_form');
    const value = document.getElementById('subsearch_key').value;
    const modal = ViewKeyModal.instance;

    if (modal && modal.contains(form)) {
        modal.load(form.dataset.url + (value !== '' ? '&subsearch=' + encodeURIComponent(value) : ''));
    } else {
        query_params({p: null, subsearch: value || null});
    }
};

document.addEventListener('click', e => {
    if (e.target.closest('#submit_subsearch')) {
        submit_subsearch();
    }
});

document.addEventListener('keypress', e => {
    if (e.key === 'Enter' && e.target.id === 'subsearch_key') {
        e.preventDefault();
        submit_subsearch();
    }
});

/**
 * Charts, custom ECharts build: https://echarts.apache.org/en/builder/echarts.html?charts=line,treemap&components=gridSimple,title,legendScroll,tooltip&svg=true&api=true
 */
const chart_series_names = new WeakMap();

const chart = (instance, options, timestamps) => {
    const {title, tooltip = {}, legend, yAxis, series} = options;
    const names = series.map(s => s.name).join('\n');
    const same_series = chart_series_names.get(instance) === names;

    chart_series_names.set(instance, names);

    instance.setOption({
        backgroundColor: 'transparent',
        title: {text: title, left: 'left', padding: [0, 5, 5, 5]},
        tooltip: {trigger: 'axis', ...tooltip},
        legend: {data: legend, type: 'scroll', bottom: 0},
        xAxis: {type: 'category', boundaryGap: false, data: timestamps},
        yAxis: yAxis,
        series: series,
        grid: {left: 10, right: 10, top: 80, bottom: 60}
    }, same_series ? {} : {replaceMerge: ['series']});
};

const metric_tile = (id, value, note = ' ') => {
    const value_element = document.getElementById(`metric_${id}`);

    if (value_element === null) {
        return;
    }

    value_element.textContent = value;
    document.getElementById(`metric_${id}_note`).textContent = note;
};

/**
 * One stored metrics sample, as the metrics endpoint returns it.
 *
 * @typedef {Object} MetricsSample
 * @property {string} timestamp
 * @property {number} unix_timestamp
 * @property {Object<string, number>} [commands_stats] Redis only, cumulative calls per command.
 */
class Metrics {
    static #live_storage_key = 'metrics_live';

    constructor(render_charts, chart_config) {
        this.render_charts = render_charts;
        this.chart_config = chart_config;
        /** @type {MetricsSample[]} */
        this.data = [];
        this.live_timer = null;
        this.live = localStorage.getItem(Metrics.#live_storage_key) === 'true';

        this.#init_time_switcher();
        this.#init_live_switch();
        this.#init_resize_and_theme();
        this.#init_visibility();

        this.update();

        setInterval(() => this.update(), metrics_refresh_interval);
    }

    update() {
        this.#fetch({filter: metrics_active_filter}, (data) => {
            if (data === null || this.#unchanged(data)) {
                return;
            }

            this.data = data;
            this.#render();
        });
    }

    /**
     * The stored samples are never modified, so the same last one means the same data.
     *
     * @param {MetricsSample[]} data
     */
    #unchanged(data) {
        const last = (points) => points.length > 0 ? points[points.length - 1].unix_timestamp : 0;

        return data.length === this.data.length && last(data) === last(this.data);
    }

    #render() {
        this.render_charts(this.data);

        const sample_time = document.getElementById('metrics_sample_time');

        if (sample_time !== null && this.data.length > 0) {
            sample_time.textContent = this.data[this.data.length - 1].timestamp;
        }
    }

    #stop_live() {
        clearTimeout(this.live_timer);
        this.live_timer = null;
    }

    #live_sample() {
        clearTimeout(this.live_timer);

        const since = this.data.length > 0 ? this.data[this.data.length - 1].unix_timestamp : 0;

        this.#fetch({filter: metrics_active_filter, live: 1, since: since}, (data, bucket) => {
            if (!this.live) {
                return;
            }

            this.#append(data ?? [], bucket);

            if (!document.hidden) {
                this.live_timer = setTimeout(() => this.#live_sample(), live_refresh_interval);
            }
        });
    }

    #append(data, bucket) {
        let appended = false;

        for (const point of data) {
            const last = this.data[this.data.length - 1];

            if (last !== undefined && point.unix_timestamp <= last.unix_timestamp) {
                continue; // already on the chart
            }

            if (last !== undefined && Math.floor(point.unix_timestamp / bucket) === Math.floor(last.unix_timestamp / bucket)) {
                this.data[this.data.length - 1] = point;
            } else {
                this.data.push(point);
            }

            appended = true;
        }

        if (appended) {
            this.#render();
        }
    }

    #init_live_switch() {
        const button = document.getElementById('metrics_live');

        if (button === null) {
            return;
        }

        const set_state = () => button.setAttribute('aria-checked', this.live ? 'true' : 'false');

        set_state();

        if (this.live) {
            this.#live_sample();
        }

        button.addEventListener('click', () => {
            this.live = !this.live;
            localStorage.setItem(Metrics.#live_storage_key, this.live ? 'true' : 'false');
            set_state();

            if (this.live) {
                this.#live_sample();
            } else {
                this.#stop_live();
            }
        });
    }

    #init_visibility() {
        document.addEventListener('visibilitychange', () => {
            if (document.hidden) {
                this.#stop_live();
            } else if (this.live) {
                this.#live_sample();
            }
        });
    }

    #fetch(params, callback) {
        ajax('metrics', (request) => {
            if (ajax_ok(request)) {
                const content_type = request.getResponseHeader('content-type');
                const data = content_type && content_type.includes('application/json') ? parse_json(request) : null;

                if (data !== null) {
                    set_alerts('');
                    callback(data, Number(request.getResponseHeader('X-Metrics-Bucket')) || 1);

                    return;
                }

                set_alerts(request.responseText);
            } else {
                set_alerts(`Server responded with status ${request.status}`);
            }

            callback(null);
        }, params, false);
    }

    #init_time_switcher() {
        const time_buttons = document.querySelectorAll('[data-tab]');

        time_buttons.forEach(button => {
            button.addEventListener('click', () => {
                time_buttons.forEach(btn => btn.classList.remove('active'));
                button.classList.add('active');

                metrics_active_filter = button.dataset.tab;
                this.update();
            });
        });
    }

    #init_resize_and_theme() {
        window.addEventListener('resize', () => {
            for (const chart_instance of Object.values(this.chart_config)) {
                chart_instance.resize();
            }
        });

        // ECharts cannot change its theme in place, so the instances are recreated.
        const theme_observer = new MutationObserver((mutations_list) => {
            for (const mutation of mutations_list) {
                if (mutation.type === 'attributes' && mutation.attributeName === 'class') {
                    const theme = document.documentElement.classList.contains('dark') ? 'dark' : null;

                    for (const key of Object.keys(this.chart_config)) {
                        const chart_element = document.getElementById(`${key}_chart`);
                        const renderer = chart_element.querySelector('canvas') !== null ? 'canvas' : 'svg';

                        this.chart_config[key].dispose();
                        this.chart_config[key] = echarts.init(chart_element, theme, {renderer: renderer});
                    }

                    if (this.data.length > 0) {
                        this.#render();
                    }

                    break;
                }
            }
        });

        theme_observer.observe(document.documentElement, {attributes: true});
    }
}

/**
 * @typedef {Object} ConsoleCommand
 * @property {string} args
 * @property {string} summary
 */

class Console {
    constructor(options) {
        this.output = document.getElementById('console');
        this.input = document.getElementById('console_input');

        if (!this.output || !this.input) {
            return;
        }

        // Keep the input row as the last child so new output appears above it.
        this.input_row = document.getElementById('console_prompt_row');
        this.prompt = this.input_row.querySelector('span').textContent;

        this.hint_typed = document.getElementById('console_hint_typed');
        this.hint_text = document.getElementById('console_hint_text');

        this.history = [];
        this.history_index = 0; // points one past the last entry (i.e., the "new" line)

        /** @type {Object<string, ConsoleCommand>} */
        this.commands = {};
        this.command_names = [];

        this.tab_matches = [];
        this.tab_index = -1;
        this.tab_last = '';

        this.input.addEventListener('input', () => this.#update_hint());
        this.input.addEventListener('keydown', e => this.#handle_keydown(e));

        // Clicking anywhere in the terminal (but not to select text) focuses the input.
        this.output.addEventListener('click', () => {
            if ((window.getSelection() ?? '').toString() === '') {
                this.input.focus();
            }
        });

        document.getElementById('console_clear').addEventListener('click', () => {
            this.#clear_output();
            this.input.focus();
        });

        this.#load_history();
        this.#load_commands(options.commandsUrl);

        this.input.focus();
    }

    #scroll_bottom() {
        this.output.scrollTop = this.output.scrollHeight;
    }

    // Resolve the command being typed, preferring a two-word one (e.g., CONFIG GET, STATS ITEMS).
    #command_key(value) {
        const tokens = value.trimStart().split(/\s+/);
        const first = (tokens[0] || '').toUpperCase();

        if (tokens.length >= 2) {
            const two = first + ' ' + tokens[1].toUpperCase();

            if (this.commands[two]) {
                return two;
            }
        }

        return this.commands[first] ? first : null;
    }

    #update_hint() {
        const value = this.input.value;
        const key = value.trim() === '' ? null : this.#command_key(value);
        const args = key && this.commands[key] ? this.commands[key].args : null;

        this.hint_typed.textContent = value;
        this.hint_text.textContent = args ? (value.endsWith(' ') ? '' : ' ') + args : '';
    }

    #complete_command() {
        const value = this.input.value;

        if (value.includes(' ')) {
            return; // Only the command name is completed
        }

        if (this.tab_index === -1 || value !== this.tab_last) {
            const prefix = value.toUpperCase();
            this.tab_matches = this.command_names.filter(name => name.startsWith(prefix));
            this.tab_index = -1;
        }

        if (this.tab_matches.length === 0) {
            return;
        }

        this.tab_index = (this.tab_index + 1) % this.tab_matches.length;
        this.input.value = this.tab_matches[this.tab_index].toLowerCase();
        this.tab_last = this.input.value;
        this.#update_hint();
    }

    #append_line(command, result, is_error) {
        const line = document.getElementById('console_line').content.cloneNode(true);
        const [prompt_span, command_span] = line.querySelectorAll('.flex > span');
        const result_div = line.querySelector('div > div:last-child');

        prompt_span.textContent = this.prompt;
        command_span.textContent = command;

        if (result === '') {
            result_div.remove();
        } else {
            result_div.textContent = result;
            result_div.classList.add(...(is_error ? ['text-red-500', 'dark:text-red-400'] : ['text-gray-600', 'dark:text-gray-400']));
        }

        this.output.insertBefore(line, this.input_row);
        this.#scroll_bottom();
    }

    #append_tab_link(tab) {
        const wrapper = document.createElement('div');
        wrapper.className = 'console-entry mt-0.5';

        const link = document.createElement('a');
        link.href = tab.url;
        link.textContent = tab.label + ' →';
        link.className = 'font-semibold text-primary-500 dark:text-primary-400 hover:text-primary-700 dark:hover:text-primary-500';

        wrapper.appendChild(link);
        this.output.insertBefore(wrapper, this.input_row);
        this.#scroll_bottom();
    }

    #run(command) {
        this.input.value = '';
        this.#update_hint();
        this.input.disabled = true;

        ajax('console', (request) => {
            this.input.disabled = false;
            const data = ajax_ok(request) ? parse_json(request) : null;

            if (data === null) {
                this.#append_line(command, 'An error occurred while running the command.', true);
            } else if (data.error) {
                this.#append_line(command, '(error) ' + data.error, true);
            } else {
                this.#append_line(command, data.output ?? '', false);
            }

            if (data && data.tab) {
                this.#append_tab_link(data.tab);
            }

            this.input.focus();
        }, {command: command}, false);
    }

    #clear_output() {
        this.output.querySelectorAll('.console-entry').forEach(el => el.remove());
        document.getElementById('console_welcome')?.remove();
    }

    #handle_keydown(e) {
        if (e.key === 'Enter') {
            const command = this.input.value.trim();

            if (command === '') {
                return;
            }

            this.history.push(command);
            this.history_index = this.history.length;

            if (command.toLowerCase() === 'clear') {
                this.#clear_output();
                this.input.value = '';
                this.#update_hint();
                return;
            }

            this.#run(command);
        } else if (e.key === 'Tab') {
            e.preventDefault();
            this.#complete_command();
        } else if (e.key === 'ArrowUp') {
            if (this.history_index > 0) {
                this.history_index--;
                this.input.value = this.history[this.history_index];
                this.#update_hint();
                e.preventDefault();
            }
        } else if (e.key === 'ArrowDown') {
            if (this.history_index < this.history.length - 1) {
                this.history_index++;
                this.input.value = this.history[this.history_index];
            } else {
                this.history_index = this.history.length;
                this.input.value = '';
            }
            this.#update_hint();
            e.preventDefault();
        }
    }

    #load_history() {
        ajax('console&history', (request) => {
            const data = ajax_ok(request) ? parse_json(request) : null;

            if (data && Array.isArray(data.history)) {
                this.history.push(...data.history);
                this.history_index = this.history.length;
            }
        }, {});
    }

    #load_commands(url) {
        fetch(url)
            .then(response => response.ok ? response.json() : {})
            .then(data => {
                this.commands = data || {};
                this.command_names = Object.keys(this.commands).filter(name => !name.includes(' '));
                this.#update_hint();
            })
            .catch(() => {
            });
    }
}

/**
 * Main tabs - the tabs that do not fit are moved into the "More" dropdown
 */
class TabsOverflow {
    constructor(nav) {
        this.nav = nav;
        this.items = [...nav.querySelectorAll(':scope > [data-tabs-item]')];
        this.more = nav.querySelector(':scope > [data-tabs-more]');
        this.toggle = this.more.querySelector('[data-tabs-more-toggle]');
        this.menu = this.more.querySelector('[data-tabs-more-menu]');
        this.menu_items = [...this.menu.querySelectorAll('[data-tabs-more-item]')];

        this.nav.style.overflow = 'visible';

        this.toggle.addEventListener('click', () => this.set_open(this.menu.hidden));

        document.addEventListener('click', e => {
            if (!this.menu.hidden && !this.more.contains(e.target)) {
                this.set_open(false);
            }
        });

        document.addEventListener('keydown', e => {
            if (e.key === 'Escape' && !this.menu.hidden) {
                this.set_open(false);
                this.toggle.focus();
            }
        });

        new ResizeObserver(() => this.layout()).observe(this.nav);
        document.fonts?.ready.then(() => this.layout());
    }

    set_open(open) {
        this.menu.hidden = !open;
        this.toggle.setAttribute('aria-expanded', String(open));
    }

    fits() {
        return this.nav.scrollWidth <= this.nav.clientWidth;
    }

    layout() {
        this.items.forEach(item => item.hidden = false);
        this.more.hidden = true;

        if (!this.fits()) {
            this.more.hidden = false;

            for (let i = this.items.length - 1; i >= 0 && !this.fits(); i--) {
                this.items[i].hidden = true;
            }
        }

        let active_hidden = false;

        this.menu_items.forEach((link, i) => {
            link.hidden = !this.items[i].hidden;
            active_hidden ||= link.hidden === false && link.classList.contains('active');
        });

        this.toggle.classList.toggle('active', active_hidden);

        if (this.more.hidden) {
            this.set_open(false);
        }
    }
}

/**
 * Settings modal: tabs, server rows and saving over ajax, untouched passwords are sent as null.
 */
class SettingsForm {
    constructor(form) {
        this.form = form;
        this.result = document.getElementById('settings_result');
        this.save_button = document.getElementById('settings_save');
        this.new_rows = 0;

        form.addEventListener('click', e => {
            const tab = e.target.closest('[data-settings-tab]');
            const add = e.target.closest('[data-server-add]');
            const remove = e.target.closest('[data-server-remove]');
            const test = e.target.closest('[data-server-test]');

            if (tab) {
                this.show_tab(tab.dataset.settingsTab);
            } else if (add) {
                this.add_server(add.dataset.serverAdd);
            } else if (remove) {
                remove.closest('[data-server]').remove();
            } else if (test) {
                this.test_server(test.closest('[data-server]'));
            }
        });

        form.addEventListener('input', e => {
            if (e.target.matches('[data-secret]')) {
                e.target.dataset.dirty = '1';
            }

            const test_result = e.target.closest('[data-server]')?.querySelector('[data-server-test-result]');

            if (test_result) {
                test_result.hidden = true;
            }

            if (e.target.matches('[data-field="name"], [data-field="host"], [data-field="url"], [data-field="path"]')) {
                this.update_title(e.target.closest('[data-server]'));
            }
        });

        form.addEventListener('submit', e => {
            e.preventDefault();

            if (this.save_button) {
                this.save();
            }
        });
    }

    show_tab(name) {
        this.form.querySelectorAll('[data-settings-tab]').forEach(tab => tab.classList.toggle('active', tab.dataset.settingsTab === name));
        this.form.querySelectorAll('[data-settings-panel]').forEach(panel => panel.hidden = panel.dataset.settingsPanel !== name);
    }

    add_server(list) {
        const template = this.form.querySelector(`[data-server-template="${list}"]`);
        const id = `new${this.new_rows++}`;
        const html = template.innerHTML.replaceAll('__new__', id);
        const container = this.form.querySelector(`[data-server-list="${list}"]`);

        container.insertAdjacentHTML('beforeend', html);

        const row = container.lastElementChild;
        row.dataset.index = '';
        row.querySelector('[data-field]')?.focus();
    }

    update_title(row) {
        const value = field => row.querySelector(`[data-field="${field}"]`)?.value.trim() ?? '';
        row.querySelector('[data-server-title]').textContent = value('name') || value('host') || value('url') || value('path') || 'New server';
    }

    collect() {
        const value = el => el.type === 'checkbox' ? el.checked : el.value;
        const data = {lists: {}};

        this.form.querySelectorAll('[data-group]').forEach(el => {
            if (!el.disabled) {
                (data[el.dataset.group] ??= {})[el.dataset.key] = value(el);
            }
        });

        this.form.querySelectorAll('[data-server-list]').forEach(list => {
            if (list.dataset.locked !== undefined) {
                return;
            }

            data.lists[list.dataset.serverList] = [...list.querySelectorAll(':scope > [data-server]')].map(row => this.server_data(row));
        });

        return data;
    }

    server_data(row) {
        const server = {_index: row.dataset.index === '' ? null : Number(row.dataset.index)};

        row.querySelectorAll('[data-field]').forEach(el => {
            const value = el.type === 'checkbox' ? el.checked : el.value;
            server[el.dataset.field] = el.dataset.secret !== undefined && el.dataset.dirty !== '1' ? null : value;
        });

        return server;
    }

    show(messages, error) {
        SettingsForm.messages(this.result, messages, error ? 'error' : 'ok', 'w-full text-sm');
    }

    static messages(element, messages, state, base = 'mb-3 text-sm wrap-break-word') {
        const colors = {
            ok: 'text-green-600 dark:text-green-400',
            error: 'text-red-600 dark:text-red-400',
            pending: 'text-gray-500 dark:text-gray-400',
        };

        element.replaceChildren(...messages.map(message => {
            const line = document.createElement('p');
            line.textContent = message;
            return line;
        }));
        element.className = `${base} ${colors[state]}`;
        element.hidden = false;
    }

    test_server(row) {
        const button = row.querySelector('[data-server-test]');
        const result = row.querySelector('[data-server-test-result]');
        const list = row.closest('[data-server-list]').dataset.serverList;

        button.disabled = true;
        SettingsForm.messages(result, ['Connecting…'], 'pending');

        ajax('settings&test', request => {
            button.disabled = false;

            if (!row.isConnected) {
                return;
            }

            const data = ajax_ok(request) ? parse_json(request) : null;

            if (data === null) {
                SettingsForm.messages(result, [`Server responded with status ${request.status}`], 'error');
            } else if (data.errors) {
                SettingsForm.messages(result, data.errors, 'error');
            } else {
                SettingsForm.messages(result, [data.message], 'ok');
            }
        }, {settings: JSON.stringify({list, server: this.server_data(row)})}, false);
    }

    save() {
        this.save_button.disabled = true;

        ajax('settings', request => {
            const data = ajax_ok(request) ? parse_json(request) : null;

            if (data === null) {
                this.save_button.disabled = false;
                this.show([`Server responded with status ${request.status}`], true);
                return;
            }

            if (data.errors) {
                this.save_button.disabled = false;
                this.show(data.errors, true);
                return;
            }

            this.show([data.message], false);
            setTimeout(() => window.location.reload(), 800);
        }, this.collect());
    }
}

new ThemeSwitcher();

/**
 * Namespace view: the keys grouped by prefix, one level at a time.
 */
class NamespaceView {
    constructor(element) {
        this.element = element;
        this.separator = element.dataset.separator;
        this.per_page = Math.max(1, parseInt(element.dataset.perPage, 10) || 50);
        this.keys_limit = parseInt(element.dataset.keysLimit, 10) || 0;
        this.total = element.dataset.total === '' ? null : parseInt(element.dataset.total, 10);
        this.summary = element.querySelector('.ns-summary');
        this.expand_button = element.querySelector('.ns-expand-all');
        this.expanded = false;
        this.levels = new WeakMap();
        this.queue = Promise.resolve(); // one scan at a time

        element.addEventListener('click', e => this.#click(e));
        this.#load(element.querySelector('.ns-level'));
    }

    #click(e) {
        const toggle = e.target.closest('.ns-toggle');
        if (toggle) {
            this.#toggle(toggle.closest('.ns-item'));
            return;
        }

        const page = e.target.closest('.ns-page');
        if (page) {
            const container = page.closest('.ns-level');
            const level = this.levels.get(container);
            level.page += parseInt(page.dataset.step, 10);
            this.#render(container, level);
            return;
        }

        const remove = e.target.closest('.ns-delete');
        if (remove) {
            void this.#delete(remove.closest('.ns-item'));
            return;
        }

        if (e.target.closest('.ns-expand-all')) {
            this.#toggle_all();
        }
    }

    #clone(id) {
        return document.getElementById(id).content.firstElementChild.cloneNode(true);
    }

    #message(level, text, error = false) {
        const message = this.#clone('ns-message');
        message.textContent = text;
        message.style.paddingLeft = this.#indent(level, '1.5rem');
        message.classList.toggle('text-red-500', error);
        return message;
    }

    #indent(level, extra = '0px') {
        return `calc(${level.depth * 1.25}rem + ${extra})`;
    }

    #path(level, name) {
        return level.prefix === '' ? name : level.prefix + this.separator + name;
    }

    #table_url(prefix) {
        const url = new URL(location.href);
        url.searchParams.set('view', 'table');
        url.searchParams.delete('p');

        if (prefix === '') {
            url.searchParams.delete('s');
        } else {
            url.searchParams.set('s', prefix + this.separator);
            url.searchParams.set('match', 'prefix');
        }

        return url.href;
    }

    #toggle(item, show = null) {
        const container = item.querySelector(':scope > .ns-level');
        const button = item.querySelector('.ns-toggle');
        const open = show ?? container.classList.contains('hidden');

        container.classList.toggle('hidden', !open);
        button.setAttribute('aria-expanded', String(open));
        button.querySelector('svg').classList.toggle('-rotate-90', !open);

        if (open && !this.levels.has(container)) {
            this.#load(container);
        }
    }

    #toggle_all() {
        const items = [...this.element.querySelectorAll('.ns-item')].filter(item => item.offsetParent !== null);

        this.expanded = !this.expanded;
        items.forEach(item => this.#toggle(item, this.expanded));
        this.expand_button.textContent = this.expanded ? 'Collapse all' : 'Expand all';
    }

    #load(container) {
        const level = {
            prefix: container.dataset.prefix,
            depth: parseInt(container.dataset.depth, 10),
            cursor: '0',
            scanned: 0,
            namespaces: new Map(),
            direct: {count: 0, size: 0},
            keys: [],
            entries: [],
            page: 1,
        };

        this.levels.set(container, level);
        container.replaceChildren(this.#message(level, 'Waiting...'));
        this.queue = this.queue.then(() => this.#read(container, level));
    }

    async #read(container, level) {
        const total = level.prefix === '' && this.total !== null ? ` of ${number_format(this.total)}` : '';

        do {
            container.replaceChildren(this.#message(level, `Reading keys... ${number_format(level.scanned)}${total}`));

            const params = new URLSearchParams({
                namespaces: level.prefix,
                nscursor: level.cursor,
                nskeys: String(this.keys_limit - level.keys.length)
            });
            const request = await new Promise(resolve => ajax(params.toString(), resolve));
            const data = ajax_ok(request) ? parse_json(request) : null;

            if (!data || data.error) {
                container.replaceChildren(this.#message(level, data?.error ?? 'Failed to read the keys.', true));
                this.levels.delete(container);
                return;
            }

            this.#add_batch(level, data);
        } while (level.cursor !== '0');

        const by_size = (a, b) => b.size - a.size;
        level.entries = [...[...level.namespaces.values()].sort(by_size), ...level.keys.sort(by_size)];
        level.namespaces = null;

        this.#render(container, level);

        const first = level.prefix === '' ? container.querySelector(':scope > .ns-item') : null;

        if (first) {
            this.#toggle(first, true);
        }
    }

    #add_batch(level, data) {
        level.cursor = String(data.cursor);
        level.scanned += data.scanned;
        level.direct.count += data.direct.count;
        level.direct.size += data.direct.size;

        for (const [key, size] of data.keys.slice(0, this.keys_limit - level.keys.length)) {
            level.keys.push({key, size});
        }

        for (const namespace of data.namespaces) {
            const known = level.namespaces.get(namespace.name);

            if (known) {
                known.count += namespace.count;
                known.size += namespace.size;
                known.nested ||= namespace.nested;
            } else {
                level.namespaces.set(namespace.name, {...namespace});
            }
        }
    }

    #render(container, level) {
        const total_size = level.entries.reduce((sum, entry) => sum + (entry.key === undefined ? entry.size : 0), level.direct.size);
        const pages = Math.max(1, Math.ceil(level.entries.length / this.per_page));
        const nodes = [];

        level.page = Math.min(Math.max(1, level.page), pages);

        for (const entry of level.entries.slice((level.page - 1) * this.per_page, level.page * this.per_page)) {
            const row = entry.key === undefined ? this.#namespace_row(level, entry) : this.#key_row(level, entry);
            const percent = total_size > 0 ? entry.size / total_size * 100 : 0;

            row.querySelector('.ns-size').textContent = format_bytes(entry.size);
            row.querySelector('.ns-bar').style.width = `${percent}%`;
            row.querySelector('.ns-percent').textContent = `${number_format(percent, percent > 0 && percent < 10 ? 1 : 0)}%`;
            nodes.push(row);
        }

        if (level.direct.count > level.keys.length) {
            const more = this.#clone('ns-more');
            more.querySelector('.ns-text').textContent = `${number_format(level.keys.length)} of ${number_format(level.direct.count)} keys of this level are listed.`;
            more.querySelector('.ns-filter').href = this.#table_url(level.prefix);
            more.style.paddingLeft = this.#indent(level, '1.5rem');
            nodes.push(more);
        }

        if (pages > 1) {
            const pager = this.#clone('ns-pager');
            const first = (level.page - 1) * this.per_page + 1;
            const last = Math.min(level.page * this.per_page, level.entries.length);

            pager.querySelector('.ns-text').textContent = `${number_format(first)} - ${number_format(last)} of ${number_format(level.entries.length)}`;
            pager.querySelector('[data-step="-1"]').disabled = level.page === 1;
            pager.querySelector('[data-step="1"]').disabled = level.page === pages;
            nodes.push(pager);
        }

        if (level.prefix === '') {
            this.#summary(level, total_size);
        }

        if (nodes.length === 0) {
            if (level.prefix === '') {
                const no_keys = document.getElementById('table-no-keys');

                if (no_keys !== null) {
                    no_keys.classList.remove('hidden');
                }
            } else {
                nodes.push(this.#message(level, 'No keys.'));
            }
        }

        container.replaceChildren(...nodes);
    }

    #namespace_row(level, namespace) {
        const item = this.#clone('ns-namespace');
        const path = this.#path(level, namespace.name);
        const name = item.querySelector('.ns-name');
        const children = item.querySelector('.ns-level');

        item.dataset.path = path;
        item.querySelector('.ns-toggle').style.paddingLeft = this.#indent(level);
        name.textContent = namespace.name + this.separator;
        name.title = `${path}${this.separator}*`;
        item.querySelector('.ns-count').textContent = `${number_format(namespace.count)} ${namespace.count === 1 ? 'key' : 'keys'}`;
        item.querySelector('.ns-filter').href = this.#table_url(path);
        children.dataset.prefix = path;
        children.dataset.depth = String(level.depth + 1);

        return item;
    }

    #key_row(level, entry) {
        const row = this.#clone('ns-key');
        const link = row.querySelector('.ns-key');
        const url = this.element.dataset.keyUrl;

        // pca-remote.php has no key view
        if (url) {
            link.href = url.replace('__key__', encodeURIComponent(entry.key));
        } else {
            link.className = 'truncate text-gray-700 dark:text-gray-300';
        }

        link.textContent = level.prefix === '' ? entry.key : entry.key.slice(level.prefix.length + this.separator.length);
        link.title = entry.key;
        link.style.paddingLeft = this.#indent(level, '18px'); // in line with the namespace names, past their arrow

        return row;
    }

    #summary(level, total_size) {
        const namespaces = level.entries.filter(entry => entry.key === undefined);
        const keys = namespaces.reduce((sum, namespace) => sum + namespace.count, level.direct.count);

        this.summary.textContent = `${number_format(keys)} ${keys === 1 ? 'key' : 'keys'}, ${format_bytes(total_size)} in ${number_format(namespaces.length)} ${namespaces.length === 1 ? 'namespace' : 'namespaces'}`
            + (level.direct.count > 0 ? ` and ${number_format(level.direct.count)} outside of any` : '');
    }

    async #delete(item) {
        const container = item.parentElement;
        const level = this.levels.get(container);
        const entry = level.entries.find(candidate => candidate.key === undefined && this.#path(level, candidate.name) === item.dataset.path);
        const noun = entry.count === 1 ? 'key' : 'keys';

        if (!window.confirm(`Delete ${number_format(entry.count)} ${noun} in "${item.dataset.path}${this.separator}"? This cannot be undone.`)) {
            return;
        }

        let cursor = '0';
        let deleted = 0;
        let data = null;

        item.classList.add('opacity-50', 'pointer-events-none');

        do {
            const request = await new Promise(resolve => ajax('deletenamespace', resolve, {
                namespace: item.dataset.path,
                cursor,
                deleted
            }, false));
            data = ajax_ok(request) ? parse_json(request) : null;

            if (!data || data.error) {
                set_alerts(data?.alert ?? request.response);
                item.classList.remove('opacity-50', 'pointer-events-none');
                return;
            }

            ({cursor, deleted} = data);
        } while (cursor !== '0');

        set_alerts(data.alert);
        level.entries = level.entries.filter(candidate => candidate !== entry);
        this.#render(container, level);
        this.#subtract(container, entry);
    }

    // Updates the parent rows in place, so they stay open.
    #subtract(container, removed) {
        for (let item = container.closest('.ns-item'); item; item = item.parentElement.closest('.ns-item')) {
            const parent = item.parentElement;
            const level = this.levels.get(parent);
            const entry = level.entries.find(candidate => candidate.key === undefined && this.#path(level, candidate.name) === item.dataset.path);

            entry.count -= removed.count;
            entry.size -= removed.size;
            item.querySelector('.ns-count').textContent = `${number_format(entry.count)} ${entry.count === 1 ? 'key' : 'keys'}`;
            item.querySelector('.ns-size').textContent = format_bytes(entry.size);

            if (level.prefix === '') {
                this.#summary(level, level.entries.reduce((sum, candidate) => sum + (candidate.key === undefined ? candidate.size : 0), level.direct.size));
            }
        }
    }
}

// The side panels are closed on a phone unless they were opened there before, and always open on a wider screen.
const init_side_panels = () => {
    const details = document.querySelector('[data-side-panels]');
    const narrow = window.matchMedia('(max-width: 767px)');

    if (!details) {
        return;
    }

    const stored = () => {
        try {
            return localStorage.getItem('pca_side_panels') === 'open';
        } catch {
            return false;
        }
    };

    const apply = () => {
        details.open = !narrow.matches || stored();
    };

    details.addEventListener('toggle', () => {
        if (narrow.matches) {
            try {
                localStorage.setItem('pca_side_panels', details.open ? 'open' : 'closed');
            } catch {
                // Private mode, it opens closed again.
            }
        }
    });

    narrow.addEventListener('change', apply);
    apply();
};

// The checkbox of the hide_zero macro, the cells hide by CSS while the target has data-hide-zero.
const init_hide_zero = () => {
    document.querySelectorAll('[data-hide-zero-for]').forEach(checkbox => {
        const target = document.querySelector(checkbox.dataset.hideZeroFor);

        checkbox.addEventListener('change', () => target?.toggleAttribute('data-hide-zero', checkbox.checked));
    });
};

// Client lists (Memcached Connections, Redis Clients): one tag at a time (a state or a flag) and a text filter.
const init_table_filter = (card) => {
    const rows = [...card.querySelectorAll('[data-filter-row]')];
    const input = card.querySelector('[data-filter-text]');
    const buttons = card.querySelectorAll('[data-filter-tag]');
    const count = card.querySelector('[data-filter-count]');
    let tag = '';

    const apply = () => {
        const text = input.value.trim().toLowerCase();
        let shown = 0;

        rows.forEach(row => {
            const tags = row.dataset.tags ? row.dataset.tags.split('|') : [];
            const visible = (tag === '' || tags.includes(tag)) && row.dataset.text.toLowerCase().includes(text);
            row.classList.toggle('hidden', !visible);
            shown += visible ? 1 : 0;
        });

        card.querySelector('[data-filter-none]')?.classList.toggle('hidden', shown > 0 || rows.length === 0);
        count.textContent = `Showing ${number_format(shown)} of ${number_format(rows.length)}`;
    };

    buttons.forEach(button => button.addEventListener('click', () => {
        tag = button.dataset.filterTag;
        buttons.forEach(other => other.setAttribute('aria-pressed', String(other === button)));
        apply();
    }));

    card.querySelectorAll('[data-filter-fill]').forEach(fill => fill.addEventListener('click', () => {
        input.value = fill.dataset.filterFill;
        apply();
    }));

    input.addEventListener('input', apply);
};

// Memcached Commands tab: reloads its table, the rates are counted since the previous reload.
const init_commands_refresh = () => {
    const container = document.getElementById('commands');

    if (!container) {
        return;
    }

    const seconds = parseInt(container.dataset.refresh, 10) || 5;
    const pause = document.getElementById('commands_pause');
    const state = document.getElementById('commands_state');
    const dot = document.getElementById('commands_dot');
    let timer = null;

    const reload = () => {
        if (document.hidden) {
            return;
        }

        ajax('commands', request => {
            if (ajax_ok(request)) {
                container.innerHTML = request.response;
            }
        });
    };

    const run = (running) => {
        clearInterval(timer);
        timer = running ? setInterval(reload, seconds * 1000) : null;
        pause.textContent = running ? 'Pause' : 'Resume';
        pause.setAttribute('aria-pressed', String(!running));
        state.textContent = running ? `Refreshing every ${seconds} s` : 'Paused';
        dot.classList.toggle('animate-pulse', running);
        dot.classList.toggle('bg-green-500', running);
        dot.classList.toggle('bg-gray-400', !running);
    };

    pause.addEventListener('click', () => {
        if (timer === null) {
            reload();
        }

        run(timer === null);
    });

    run(true);
};

document.addEventListener('DOMContentLoaded', () => {
    const treeview_element = document.querySelector('.treeview');
    const tree_view = treeview_element ? new TreeView(treeview_element) : null;

    new KeyList(tree_view);
    ttl_countdown();
    init_hide_zero();
    init_side_panels();
    init_commands_refresh();
    document.querySelectorAll('[data-table-filter]').forEach(init_table_filter);
    document.querySelectorAll('.namespaceview').forEach(element => new NamespaceView(element));

    document.querySelectorAll('[data-tabs-overflow]').forEach(nav => new TabsOverflow(nav));

    select_and_redirect('per_page', 'pp');
    select_and_redirect('server_select', 'server', {db: null}); // The other server can have fewer databases.
    select_and_redirect('db_select', 'db');

    if (ajax_panels) {
        new Panels(panels_refresh_interval);
    }

    const modals = {};
    document.querySelectorAll('.modal').forEach(modal => {
        modals[modal.id] = new Modal(modal);
    });

    if (modals['view-key-modal'] && document.getElementById('view-key-modal-content')) {
        new ViewKeyModal(modals['view-key-modal']);
    }

    const settings_form = document.getElementById('settings_form');

    if (settings_form) {
        new SettingsForm(settings_form);
    }

    if (modals['auth-warning-modal']) {
        auth_warning(modals['auth-warning-modal']);
        auth_setup();
    }
});

/**
 * A live capture log (Profiler, Pub/Sub monitor). It keeps the last max_lines, follows new lines unless scrolled up,
 * and wires the {prefix}_freeze, {prefix}_copy and {prefix}_download buttons. A frozen log holds new lines back
 * while the capture goes on, so it can be read. prepare(line) runs on a line right before it is shown.
 */
const live_log = (box, prefix, max_lines, prepare = null) => {
    const freeze_btn = document.getElementById(`${prefix}_freeze`);
    const copy_btn = document.getElementById(`${prefix}_copy`);
    let held = null;

    const show = (lines) => {
        const follow = box.scrollHeight - box.scrollTop - box.clientHeight < 20;

        box.querySelector('[data-empty]')?.remove();
        lines.forEach(line => {
            prepare?.(line);
            box.appendChild(line);
        });

        while (box.children.length > max_lines) {
            box.firstElementChild.remove();
        }

        if (follow) {
            box.scrollTop = box.scrollHeight;
        }
    };

    const freeze_label = () => {
        if (held === null) {
            freeze_btn.textContent = 'Freeze';
        } else {
            freeze_btn.textContent = held.length > 0 ? `Resume (${held.length.toLocaleString()} new)` : 'Resume';
        }
    };

    // What is on screen, the lines a filter hides are left out.
    const text = () => [...box.children]
        .filter(line => !line.hidden && !line.hasAttribute('data-empty'))
        .map(line => [...line.children].map(part => part.textContent).filter(part => part !== '').join(' '))
        .join('\n');

    freeze_btn.addEventListener('click', () => {
        if (held === null) {
            held = [];
        } else {
            const lines = held;
            held = null;
            show(lines);
            box.scrollTop = box.scrollHeight;
        }

        freeze_label();
    });

    // The Clipboard API needs HTTPS or localhost, without it Download is left.
    copy_btn.hidden = navigator.clipboard === undefined;

    copy_btn.addEventListener('click', () => {
        navigator.clipboard.writeText(text())
            .then(() => copy_btn.textContent = 'Copied')
            .catch(() => copy_btn.textContent = 'Copy failed')
            .finally(() => setTimeout(() => copy_btn.textContent = 'Copy', 1500));
    });

    document.getElementById(`${prefix}_download`).addEventListener('click', () => {
        const link = document.createElement('a');
        link.href = URL.createObjectURL(new Blob([text() + '\n'], {type: 'text/plain'}));
        // In local time, like the lines.
        const now = new Date(Date.now() - new Date().getTimezoneOffset() * 60000);
        link.download = `${prefix}-${now.toISOString().slice(0, 19).replace(/[:T]/g, '-')}.txt`;
        link.click();
        URL.revokeObjectURL(link.href);
    });

    return {
        add: (line) => {
            if (held === null) {
                show([line]);
                return;
            }

            held.push(line);
            held.splice(0, held.length - max_lines);
            freeze_label();
        },
        clear: () => {
            box.innerHTML = '';
            held = held === null ? null : [];

            freeze_label();
        },
    };
};
