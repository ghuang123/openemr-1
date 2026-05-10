/*
 * Clinical Co-Pilot — sources sub-panel controller (V8c).
 *
 * Responsibilities:
 *   1. When the W1 drawer opens, GET ?action=list_sources&pid=<pid> and render
 *      a sub-panel below the briefing prose with state-driven UI:
 *        LOADING / EMPTY / HAS_NEW / HAS_RETRIEVED / MIXED / ERROR.
 *   2. Keep the trust rail compact: source-count badges + a single Upload source
 *      action. Retrieved source links + citation fact chips render under the
 *      briefing body where the citation modal can open them.
 *   3. On upload, POST `upload_source`, then immediately POST
 *      `attach_and_extract`; on success, refresh the source badge and trigger
 *      the existing W1 briefing-regen handler (CP._regenerateBriefing or
 *      `cp-generate-btn` click) so the prose picks up the new evidence.
 *
 * Parallel-dev mode:
 *   When the URL contains `?stub=1` (or `?stub=true`), the controller calls
 *   window.__COPILOT_SOURCES_STUB__ instead of hitting the real endpoint.
 *   This unblocks V8c development before V8b ships.
 *
 * Owned by V8c. Does NOT modify the W1 briefing path.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */
(function () {
    'use strict';

    var SourcesController = {
        /* ── Configuration ───────────────────────────────────────────────── */
        ajaxUrl:  null,
        pid:      null,
        csrf:     null,
        useStub:  false,

        /* ── DOM refs (resolved on init) ─────────────────────────────────── */
        $root:        null,
        $eyebrow:     null,
        $badges:      null,
        $msg:         null,
        $actions:     null,
        $extractBtn:  null,
        $newBadgeBtn: null,
        $retryBtn:    null,
        $uploadBtn:   null,
        $uploadInput: null,
        $chips:       null,
        $toggle:      null,
        $toast:       null,
        $detail:      null,
        $detailMeta:  null,
        $detailList:  null,
        $detailChips: null,
        $detailToggle: null,

        /* ── Runtime state ───────────────────────────────────────────────── */
        _data:           null,
        _expanded:       false,
        _extractInFlight: false,
        _uploadInFlight:  false,
        _extractProgressTimer: null,
        _extractProgressButton: null,
        _extractProgressStep: 0,
        _pendingToast:    '',
        _pendingToastKind: 'success',
        _opened:         false,
        _lastDocumentId: '',

        init: function () {
            var rootEl = document.getElementById('cp-sources');
            if (!rootEl) {
                /* Sub-panel markup not present (panel hidden / not rendered yet). */
                return;
            }
            SourcesController.$root       = rootEl;
            SourcesController.$eyebrow    = rootEl.querySelector('.cp-sources-eyebrow');
            SourcesController.$badges     = rootEl.querySelector('.cp-sources-badges');
            SourcesController.$msg        = rootEl.querySelector('.cp-sources-msg');
            SourcesController.$actions    = rootEl.querySelector('.cp-sources-actions');
            SourcesController.$chips      = rootEl.querySelector('.cp-sources-chips');
            SourcesController.$toggle     = rootEl.querySelector('.cp-sources-toggle');
            SourcesController.$toast      = rootEl.querySelector('.cp-sources-toast');
            SourcesController.$detail     = document.getElementById('cp-sources-detail');
            if (SourcesController.$detail) {
                SourcesController.$detailMeta   = SourcesController.$detail.querySelector('.cp-sources-detail__meta');
                SourcesController.$detailList   = SourcesController.$detail.querySelector('.cp-sources-detail__list');
                SourcesController.$detailChips  = SourcesController.$detail.querySelector('.cp-sources-detail__chips');
                SourcesController.$detailToggle = SourcesController.$detail.querySelector('.cp-sources-detail__toggle');
            }

            /* Configuration injected via data-* attributes on the root <section>. */
            SourcesController.ajaxUrl = rootEl.getAttribute('data-ajax-url') || '';
            SourcesController.pid     = rootEl.getAttribute('data-pid') || '';
            SourcesController.csrf    = rootEl.getAttribute('data-csrf') || '';

            SourcesController._wireToggle();
            SourcesController._wireDrawerOpen();
        },

        /* ── Event wiring ────────────────────────────────────────────────── */
        _emitStatus: function (name, detail) {
            SourcesController._syncHeaderPill(name);
            if (!name || typeof document === 'undefined' || typeof CustomEvent !== 'function') {
                return;
            }
            try {
                document.dispatchEvent(new CustomEvent('copilot:sources-' + name, {
                    detail: detail || {}
                }));
            } catch (e) {
                /* Status events are best-effort UI synchronization only. */
            }
        },

        _syncHeaderPill: function (name) {
            var state = '';
            var text = '';
            if (name === 'loading') {
                state = 'syncing';
                text = '● Chart loading';
            } else if (name === 'synced') {
                state = 'ready';
                text = '● Chart synced';
            } else if (name === 'error') {
                state = 'error';
                text = '● Sync issue';
            }
            if (!state) {
                return;
            }

            var pill = document.getElementById('cp-chart-sync-pill');
            if (!pill) {
                return;
            }
            pill.classList.remove(
                'cp-drawer-header__synced-pill--ready',
                'cp-drawer-header__synced-pill--syncing',
                'cp-drawer-header__synced-pill--error',
                'cp-drawer-header__synced-pill--expired'
            );
            pill.classList.add('cp-drawer-header__synced-pill--' + state);
            pill.setAttribute('aria-label', text.replace(/^●\s*/, ''));
            pill.textContent = text;
        },

        _detectStubMode: function () {
            try {
                var search = (window.location && window.location.search) || '';
                if (!search) {
                    /* iframe — pull from parent if accessible. */
                    if (window.parent && window.parent !== window) {
                        try { search = window.parent.location.search || ''; } catch (e) { search = ''; }
                    }
                }
                if (!search) {
                    return false;
                }
                var params = new URLSearchParams(search);
                var stub = params.get('stub');
                if (stub === '1' || stub === 'true') {
                    return true;
                }
            } catch (e) {
                /* ignore */
            }
            return Boolean(window.__COPILOT_TEST_STUB__);
        },

        _wireToggle: function () {
            if (!SourcesController.$toggle) {
                if (!SourcesController.$detailToggle) {
                    return;
                }
            }
            var onToggle = function () {
                SourcesController._expanded = !SourcesController._expanded;
                SourcesController._renderChips();
            };
            if (SourcesController.$toggle) {
                SourcesController.$toggle.addEventListener('click', onToggle);
            }
            if (SourcesController.$detailToggle) {
                SourcesController.$detailToggle.addEventListener('click', onToggle);
            }
        },

        _wireDrawerOpen: function () {
            /* The W1 panel toggles `cp-open` on #cp-panel. Watch for that class
               change and load sources the first time the drawer opens. */
            var panel = document.getElementById('cp-panel');
            if (!panel) {
                return;
            }

            var observer = new MutationObserver(function () {
                if (panel.classList.contains('cp-open') && !SourcesController._opened) {
                    SourcesController._opened = true;
                    SourcesController.load();
                } else if (!panel.classList.contains('cp-open')) {
                    SourcesController._opened = false;
                }
            });
            observer.observe(panel, { attributes: true, attributeFilter: ['class'] });

            /* If the panel is already open at init time, load immediately. */
            if (panel.classList.contains('cp-open')) {
                SourcesController._opened = true;
                SourcesController.load();
            }
        },

        /* ── State transitions ──────────────────────────────────────────── */
        load: function () {
            SourcesController._emitStatus('loading', { pid: SourcesController.pid || '' });
            SourcesController._renderLoading();

            /* Compute stub mode lazily so tests can flip the toggle after init. */
            SourcesController.useStub = SourcesController._detectStubMode();

            var fetcher = SourcesController.useStub
                ? SourcesController._fetchViaStub
                : SourcesController._fetchViaAjax;

            fetcher().then(function (data) {
                SourcesController._data = data;
                SourcesController._render();
                SourcesController._emitStatus('synced', SourcesController._statusDetailFromData(data));
                SourcesController._flushPendingToast();
            }).catch(function (err) {
                SourcesController._renderError(err);
                if (err && err.code === 'ERR_PATIENT_MISMATCH') {
                    SourcesController._emitStatus('synced', { pid: SourcesController.pid || '', source_count: 0 });
                    return;
                }
                SourcesController._emitStatus('error', {
                    pid: SourcesController.pid || '',
                    code: err && err.code ? String(err.code) : ''
                });
            });
        },

        _statusDetailFromData: function (data) {
            data = data || {};
            var sources = Array.isArray(data.sources) ? data.sources : [];
            return {
                pid: SourcesController.pid || '',
                source_count: sources.length,
                new_count: parseInt(data.new_count, 10) || 0,
                retrieved_count: parseInt(data.retrieved_count, 10) || 0,
                mismatch_count: parseInt(data.mismatch_count, 10) || 0
            };
        },

        _fetchViaStub: function () {
            if (window.__COPILOT_SOURCES_STUB__ && typeof window.__COPILOT_SOURCES_STUB__.fetch === 'function') {
                return window.__COPILOT_SOURCES_STUB__.fetch(SourcesController.pid);
            }
            return Promise.reject(new Error('Stub mode requested but stub script not loaded.'));
        },

        _fetchViaAjax: function () {
            return new Promise(function (resolve, reject) {
                var xhr = new XMLHttpRequest();
                var url = SourcesController.ajaxUrl + (SourcesController.ajaxUrl.indexOf('?') >= 0 ? '&' : '?')
                    + 'action=list_sources&pid=' + encodeURIComponent(SourcesController.pid)
                    + '&csrf_token_form=' + encodeURIComponent(SourcesController.csrf || '');
                try {
                    SourcesController._restoreOpenEmrSession();
                    xhr.open('GET', url, true);
                    xhr.setRequestHeader('X-Requested-With', 'XMLHttpRequest');
                    xhr.timeout = 8000;
                    xhr.onreadystatechange = function () {
                        if (xhr.readyState !== 4) {
                            return;
                        }
                        if (xhr.status >= 200 && xhr.status < 300) {
                            try {
                                resolve(JSON.parse(xhr.responseText));
                            } catch (e) {
                                if (SourcesController._isSessionTimeoutResponse(xhr)) {
                                    reject(SourcesController._sessionExpiredError());
                                    return;
                                }
                                reject(new Error('Could not parse sources response.'));
                            }
                        } else {
                            reject(SourcesController._errorFromXhr(
                                xhr,
                                'Sources request failed (status ' + xhr.status + ').'
                            ));
                        }
                    };
                    xhr.ontimeout = function () { reject(new Error('Sources request timed out.')); };
                    xhr.onerror = function () { reject(new Error('Sources request error.')); };
                    xhr.send();
                } catch (e) {
                    reject(new Error('Sources request could not be sent.'));
                }
            });
        },

        /* ── Rendering ─────────────────────────────────────────────────── */
        _renderLoading: function () {
            SourcesController._setBadge([
                { kind: 'loading', text: 'Detecting…' }
            ]);
            SourcesController._setMsg('<span class="cp-sources-spinner" role="status" aria-label="Loading"></span>'
                + 'Detecting sources&hellip;', false);
            SourcesController._clearActions();
            SourcesController._clearChips();
            SourcesController._clearDetailSources();
            SourcesController._clearToast();
        },

        _renderError: function (err) {
            if (err && err.code === 'ERR_PATIENT_MISMATCH') {
                SourcesController._renderEmpty();
                return;
            }
            SourcesController._setBadge([
                { kind: 'error', text: 'Error' }
            ]);
            if (err && err.code === 'ERR_OPENEMR_SESSION_EXPIRED') {
                SourcesController._setMsg('OpenEMR session expired. Refresh this chart, then reopen Co-Pilot.', true);
                SourcesController._clearActions();
                SourcesController._renderRefreshAction();
            } else {
                SourcesController._setMsg('Couldn&rsquo;t load sources. Retry?', true);
                SourcesController._renderRetryAction();
            }
            SourcesController._clearChips();
            SourcesController._clearDetailSources();
            SourcesController._clearToast();

            if (window.console && console.warn) {
                console.warn('[copilot-sources] load failed', err && err.message ? err.message : err);
            }
        },

        _render: function () {
            var data = SourcesController._data || { sources: [], new_count: 0, retrieved_count: 0 };
            var sources = Array.isArray(data.sources) ? data.sources : [];
            var newCount = parseInt(data.new_count, 10) || 0;
            var retrievedCount = parseInt(data.retrieved_count, 10) || 0;

            SourcesController._clearToast();

            if (sources.length === 0 && newCount === 0 && retrievedCount === 0) {
                SourcesController._renderEmpty();
                return;
            }

            var newSources = sources.filter(function (s) { return s && s.status === 'new'; });
            var availableNewSources = newSources.filter(function (s) { return s && s.available !== false; });
            var unavailableNewSources = newSources.filter(function (s) { return s && s.available === false; });
            var retrievedSources = sources.filter(function (s) { return s && s.status === 'retrieved'; });
            var mismatchSources = sources.filter(function (s) { return s && s.status === 'patient_mismatch'; });

            var badges = [];
            if (newCount > 0) {
                badges.push({
                    kind: 'new',
                    text: '📄 ' + newCount + ' new source' + (newCount === 1 ? '' : 's') + ' detected',
                    action: 'extract_new',
                    sources: availableNewSources
                });
            }
            if (retrievedCount > 0) {
                badges.push({ kind: 'retrieved', text: '✅ ' + retrievedCount + ' source' + (retrievedCount === 1 ? '' : 's') + ' retrieved' });
            }
            if (mismatchSources.length > 0) {
                badges.push({
                    kind: 'error',
                    text: mismatchSources.length + ' source' + (mismatchSources.length === 1 ? '' : 's') + ' blocked'
                });
            }
            SourcesController._setBadge(badges);

            /* Compose message + actions. */
            var msgParts = [];
            var pid = SourcesController.pid || '';
            if (availableNewSources.length > 0) {
                var first = availableNewSources[0];
                msgParts.push('New: ' + SourcesController._buildSourceLink(first, pid));
                if (availableNewSources.length > 1) {
                    msgParts.push('+' + (availableNewSources.length - 1) + ' more');
                }
            }
            if (unavailableNewSources.length > 0) {
                msgParts.push(unavailableNewSources.length === newSources.length
                    ? 'Source file unavailable. Upload the file again.'
                    : unavailableNewSources.length + ' source file'
                        + (unavailableNewSources.length === 1 ? '' : 's') + ' unavailable');
            }
            if (retrievedSources.length > 0) {
                var retrievedLinks = retrievedSources.map(function (s) {
                    return SourcesController._buildSourceLink(s, pid);
                });
                msgParts.push('Retrieved: ' + retrievedLinks.join(', '));
            }
            if (mismatchSources.length > 0) {
                msgParts.push(mismatchSources.length === 1
                    ? 'Blocked: source appears to belong to a different patient.'
                    : 'Blocked: sources appear to belong to a different patient.');
            }
            SourcesController._setMsg(msgParts.join(' &middot; '), false);

            /* Upload is the single visible action. Uploaded source files auto-extract
               once the document is attached, so the doctor has one path. */
            SourcesController._clearActions();
            SourcesController._renderUploadAction();

            SourcesController._renderDetailSources(sources, pid);

            /* Citation fact chips render in the briefing detail block. */
            SourcesController._renderChips();
        },

        _renderEmpty: function () {
            SourcesController._setBadge([
                { kind: 'empty', text: 'No sources found' }
            ]);
            SourcesController._setMsg(
                'No sources found.',
                false
            );
            SourcesController._clearActions();
            SourcesController._renderUploadAction();
            SourcesController._clearChips();
            SourcesController._clearDetailSources();
        },

        _renderRetryAction: function () {
            SourcesController._clearActions();
            var btn = document.createElement('button');
            btn.type = 'button';
            btn.className = 'cp-sources-retry-btn';
            btn.textContent = 'Retry';
            btn.addEventListener('click', function () {
                SourcesController.load();
            });
            SourcesController.$actions.appendChild(btn);
            SourcesController.$retryBtn = btn;
        },

        _renderRefreshAction: function () {
            SourcesController._clearActions();
            var btn = document.createElement('button');
            btn.type = 'button';
            btn.className = 'cp-sources-retry-btn';
            btn.textContent = 'Refresh chart';
            btn.addEventListener('click', function () {
                try {
                    SourcesController._restoreOpenEmrSession();
                    window.location.reload();
                } catch (e) {
                    window.location.href = window.location.href;
                }
            });
            SourcesController.$actions.appendChild(btn);
            SourcesController.$retryBtn = btn;
        },

        _renderUploadAction: function () {
            if (!SourcesController.$actions) {
                return;
            }

            var input = document.createElement('input');
            input.type = 'file';
            input.accept = 'application/pdf,image/png,image/jpeg,.pdf,.png,.jpg,.jpeg';
            input.name = 'source_file';
            input.className = 'cp-sources-upload-input';
            input.hidden = true;

            var btn = document.createElement('button');
            btn.type = 'button';
            btn.className = 'cp-sources-upload-btn';
            btn.textContent = 'Upload source';
            btn.title = 'Attach a PDF, PNG, or JPEG source to this chart';
            btn.addEventListener('click', function () {
                if (SourcesController._uploadInFlight) {
                    return;
                }
                input.click();
            });
            input.addEventListener('change', function () {
                var file = input.files && input.files.length > 0 ? input.files[0] : null;
                if (file) {
                    SourcesController._performUpload(file);
                }
            });

            SourcesController.$actions.appendChild(btn);
            SourcesController.$actions.appendChild(input);
            SourcesController.$uploadBtn = btn;
            SourcesController.$uploadInput = input;
        },

        _renderChips: function () {
            SourcesController._clearChips();
            var chipsHost = SourcesController._chipsHost();
            var toggleHost = SourcesController._toggleHost();
            if (!chipsHost) {
                return;
            }
            var data = SourcesController._data || {};
            var sources = Array.isArray(data.sources) ? data.sources : [];
            var allFacts = [];
            for (var i = 0; i < sources.length; i++) {
                var src = sources[i];
                if (!src || src.status !== 'retrieved' || !Array.isArray(src.facts)) {
                    continue;
                }
                for (var j = 0; j < src.facts.length; j++) {
                    allFacts.push({ source: src, fact: src.facts[j] });
                }
            }

            if (allFacts.length === 0) {
                if (toggleHost) {
                    toggleHost.hidden = true;
                }
                return;
            }

            var COLLAPSED_LIMIT = SourcesController.$detailChips ? 8 : 4;
            var visible = SourcesController._expanded ? allFacts.length : Math.min(COLLAPSED_LIMIT, allFacts.length);
            for (var k = 0; k < visible; k++) {
                var entry = allFacts[k];
                chipsHost.appendChild(SourcesController._buildChip(entry.fact, entry.source));
            }

            if (toggleHost) {
                if (allFacts.length > COLLAPSED_LIMIT) {
                    toggleHost.hidden = false;
                    toggleHost.textContent = SourcesController._expanded
                        ? 'Show fewer'
                        : 'Show all ' + allFacts.length + ' facts';
                    toggleHost.setAttribute('aria-expanded', SourcesController._expanded ? 'true' : 'false');
                } else {
                    toggleHost.hidden = true;
                }
            }
        },

        _buildChip: function (fact, source) {
            var citation = (fact && fact.citation) || {};
            var citationSourceId = String(citation.source_id || '');
            var citationDocumentId = String(citation.document_id || source.document_id || '');
            if (!citationDocumentId && /^[0-9]+$/.test(citationSourceId)) {
                citationDocumentId = citationSourceId;
            }
            var chip = document.createElement('button');
            chip.type = 'button';
            /* `cp-fact-chip` is the selector V8i's pdf-citation-modal.js listens
             * for — clicking the chip opens the modal with PDF.js + bbox
             * highlight on the cited region. `cp-sources-chip` carries our
             * styling. Both classes are additive. */
            chip.className = 'cp-sources-chip cp-fact-chip';

            var flag = (fact && fact.abnormal_flag) ? String(fact.abnormal_flag) : 'N';
            if (flag === 'H' || flag === 'L' || flag === 'A' || flag === 'B') {
                chip.classList.add('cp-sources-chip--abnormal');
            } else if (flag === 'HH' || flag === 'LL') {
                chip.classList.add('cp-sources-chip--critical');
            }

            /* Data attributes — V8i's citation modal reads these. */
            chip.setAttribute('data-source-type', String(citation.source_type || source.doc_type_guess || ''));
            chip.setAttribute('data-source-id', String(citationSourceId || citationDocumentId || ''));
            chip.setAttribute('data-document-id', citationDocumentId);
            chip.setAttribute('data-patient-id', String(SourcesController.pid || ''));
            chip.setAttribute('data-mime-type', String(source.mimetype || 'application/pdf'));
            chip.setAttribute('data-preview-type', String(source.preview_type || 'pdf'));
            chip.setAttribute('data-page', String(citation.page_or_section || ''));
            chip.setAttribute('data-region', String(citation.field_or_chunk_id || ''));
            chip.setAttribute('data-quote', String(citation.quote_or_value || ''));

            var name = document.createElement('span');
            name.className = 'cp-sources-chip-name';
            name.textContent = String((fact && fact.test_name) || 'unknown');
            chip.appendChild(name);

            var value = document.createElement('span');
            value.className = 'cp-sources-chip-value';
            var unit = (fact && fact.unit) ? ' ' + fact.unit : '';
            value.textContent = String((fact && fact.value !== undefined && fact.value !== null) ? fact.value : '') + unit;
            chip.appendChild(value);

            if (flag && flag !== 'N') {
                var flagEl = document.createElement('span');
                flagEl.className = 'cp-sources-chip-flag';
                flagEl.textContent = '[' + flag + ']';
                chip.appendChild(flagEl);
            }

            /* Lightweight tooltip — V8i's modal will replace this on click. */
            var tip = (citation.page_or_section ? citation.page_or_section : '')
                + (citation.field_or_chunk_id ? ' • ' + citation.field_or_chunk_id : '');
            if (tip) {
                chip.title = tip;
                chip.setAttribute('aria-label',
                    (name.textContent + ': ' + value.textContent + (tip ? ' — ' + tip : '')).trim());
            }

            return chip;
        },

        /* ── Extract flow ────────────────────────────────────────────────── */
        _performExtract: function (source) {
            SourcesController._extractInFlight = true;
            SourcesController._rememberSourceDocument(source);
            if (SourcesController.$extractBtn) {
                SourcesController._startExtractProgress(SourcesController.$extractBtn);
            }

            var op = SourcesController.useStub
                ? SourcesController._extractViaStub(source)
                : SourcesController._extractViaAjax(source);

            op.then(function (resp) {
                SourcesController._extractInFlight = false;
                if (resp && resp.ok) {
                    SourcesController._afterExtractSuccess();
                } else {
                    SourcesController._afterExtractFailure(
                        SourcesController._errorFromResponse(
                            resp,
                            'Extraction did not complete (server returned not-ok).'
                        )
                    );
                }
            }).catch(function (err) {
                SourcesController._extractInFlight = false;
                SourcesController._afterExtractFailure(err);
            });
        },

        _extractViaStub: function (source) {
            if (window.__COPILOT_SOURCES_STUB__ && typeof window.__COPILOT_SOURCES_STUB__.attach === 'function') {
                return window.__COPILOT_SOURCES_STUB__.attach(SourcesController.pid, source.document_id);
            }
            return Promise.reject(new Error('Stub mode requested but stub script not loaded.'));
        },

        _extractViaAjax: function (source) {
            return new Promise(function (resolve, reject) {
                var xhr = new XMLHttpRequest();
                try {
                    SourcesController._restoreOpenEmrSession();
                    xhr.open('POST', SourcesController.ajaxUrl, true);
                    xhr.setRequestHeader('Content-Type', 'application/x-www-form-urlencoded');
                    xhr.setRequestHeader('X-Requested-With', 'XMLHttpRequest');
                    xhr.timeout = 30000;
                    xhr.onreadystatechange = function () {
                        if (xhr.readyState !== 4) {
                            return;
                        }
                        if (xhr.status >= 200 && xhr.status < 300) {
                            try {
                                resolve(JSON.parse(xhr.responseText));
                            } catch (e) {
                                if (SourcesController._isSessionTimeoutResponse(xhr)) {
                                    reject(SourcesController._sessionExpiredError());
                                    return;
                                }
                                reject(new Error('Could not parse extract response.'));
                            }
                        } else {
                            reject(SourcesController._errorFromXhr(
                                xhr,
                                'Extract failed (status ' + xhr.status + ').'
                            ));
                        }
                    };
                    xhr.ontimeout = function () { reject(new Error('Extract timed out.')); };
                    xhr.onerror = function () { reject(new Error('Extract request error.')); };

                    var body = 'action=attach_and_extract'
                        + '&document_id=' + encodeURIComponent(source.document_id)
                        + '&doc_type=' + encodeURIComponent(source.doc_type_guess || 'intake_form')
                        + '&pid=' + encodeURIComponent(SourcesController.pid)
                        + '&csrf_token_form=' + encodeURIComponent(SourcesController.csrf);
                    xhr.send(body);
                } catch (e) {
                    reject(new Error('Extract request could not be sent.'));
                }
            });
        },

        _extractFromNewBadge: function (sources) {
            if (SourcesController._extractInFlight || SourcesController._uploadInFlight) {
                return;
            }
            var candidates = Array.isArray(sources)
                ? sources.filter(function (s) {
                    return s && s.available !== false && s.document_id;
                })
                : [];
            if (candidates.length === 0) {
                SourcesController._showToast('Source file unavailable. Upload the file again.', 'error');
                return;
            }
            SourcesController._performExtract(candidates[0]);
        },

        /* ── Upload flow ─────────────────────────────────────────────────── */
        _performUpload: function (file) {
            if (SourcesController._uploadInFlight) {
                return;
            }

            var clientError = SourcesController._clientUploadError(file);
            if (clientError) {
                SourcesController._afterUploadFailure(clientError);
                return;
            }

            SourcesController._uploadInFlight = true;
            if (SourcesController.$uploadBtn) {
                SourcesController.$uploadBtn.disabled = true;
                SourcesController.$uploadBtn.innerHTML =
                    '<span class="cp-sources-spinner" aria-hidden="true"></span>Uploading';
            }

            SourcesController._uploadViaAjax(file).then(function (resp) {
                if (resp && resp.ok) {
                    SourcesController._afterUploadSuccess(resp);
                } else {
                    SourcesController._uploadInFlight = false;
                    SourcesController._afterUploadFailure(
                        SourcesController._errorFromResponse(
                            resp,
                            'Upload did not complete (server returned not-ok).'
                        )
                    );
                }
            }).catch(function (err) {
                SourcesController._uploadInFlight = false;
                SourcesController._afterUploadFailure(err);
            });
        },

        _uploadViaAjax: function (file) {
            return new Promise(function (resolve, reject) {
                var xhr = new XMLHttpRequest();
                try {
                    var body = new FormData();
                    body.append('action', 'upload_source');
                    body.append('pid', String(SourcesController.pid || ''));
                    body.append('csrf_token_form', String(SourcesController.csrf || ''));
                    body.append('source_file', file, file.name || 'copilot-source.pdf');

                    SourcesController._restoreOpenEmrSession();
                    xhr.open('POST', SourcesController.ajaxUrl, true);
                    xhr.setRequestHeader('X-Requested-With', 'XMLHttpRequest');
                    xhr.timeout = 30000;
                    xhr.onreadystatechange = function () {
                        if (xhr.readyState !== 4) {
                            return;
                        }
                        if (xhr.status >= 200 && xhr.status < 300) {
                            try {
                                resolve(JSON.parse(xhr.responseText));
                            } catch (e) {
                                if (SourcesController._isSessionTimeoutResponse(xhr)) {
                                    reject(SourcesController._sessionExpiredError());
                                    return;
                                }
                                reject(new Error('Could not parse upload response.'));
                            }
                        } else {
                            reject(SourcesController._errorFromXhr(
                                xhr,
                                'Upload failed (status ' + xhr.status + ').'
                            ));
                        }
                    };
                    xhr.ontimeout = function () { reject(new Error('Upload timed out.')); };
                    xhr.onerror = function () { reject(new Error('Upload request error.')); };
                    xhr.send(body);
                } catch (e) {
                    reject(new Error('Upload request could not be sent.'));
                }
            });
        },

        _afterUploadSuccess: function (resp) {
            var source = SourcesController._sourceFromUploadResponse(resp);
            if (!source || !source.document_id) {
                SourcesController._uploadInFlight = false;
                SourcesController._resetUploadControl();
                SourcesController._pendingToast = 'Source uploaded. Refreshing sources.';
                SourcesController._pendingToastKind = 'success';
                SourcesController.load();
                return;
            }

            if (SourcesController.$uploadBtn) {
                SourcesController._startExtractProgress(SourcesController.$uploadBtn);
            }
            SourcesController._rememberSourceDocument(source);

            var op = SourcesController.useStub
                ? SourcesController._extractViaStub(source)
                : SourcesController._extractViaAjax(source);

            op.then(function (extractResp) {
                SourcesController._uploadInFlight = false;
                if (extractResp && extractResp.ok) {
                    SourcesController._resetUploadControl();
                    SourcesController._pendingToast = 'Source uploaded and citations extracted.';
                    SourcesController._pendingToastKind = 'success';
                    SourcesController._afterExtractSuccess();
                } else {
                    SourcesController._afterUploadExtractFailure(
                        SourcesController._errorFromResponse(
                            extractResp,
                            'Extraction did not complete (server returned not-ok).'
                        )
                    );
                }
            }).catch(function (err) {
                SourcesController._uploadInFlight = false;
                SourcesController._afterUploadExtractFailure(err);
            });
        },

        _afterUploadFailure: function (err) {
            SourcesController._stopExtractProgress();
            SourcesController._resetUploadControl();
            SourcesController._showToast(SourcesController._messageForError(err, 'upload'), 'error');
            if (window.console && console.warn) {
                console.warn('[copilot-sources] upload failed', err && err.message ? err.message : err);
            }
        },

        _afterExtractSuccess: function () {
            SourcesController._stopExtractProgress();
            /* Clear pending extract button + toast, then re-load the source list
               so the badge transitions from "new" → "retrieved". */
            SourcesController._clearActions();
            SourcesController.load();

            /* Trigger W1 briefing regen so the prose picks up the new evidence.
               Prefer the explicit hook if W1 exposes one; otherwise click the
               generate button. */
            try {
                if (window.CP && typeof window.CP._regenerateBriefing === 'function') {
                    window.CP._regenerateBriefing();
                } else {
                    var genBtn = document.getElementById('cp-generate-btn');
                    if (genBtn && !genBtn.disabled) {
                        genBtn.click();
                    }
                }
            } catch (e) {
                /* Briefing-regen is best-effort; do not break the success flow. */
                if (window.console && console.warn) {
                    console.warn('[copilot-sources] briefing regen hook failed', e && e.message);
                }
            }
        },

        _afterUploadExtractFailure: function (err) {
            SourcesController._stopExtractProgress();
            SourcesController._resetUploadControl();
            SourcesController._pendingToast = SourcesController._messageForError(err, 'extract');
            SourcesController._pendingToastKind = 'error';
            SourcesController.load();
            if (window.console && console.warn) {
                console.warn('[copilot-sources] upload extraction failed', err && err.message ? err.message : err);
            }
        },

        _afterExtractFailure: function (err) {
            SourcesController._stopExtractProgress();
            if (SourcesController.$extractBtn) {
                SourcesController.$extractBtn.disabled = false;
                SourcesController.$extractBtn.textContent =
                    SourcesController.$extractBtn.getAttribute('data-label') || 'Extract & cite';
            }
            SourcesController._showToast(SourcesController._messageForError(err, 'extract'), 'error');
            if (window.console && console.warn) {
                console.warn('[copilot-sources] extract failed', err && err.message ? err.message : err);
            }
        },

        /* ── Helpers ────────────────────────────────────────────────────── */
        _setBadge: function (badges) {
            if (!SourcesController.$badges) {
                return;
            }
            SourcesController.$badges.innerHTML = '';
            SourcesController.$newBadgeBtn = null;
            for (var i = 0; i < badges.length; i++) {
                var b = badges[i];
                var el = b.action === 'extract_new'
                    ? document.createElement('button')
                    : document.createElement('span');
                el.className = 'cp-sources-badge cp-sources-badge--' + b.kind;
                el.textContent = b.text;
                if (b.action === 'extract_new') {
                    el.type = 'button';
                    el.title = 'Extract citation facts from the newest available source';
                    el.setAttribute('aria-label', b.text + '. Extract and cite.');
                    el.setAttribute('data-label', b.text);
                    el.disabled = SourcesController._extractInFlight || SourcesController._uploadInFlight;
                    (function (badgeSources) {
                        el.addEventListener('click', function (event) {
                            event.preventDefault();
                            SourcesController.$extractBtn = event.currentTarget;
                            SourcesController._extractFromNewBadge(badgeSources || []);
                        });
                    })(b.sources);
                    SourcesController.$newBadgeBtn = el;
                }
                SourcesController.$badges.appendChild(el);
            }
        },

        _setMsg: function (html, isError) {
            if (!SourcesController.$msg) {
                return;
            }
            SourcesController.$msg.innerHTML = html;
            if (isError) {
                SourcesController.$msg.classList.add('cp-sources-msg--error');
            } else {
                SourcesController.$msg.classList.remove('cp-sources-msg--error');
            }
        },

        _clearActions: function () {
            SourcesController._stopExtractProgress();
            if (SourcesController.$actions) {
                SourcesController.$actions.innerHTML = '';
            }
            SourcesController.$extractBtn = null;
            SourcesController.$retryBtn = null;
            SourcesController.$uploadBtn = null;
            SourcesController.$uploadInput = null;
        },

        _clearChips: function () {
            if (SourcesController.$chips) {
                SourcesController.$chips.innerHTML = '';
            }
            if (SourcesController.$toggle) {
                SourcesController.$toggle.hidden = true;
            }
            if (SourcesController.$detailChips) {
                SourcesController.$detailChips.innerHTML = '';
            }
            if (SourcesController.$detailToggle) {
                SourcesController.$detailToggle.hidden = true;
            }
        },

        _renderDetailSources: function (sources, pid) {
            if (!SourcesController.$detail || !SourcesController.$detailList) {
                return;
            }

            var visibleSources = Array.isArray(sources)
                ? sources.filter(function (s) {
                    return s && s.available !== false && (s.status === 'retrieved' || s.status === 'new');
                })
                : [];
            if (visibleSources.length === 0) {
                SourcesController._clearDetailSources();
                return;
            }

            var retrieved = visibleSources.filter(function (s) { return s.status === 'retrieved'; });
            var pending = visibleSources.filter(function (s) { return s.status === 'new'; });
            var parts = [];
            if (retrieved.length > 0) {
                parts.push('<span>Retrieved:</span>');
                parts = parts.concat(retrieved.map(function (s) {
                    return SourcesController._buildSourceLink(s, pid);
                }));
            }
            if (pending.length > 0) {
                if (parts.length > 0) {
                    parts.push('<span>&middot;</span>');
                }
                parts.push('<span>Needs extraction:</span>');
                parts = parts.concat(pending.map(function (s) {
                    return SourcesController._buildSourceLink(s, pid);
                }));
            }

            SourcesController.$detailList.innerHTML = parts.join(' ');
            if (SourcesController.$detailMeta) {
                SourcesController.$detailMeta.textContent = visibleSources.length + ' source'
                    + (visibleSources.length === 1 ? '' : 's');
            }
            SourcesController.$detail.hidden = false;
        },

        _clearDetailSources: function () {
            if (SourcesController.$detailList) {
                SourcesController.$detailList.innerHTML = '';
            }
            if (SourcesController.$detailMeta) {
                SourcesController.$detailMeta.textContent = '';
            }
            if (SourcesController.$detail) {
                SourcesController.$detail.hidden = true;
            }
        },

        _chipsHost: function () {
            if (SourcesController.$detailChips) {
                return SourcesController.$detailChips;
            }
            if (SourcesController._isCompactRail()) {
                return null;
            }
            return SourcesController.$chips;
        },

        _toggleHost: function () {
            if (SourcesController.$detailToggle) {
                return SourcesController.$detailToggle;
            }
            if (SourcesController._isCompactRail()) {
                return null;
            }
            return SourcesController.$toggle;
        },

        _showToast: function (text, kind) {
            if (!SourcesController.$toast) {
                return;
            }
            SourcesController.$toast.classList.remove('cp-sources-toast--success', 'cp-sources-toast--error');
            SourcesController.$toast.classList.add(kind === 'success'
                ? 'cp-sources-toast--success'
                : 'cp-sources-toast--error');
            SourcesController.$toast.textContent = text;
            SourcesController.$toast.hidden = false;
        },

        _clearToast: function () {
            if (!SourcesController.$toast) {
                return;
            }
            SourcesController.$toast.textContent = '';
            SourcesController.$toast.classList.remove('cp-sources-toast--success', 'cp-sources-toast--error');
            SourcesController.$toast.hidden = true;
        },

        _flushPendingToast: function () {
            if (!SourcesController._pendingToast) {
                return;
            }
            var text = SourcesController._pendingToast;
            var kind = SourcesController._pendingToastKind || 'success';
            SourcesController._pendingToast = '';
            SourcesController._pendingToastKind = 'success';
            SourcesController._showToast(text, kind);
        },

        _resetUploadControl: function () {
            SourcesController._stopExtractProgress();
            if (SourcesController.$uploadBtn) {
                SourcesController.$uploadBtn.disabled = false;
                SourcesController.$uploadBtn.textContent = 'Upload source';
            }
            if (SourcesController.$uploadInput) {
                SourcesController.$uploadInput.value = '';
            }
        },

        _clientUploadError: function (file) {
            if (!file) {
                return new Error('Choose a PDF, PNG, or JPEG before uploading.');
            }
            var name = String(file.name || '');
            if (!/\.(pdf|png|jpe?g)$/i.test(name)) {
                var typeErr = new Error('Upload failed: PDF, PNG, or JPEG files only.');
                typeErr.code = 'ERR_INVALID_UPLOAD_TYPE';
                return typeErr;
            }
            if (file.size > 10485760) {
                var sizeErr = new Error('Upload failed: source file is over the 10 MB limit.');
                sizeErr.code = 'ERR_UPLOAD_TOO_LARGE';
                return sizeErr;
            }
            if (file.size <= 0) {
                var emptyErr = new Error('Upload failed: the source file is empty.');
                emptyErr.code = 'ERR_UPLOAD_EMPTY';
                return emptyErr;
            }
            return null;
        },

        _startExtractProgress: function (button) {
            var labels = [
                'Checking chart match',
                'Reading source',
                'Extracting facts',
                'Verifying patient',
                'Updating sources'
            ];
            SourcesController._stopExtractProgress();
            SourcesController._extractProgressButton = button || null;
            SourcesController._extractProgressStep = 0;

            var render = function () {
                var btn = SourcesController._extractProgressButton;
                if (!btn) {
                    return;
                }
                var index = Math.min(SourcesController._extractProgressStep, labels.length - 1);
                btn.disabled = true;
                btn.innerHTML = '<span class="cp-sources-spinner" aria-hidden="true"></span>' + labels[index];
                SourcesController._extractProgressStep = Math.min(index + 1, labels.length - 1);
            };

            render();
            SourcesController._extractProgressTimer = window.setInterval(render, 2200);
        },

        _stopExtractProgress: function () {
            if (SourcesController._extractProgressTimer !== null) {
                window.clearInterval(SourcesController._extractProgressTimer);
                SourcesController._extractProgressTimer = null;
            }
            SourcesController._extractProgressButton = null;
            SourcesController._extractProgressStep = 0;
        },

        _sourceFromUploadResponse: function (resp) {
            if (!resp || !resp.document_id) {
                return null;
            }
            return {
                document_id: resp.document_id,
                filename: resp.filename || '',
                doc_type_guess: resp.doc_type_guess || 'lab_pdf',
                mimetype: resp.mimetype || 'application/pdf',
                preview_type: resp.preview_type || 'pdf'
            };
        },

        _rememberSourceDocument: function (source) {
            if (!source || !source.document_id) {
                return;
            }
            SourcesController._lastDocumentId = String(source.document_id);
            window.__CopilotLastUploadedDocumentId = SourcesController._lastDocumentId;
            if (typeof document !== 'undefined' && typeof CustomEvent === 'function') {
                document.dispatchEvent(new CustomEvent('copilot:source-document-selected', {
                    detail: {
                        pid: SourcesController.pid || '',
                        document_id: SourcesController._lastDocumentId,
                        doc_type: source.doc_type_guess || '',
                    },
                }));
            }
        },

        _isCompactRail: function () {
            return !!(SourcesController.$root
                && SourcesController.$root.classList
                && SourcesController.$root.classList.contains('cp-sources--inline'));
        },

        _restoreOpenEmrSession: function () {
            try {
                if (window.top && typeof window.top.restoreSession === 'function') {
                    window.top.restoreSession();
                    return;
                }
            } catch (e) {
                /* Cross-frame access can be blocked; fall through. */
            }
            try {
                if (window.parent && typeof window.parent.restoreSession === 'function') {
                    window.parent.restoreSession();
                }
            } catch (e2) {
                /* Best-effort only. */
            }
        },

        _isSessionTimeoutResponse: function (xhr) {
            var body = String((xhr && xhr.responseText) || '');
            var contentType = '';
            try {
                contentType = String(xhr.getResponseHeader('Content-Type') || '').toLowerCase();
            } catch (e) {
                contentType = '';
            }
            if (body.indexOf('/interface/login_screen.php?error=1') !== -1) {
                return true;
            }
            if (body.indexOf('w.top.timed_out') !== -1 || body.indexOf('session timeout') !== -1) {
                return true;
            }
            return contentType.indexOf('text/html') !== -1
                && (body.indexOf('login_screen.php') !== -1 || body.indexOf('OpenEMR Login') !== -1);
        },

        _sessionExpiredError: function () {
            var err = new Error('OpenEMR session expired.');
            err.code = 'ERR_OPENEMR_SESSION_EXPIRED';
            err.retryable = true;
            return err;
        },

        _errorFromResponse: function (resp, fallbackMessage) {
            var err = new Error(fallbackMessage);
            if (resp && resp.error_code) {
                err.code = String(resp.error_code);
                err.serverMessage = String(resp.error || resp.message || '');
                err.retryable = Boolean(resp.retryable);
                if (resp.document_id !== undefined) {
                    err.documentId = String(resp.document_id);
                }
            }
            return err;
        },

        _errorFromXhr: function (xhr, fallbackMessage) {
            if (SourcesController._isSessionTimeoutResponse(xhr)) {
                return SourcesController._sessionExpiredError();
            }
            var err = new Error(fallbackMessage);
            err.httpStatus = xhr.status;
            try {
                var parsed = JSON.parse(xhr.responseText || '{}');
                if (parsed && parsed.error_code) {
                    err.code = String(parsed.error_code);
                    err.serverMessage = String(parsed.error || parsed.message || '');
                    err.retryable = Boolean(parsed.retryable);
                    if (parsed.document_id !== undefined) {
                        err.documentId = String(parsed.document_id);
                    }
                }
            } catch (e) {
                /* Keep the transport-level fallback. */
            }
            return err;
        },

        _messageForError: function (err, context) {
            var code = err && err.code ? String(err.code) : '';
            var messages = {
                ERR_DUPLICATE_SOURCE: 'Duplicate source: this file is already attached to this chart.',
                ERR_SOURCE_UNAVAILABLE: 'Source file unavailable. Upload the file again.',
                ERR_PATIENT_MISMATCH: 'This document belongs to a different patient chart.',
                ERR_DOCUMENT_PATIENT_MISMATCH: 'Upload stopped: this file appears to belong to a different patient.',
                ERR_DOCUMENT_NOT_FOUND: 'Document not found. Refresh sources and try again.',
                ERR_INVALID_UPLOAD_TYPE: 'Upload failed: PDF, PNG, or JPEG files only.',
                ERR_UPLOAD_TOO_LARGE: 'Upload failed: source file is over the 10 MB limit.',
                ERR_UPLOAD_EMPTY: 'Upload failed: the source file is empty.',
                ERR_UPLOAD_MISSING: 'Choose a PDF, PNG, or JPEG before uploading.',
                ERR_PERMISSION_DENIED: 'You do not have document permission for this chart.',
                ERR_ACTIVE_PATIENT_MISMATCH: 'Upload stopped: refresh this chart before attaching a source.',
                ERR_CSRF_INVALID: 'Upload stopped: refresh this chart before attaching a source.',
                ERR_OPENEMR_SESSION_EXPIRED: 'OpenEMR session expired. Refresh this chart, then try again.',
                ERR_PROVIDER_UNAVAILABLE: 'Extraction provider unavailable. Retry in a minute.',
                ERR_UPLOAD_SAVE_FAILED: 'Upload failed: OpenEMR could not save the source file.'
            };
            if (messages[code]) {
                return messages[code];
            }
            if (err && err.serverMessage) {
                return String(err.serverMessage);
            }
            if (err && err.message && /timed out/i.test(err.message)) {
                return context === 'upload'
                    ? 'Upload timed out. Retry with the same PDF.'
                    : 'Extraction timed out. Retry the same source.';
            }
            if (context === 'upload') {
                return 'Upload failed. Try again or contact support.';
            }
            return 'Extraction failed. Try again or contact support.';
        },

        _escapeHtml: function (s) {
            var str = String(s == null ? '' : s);
            return str
                .replace(/&/g, '&amp;')
                .replace(/</g, '&lt;')
                .replace(/>/g, '&gt;')
                .replace(/"/g, '&quot;')
                .replace(/'/g, '&#39;');
        },

        /* Render a source filename as a clickable link. The href remains a
         * fallback, but source links carry the citation-chip contract so
         * the citation modal opens an in-page preview instead of a new tab. */
        _buildSourceLink: function (source, pid) {
            var label = SourcesController._escapeHtml(source.filename || ('document #' + source.document_id));
            var docId = SourcesController._escapeHtml(String(source.document_id || ''));
            var safePid = SourcesController._escapeHtml(String(pid || ''));
            var docType = SourcesController._escapeHtml(String(source.doc_type_guess || 'lab_pdf'));
            var mimeType = SourcesController._escapeHtml(String(source.mimetype || 'application/pdf'));
            var previewType = SourcesController._escapeHtml(String(source.preview_type || 'pdf'));
            var href = SourcesController._sourcePdfUrl(source.document_id || '', pid || '');
            return '<a class="cp-sources-filename cp-source-link cp-fact-chip" href="' + href + '" target="_blank" rel="noopener"'
                + ' data-document-id="' + docId + '"'
                + ' data-patient-id="' + safePid + '"'
                + ' data-source-type="' + docType + '"'
                + ' data-source-id="' + docId + '"'
                + ' data-mime-type="' + mimeType + '"'
                + ' data-preview-type="' + previewType + '"'
                + ' data-page="1"'
                + ' data-region=""'
                + ' data-quote=""'
                + '>' + label + '</a>';
        },

        _sourcePdfUrl: function (documentId, pid) {
            var ajaxUrl = SourcesController.ajaxUrl
                || ('clinical_copilot_ajax.php?site=' + encodeURIComponent(SourcesController._siteId()));
            return ajaxUrl
                + (ajaxUrl.indexOf('?') >= 0 ? '&' : '?')
                + 'action=retrieve_source_pdf'
                + '&pid=' + encodeURIComponent(pid || '')
                + '&document_id=' + encodeURIComponent(documentId || '')
                + '&csrf_token_form=' + encodeURIComponent(SourcesController.csrf || '');
        },

        _siteId: function () {
            var site = SourcesController._siteFromUrl(SourcesController.ajaxUrl || '')
                || SourcesController._siteFromUrl(window.location && window.location.href ? window.location.href : '');
            try {
                site = site || SourcesController._siteFromUrl(window.top && window.top.location ? window.top.location.href : '');
            } catch (e) {
                // Ignore cross-frame access restrictions; default site is safe for this deployment.
            }
            return site || 'default';
        },

        _siteFromUrl: function (rawUrl) {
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
    };

    /* Expose for tests + V8i hook-in. Read-only intent (do not mutate). */
    window.__CopilotSources = SourcesController;

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', SourcesController.init);
    } else {
        SourcesController.init();
    }
})();
