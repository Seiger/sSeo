window.sSeo = window.sSeo || {};

/**
 * Encode notification text for APIs that interpret their message as HTML.
 *
 * @param {unknown} value Message value; null and undefined display as empty text.
 * @returns {string} HTML-escaped text, including literal entity spellings.
 * @since 1.4.0
 */
window.sSeo.escapeHtml = function escapeHtml(value) {
    const entities = {'&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'};
    return String(value ?? '').replace(/[&<>"']/g, character => entities[character]);
};

/**
 * Insert a stored URI as text into trusted confirmation markup.
 *
 * @param {string} template Translated manager HTML with a :uri placeholder.
 * @param {string} uri Stored redirect URI, never JavaScript or HTML source.
 * @returns {string} Confirmation HTML with only the URI escaped.
 * @since 1.4.0
 */
window.sSeo.redirectDeleteMessage = function redirectDeleteMessage(template, uri) {
    const escapedUri = window.sSeo.escapeHtml(uri);

    // A callback keeps dollar replacement tokens in the URI literal.
    return template.replace(':uri', () => escapedUri);
};

/**
 * Auto-initialize lucide after load
 */
window.addEventListener('DOMContentLoaded', () => {
    if (window.lucide?.createIcons) {
        lucide.createIcons();
    } else {
        const lucideScript = document.querySelector('script[src*="lucide"]');
        if (lucideScript) {
            lucideScript.addEventListener('load', () => {
                lucide.createIcons();
                document.dispatchEvent(new Event('lucide:ready'));
            });
        }
    }
});

/**
 * Event handler
 */
document.addEventListener("click", async function(e) {
    if (e.target) {
        // Search
        if (Boolean(e.target.closest('.js_search')?.classList.contains('js_search'))) {
            e.preventDefault();
            runSearch(e.target.closest('.js_search').parentElement.querySelector('[name="s"]').value);
        }
        // Change value for Toggle button
        if (Boolean(e.target?.closest('input[type="checkbox"].peer'))) {
            changeToggleValue(e.target);
        }
        // Ordering Table
        if (Boolean(e.target.closest('[data-by]')?.hasAttribute("data-by"))) {
            e.preventDefault();
            let clickedElement = e.target.closest('[data-by]');
            if ('disabled' in e.target) e.target.disabled = true;
            let attrValue = clickedElement.getAttribute('data-by').trim().toLowerCase() || '';
            setOrder(attrValue);
            if ('disabled' in e.target) e.target.disabled = false;
        }
    }
});

document.addEventListener('DOMContentLoaded', function () {
    /**
     * Per Page selector
     */
    const selector = document.getElementById('perPageSelector');
    if (selector) {
        const cookieName = 'sSeoPerPage';

        const getCookie = (name) => {
            const match = document.cookie.match(new RegExp('(^| )' + name + '=([^;]+)'));
            return match ? match[2] : null;
        };

        const setCookie = (name, value, days = 365) => {
            const expires = new Date(Date.now() + days * 864e5).toUTCString();
            document.cookie = `${name}=${value}; expires=${expires}; path=/`;
        };

        const saved = getCookie(cookieName) || '150';
        selector.value = saved;

        selector.addEventListener('change', function () {
            setCookie(cookieName, this.value);
            window.location.reload();
        });
    }

    /**
    * Search
    */
    const searchInput = document.querySelector('[name="s"]');
    if (searchInput) {
        searchInput.addEventListener('keydown', function (e) {
            if (e.key === 'Enter') {
                e.preventDefault();
                runSearch(searchInput.value);
            }
        });
    }

    /**
     * Placeholders
     */
    const elements = document.querySelectorAll('.placeholders');
    if (elements) {
        elements.forEach(el => {
            el.innerHTML = el.innerHTML.replace(
                /(\[\([^)]+\)\]|\[\*[^*]+\*\])/g,
                match => `<code class="placeholder">${match}</code>`
            );
        });
    }
});

/**
 * Handle pinning and hover behavior.
 */
window.sSeo.sPinner = function sPinner(key) {
    return {
        open: false,

        init() {
            const v = localStorage.getItem(key);
            this.open = (v === 'true' || v === '1');
        },

        toggle() {
            this.open = !this.open;
            localStorage.setItem(key, this.open ? '1' : '0');
        },
    };
};

/**
 * Queue Lucide icon rendering.
 */
window.sSeo.queueLucide = function queueLucide() {
    if (window.lucide?.createIcons) {
        lucide.createIcons();
    } else {
        document.addEventListener('lucide:ready', () => {
            lucide.createIcons();
        }, {once: true});
    }
}

/**
 * Send a same-origin manager request using the current page's core CSRF token.
 *
 * Mutations without a rendered token never reach fetch. Core refusal messages are
 * returned as unsuccessful results; no failed mutation is retried automatically.
 *
 * @param {string} url - Same-origin endpoint URL, resolved against the document base.
 * @param {FormData|string|null} form - Form data, an already encoded body, or null.
 * @param {string} [method='POST'] - HTTP method.
 * @param {string} [type='json'] - Response type: json, text, blob, formData, arrayBuffer.
 * @param {HeadersInit} [headers={}] - Additional headers; the page token takes precedence.
 * @returns {Promise<any|null>} - Parsed response or null on failure.
 * @since 1.4.0
 */
window.sSeo.callApi = async function callApi(url, form = null, method = 'POST', type = 'json', headers = {}) {
    try {
        const target = new URL(url, document.baseURI || window.location.href);
        if (target.origin !== window.location.origin) {
            throw new Error('Manager requests must use the current origin.');
        }
        const requestMethod = method.toUpperCase();
        const finalHeaders = new Headers(headers);
        finalHeaders.set('X-Requested-With', 'XMLHttpRequest');
        if (!['GET', 'HEAD', 'OPTIONS'].includes(requestMethod)) {
            const token = document.querySelector('meta[name="csrf-token"]')?.content;
            if (typeof token !== 'string' || token === '') {
                throw new Error('Missing CSRF token. Reload the page and try again.');
            }
            finalHeaders.set('X-CSRF-TOKEN', token);
        }

        let body = form;

        if (form instanceof FormData && ['DELETE', 'PUT', 'PATCH'].includes(requestMethod)) {
            const jsonObject = {};
            for (const [key, value] of form.entries()) {
                jsonObject[key] = value;
            }
            body = JSON.stringify(jsonObject);
            finalHeaders.set('Content-Type', 'application/json');
        }

        const response = await fetch(target.href, {
            method: requestMethod,
            cache: 'no-store',
            credentials: 'same-origin',
            mode: 'same-origin',
            redirect: 'error',
            headers: finalHeaders,
            body
        });

        if (!response.ok) {
            if (response.headers.get('Content-Type')?.includes('application/json')) {
                const refusal = await response.json();
                if (typeof refusal?.message === 'string') {
                    return {success: false, message: refusal.message};
                }
            }
            if (response.status === 404) throw new Error('404, Not Found');
            if (response.status === 500) throw new Error('500, Internal Server Error');
            throw new Error(`HTTP error: ${response.status}`);
        }

        switch (type) {
            case 'text': return await response.text();
            case 'json': return await response.json();
            case 'blob': return await response.blob();
            case 'formData': return await response.formData();
            case 'arrayBuffer': return await response.arrayBuffer();
            default: throw new Error('Unsupported response type');
        }
    } catch (error) {
        console.error('Request failed:', error);
        return null;
    }
}

function submitForm(selector) {
    const form = document.querySelector(selector);
    if (form) {
        documentDirty = false;
        form.submit();
    }
}

function runSearch(s) {
    const urlParams = new URLSearchParams(window.location.search);
    urlParams.delete('s');
    if (s.trim().length > 0) {
        urlParams.append('s', s.trim());
    }
    window.location.href = window.location.pathname + '?' + urlParams.toString();
}

function changeToggleValue(checkbox) {
    const targetId = checkbox.dataset.target;
    const hiddenInput = document.getElementById(targetId);
    if (hiddenInput) {
        hiddenInput.value = checkbox.checked ? '1' : '0';
    }
    documentDirty = true;
}

function setOrder(b = '') {
    if (b.trim().length > 0) {
        const urlParams = new URLSearchParams(window.location.search);
        let checkB = urlParams.get('b') === b;
        let checkD = urlParams.get('d') !== 'desc';

        urlParams.delete('b');
        urlParams.delete('d');
        urlParams.append('b', b.trim());
        if (checkB && checkD) {
            urlParams.append('d', 'desc');
        }

        window.location.href = window.location.pathname + '?' + urlParams.toString();
    }
}
