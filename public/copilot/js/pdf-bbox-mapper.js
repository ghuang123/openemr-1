/**
 * pdf-bbox-mapper.js — V8i
 *
 * Maps a citation region (Anthropic Citations-API character offsets) to
 * PDF coordinate rectangles by walking PDF.js text-layer text-spans.
 *
 * The mapper is intentionally tolerant, but it refuses to draw a misleading
 * rectangle: when neither the cited quote nor the offsets can be resolved it
 * returns an empty result and lets the caller explain that the citation text
 * was not located on the rendered page.
 *
 * Geometry note: each text-span produced by PDF.js text-layer rendering has
 * absolute pixel coordinates inside the .textLayer container (matched to
 * the rendered <canvas>). We assemble the highlight rectangles in those
 * same pixel coordinates, then place them in a sibling overlay layer so
 * scaling stays consistent.
 *
 * @module pdf-bbox-mapper
 */

(function attachBboxMapper(global) {
    'use strict';

    /**
     * Resolve the cited character range to a list of pixel rectangles in
     * .textLayer coordinate space.
     *
     * @param {object} region        - { start: int, end: int, quote: string }
     * @param {HTMLElement} textLayer - .textLayer element rendered by PDF.js
     * @param {object} [options]
     * @param {boolean} [options.preferQuoteFallback=true] If offset walk yields
     *   no rectangles, fall back to substring search by `region.quote`.
     * @returns {{rects: Array<{left:number,top:number,width:number,height:number}>, mode: string}}
     *   `mode` is one of:
     *     - "offsets"      offset walk succeeded
     *     - "quote_match"  fallback string search matched the quote
     *     - "page_only"    nothing matched and caller explicitly allowed page-only
     *     - "unmatched"    nothing matched
     */
    function mapRegionToRects(region, textLayer, options) {
        var opts = options || {};
        var preferQuoteFallback = opts.preferQuoteFallback !== false;
        var allowPageOnly = opts.allowPageOnly === true;

        if (!region || !textLayer) {
            return { rects: [], mode: allowPageOnly ? 'page_only' : 'unmatched' };
        }

        // Strategy 1 — character offsets walking text-spans.
        var byOffset = walkByOffsets(region, textLayer);
        if (byOffset.length > 0) {
            return { rects: mergeRects(byOffset), mode: 'offsets' };
        }

        // Strategy 2 — substring search by exact quote (handles offset drift).
        if (preferQuoteFallback && region.quote && region.quote.length > 0) {
            var byQuote = walkByQuote(region.quote, textLayer);
            if (byQuote.length > 0) {
                return { rects: mergeRects(byQuote), mode: 'quote_match' };
            }
        }

        return { rects: [], mode: allowPageOnly ? 'page_only' : 'unmatched' };
    }

    /**
     * Preferred V8j path: quote-match directly against PDF.js textContent,
     * then convert the contributing text items through the page viewport.
     * This avoids using Anthropic/PDF offset numbers as if they were PDF.js
     * text-layer offsets, which can draw a plausible-looking but wrong box.
     */
    function mapTextContentQuoteToRects(region, textContent, viewport, pdfjsLib) {
        if (!region || !region.quote || !textContent || !Array.isArray(textContent.items) || !viewport) {
            return { rects: [], mode: 'unmatched' };
        }

        var segments = buildTextContentSegments(textContent.items);
        if (segments.length === 0) {
            return { rects: [], mode: 'unmatched' };
        }

        var haystack = segments.map(function (segment) { return segment.normalized; }).join(' ');
        var needle = firstMatchingNeedle(region.quote, haystack);
        if (!needle) {
            return { rects: [], mode: 'unmatched' };
        }

        var hit = haystack.indexOf(needle);
        if (hit < 0) {
            return { rects: [], mode: 'unmatched' };
        }

        var rects = [];
        var matchStart = hit;
        var matchEnd = hit + needle.length;

        for (var i = 0; i < segments.length; i += 1) {
            var segment = segments[i];
            if (segment.end <= matchStart || segment.start >= matchEnd) {
                continue;
            }
            var localStart = Math.max(0, matchStart - segment.start);
            var localEnd = Math.min(segment.normalized.length, matchEnd - segment.start);
            var rect = rectForTextContentItem(segment.item, viewport, pdfjsLib, localStart, localEnd, segment.normalized.length);
            if (rect) {
                rects.push(rect);
            }
        }

        return { rects: mergeRects(rects), mode: 'text_content_quote' };
    }

    function buildTextContentSegments(items) {
        var segments = [];
        var cursor = 0;

        for (var i = 0; i < items.length; i += 1) {
            var raw = items[i] && typeof items[i].str === 'string' ? items[i].str : '';
            var normalized = normalizeText(raw);
            if (!normalized) {
                continue;
            }
            if (cursor > 0) {
                cursor += 1; // separator added by haystack join
            }
            segments.push({
                item: items[i],
                normalized: normalized,
                start: cursor,
                end: cursor + normalized.length,
            });
            cursor += normalized.length;
        }

        return segments;
    }

    function firstMatchingNeedle(quote, haystack) {
        var candidates = quoteCandidates(quote);
        for (var i = 0; i < candidates.length; i += 1) {
            if (candidates[i] && haystack.indexOf(candidates[i]) >= 0) {
                return candidates[i];
            }
        }
        return '';
    }

    function quoteCandidates(quote) {
        var normalized = normalizeText(quote);
        var candidates = [];
        var seen = {};

        function add(value) {
            var candidate = normalizeText(value);
            if (candidate.length < 3 || seen[candidate]) {
                return;
            }
            seen[candidate] = true;
            candidates.push(candidate);
        }

        add(normalized);
        add(normalized.replace(/\s+\[[a-z]+\]$/i, ''));
        add(normalized.replace(/\s+(?:optimal|desirable|normal|reference range)\b.*$/i, ''));

        var valueMatch = quote.match(/^(.{3,90}?\b\d+(?:\.\d+)?(?:\/\d+)?\s*(?:mg\/dL|mmol\/L|mL\/min\/1\.73m(?:2|3|²)|U\/L|IU|%|mmHg)?)/i);
        if (valueMatch) {
            add(valueMatch[1]);
        }

        var firstSentence = quote.split(/[.;\n]/)[0] || '';
        add(firstSentence);

        return candidates.sort(function (a, b) { return b.length - a.length; });
    }

    function normalizeText(value) {
        return String(value || '')
            .replace(/[‐-‒–—―]/g, '-')
            .replace(/\u00a0/g, ' ')
            .replace(/\s+/g, ' ')
            .trim()
            .toLowerCase();
    }

    function rectForTextContentItem(item, viewport, pdfjsLib, localStart, localEnd, normalizedLength) {
        if (!item || !Array.isArray(item.transform) || item.transform.length < 6) {
            return null;
        }

        var tx = pdfjsLib && pdfjsLib.Util && typeof pdfjsLib.Util.transform === 'function'
            ? pdfjsLib.Util.transform(viewport.transform, item.transform)
            : multiplyTransforms(viewport.transform, item.transform);
        if (!Array.isArray(tx) || tx.length < 6) {
            return null;
        }

        var height = Math.sqrt((tx[2] * tx[2]) + (tx[3] * tx[3]));
        var itemHeight = (typeof item.height === 'number' ? item.height : 0) * (viewport.scale || 1);
        if (!isFinite(height) || height <= 0) {
            height = itemHeight > 0 ? itemHeight : 10 * (viewport.scale || 1);
        } else if (itemHeight > height) {
            height = itemHeight;
        }

        var width = (typeof item.width === 'number' ? item.width : 0) * (viewport.scale || 1);
        if (!isFinite(width) || width <= 0) {
            width = Math.max(8, normalizeText(item.str || '').length * height * 0.55);
        }

        var textLength = Math.max(1, normalizedLength || normalizeText(item.str || '').length);
        var startFrac = Math.max(0, Math.min(1, localStart / textLength));
        var endFrac = Math.max(startFrac, Math.min(1, localEnd / textLength));
        var clippedLeft = tx[4] + (width * startFrac);
        var clippedWidth = Math.max(2, width * Math.max(0.02, endFrac - startFrac));

        return {
            left: clippedLeft,
            top: tx[5] - height,
            width: clippedWidth,
            height: height * 1.15,
        };
    }

    function multiplyTransforms(a, b) {
        if (!Array.isArray(a) || a.length < 6) {
            a = [1, 0, 0, 1, 0, 0];
        }
        return [
            a[0] * b[0] + a[2] * b[1],
            a[1] * b[0] + a[3] * b[1],
            a[0] * b[2] + a[2] * b[3],
            a[1] * b[2] + a[3] * b[3],
            a[0] * b[4] + a[2] * b[5] + a[4],
            a[1] * b[4] + a[3] * b[5] + a[5],
        ];
    }

    /**
     * Walk text-spans accumulating character lengths until we cross
     * `region.start`, then keep accumulating bounding rectangles until we
     * pass `region.end`. Each contributing span yields one rectangle clipped
     * to the active sub-range.
     */
    function walkByOffsets(region, textLayer) {
        var spans = textLayer.querySelectorAll('span');
        if (!spans || spans.length === 0) {
            return [];
        }
        var start = Math.max(0, region.start | 0);
        var end = Math.max(start, region.end | 0);
        if (end <= start) {
            return [];
        }

        var rects = [];
        var charCursor = 0;
        var hostRect = textLayer.getBoundingClientRect();

        for (var i = 0; i < spans.length; i += 1) {
            var span = spans[i];
            var text = span.textContent || '';
            var spanStart = charCursor;
            var spanEnd = charCursor + text.length;

            if (spanEnd <= start) {
                charCursor = spanEnd;
                continue;
            }
            if (spanStart >= end) {
                break;
            }

            // Compute clipped sub-range inside this span.
            var subStart = Math.max(0, start - spanStart);
            var subEnd = Math.min(text.length, end - spanStart);

            var clientRect = computeSpanRectForSubrange(span, text, subStart, subEnd);
            if (clientRect) {
                rects.push({
                    left: clientRect.left - hostRect.left,
                    top: clientRect.top - hostRect.top,
                    width: clientRect.width,
                    height: clientRect.height,
                });
            }
            charCursor = spanEnd;
        }
        return rects;
    }

    /**
     * Find the cited quote inside textLayer by concatenating span texts and
     * substring-matching. Used as a forgiving fallback when offsets drift.
     */
    function walkByQuote(quote, textLayer) {
        var normalized = quote.replace(/\s+/g, ' ').trim();
        if (normalized.length === 0) {
            return [];
        }
        var spans = textLayer.querySelectorAll('span');
        if (!spans || spans.length === 0) {
            return [];
        }
        var concat = '';
        var index = [];
        for (var i = 0; i < spans.length; i += 1) {
            var t = spans[i].textContent || '';
            for (var c = 0; c < t.length; c += 1) {
                index.push({ span: spans[i], offset: c });
            }
            concat += t;
        }
        var hit = concat.toLowerCase().indexOf(normalized.toLowerCase());
        if (hit < 0) {
            return [];
        }
        var hostRect = textLayer.getBoundingClientRect();
        var rects = [];
        var spanRunStart = hit;
        var currentSpan = index[spanRunStart].span;
        var currentLocalStart = index[spanRunStart].offset;
        for (var j = hit + 1; j <= hit + normalized.length; j += 1) {
            var nextEntry = j < index.length ? index[j] : null;
            var spanChange = !nextEntry || nextEntry.span !== currentSpan;
            if (spanChange) {
                var localEnd = (nextEntry && nextEntry.span === currentSpan)
                    ? nextEntry.offset
                    : (currentSpan.textContent || '').length;
                var clientRect = computeSpanRectForSubrange(
                    currentSpan,
                    currentSpan.textContent || '',
                    currentLocalStart,
                    localEnd
                );
                if (clientRect) {
                    rects.push({
                        left: clientRect.left - hostRect.left,
                        top: clientRect.top - hostRect.top,
                        width: clientRect.width,
                        height: clientRect.height,
                    });
                }
                if (!nextEntry) {
                    break;
                }
                currentSpan = nextEntry.span;
                currentLocalStart = nextEntry.offset;
            }
        }
        return rects;
    }

    /**
     * Use a Range to get the bounding rect of a sub-range of a text-span's
     * first text node. Returns null if the range cannot be measured.
     */
    function computeSpanRectForSubrange(span, text, subStart, subEnd) {
        if (subEnd <= subStart) {
            return null;
        }
        var node = span.firstChild;
        if (!node || node.nodeType !== 3 /* TEXT_NODE */) {
            // span has no direct text node — approximate with the span box.
            var box = span.getBoundingClientRect();
            return {
                left: box.left,
                top: box.top,
                width: box.width,
                height: box.height,
            };
        }
        try {
            var range = span.ownerDocument.createRange();
            range.setStart(node, Math.min(subStart, node.length));
            range.setEnd(node, Math.min(subEnd, node.length));
            var rect = range.getBoundingClientRect();
            range.detach && range.detach();
            if (rect.width === 0 && rect.height === 0) {
                var fallback = span.getBoundingClientRect();
                return {
                    left: fallback.left,
                    top: fallback.top,
                    width: fallback.width,
                    height: fallback.height,
                };
            }
            return {
                left: rect.left,
                top: rect.top,
                width: rect.width,
                height: rect.height,
            };
        } catch (_err) {
            return null;
        }
    }

    /**
     * Merge rectangles that share the same line so we draw one bar per line
     * instead of one rect per glyph. Line membership = top/height proximity.
     */
    function mergeRects(rects) {
        if (rects.length <= 1) {
            return rects.slice();
        }
        var sorted = rects.slice().sort(function (a, b) {
            if (a.top !== b.top) {
                return a.top - b.top;
            }
            return a.left - b.left;
        });
        var merged = [];
        var current = Object.assign({}, sorted[0]);
        for (var i = 1; i < sorted.length; i += 1) {
            var r = sorted[i];
            var sameLine = Math.abs(r.top - current.top) <= Math.max(2, current.height * 0.3)
                && Math.abs(r.height - current.height) <= Math.max(2, current.height * 0.3);
            if (sameLine && r.left <= current.left + current.width + 4) {
                var right = Math.max(current.left + current.width, r.left + r.width);
                current.left = Math.min(current.left, r.left);
                current.width = right - current.left;
                current.height = Math.max(current.height, r.height);
            } else {
                merged.push(current);
                current = Object.assign({}, r);
            }
        }
        merged.push(current);
        return merged;
    }

    /**
     * Parse a chip's `data-region` attribute into the region object the
     * mapper expects. The attribute may be a JSON object (preferred) or a
     * shorthand string `start:end` for crude integration.
     */
    function parseRegionAttr(raw) {
        if (raw === null || raw === undefined) {
            return null;
        }
        var trimmed = String(raw).trim();
        if (trimmed.length === 0) {
            return null;
        }
        if (trimmed.charAt(0) === '{') {
            try {
                var parsed = JSON.parse(trimmed);
                return {
                    start: typeof parsed.start === 'number' ? parsed.start : 0,
                    end: typeof parsed.end === 'number' ? parsed.end : 0,
                    quote: typeof parsed.quote === 'string' ? parsed.quote : '',
                };
            } catch (_err) {
                return null;
            }
        }
        var m = trimmed.match(/^(\d+):(\d+)$/);
        if (m) {
            return { start: parseInt(m[1], 10), end: parseInt(m[2], 10), quote: '' };
        }
        return null;
    }

    var api = {
        mapRegionToRects: mapRegionToRects,
        mapTextContentQuoteToRects: mapTextContentQuoteToRects,
        parseRegionAttr: parseRegionAttr,
        // exposed for unit tests:
        _mergeRects: mergeRects,
        _quoteCandidates: quoteCandidates,
    };

    if (typeof module === 'object' && module.exports) {
        module.exports = api;
    }
    global.OpenEMRCopilotPdfBboxMapper = api;
}(typeof window !== 'undefined' ? window : globalThis));
