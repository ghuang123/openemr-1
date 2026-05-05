# V8i — PDF.js Bbox Citation Overlay

_Last Panther run outcome: **rendered**_

## Visual verification (Grace, morning)

**bbox visual correctness IS NOT VERIFIED OVERNIGHT** — the
Panther test only confirms the modal opens, the PDF host
renders, and the bbox layer is populated. Pixel accuracy of
the highlight requires a human eyeball pass.

Screenshots (repo-relative, host paths):
- Full page: `tests/eval/screenshots/v8i-bbox-pid30-ldl.png` (exists: yes)
- Modal-only: `tests/eval/screenshots/v8i-bbox-pid30-ldl-modal.png` (exists: yes)

## Bbox layer state

- Rectangles drawn: **0**
- Page-only fallback active: yes
- JS console error count: 2
  ```
  http://openemr/controller.php?document&retrieve&patient_id=30&document_id=-1&as_file=false&original_file=true&disable_exit=false&show_original=true&context=patient_picture - Failed to load resource: the server responded with a status of 403 (Forbidden)
  http://openemr/controller.php?document&retrieve&patient_id=30&document_id=999&as_file=false&original_file=true&disable_exit=false - Failed to load resource: the server responded with a status of 403 (Forbidden)
  ```

## Manual visual check (Grace's morning checklist)

1. Open `tests/eval/screenshots/v8i-bbox-pid30-ldl.png` and confirm the modal is centered
   over a dimmed backdrop.
2. Inside the modal, confirm a PDF page is visible (canvas).
3. Confirm a yellow translucent rectangle appears on top of
   the cited text. If the rectangle is far off the cited
   text, file V8i-followup with the screenshot attached.
4. Confirm the modal closes when clicking the backdrop or
   pressing Escape (manual smoke test).
