# Clinical Co-Pilot — Target User and Use Cases

## Summary

This document defines the target user, workflow, and use cases for the Clinical Co-Pilot.

The product is being built for one narrow user and one narrow job:

- **User:** one family medicine physician in a 2 to 5 provider outpatient clinic using OpenEMR.
- **Job:** help that physician prepare for the next scheduled follow-up visit in the short window after opening one patient chart and before entering the exam room.

This is not a product for all physicians, all clinical roles, or all care settings. It is not designed for ED intake, inpatient rounding, procedure-heavy specialty workflows, population management, or back-office administration.

In this project, useful does not mean "answer any medical question." Useful means:

- identify what changed in the chart data the current environment actually supports,
- identify what is uncertain or incomplete,
- and turn that uncertainty into a few concrete questions the physician can ask the patient during the visit.

The product should only be built around behaviors that the local OpenEMR environment can support. It must not imply access to richer outside records, broad longitudinal history across systems, or document sources that are not present in the current environment.

## Target user

### User definition

**Target user:** one family medicine physician using OpenEMR in a 2 to 5 provider outpatient clinic.

### Practice archetype

- Small ambulatory clinic, not a hospital.
- Scheduled outpatient follow-up visits, not ED intake and not inpatient rounding.
- One patient chart open at a time.
- The physician performs their own pre-visit chart review.
- In the assumed workflow for this version, the physician performs their own pre-visit chart review without a dedicated prep step from a nurse, MA, scribe, or care coordinator.
- The initial version assumes manual invocation by the physician. It does not assume background summarization on every chart open.

### What this user is not

- Not an ED resident.
- Not a hospitalist.
- Not a nurse or MA.
- Not a specialist with a procedure-heavy workflow.
- Not an administrator, biller, or compliance officer.

### Why this user

This user is the best fit for the current project because:

1. The project case is centered on a physician who has a short between-patient chart review window and needs patient-specific context quickly.
2. OpenEMR in this repo supports an outpatient chart workflow more naturally than a hospital workflow.
3. The current audit and demo environment point to chart-quality and trust problems, not broad missing-knowledge problems.
4. The supported local data is small, chart-centric, and ambulatory enough to justify a narrow pre-visit use case, but not a broad cross-setting assistant.

## Workflow

### Exact workflow moment

The primary workflow moment is **after the physician opens a patient chart and before they enter the exam room**.

The physician is already inside the normal OpenEMR workflow. The agent is not a standalone dashboard, not a population report, and not a schedule-wide batch summarizer.

### Entry point

The entry point is the **patient summary/chart view** for the currently selected patient in OpenEMR.

The physician has already selected the patient through the normal clinic workflow and is now trying to get oriented before the conversation starts.

### Trigger

The initial trigger is **manual invocation by the physician**.

This version does not assume automatic chart summarization on every chart open. Manual invocation keeps the workflow explicit, avoids unnecessary PHI processing, and avoids fetching or generating summaries when the physician does not want help.

**Manual invocation is the human-in-the-loop (HITL) mechanism for the pre-visit briefing.** The physician explicitly triggers each briefing and reads the output before entering the room. The system takes no autonomous actions, writes nothing to the chart, and makes no clinical decisions on its own. Every output is advisory and requires the physician to act on it.

**For in-visit auto-insight, the session start is the HITL gate.** Once the physician manually starts a voice session, detected questions trigger chart lookups automatically without additional physician input. The physician retains full control: the auto-insight toggle can be switched off at any time, and the session can be stopped immediately. No audio leaves the browser; transcription runs locally via the Web Speech API.

### Product definitions used in this version

- **One patient at a time** means the agent only operates on the patient currently open in OpenEMR.
- **Last visit** means the most recent encounter visible in OpenEMR for the current patient in the local environment.
- **Current environment** means the local OpenEMR demo environment used in this project. It does not include outside hospitals, external HIE data, or document history that is not initialized and visible in this environment.

### Supported data sources in this version

In this version, the agent may rely on:

- the currently selected patient context in OpenEMR,
- medication records available in the chart (`lists` table, `type = 'medication'`),
- allergy records available in the chart (`lists` table, `type = 'allergy'`),
- active problems from the problem list (`lists` table, `type = 'medical_problem'`),
- encounter rows available in the local environment (up to 5 most recent),
- SOAP note content (Subjective, Objective, Assessment, Plan) from the `form_soap` table, providing the clinical narrative and doctor's reasoning,
- other note content available in the local environment (up to 5 most recent),
- the most recent vitals record (`form_vitals`),
- active clinical reminders computed by the OpenEMR rules engine,
- and recent lab results (up to 10 most recent).

It must not assume:

- external clinical records,
- richer multi-system longitudinal history,
- initialized CouchDB document history unless it is actually present and visible,
- or hidden data sources outside the local OpenEMR environment.

### What happens in the 30-90 seconds before the agent is opened

Right before using the agent, the physician is doing a fast manual scan of the chart:

- looking at the patient summary,
- checking the medication list and allergy list,
- looking at the most recent visible encounter or note,
- trying to remember what changed since the most recent visible encounter,
- and deciding what needs to be verified with the patient before making decisions.

This is the weak point in the current workflow. OpenEMR can display raw chart sections, but it does not answer the physician's operational question:

**What matters right now, what is uncertain, and what should I ask about first?**

### What the physician does with the output

The physician uses the output in three ways:

1. to get oriented before entering the room,
2. to decide which chart items need verification during the visit,
3. and to ask better opening questions when medication status, allergy details, or recent encounter context is unclear.

The output is only useful if it changes what the physician asks or checks in the room. If it is just a prettier restatement of what is already obvious on the page, it is not worth using.

## Why the current OpenEMR workflow fails for this user

For this user, the current workflow has four problems:

1. **Important information is split across sections.** The physician has to mentally combine medications, allergies, encounters, and note content in a short amount of time.
2. **The chart does not surface uncertainty.** A medication with no dates and an allergy with no reaction still appear as chart entries even when their current meaning is unclear.
3. **The chart does not translate gaps into next actions.** It does not help the physician convert "missing data" into "questions to ask the patient."
4. **The chart encourages over-trust in recorded data.** A source-backed but stale or incomplete entry can still lead to a wrong clinical assumption if the system presents it without qualification.

This is why the need is not just "better search" or "more panels." The real need is synthesis plus uncertainty handling in the workflow moment where the physician actually has to act.

## Primary use case

### Pre-visit briefing for one patient

**Job to be done:**

After opening one patient's chart, the physician wants one short answer to:

**What changed, what matters, and what do I need to verify with the patient before I start the visit?**

### What the physician asks

- "What changed since the last visit?"
- "What should I know before I walk in?"
- "What in this chart is unclear or missing?"

### What "last visit" means here

In this version, "last visit" means the most recent encounter visible in OpenEMR for the current patient in the local environment.

If no prior visible encounter exists, the agent should say that comparison is limited and focus on current chart uncertainty instead of pretending there is a meaningful historical comparison.

### What the agent should return

- A short patient-specific briefing grounded only in supported chart data.
- Explicit uncertainty, not hidden uncertainty.
- Follow-up questions the physician can ask the patient when the chart does not resolve a gap.
- No unsupported medical conclusions.

Examples of acceptable phrasing:

- "Lisinopril is listed, but there is no start or end date, so current status is unknown based on the chart alone." *(Audit Finding 4.1 — `lists.begdate` and `lists.enddate` are NULL on every medication record in the demo environment)*
- "Penicillin is listed as an allergy, but no reaction is documented." *(Audit Finding 4.2 — `lists.reaction` is empty for the penicillin allergy record)*
- "The most recent encounter note is from [date]. Context may not reflect current status." *(Audit Finding 4.3 — copy-forward note structure; "most recent" does not mean "current")*
- "There is only one visible encounter in this environment, so change since a prior visit cannot be compared here." *(Audit Finding 3.3 — CouchDB document store is uninitialized; no external visit history available)*

### Why an agent is the right solution here

A dashboard or static summary card could show the medication list, allergy list, and latest encounter or note. That does not solve the user's actual problem.

The physician's real need is to ask a cross-cutting question in plain language and get one synthesized answer that spans multiple chart sections.

An agent is justified here for three specific reasons:

1. **Cross-section synthesis:** the question requires combining multiple chart sections into one answer, not just improving the display of one section.
2. **Follow-up clarification:** the physician may immediately ask "why is that uncertain?" or "which med are you talking about?" and get a direct answer in the same interaction.
3. **Uncertainty-to-question translation:** when the data is incomplete, the useful output is not just a warning badge. It is a short set of patient questions the physician can use in the room.

If this task could be solved by a sorted list plus a few badges, an agent would be the wrong product. The justification for an agent is the need for synthesis, clarification, and conversion of chart gaps into usable visit questions.

## Use case: clarify a flagged chart item during pre-visit review

### Scenario

The briefing surfaces a flagged item — a medication with no dates, an allergy with no reaction, a note older than a year. The physician asks a follow-up question about that specific item before entering the room.

### Trigger

The physician reads the briefing output and submits a follow-up question into the same agent interface — by typing, or by using the voice session to dictate and then submitting. The trigger is explicit physician action responding to something the briefing surfaced — not an automatic drill-down. The physician chooses what to clarify and when.

### Job to be done

Get one direct answer about one specific chart gap without reopening tabs or hunting through sections manually.

### Example questions

- "Is this allergy reaction documented anywhere in the chart?"
- "Why did you say this medication status is unknown?"
- "What part of the chart supports that statement?"

### What the agent should return

- A direct answer tied to supported patient-record data.
- A clear statement when the needed detail is absent from the chart.
- A suggested patient question when the chart does not resolve the issue.

### Why an agent is the right solution here

A static summary card surfaces a flag. It cannot answer the physician's next question without forcing them back into manual chart navigation. The agent keeps the physician in one flow — briefing, one clarification, then into the room — without requiring a tab change or a chart reload.

## Use case: resolve one medication or allergy uncertainty surfaced by the briefing

### Scenario

The briefing flags that a medication or allergy record has incomplete data. The physician asks the agent to confirm exactly what the chart contains for that specific record before deciding whether to verify with the patient.

### Trigger

Follow-up text input in the same session as the pre-visit briefing. The physician is still in chart review, not yet in the room.

### Job to be done

Get a precise, chart-grounded answer about a single medication or allergy record — specifically what fields are populated, what fields are empty, and what the absence of a field means for clinical decision-making.

### What the agent should return

- The exact values from the relevant `lists` record: `title`, `begdate`, `enddate`, `reaction`, `comments`.
- An explicit statement for each null or empty field: "No start date recorded," "Reaction not documented."
- One suggested patient question per gap: "You have penicillin listed as an allergy — can you describe the reaction you had?"
- No inference about what the missing field probably contains.

### Why an agent is the right solution here

The medication and allergy tabs in OpenEMR display what is there. They do not tell the physician what is missing or what that absence means. *(Audit Finding 4.1 — NULL dates on every medication record; Audit Finding 4.2 — empty reaction field on penicillin allergy)* The agent converts a silent empty field into an actionable clinical question. That translation — from missing data to patient question — is not something a display panel can do.

---

## Use case: in-visit auto-insight during a voice session

### Scenario

The physician is in the exam room with the patient. A question comes up — about a medication, an allergy, a lab result. Rather than stopping to navigate the chart, the physician has already started a voice session in the co-pilot panel. The system detects the question in the live transcript and looks up the relevant chart context automatically.

### Trigger

The physician manually starts a voice session from within the co-pilot panel. Once the session is active, the system detects clinical questions in the live transcript using rule-based lexical heuristics — interrogative markers (`what`, `is`, `are`, `how`, etc.), inverted subject-auxiliary patterns, and trailing question marks — and automatically fires a chart lookup without the physician having to type or tap anything.

This is not autonomous background activity. The physician started the session intentionally, and the session can be stopped or the auto-insight toggle can be switched off at any time. No audio leaves the browser; transcription runs locally via the Web Speech API.

### Job to be done

Get chart-grounded context for questions that come up mid-visit without interrupting the patient conversation to navigate tabs.

### Example questions detected automatically

- "Are you still taking metformin?" → agent checks medication record, surfaces date/status uncertainty
- "What was your last A1C?" → agent checks lab results, reports most recent value and date
- "Have you had a reaction to penicillin before?" → agent surfaces documented allergy with missing reaction field

### What the agent returns

- The same chart-grounded answer as a manual clarify call — same verification, same uncertainty language, same suggested patient question when chart data is incomplete.
- An "Auto-Insight" badge distinguishes automatically triggered answers from manually submitted ones.
- Detected questions are marked in the live transcript so the physician can see what triggered each lookup.

### Why the current workflow fails here

When a chart question comes up mid-visit today, the physician has two options:

1. **Break the conversation.** Stop making eye contact, unlock the screen, navigate to the right tab, find the entry, read it, return to the conversation. The patient pauses. The rhythm is gone. For a 90-second question like "are you still on metformin?" this is a disproportionate interruption.
2. **Rely on memory.** Trust that they remembered the medication list from the pre-visit scan. Risk acting on a stale or incorrect assumption.

Neither option is good. The physician already said the question out loud — to the patient. They were going to say it regardless. The chart lookup is the only step that costs them anything.

### Why an agent is the right solution here

The physician speaks the question naturally as part of the patient conversation. The system overhears it, recognizes it as a clinical question, and surfaces the chart-grounded context — while the patient is still responding. By the time the physician needs to act on the answer, it is already in the panel.

No additional workflow step. No tab switch. No broken eye contact. The physician gets more accurate chart context while giving the patient a better experience of being heard rather than watched while their doctor navigates a screen.

A static summary card cannot do this. It is fixed at the moment the briefing was generated. It cannot respond to what is actually said in the room.

---

## Safety and boundary conditions

These are not separate user workflows, but they define what this user can trust the system to do.

- The agent must operate inside the logged-in user's existing access rights and must not create an AI superuser path.
- If medication status is unclear because dates are missing, the agent must say status is unknown rather than assuming the medication is active.
- If an allergy is listed without a reaction, the agent must say reaction not documented rather than inferring one.
- If the source is missing, ambiguous, or too thin to support a claim, the agent must return uncertainty plus a suggested patient question rather than a confident answer.
- If the local environment does not contain outside documents or richer historical data, the agent must not imply that it reviewed them.
- The agent must stay chart-grounded. It is not a diagnostic engine, treatment recommender, or autonomous clinical decision-maker.

## Why this user would actually choose the agent

This physician would choose the Clinical Co-Pilot only if it is faster than manual chart scanning **and** more useful than a static summary card.

That means the product must do four things the current workflow does not do well:

1. answer "what changed?" across multiple chart sections in one step,
2. explain uncertainty in plain language,
3. turn incomplete chart data into concrete patient questions the physician can use immediately,
4. and surface chart context for questions that arise during the visit — without requiring the physician to break the patient conversation to navigate the EHR.

If it cannot do those four things reliably, then a better summary widget and a better chart layout are the right products. The justification for an agent is only valid when the task requires synthesis, clarification, and real-time responsiveness that a display panel cannot provide.

---

## Out of scope for this version

These capabilities are explicitly excluded from the MVP. Each exclusion is a deliberate decision, not an oversight.

| Capability | Reason excluded |
|---|---|
| Order entry or prescription writing | Write operations to `prescriptions` or `procedure_order` require a separate human-in-the-loop signing step not present in this MVP; liability without it is unacceptable |
| Diagnostic suggestion or differential diagnosis | Requires clinical reasoning validation outside the submission timeline; BAA with LLM provider must be formally confirmed before any PHI-inclusive inference |
| CCDA document parsing | CouchDB `example` database is initialized but contains no documents *(Audit Finding 3.3)*; document-based reasoning is excluded until the data store is populated |
| Schedule context pre-fetch before chart open | Deferred from the committed MVP architecture; it adds a second entry point, earlier patient-context establishment, and broader auth/eval surface area before the chart-open flow is proven |
| Multi-patient population queries | One patient at a time is a hard constraint; population queries require resolving multiple patient identities without ambiguity and a separate batch workflow not in scope *(Audit Finding 2.1)* |
| External records or HIE data | No external data sources are connected in this environment; the agent must not imply coverage of data it cannot see |
| Autonomous background summarization | Manual invocation only in this version; background summarization on every chart open creates unnecessary PHI processing and session complexity. Note: in-visit auto-insight fires within a manually started voice session — it is not background summarization. |
| Clinical advice or treatment recommendations | The agent is a chart-oriented briefing tool, not a diagnostic engine |

---

## Connection to architecture

This document is the source of truth for the architecture. Each constraint below is a direct traceability requirement — ARCHITECTURE.md must address each one explicitly.

**1. Tool calls must operate on an already-established `pid`.**
The MVP assumes the physician has already opened the chart in OpenEMR and patient identity is already established by the host workflow. No tool should accept or return a raw name string as a patient identifier. *(Audit Finding 2.1 — names are not unique identifiers; ambiguous name matches cannot be auto-resolved)*

**2. The agent must inherit GACL permissions — there is no AI superuser path.**
All tool calls execute under the logged-in physician's existing OpenEMR access rights. The agent cannot grant access to records the user cannot already see. This is a precondition for every tool, not a feature to be added later. *(Audit Section 3.1)*

**3. The verification layer must treat missing temporal metadata as unknown, not active.**
Every medication record in the demo environment has NULL `begdate` and `enddate`. *(Audit Finding 4.1)* The verification layer cannot present a medication as "current" when dates are absent. The failure mode for missing dates is explicit uncertainty surfaced to the physician — not a silent default to active status.

**4. Observability must record what happened without recording what was said.**
Agent traces must capture `user_id`, `pid`, `tool_called`, `timestamp`, and latency. They must not capture the LLM output or the chart content it processed. The audit log finding — raw SQL with PHI in the `log` table `comments` field — is the failure mode this constraint is designed to prevent in the agent layer. *(Audit Finding 5.1)*

**5. Failure modes must produce explicit uncertainty plus a patient question — not silence and not a confident guess.**
When a tool returns no data, ambiguous data, or data with missing fields, the output must say so in plain language and offer a suggested patient question. A confident wrong answer is the failure mode that ends physician trust. This applies to every tool in every use case above.
