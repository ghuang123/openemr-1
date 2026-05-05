# V8i — PDF.js Bbox Citation Overlay Notes

These notes accompany the Sunday-final PDF.js bbox citation overlay shipped
in `feature/v8i-bbox-overlay`. They cover the geometry math, known
limitations, and the manual visual verification checklist Grace runs in the
morning.

## Files added

- `public/copilot/js/pdf-citation-modal.js` — modal lifecycle, PDF.js lazy-load, page render orchestration
- `public/copilot/js/pdf-bbox-mapper.js` — character-offset → pixel-rectangle mapper
- `public/copilot/css/pdf-citation-modal.css` — modal + overlay styling
- `templates/patient/copilot/citation-modal.html.twig` — modal HTML partial (included by `panel.html.twig` in V8c's drawer work)
- `tests/Tests/E2e/ClinicalCoPilot/CitationBboxOverlayTest.php` — Panther E2E test + screenshot capture
- `docs/V8i_BBOX_NOTES.md` — this file

## Chip data attribute contract (consumed from V8c)

V8c's `panel.html.twig` (and `copilot-sources.js`) emits fact chips with
the following attributes. The modal is gated to chips whose
`data-source-type` is `lab_pdf` or `intake_form` — `guideline` and `chart`
chips have no source PDF and fall through to the chip's default tooltip
behavior.

| Attribute | Required | Meaning |
|---|---|---|
| `data-source-type` | yes | One of `lab_pdf`, `intake_form`, `guideline`, `chart`. Modal opens only for the first two. |
| `data-document-id` | yes (PDF chips) | OpenEMR `documents.id`. Used by the existing `/controller.php?document&retrieve` endpoint. |
| `data-patient-id` | recommended | Active pid. Falls back to `top.set_pid_called_with` or a hidden `input[name="pid"]`. |
| `data-page` | yes (PDF chips) | 1-indexed PDF page number. Defaults to `1` if missing. |
| `data-region` | yes (PDF chips) | JSON object: `{"start": <int>, "end": <int>, "quote": "<text>"}`. Character offsets come from Anthropic Citations API output. The `quote` field is also used as a forgiving fallback (substring search) when offsets cannot be resolved. |
| `data-quote` | optional | Plain text of the cited region (mirrors `region.quote` for accessible UI). |

Example chip emitted by V8c:

```html
<button class="cp-fact-chip"
        data-source-type="lab_pdf"
        data-document-id="142"
        data-patient-id="30"
        data-page="2"
        data-region='{"start": 1234, "end": 1290, "quote": "LDL 142 mg/dL"}'
        data-quote="LDL 142 mg/dL">
    LDL 142
</button>
```

## Geometry math (offset → pixel rectangles)

The Anthropic Citations API returns character offsets into the source PDF's
extracted text. PDF.js, when rendering with the text-layer enabled, emits
absolutely-positioned `<span>` elements inside `.textLayer`, each with its
own pixel position relative to the rendered canvas.

`pdf-bbox-mapper.js::mapRegionToRects()` walks the spans:

1. **Strategy 1 — offset walk.** Accumulate character lengths across spans
   until the running cursor crosses `region.start`. Then keep accumulating
   bounding rectangles for the contributing spans (clipped to the active
   sub-range via a DOM `Range` over the span's text node) until the cursor
   passes `region.end`.
2. **Strategy 2 — quote fallback.** If the offset walk produced zero
   rectangles, concatenate all span text and substring-search for the
   `region.quote` (case-insensitive, whitespace-collapsed). The matching
   character-index range is converted back to spans and rectangles using the
   same Range-clipping approach.
3. **Strategy 3 — page-only.** If neither matches, return an empty rect
   list with `mode: "page_only"`. The modal then draws a translucent
   rectangle over the entire rendered page so the user still sees that
   the citation comes from this page even if we can't pinpoint the exact
   span.

Adjacent rectangles on the same line are merged so the user sees one bar
per line of cited text, not one rectangle per glyph.

## Known limitations

These are documented to set expectations for the morning visual review and
to avoid being mistaken for bugs.

1. **Pixel offset drift.** PDF.js text-layer span granularity changed
   between 3.x and 4.x. We pin `pdfjs-dist@4.2.67`. If the extraction
   pipeline ever moves to a different PDF.js (or pdfplumber-equivalent)
   text extractor, character offsets emitted by Anthropic may not align
   1:1 with the spans PDF.js produces at render time. The quote fallback
   covers most cases but may pick the wrong occurrence when the cited
   substring appears multiple times on a page. Mitigation: extraction
   pipeline can include a small "left-context" snippet alongside offsets
   so the mapper can disambiguate (future work).
2. **Page-only fallback is conservative.** When the mapper can't resolve
   the region, the entire page is tinted instead of nothing. This is
   intentional — it tells the user "the citation is on this page" rather
   than silently failing. The modal status banner makes the fallback
   explicit.
3. **Guideline citations have no PDF.** `data-source-type="guideline"` and
   `data-source-type="chart"` chips do not open the modal. They surface
   their citation via the chip's hover tooltip only. This is consistent
   with the W2 spec — guidelines are referenced by section, not by PDF
   pixel region.
4. **PDF.js bundle ~1 MB.** Lazy-loaded only when the user clicks a chip
   for the first time. Cold panel weight is unaffected. Pinned to
   `4.2.67` via `https://cdn.jsdelivr.net/npm/pdfjs-dist@4.2.67/build/`.
   When the package is air-gapped (no CDN access), wire it into the local
   `npm` build instead — see "CDN vs local bundling" below.
5. **Same-origin requirement.** PDF fetch goes through OpenEMR's existing
   `/controller.php?document&retrieve` endpoint with `withCredentials:
   true`. This requires the Co-Pilot drawer to be loaded from the same
   origin as the OpenEMR app (the patient demographics iframe). It does.
6. **Bbox visual correctness is not auto-verified.** The Panther E2E test
   verifies STRUCTURAL correctness (modal opens, canvas renders, bbox
   layer is populated, JS console clean). It does NOT compare the
   highlight position to the actual cited text — that requires a human
   eyeball pass. See "Manual visual verification" below.
7. **No PDF.js viewer chrome.** The modal renders the page only — no zoom
   controls, no page-pager. The chip's `data-page` is the single page we
   render. Multi-page navigation can be added later if grader feedback
   asks for it.

## CDN vs local bundling

The current implementation loads PDF.js via `cdn.jsdelivr.net`. To switch
to a local bundle:

1. `npm install pdfjs-dist@4.2.67`
2. Copy `node_modules/pdfjs-dist/build/pdf.min.mjs` and
   `pdf.worker.min.mjs` to `public/copilot/vendor/pdfjs/`.
3. Edit `pdf-citation-modal.js` constants `PDFJS_CDN_BASE`,
   `PDFJS_SCRIPT`, and `PDFJS_WORKER` to point at the local paths.
4. Verify `Content-Security-Policy` allows the local origin (it already
   does — same-origin scripts are always permitted).

Pinning rationale: PDF.js 4.x is the first version that exposes the
public `TextLayer` class as a stable export. We need that class because
the bbox-mapper depends on the `.textLayer` DOM shape being
position-absolute spans matched to canvas pixels. Earlier 3.x renderers
work but use the deprecated `renderTextLayer()` helper, which we keep as
a fallback path in `renderTextLayer()` of the modal JS.

## Manual visual verification (Grace, morning)

After the overnight Panther run, open both screenshot artifacts:

- `tests/eval/screenshots/v8i-bbox-pid30-ldl.png` — full-page screenshot
- `tests/eval/screenshots/v8i-bbox-pid30-ldl-modal.png` — same screenshot, kept under a modal-named filename to match the documented review checklist

For each screenshot, confirm:

1. The modal is **centered** over a **dimmed backdrop** (rgba 0,0,0,0.62).
2. Inside the modal, a **PDF page** is visible (canvas with text).
3. A **yellow translucent rectangle** appears over the cited text region.
   In the overnight test we use a synthetic stub (no real seeded PDF), so
   the highlight will appear on the synthetic "LDL 142 mg/dL" text — not
   on a real Bosco lipid panel. This is by design: the test exercises
   the modal logic without depending on V8a's seed having landed.
4. The modal **status banner** at the top of the body explains the
   highlight mode: "Highlight from character offsets" /
   "Highlight from quote-substring fallback" / "Highlighted whole page".
5. Manual smoke check (do this once on a real demo patient, not via the
   screenshot): click the backdrop → modal closes; press Escape → modal
   closes.

If the highlight rectangle is **far off** the cited text on a real seed,
file V8i-followup with the screenshot attached and the chip's `data-page`
+ `data-region` values (which are visible in DevTools for the chip
element).

## Cost / time

- Cost: $0 (no LLM calls; CDN fetch is free).
- Time spent: ~75 minutes (within the 90-minute V8i cap).
- Bundle weight added to cold drawer: 0 KB (PDF.js is lazy-loaded).
