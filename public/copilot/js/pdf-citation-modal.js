/**
 * pdf-citation-modal.js — V8i
 *
 * Citation modal — opens when a user clicks a fact chip, fetches the source
 * PDF, renders the cited page with PDF.js, then asks pdf-bbox-mapper.js to
 * compute pixel rectangles for the cited region and draws semi-transparent
 * yellow highlights over them.
 *
 * Lifecycle:
 *   1. Listen for `.cp-fact-chip[data-source-type="lab_pdf"]` (or
 *      `intake_form`) clicks anywhere in the document.
 *   2. Lazy-load PDF.js (via CDN if `window.pdfjsLib` is absent) to keep the
 *      cold panel weight ~0 KB. PDF.js bundle is ~1 MB and only loaded on
 *      demand.
     *   3. Fetch the PDF via Co-Pilot's authenticated source endpoint:
     *        clinical_copilot_ajax.php?site=<site>&action=retrieve_source_pdf&...
     *      CSRF, document ACL, and patient ownership are enforced server-side.
 *   4. Render the requested page on a <canvas> sized to fit the modal,
 *      append the .textLayer (so the bbox-mapper has text-spans to walk),
 *      then draw the highlight overlay.
 *
 * @module pdf-citation-modal
 */

(function attachCitationModal(global) {
    'use strict';

    /**
     * Pinned PDF.js version. We pin a specific build so the bbox geometry
     * math (pdf-bbox-mapper.js) stays stable across PDF.js minor releases —
     * text-layer span granularity has changed between 3.x and 4.x.
     */
    var PDFJS_VERSION = '4.2.67';
    var PDFJS_CDN_BASE = 'https://cdn.jsdelivr.net/npm/pdfjs-dist@' + PDFJS_VERSION + '/build/';
    var PDFJS_SCRIPT = PDFJS_CDN_BASE + 'pdf.min.mjs';
    var PDFJS_WORKER = PDFJS_CDN_BASE + 'pdf.worker.min.mjs';

    /** Selector that V8c's panel emits for fact chips. */
    var CHIP_SELECTOR = '.cp-fact-chip';

    /** source_type values that carry a PDF the user can drill into. */
    var PDF_SOURCE_TYPES = { lab_pdf: true, intake_form: true };

    var pdfjsPromise = null;
    var initialized = false;
    var currentObjectUrl = null;

    function init() {
        if (initialized) {
            return;
        }
        initialized = true;
        document.addEventListener('click', onChipClick, false);
        document.addEventListener('keydown', onKeyDown, false);
        var modal = getModalEl();
        if (modal) {
            var closers = modal.querySelectorAll('[data-cp-citation-close]');
            for (var i = 0; i < closers.length; i += 1) {
                closers[i].addEventListener('click', closeModal, false);
            }
        }
    }

    function onChipClick(event) {
        var target = event.target;
        if (!target || typeof target.closest !== 'function') {
            return;
        }
        var chip = target.closest(CHIP_SELECTOR);
        if (!chip) {
            return;
        }
        var sourceType = chip.getAttribute('data-source-type') || '';
        if (!Object.prototype.hasOwnProperty.call(PDF_SOURCE_TYPES, sourceType)) {
            // Guideline / chart citations have no PDF — let the chip's
            // default tooltip behavior take over.
            return;
        }
        event.preventDefault();
        event.stopPropagation();
        openModalForChip(chip);
    }

    function onKeyDown(event) {
        if (event.key !== 'Escape' && event.keyCode !== 27) {
            return;
        }
        var modal = getModalEl();
        if (!modal || modal.getAttribute('aria-hidden') === 'true') {
            return;
        }
        closeModal();
    }

    function openModalForChip(chip) {
        var modal = getModalEl();
        if (!modal) {
            return;
        }
        var documentId = chip.getAttribute('data-document-id') || '';
        var patientId = chip.getAttribute('data-patient-id')
            || chip.getAttribute('data-pid')
            || readGlobalPid();
        var pageRaw = chip.getAttribute('data-page') || '1';
        var pageNo = Math.max(1, parseInt(pageRaw, 10) || 1);
        var regionRaw = chip.getAttribute('data-region') || '';
        var quote = chip.getAttribute('data-quote') || '';
        var mimeType = normalizeMimeType(chip.getAttribute('data-mime-type') || '');
        var previewType = chip.getAttribute('data-preview-type')
            || previewTypeForMimeType(mimeType)
            || 'pdf';
        var region = (global.OpenEMRCopilotPdfBboxMapper
            && global.OpenEMRCopilotPdfBboxMapper.parseRegionAttr(regionRaw))
            || { start: 0, end: 0, quote: quote };
        if (region && !region.quote && quote) {
            region.quote = quote;
        }

        showModal(modal);
        setField(modal, 'document-id', documentId || '—');
        setField(modal, 'page-no', previewType === 'image' ? 'Image' : String(pageNo));
        setField(modal, 'quote', quote || (region && region.quote) || '—');
        setStatus(modal, 'Loading source…');
        clearPdfHost(modal);

        if (!documentId || !patientId) {
            setStatus(modal, 'Citation missing document_id / patient_id.');
            return;
        }

        if (previewType === 'image') {
            fetchAndRenderImage(modal, {
                patientId: patientId,
                documentId: documentId,
                mimeType: mimeType
            }).catch(function (err) {
                renderUnsupportedSource(modal, patientId, documentId, mimeType || 'image/*');
                setStatus(modal, 'Image preview unavailable. ' + sanitizeError(err));
            });
            return;
        }

        if (previewType !== 'pdf') {
            renderUnsupportedSource(modal, patientId, documentId, mimeType);
            return;
        }

        loadPdfJs()
            .then(function (pdfjsLib) {
                return fetchAndRender(pdfjsLib, modal, {
                    patientId: patientId,
                    documentId: documentId,
                    pageNo: pageNo,
                    region: region,
                });
            })
            .catch(function (err) {
                setStatus(modal, 'Failed to load citation source. ' + sanitizeError(err));
            });
    }

    function fetchAndRender(pdfjsLib, modal, opts) {
        var url = buildDocumentUrl(opts.patientId, opts.documentId);
        var loadingTask = pdfjsLib.getDocument({
            url: url,
            withCredentials: true,
            disableAutoFetch: true,
            disableStream: true,
        });
        return loadingTask.promise.then(function (pdf) {
            var safePageNo = Math.min(opts.pageNo, pdf.numPages);
            return pdf.getPage(safePageNo).then(function (page) {
                return renderPage(page, modal, opts.region);
            });
        });
    }

    function fetchAndRenderImage(modal, opts) {
        var url = buildDocumentUrl(opts.patientId, opts.documentId);
        return fetch(url, {
            credentials: 'same-origin',
            headers: { 'X-Requested-With': 'XMLHttpRequest' }
        }).then(function (response) {
            if (!response.ok) {
                throw new Error('source fetch failed');
            }
            var contentType = normalizeMimeType(response.headers && response.headers.get
                ? response.headers.get('Content-Type') || opts.mimeType
                : opts.mimeType);
            if (contentType && previewTypeForMimeType(contentType) !== 'image') {
                throw new Error('source is not an image');
            }
            return response.blob();
        }).then(function (blob) {
            renderImageBlob(modal, blob, opts.mimeType);
        });
    }

    function renderImageBlob(modal, blob, mimeType) {
        var host = modal.querySelector('[data-cp-field="pdf-host"]');
        if (!host) {
            return;
        }
        clearPdfHost(modal);
        var image = document.createElement('img');
        image.className = 'cp-citation-modal__image';
        image.alt = 'Citation source image';
        image.onload = function () {
            setStatus(modal, 'Image loaded. Exact text highlighting is not available for image sources.');
        };
        image.onerror = function () {
            setStatus(modal, 'Image preview unavailable. Open the source in a new tab.');
        };
        currentObjectUrl = global.URL && typeof global.URL.createObjectURL === 'function'
            ? global.URL.createObjectURL(blob)
            : '';
        image.src = currentObjectUrl;
        host.appendChild(image);
        if (mimeType) {
            host.setAttribute('data-cp-preview-mime-type', mimeType);
        }
    }

    function renderUnsupportedSource(modal, patientId, documentId, mimeType) {
        var host = modal.querySelector('[data-cp-field="pdf-host"]');
        if (!host) {
            return;
        }
        clearPdfHost(modal);
        var box = document.createElement('div');
        box.className = 'cp-citation-modal__unsupported';
        var message = document.createElement('p');
        message.textContent = 'Preview is unavailable for this source type'
            + (mimeType ? ' (' + mimeType + ')' : '')
            + '.';
        var link = document.createElement('a');
        link.href = buildDocumentUrl(patientId, documentId);
        link.target = '_blank';
        link.rel = 'noopener';
        link.textContent = 'Open source in a new tab';
        box.appendChild(message);
        box.appendChild(link);
        host.appendChild(box);
        setStatus(modal, 'Preview unavailable for this source type.');
    }

    function renderPage(page, modal, region) {
        var host = modal.querySelector('[data-cp-field="pdf-host"]');
        if (!host) {
            return;
        }
        host.innerHTML = '';

        // Compute scale to fit modal width with a sensible cap.
        var hostWidth = Math.max(320, host.clientWidth || 800);
        var rawViewport = page.getViewport({ scale: 1 });
        var scale = Math.min(2.0, hostWidth / rawViewport.width);
        var viewport = page.getViewport({ scale: scale });

        var canvas = document.createElement('canvas');
        canvas.className = 'cp-citation-modal__canvas';
        canvas.width = Math.floor(viewport.width);
        canvas.height = Math.floor(viewport.height);
        canvas.style.width = viewport.width + 'px';
        canvas.style.height = viewport.height + 'px';

        var textLayer = document.createElement('div');
        textLayer.className = 'textLayer cp-citation-modal__text-layer';
        textLayer.style.width = viewport.width + 'px';
        textLayer.style.height = viewport.height + 'px';

        var bboxLayer = document.createElement('div');
        bboxLayer.className = 'cp-bbox-layer';
        bboxLayer.setAttribute('data-cp-field', 'bbox-layer');
        bboxLayer.style.width = viewport.width + 'px';
        bboxLayer.style.height = viewport.height + 'px';

        var stage = document.createElement('div');
        stage.className = 'cp-citation-modal__stage';
        stage.style.width = viewport.width + 'px';
        stage.style.height = viewport.height + 'px';
        stage.appendChild(canvas);
        stage.appendChild(textLayer);
        stage.appendChild(bboxLayer);
        host.appendChild(stage);

        var ctx = canvas.getContext('2d');
        var renderTask = page.render({ canvasContext: ctx, viewport: viewport });

        return renderTask.promise
            .then(function () {
                return page.getTextContent();
            })
            .then(function (textContent) {
                return renderTextLayer(textContent, textLayer, viewport)
                    .then(function () {
                        return drawBbox(modal, textLayer, bboxLayer, region, textContent, viewport, global.pdfjsLib);
                    });
            })
    }

    function renderTextLayer(textContent, container, viewport) {
        var pdfjsLib = global.pdfjsLib;
        if (!pdfjsLib) {
            return Promise.resolve();
        }
        // PDF.js 4.x exposes a TextLayer class.
        if (typeof pdfjsLib.TextLayer === 'function') {
            var tl = new pdfjsLib.TextLayer({
                textContentSource: textContent,
                container: container,
                viewport: viewport,
            });
            var rendered = tl.render();
            return Promise.resolve(rendered);
        }
        // Fallback for older builds (e.g. 3.x renderTextLayer helper).
        if (typeof pdfjsLib.renderTextLayer === 'function') {
            return pdfjsLib.renderTextLayer({
                textContentSource: textContent,
                container: container,
                viewport: viewport,
            }).promise;
        }
        // Last-resort manual render: emit minimal spans so the bbox-mapper
        // still has text-spans to walk (geometry will be approximate).
        var items = textContent.items || [];
        for (var i = 0; i < items.length; i += 1) {
            var span = document.createElement('span');
            span.textContent = items[i].str || '';
            container.appendChild(span);
        }
        return Promise.resolve();
    }

    function drawBbox(modal, textLayer, bboxLayer, region, textContent, viewport, pdfjsLib) {
        var mapper = global.OpenEMRCopilotPdfBboxMapper;
        if (!mapper) {
            setStatus(modal, 'Bbox mapper missing; PDF rendered without highlight.');
            return;
        }
        var hasQuote = !!(region && region.quote && String(region.quote).trim());
        var hasOffsetRegion = !!(region && region.end > region.start);
        if (!hasQuote && !hasOffsetRegion) {
            setStatus(modal, 'PDF loaded. Select a cited fact to highlight the exact value.');
            return;
        }
        var result = { rects: [], mode: 'unmatched' };
        if (hasQuote && typeof mapper.mapTextContentQuoteToRects === 'function') {
            result = mapper.mapTextContentQuoteToRects(region, textContent, viewport, pdfjsLib);
        }
        if ((!result.rects || result.rects.length === 0) && hasQuote) {
            result = mapper.mapRegionToRects(
                { start: 0, end: 0, quote: region.quote },
                textLayer,
                { preferQuoteFallback: true, allowPageOnly: false }
            );
        } else if ((!result.rects || result.rects.length === 0) && hasOffsetRegion) {
            result = mapper.mapRegionToRects(region, textLayer, { preferQuoteFallback: false, allowPageOnly: false });
        }
        bboxLayer.innerHTML = '';
        if (result.mode === 'page_only' || !result.rects || result.rects.length === 0) {
            setStatus(modal, 'Citation text was not located on this PDF page.');
            return;
        }
        for (var i = 0; i < result.rects.length; i += 1) {
            var r = result.rects[i];
            var rect = document.createElement('div');
            rect.className = 'cp-bbox-layer__rect';
            rect.setAttribute('data-cp-bbox-mode', result.mode);
            rect.style.left = Math.max(0, r.left) + 'px';
            rect.style.top = Math.max(0, r.top) + 'px';
            rect.style.width = Math.max(2, r.width) + 'px';
            rect.style.height = Math.max(2, r.height) + 'px';
            bboxLayer.appendChild(rect);
        }
        var label = result.mode === 'offsets'
            ? 'Highlight from character offsets.'
            : 'Highlight matched to cited PDF text.';
        setStatus(modal, label);
    }

    function loadPdfJs() {
        if (global.pdfjsLib) {
            return Promise.resolve(global.pdfjsLib);
        }
        if (pdfjsPromise) {
            return pdfjsPromise;
        }
        pdfjsPromise = new Promise(function (resolve, reject) {
            // Prefer ESM import when available — PDF.js 4.x ships .mjs only.
            if (typeof global.import === 'function') {
                // legacy non-spec import shim — never used in real browsers
                // but kept for symmetry with module bundlers.
                global.import(PDFJS_SCRIPT).then(handleEsm).catch(reject);
                return;
            }
            // Use a dynamic <script type="module"> to load the ESM bundle
            // and re-expose pdfjsLib globally.
            var script = document.createElement('script');
            script.type = 'module';
            script.text = ''
                + 'import * as pdfjsLib from ' + JSON.stringify(PDFJS_SCRIPT) + ';\n'
                + 'window.pdfjsLib = pdfjsLib;\n'
                + 'pdfjsLib.GlobalWorkerOptions.workerSrc = ' + JSON.stringify(PDFJS_WORKER) + ';\n'
                + 'window.dispatchEvent(new CustomEvent("cp-pdfjs-ready"));\n';
            window.addEventListener('cp-pdfjs-ready', function ready() {
                window.removeEventListener('cp-pdfjs-ready', ready, false);
                if (global.pdfjsLib) {
                    resolve(global.pdfjsLib);
                } else {
                    reject(new Error('PDF.js failed to expose pdfjsLib'));
                }
            }, false);
            // Failure: timer + error handler
            setTimeout(function () {
                if (!global.pdfjsLib) {
                    reject(new Error('PDF.js load timed out'));
                }
            }, 15000);
            document.head.appendChild(script);
        });
        return pdfjsPromise;
    }

    function handleEsm(mod) {
        if (mod && mod.GlobalWorkerOptions) {
            mod.GlobalWorkerOptions.workerSrc = PDFJS_WORKER;
            global.pdfjsLib = mod;
            return mod;
        }
        throw new Error('PDF.js ESM import returned unexpected shape');
    }

    function buildDocumentUrl(patientId, documentId) {
        var ajaxUrl = readAjaxUrl();
        var qs = (ajaxUrl.indexOf('?') >= 0 ? '&' : '?')
            + 'action=retrieve_source_pdf'
            + '&pid=' + encodeURIComponent(String(patientId))
            + '&document_id=' + encodeURIComponent(String(documentId))
            + '&csrf_token_form=' + encodeURIComponent(readCsrfToken());
        return ajaxUrl + qs;
    }

    function normalizeMimeType(value) {
        return String(value || '').split(';')[0].trim().toLowerCase();
    }

    function previewTypeForMimeType(mimeType) {
        var normalized = normalizeMimeType(mimeType);
        if (normalized === 'application/pdf') {
            return 'pdf';
        }
        if (normalized === 'image/jpeg' || normalized === 'image/png') {
            return 'image';
        }
        return '';
    }

    function readAjaxUrl() {
        if (global.CP && global.CP.ajaxUrl) {
            return String(global.CP.ajaxUrl);
        }
        var sources = document.getElementById('cp-sources');
        if (sources && sources.getAttribute('data-ajax-url')) {
            return String(sources.getAttribute('data-ajax-url'));
        }
        return 'clinical_copilot_ajax.php?site=' + encodeURIComponent(readSiteId());
    }

    function readCsrfToken() {
        if (global.CP && global.CP.csrf) {
            return String(global.CP.csrf);
        }
        var sources = document.getElementById('cp-sources');
        if (sources && sources.getAttribute('data-csrf')) {
            return String(sources.getAttribute('data-csrf'));
        }
        return '';
    }

    function readSiteId() {
        var ajaxUrl = global.CP && global.CP.ajaxUrl ? String(global.CP.ajaxUrl) : '';
        var candidates = [
            ajaxUrl,
            global.location && global.location.href ? String(global.location.href) : '',
        ];
        try {
            if (global.top && global.top.location && global.top.location.href) {
                candidates.push(String(global.top.location.href));
            }
        } catch (_err) { /* cross-origin frame */ }
        for (var i = 0; i < candidates.length; i += 1) {
            var site = siteFromUrl(candidates[i]);
            if (site) {
                return site;
            }
        }
        return 'default';
    }

    function siteFromUrl(rawUrl) {
        if (!rawUrl) {
            return '';
        }
        var query = '';
        var qIndex = rawUrl.indexOf('?');
        if (qIndex >= 0) {
            query = rawUrl.slice(qIndex + 1);
        } else if (rawUrl.charAt(0) === '?') {
            query = rawUrl.slice(1);
        }
        if (!query) {
            return '';
        }
        var hashIndex = query.indexOf('#');
        if (hashIndex >= 0) {
            query = query.slice(0, hashIndex);
        }
        var params = query.split('&');
        for (var i = 0; i < params.length; i += 1) {
            var pair = params[i].split('=');
            if (decodeURIComponent(pair[0] || '') === 'site') {
                return decodeURIComponent(pair.slice(1).join('=') || '').trim();
            }
        }
        return '';
    }

    function readGlobalPid() {
        // OpenEMR stores the active pid in `top.set_pid_called_with` in
        // some flows, or as a hidden form value. The modal accepts pid
        // explicitly via data-attr; this is just a polite fallback.
        try {
            if (global.top && typeof global.top.set_pid_called_with === 'string') {
                return global.top.set_pid_called_with;
            }
        } catch (_err) { /* cross-origin frame */ }
        var hidden = document.querySelector('input[name="pid"]');
        if (hidden && hidden.value) {
            return hidden.value;
        }
        return '';
    }

    function showModal(modal) {
        modal.removeAttribute('hidden');
        modal.setAttribute('aria-hidden', 'false');
        document.body.classList.add('cp-citation-modal-open');
    }

    function closeModal() {
        var modal = getModalEl();
        if (!modal) {
            return;
        }
        modal.setAttribute('hidden', '');
        modal.setAttribute('aria-hidden', 'true');
        document.body.classList.remove('cp-citation-modal-open');
        clearPdfHost(modal);
    }

    function clearPdfHost(modal) {
        if (currentObjectUrl && global.URL && typeof global.URL.revokeObjectURL === 'function') {
            global.URL.revokeObjectURL(currentObjectUrl);
            currentObjectUrl = null;
        }
        var host = modal.querySelector('[data-cp-field="pdf-host"]');
        if (host) {
            host.innerHTML = '';
            host.removeAttribute('data-cp-preview-mime-type');
        }
    }

    function setField(modal, name, value) {
        var el = modal.querySelector('[data-cp-field="' + name + '"]');
        if (el) {
            el.textContent = value;
        }
    }

    function setStatus(modal, text) {
        var el = modal.querySelector('[data-cp-field="status"]');
        if (el) {
            el.textContent = text;
        }
    }

    function getModalEl() {
        return document.getElementById('cp-citation-modal');
    }

    function sanitizeError(err) {
        if (!err) {
            return '';
        }
        // Never expose raw error messages — they may leak internal paths.
        return '(see browser console for details)';
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init, false);
    } else {
        init();
    }

    global.OpenEMRCopilotCitationModal = {
        open: openModalForChip,
        close: closeModal,
        _loadPdfJs: loadPdfJs,
        _PDFJS_VERSION: PDFJS_VERSION,
    };
}(typeof window !== 'undefined' ? window : globalThis));
