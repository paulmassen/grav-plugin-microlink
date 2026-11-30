/**
 * Microlink – link previews for links with class "link-preview" or "microlink-preview".
 * Calls the plugin cache endpoint (/microlink-cache) instead of the Microlink API directly.
 *
 * In Grav Markdown: [Link text](https://example.com?classes=link-preview&target=_blank)
 */
(function () {
    'use strict';

    var cacheUrl = document.body && document.body.dataset.microlinkCache;
    var MICROLINK_API = cacheUrl || '/microlink-cache';
    var SELECTOR = 'a[href^="http"].link-preview, a[href^="http"].microlink-preview';
    var locale = (document.documentElement.lang || navigator.language || 'en').toLowerCase().split('-')[0];
    var translations = {
        en: { loading: 'Loading preview…', unavailable: 'Preview unavailable.' },
        fr: { loading: 'Chargement de l’aperçu…', unavailable: 'Aperçu indisponible.' },
        es: { loading: 'Cargando la vista previa…', unavailable: 'Vista previa no disponible.' }
    };
    var messages = translations[locale] || translations.en;

    function isExternalUrl(href) {
        try {
            var url = new URL(href);
            return url.protocol === 'http:' || url.protocol === 'https:';
        } catch (error) {
            return false;
        }
    }

    function addElement(parent, tagName, className, text) {
        var element = document.createElement(tagName);
        element.className = className;
        if (text) {
            element.textContent = text;
        }
        parent.appendChild(element);
        return element;
    }

    function buildPreviewCard(data, originalUrl) {
        var card = document.createElement('a');
        card.href = originalUrl;
        card.target = '_blank';
        card.rel = 'noopener noreferrer';
        card.className = 'microlink-preview-card';

        var image = data.image && typeof data.image.url === 'string' ? data.image.url : '';
        var title = String(data.title || data.url || originalUrl);
        var description = typeof data.description === 'string' ? data.description : '';
        var hostname = originalUrl;
        try {
            hostname = new URL(originalUrl).hostname;
        } catch (error) {
            // The original URL is the safe fallback shown to the visitor.
        }

        if (image) {
            var imagePart = addElement(card, 'span', 'microlink-preview-card__image');
            imagePart.style.backgroundImage = 'url(' + JSON.stringify(image) + ')';
        } else {
            card.classList.add('microlink-preview-card--no-image');
        }

        var content = addElement(card, 'span', 'microlink-preview-card__content');
        addElement(content, 'span', 'microlink-preview-card__title', title);
        if (description) {
            addElement(content, 'span', 'microlink-preview-card__description', description.slice(0, 120) + (description.length > 120 ? '…' : ''));
        }
        addElement(content, 'span', 'microlink-preview-card__url', hostname);
        return card;
    }

    function createStatus(message, isError) {
        var placeholder = document.createElement('div');
        placeholder.className = 'microlink-preview-placeholder' + (isError ? ' microlink-preview-placeholder--error' : '');
        placeholder.setAttribute('role', 'status');
        placeholder.setAttribute('aria-live', 'polite');
        addElement(placeholder, 'span', 'microlink-preview-loading', message);
        return placeholder;
    }

    function normalizedUrl(url) {
        return url.replace(/[?&](?:classes|target|rel)=[^&]*/gi, '').replace(/\?&/, '?').replace(/\?$/, '') || url;
    }

    function wrapLinkWithPreview(link) {
        if (link.closest('.microlink-preview-wrapper') || link.dataset.microlinkProcessed === 'true') {
            return;
        }
        link.dataset.microlinkProcessed = 'true';

        var wrapper = document.createElement('div');
        wrapper.className = 'microlink-preview-wrapper';
        var parent = link.parentNode;
        if (parent && parent.tagName === 'P' && parent.childNodes.length === 1) {
            parent.parentNode.replaceChild(wrapper, parent);
        } else {
            parent.insertBefore(wrapper, link);
        }
        wrapper.appendChild(link);

        var placeholder = createStatus(messages.loading, false);
        wrapper.appendChild(placeholder);
        var urlForApi = normalizedUrl(link.href);
        var controller = typeof AbortController === 'function' ? new AbortController() : null;
        var timeout = controller ? window.setTimeout(function () { controller.abort(); }, 10000) : null;

        fetch(MICROLINK_API + '?url=' + encodeURIComponent(urlForApi), {
            credentials: 'same-origin',
            signal: controller ? controller.signal : undefined
        })
            .then(function (response) {
                if (!response.ok) {
                    throw new Error('Preview request failed');
                }
                return response.json();
            })
            .then(function (response) {
                placeholder.remove();
                if (response.status === 'success' && response.data) {
                    wrapper.appendChild(buildPreviewCard(response.data, urlForApi));
                } else {
                    wrapper.appendChild(createStatus(messages.unavailable, true));
                }
            })
            .catch(function () {
                placeholder.remove();
                wrapper.appendChild(createStatus(messages.unavailable, true));
            })
            .finally(function () {
                if (timeout !== null) {
                    window.clearTimeout(timeout);
                }
            });
    }

    function initMicrolinkPreviews() {
        document.querySelectorAll(SELECTOR).forEach(function (link) {
            if (isExternalUrl(link.href)) {
                wrapLinkWithPreview(link);
            }
        });
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', initMicrolinkPreviews);
    } else {
        initMicrolinkPreviews();
    }
})();
