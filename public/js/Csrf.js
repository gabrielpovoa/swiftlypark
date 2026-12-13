/**
 * Proteção CSRF no navegador.
 *
 * O servidor rejeita (HTTP 419) toda requisição POST sem token válido.
 * Este script garante que a aplicação envie o token automaticamente:
 *  - formulários POST recebem o campo oculto `csrf_token`;
 *  - fetch/axios para a mesma origem recebem o cabeçalho `X-CSRF-Token`.
 */
(function () {
    'use strict';

    const FIELD = 'csrf_token';
    const HEADER = 'X-CSRF-Token';
    const SAFE_METHODS = ['GET', 'HEAD', 'OPTIONS'];

    function token() {
        const meta = document.querySelector('meta[name="csrf-token"]');

        return meta ? meta.getAttribute('content') || '' : '';
    }

    function isSameOrigin(url) {
        try {
            return new URL(url, window.location.href).origin === window.location.origin;
        } catch (error) {
            return false;
        }
    }

    function protectForm(form) {
        if (!(form instanceof HTMLFormElement)) {
            return;
        }

        const method = (form.getAttribute('method') || 'GET').toUpperCase();
        if (SAFE_METHODS.includes(method) || !isSameOrigin(form.action || window.location.href)) {
            return;
        }

        const value = token();
        if (!value) {
            return;
        }

        let input = form.querySelector(`input[name="${FIELD}"]`);
        if (!input) {
            input = document.createElement('input');
            input.type = 'hidden';
            input.name = FIELD;
            form.appendChild(input);
        }

        input.value = value;
    }

    function protectAllForms(root) {
        (root || document).querySelectorAll('form').forEach(protectForm);
    }

    // Formulários enviados pelo usuário (inclusive os criados dinamicamente).
    document.addEventListener('submit', (event) => protectForm(event.target), true);

    // form.submit() não dispara o evento "submit": cobrimos pelo protótipo.
    const nativeSubmit = HTMLFormElement.prototype.submit;
    HTMLFormElement.prototype.submit = function () {
        protectForm(this);

        return nativeSubmit.apply(this, arguments);
    };

    document.addEventListener('DOMContentLoaded', () => {
        protectAllForms(document);

        new MutationObserver((mutations) => {
            mutations.forEach((mutation) => {
                mutation.addedNodes.forEach((node) => {
                    if (node instanceof HTMLFormElement) {
                        protectForm(node);
                    } else if (node instanceof Element) {
                        protectAllForms(node);
                    }
                });
            });
        }).observe(document.body, { childList: true, subtree: true });
    });

    const originalFetch = window.fetch ? window.fetch.bind(window) : null;
    if (originalFetch) {
        window.fetch = function (input, init) {
            const requestInit = init ? Object.assign({}, init) : {};
            const method = String(
                requestInit.method || (input instanceof Request ? input.method : 'GET')
            ).toUpperCase();
            const url = input instanceof Request ? input.url : String(input);

            if (!SAFE_METHODS.includes(method) && isSameOrigin(url)) {
                const headers = new Headers(
                    requestInit.headers || (input instanceof Request ? input.headers : undefined)
                );

                if (!headers.has(HEADER)) {
                    headers.set(HEADER, token());
                }

                requestInit.headers = headers;
            }

            return originalFetch(input, requestInit);
        };
    }

    function installAxiosInterceptor() {
        if (!window.axios || window.axios.__swiftlyParkCsrfInterceptor) {
            return;
        }

        window.axios.interceptors.request.use((config) => {
            const method = String(config.method || 'get').toUpperCase();

            if (!SAFE_METHODS.includes(method) && isSameOrigin(config.url || '')) {
                config.headers = config.headers || {};
                config.headers[HEADER] = token();
            }

            return config;
        });
        window.axios.__swiftlyParkCsrfInterceptor = true;
    }

    installAxiosInterceptor();
    document.addEventListener('DOMContentLoaded', installAxiosInterceptor);

    window.SwiftlyParkCsrf = { token, protectForm };
})();
