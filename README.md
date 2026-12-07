# Lunara Film Dispatch Automation

Private WordPress plugin source for the Lunara Film Dispatch automation system.

## Role

Dispatch aggregates film-news sources, routes eligible items through the Lunara editorial prompt, and hands verified draft payloads to Lunara Journal Foundation. Journal Foundation is a required dependency and is the only component allowed to create the canonical Journal drafts.

## Source Locations

- Local source: `C:\Users\silve_i21do49\OneDrive\Desktop\New folder\01_ACTIVE_PROJECTS\lunara-dispatch-first-draft-voice-20260801`
- Live plugin: `/home/151589083/htdocs/wp-content/plugins/lunara-dispatch`
- Continuity workspace: `C:\Users\silve_i21do49\OneDrive\Desktop\New folder`

## Version

Current baseline: `3.5.0`.

### 3.5.0 News again: one fresh story per run, a publish gate, and loud failures

The Journal stopped on 2026-11-13. The Anthropic account ran out of credit, and the run filed a source packet instead of an entry. Four days later Journal Foundation went inactive, and every run after that stopped at the Foundation check. Nothing said so.

This release follows 3.4.8 (pull request #30), which removed the last field-plugin call: the source-image repair reads stored sources from post meta, through `Lunara_Journal_Fields::get()` when Journal Foundation offers it, else from the two shapes the entries carry (a plain list, or a row count of at most 50 with one meta key per cell), and it takes the publication name only from the row whose https address it uses. 3.5.0 keeps that reader as 3.4.8 shipped it and migrates nothing. Everything below is new in 3.5.0. It works with Journal Foundation 1.6.0.

Stored data: 3.5.0 renames nothing and migrates nothing. It adds five options (`lunara_dispatch_health_state`, `lunara_dispatch_ai_failure`, `lunara_dispatch_packet_day`, `lunara_dispatch_alert_day`, `lunara_dispatch_schedule_set_at`), one post meta key (`_lunara_dispatch_publish_gate`) and one cron event (`lunara_dispatch_health_check`). A run report gains keys (`status` first among them); a report or history line that 3.4.8 wrote has none of them and is read as it is. The count of runs with no draft reads such a line by its sentence: a switched-off run, a locked run and a pitch-mode run of 3.4.8 are passed over, as the 3.5.0 runs with those codes are, and every other 3.4.8 run that filed nothing counts (`Lunara_Dispatch_Health::report_status()`).

Dispatch still never publishes. It files drafts and records a verdict on each. Journal Foundation 1.6.0 does not read the verdict; the Journal Foundation release after it does, and decides. The settings screen says which of the two is on the site (`Lunara_Dispatch_Publish_Gate::foundation_reader()`): next to 1.6.0 it says that nothing reads the verdict and that publication stays a person's decision, and it says that Journal Foundation decides only when the automatic publication lane of the later release is on. Contract: `tests/dispatch-foundation-ownership-runtime.php`.

- **Field map name.** The ingest payload sends the field map as `fields`, the name Journal Foundation 1.6.0 prefers when both are sent. `acf` carries the same map for one release, for a Foundation before 1.6.0. `Lunara_Dispatch_Journal_Ingest_Bridge::set_field()` writes a value under both names.
- **Publish gate.** Each filed draft gets post meta `_lunara_dispatch_publish_gate`: `passed`, `checks` (name => `ok`, `note`), `checked_at` (GMT, ISO 8601), `dispatch_version`. The checks: written by the model, the full source story was read, the source has an https URL and a publication name, the source is within 36 hours, 150 to 700 words in at least 3 paragraphs, the voice revision left no banned phrase, every quoted passage of five or more words is in the source (see "Quotes" below), no viewing claim ("I watched", "I saw", "I was there", "at the screening") unless the editor's angle supplies it, and the body links the source. The image state is a note on the verdict. It never fails the gate. A source packet and a local-composer draft carry a failing verdict. Class: `includes/class-publish-gate.php`.
- **Quotes.** The quote check reads the body one paragraph at a time, before any mark is changed. A typeset mark says whether it opens or closes; a straight mark is read from the characters around it. A quote left open runs to the end of its paragraph, so a quote over two paragraphs is checked in both. A closing mark with no opening mark claims the text before it. Single marks, a `<blockquote>` and a `<q>` count as quotes. An apostrophe inside a word never does. When in doubt the check holds the draft for the Desk.
- **Source credit.** The body ends with one paragraph, `Source: <a href="{url}" rel="noopener noreferrer">{publication}</a>`, built from the selected source item. A body that already links that URL gets no second credit. Journal Foundation's ingest sanitizer keeps the anchor and its `rel`.
- **One story per model call.** A run sends the highest-priority fresh item, so the 18,000-character input cut never splits an item. The other items wait for the next run.
- **36 hours.** The feed reader drops a story older than 36 hours before it scrapes the article for an image. A story with no date stays, and the gate holds it. A Source Radar signal carries its capture time as `received_at`, never as a publication time, so the gate holds its draft for the Desk. A signal that waited longer than 36 hours is not sent to the model. It stays in the Automation Inbox, and the report counts it as stale. An approved pitch is written whatever its age.
- **Daily limit.** A scheduled run counts today's Journal posts that carry `_lunara_dispatch_run_id`, in any status. At 4 it stops before it fetches a feed. Filter: `lunara_dispatch_daily_draft_limit` (0 switches the limit off). A manual run may go past that limit and stops at twice it: a run queues the next manual run by itself while approved pitches wait. Filter: `lunara_dispatch_manual_daily_draft_limit` (0 switches it off).
- **Filing day.** "Filed today" is the day of filing: the count reads the time Journal Foundation stamps at ingest (`_lunara_journal_generated_at_gmt`, GMT) as a site-local day. `post_date` moves to the publication time, so a draft of yesterday that goes out today no longer uses one of today's slots, and a draft filed today and scheduled for later still does. A post with no readable stamp is counted by its `post_date`. The pulse value `drafts_today` follows. Contract: `tests/dispatch-drafts-today-runtime.php`.
- **Feed cache.** A Dispatch feed read keeps a feed for 30 minutes instead of the WordPress default of 12 hours. The filter is on for that one read only.
- **No stories spent on packets.** A rejected key, an empty account or a missing key files nothing, does not mark the story seen, and stays on record in option `lunara_dispatch_ai_failure` (code, time, count) until a model call works. A passing failure (rate limit, timeout) may leave one source packet per site-local day. The day's packet is used the moment it is filed, also when a later step of that run fails. The Gemini and Grok clients name a rejected key and an empty account the way the Claude and OpenAI clients do (`ai_auth_error`, `ai_billing_error`).
- **A packet is compared by its story.** The topic comparison leaves out the paragraphs every source packet shares (the source note, the editorial brief, the link line, the stand-in for a missing description), so a packet for a new story is filed while an older packet sits in the 45-day window. A packet that is not filed (a real topic match, a broken packet) leaves its story unseen, its pitch open and the day's packet unused; the run ends as `ai_failed`. Contract: `tests/dispatch-packet-topic-runtime.php` (the real post builder).
- **Loud failures.** One list of problems feeds an admin notice for users who can `manage_options`, a Site Health test, and one email per site-local day to the admin address (filter `lunara_dispatch_alert_email`, return `false` to switch it off). The problems: Journal Foundation absent or incompatible, an open key or billing failure, three runs in a row with no draft, no run report for twice the schedule interval, a run that started and never finished. Class: `includes/class-health.php`.
- **Pulse.** Dispatch adds `dispatch` to the `lunara_journal_pulse` filter: `version`, `enabled`, `last_run_at`, `last_run_status`, `last_error_code`, `drafts_today`. Codes, counts and times only. Journal Foundation 1.6.0 does not apply that filter, so nothing calls the callback until the Journal Foundation release after it is active.
- **Run report.** A run writes a "started" line to the run history and the health state before the feed fetch. A process the host kills leaves that line. The line never goes into option `lunara_dispatch_last_run_report`: Journal Foundation reads every write of that option as a finished run and alerts on a failed one. The option is written once, when the run ends. Each report has a `status` code and keeps the feed errors, the stale count and each draft's gate verdict. The settings screen prints them. The history keeps 60 runs. A run in which every enabled feed failed no longer reads as healthy.
- **Local composer off the automatic path.** A run no longer calls `Lunara_Dispatch_Cadence::fill_due_slots()`, and that method files nothing unless the call sets `manual`. The automatic Journal is news the model wrote from a fresh source.
- **Schedule.** Hooks: `lunara_dispatch_scheduled` (the run; the interval follows the Control Plane: `daily`, `lunara_twice_daily`, `lunara_every_4_hours` or `lunara_every_2_hours`), `lunara_dispatch_manual_requested` (one manual run, queued a second ahead), `lunara_dispatch_health_check` (`twicedaily`; the stale-run check and the day's email). A missing event comes back on the next load. In admin or cron context a run event with the wrong interval is corrected. Option `lunara_dispatch_schedule_set_at` records when Dispatch last created the run event. After an upgrade in place the event is already there, so the stale-run check counts from the last stored run report, or from the first admin or cron load when there is none.

Two to three entries a day need the Control Plane schedule at every 4 hours or faster. A daily schedule files one draft a day.

Not in this release: the prompt contract with the Control Plane (section, topics and people for each entry) and the run timing (image scrape per feed item, model timeout).

Contracts: `tests/dispatch-publish-gate-runtime.php`, `tests/dispatch-run-guard-runtime.php`, `tests/dispatch-ai-fallback-runtime.php`, `tests/dispatch-health-runtime.php`, `tests/dispatch-feed-freshness-runtime.php`, `tests/dispatch-source-radar-freshness-runtime.php`, `tests/dispatch-provider-refusal-runtime.php`, `tests/dispatch-schedule-runtime.php`. The stored-source reader of 3.4.8: `tests/dispatch-source-items-runtime.php`, which holds the cases of the 3.4.8 test and of the test written on this branch.

### 3.4.6 One entry is one draft; a quiet Journal explains itself

- The Control Plane asks for one entry per run and tells the writer to "separate entries with `<hr>`". A lone entry has no separator, and the splitter returned no sections without one, so the run ended with "no publishable Journal entries", wrote no draft, marked nothing seen, and sent the same source items to the model again four hours later. A headline (`<h3>`) and at least one paragraph with no `<hr>` is now one section. A Markdown code fence around the output (with a lead-in line before it or a chat line after it), a plain lead-in line before the headline, and the `<html>`, `<head>` and `<body>` wrapper of a whole document are removed. Plain prose with no headline is still not an entry. Contract: `tests/dispatch-single-entry-runtime.php` (the real post builder, no stub).
- An unreadable answer no longer repeats forever. Each source item gets two runs (`MAX_UNREADABLE_ATTEMPTS`); then it is marked seen, its Source Radar signal is closed as `editorial_skip`, and an approved pitch is settled as `skipped`, so it cannot stay in front of the feed pull. Contract: `tests/dispatch-unreadable-output-runtime.php`.
- A run that throws writes a failed report ("stopped on an internal error") and releases the lock. The report says whether drafts were already written. The PHP log keeps the file and line. Before, the run wrote no report and Automation Health kept the older run's status.
- Automation Health shows "Runs since the last new draft" (a warning from three) and the stored run history (up to 20 runs: time, result, drafts, note). A "Completed" run that writes nothing was indistinguishable from a working one.
- The source-packet messages say "The AI provider was unavailable" instead of naming OpenAI for every provider.

### 3.4.5 Pitch mode has a switch on the Dispatch screen

- Pitch mode (`lunara_dispatch_pitch_mode`) could be changed only through the Hub's `pitches/mode` endpoint, so a Journal that fell silent (pitches filed, none approved, nothing written) had no switch in wp-admin. The Dispatch settings screen now shows the state in Automation Health and saves a Pitch Mode checkbox in both the Journal Foundation branch and the legacy branch. Drafts only, either way.

### 3.4.0 Claude writes the Journal

- Drafts did not sound like Dalton: a small model wrote up to three entries into one 2,200-token response, so each came out near 200 words, and a banned phrase got an entry thrown away rather than fixed. Journal Foundation 1.4.0 moves the voice (one story per run, his Hook / Context / Specifics / Take / Close / Engagement Question shape at 300 to 700 words, a closing question every time, and his Eggers and Street Fighter entries as the voice target) and, once an Anthropic key is saved here, switches the writer to Claude Opus 5.
- Claude requests use the Opus 5 shape: adaptive thinking at `high` effort, `fallbacks: "default"` with the `server-side-fallback-2026-07-01` beta header (a policy decline re-runs on Anthropic's recommended model), the system prompt as a cached block, no sampling parameters, and a 300-second timeout. `stop_reason` is checked before any text is read: a `refusal` or a draft cut off at `max_tokens` never becomes a draft. Only `text` blocks are kept. Usage and an Opus 5 cost estimate go into the run report. An older Claude model ID keeps the plain request.
- Claude may use up to 16,000 output tokens because its thinking counts against the same limit; OpenAI, Gemini, and Grok keep the 2,200 cap.
- Approved pitches are written one per run, each with its own full generation, and marked `EDITOR_APPROVED` outside the untrusted block so the model writes Dalton's pick instead of skipping it.
- A draft that uses a Control Plane banned or cut-on-sight phrase, or one of the post builder's outright rejections (`Lunara_Dispatch_Post_Builder::HARD_TELLS`), goes back to the model once with the phrases named. Claude sees its own draft as the previous turn. The revision replaces the draft; a failed or skipping revision keeps the original. The run report records `voice_revision`. Contract: `tests/dispatch-claude-voice-runtime.php`.

### 3.3.0 Pitch gate

- New pitch mode (`lunara_dispatch_pitch_mode`, off by default). With it on, a Dispatch run collects stories as usual but files up to 12 of them as pitches (headline, source, summary, link) instead of writing drafts. The editor decides in the LUNARA Hub: **Write it** (with an optional angle) or **Pass**. Only approved pitches are ever written, through the unchanged hydrate → generate → Foundation ingest path, still draft-only.
- Approved pitches jump the queue: the next worker run skips the feed pull, writes up to three, and queues another run while more remain. A decision with approvals queues that run immediately. The editor's angle travels to the model as a trusted `EDITOR_ANGLE` line outside the untrusted source block.
- Every pitch is closed out honestly: `written` (with post ids), `skipped` (with the editorial gate's reason) or `passed`. Passing a Source Radar pitch closes its Automation Inbox signal as `editorial_skip`.
- REST, for the hub (Application Password, `edit_others_posts`): `GET lunara/v1/dispatch/pitches`, `POST lunara/v1/dispatch/pitches/decide` `{write:[ids], pass:[ids], angles:{id:note}}`, `GET|POST lunara/v1/dispatch/pitches/mode` `{enabled}`. Contract: `tests/dispatch-pitches-runtime.php`.

### 3.2.8 Journal voice alignment

- The fallback system prompt and user directive now agree with the voice Journal Foundation 1.2.14 compiles: talk not essay, first person allowed, opinion in paragraph one, performed-expertise phrases banned, template headlines banned, and every entry closing on a landing sentence with an engagement question only when the entry has a real fork worth arguing. The old "do not force a question" rule is gone; it contradicted the Journal skill. The fallback only executes when Foundation is absent, but the two must not disagree.
- OpenAI Responses requests now send `text.verbosity: medium` instead of `low`. Low is an explicit instruction to be terse, which is the wire-service register the Journal exists to reject. Reasoning stays off because reasoning tokens count against the 2200 output cap and would truncate a two-entry run; output cost is bounded by the same cap either way. The cost-guard contract pins the new pair.
- The post builder folds typographic punctuation (curly quotes, em and en dashes, ellipses, no-break spaces, and their HTML entities) to ASCII before splitting sections, so Foundation's non-ASCII warning is reserved for accented names and titles that a human should look at. Contract: `tests/journal-voice-runtime.php`.

### 3.2.7 Journal Foundation ownership and Site Studio status

- Replaces duplicate Foundation-owned runtime, voice, prompt, model, token, and source controls with plain-language read-only summaries and an authoritative Journal Control Plane handoff whenever the compatible protocol is available.
- Preserves every legacy recovery value against forged Settings API and source-storage writes while keeping provider credentials, diagnostics, manual runs, Reset Seen, history, and the visual-assignment queue in Dispatch.
- Adds an inert Site Studio operations destination and a deliberately redacted status API that exposes only aggregate health, timestamp, enabled-source count, and the canonical Dispatch action.
- Keeps the complete legacy recovery form available when Journal Foundation is absent or protocol-incompatible.

### 3.2.6 RSS source provenance

- Preserves the publication timestamp already supplied by RSS or Atom feeds and passes it to Journal Foundation in explicit-offset ISO-8601 form.
- Preserves the article author from SimplePie, with Dublin Core creator as a bounded fallback.
- Adds no new page request, API dependency, or publication capability; Dispatch remains draft-only.

### 3.2.5 Cost-safe OpenAI and no-AI continuity

- Moves OpenAI generation to the Responses API with `store: false`, no reasoning overhead, low verbosity, an 18,000-character input ceiling, and a 2,200-token output ceiling.
- Enforces a cost-controlled model allowlist and defaults stale or frontier-priced configuration to `gpt-5.4-mini`.
- Records requested/effective model, token usage, and a per-run cost estimate without storing secret values.
- Classifies billing, authentication, and rate-limit failures distinctly.
- Creates clearly marked, four-paragraph source-packet drafts when AI is unavailable instead of allowing billing or provider failure to stop the Journal desk.
- Preserves canonical source URL, source date, idempotency, draft-only status, original image handling, and explicit needs-review state through the existing Journal Foundation contract.
- Keeps the normal editorial quality gate unchanged; only internally marked source packets use the narrow fallback contract.

### 3.2.4 Source Radar full-context bridge

- Consumes only new private Source Radar signals exposed by Journal Foundation 1.2.6 and keeps IFTTT in its intended transport role.
- Retrieves article text with WordPress safe HTTP validation, a 1 MB response ceiling, two-redirect cap, ten-second timeout, eight-read run budget, and positive/negative transient caching.
- Extracts the likely article body, caps ephemeral model context at 12,000 characters, and places it inside the existing untrusted-source envelope.
- Keeps copied article bodies out of the canonical Journal source ledger; only the bounded source excerpt, headline, publication, and URL persist.
- Reuses the exact source-story image path for captured Source Radar URLs when an Open Graph/Twitter lead is available.
- Triages Source Radar only after a draft or an allowlisted editorial terminal outcome. Network, AI, insertion, and lock failures remain eligible for retry.
- Does not select or change an AI provider. The active Journal Control Plane remains authoritative, and Dispatch remains draft-only with explicit approval required for publication.

### 3.2.3 Exact source-story images

- Restores automatic featured-image imports from the exact story that produced each Journal draft.
- Prefers RSS media, Open Graph, and Twitter lead-image signals and records the source story, publication, extraction signal, and any supplied credit or license metadata.
- Matches new drafts to images only by their canonical source URL; it never guesses from titles or keywords.
- Reuses an existing Media Library attachment when either the image URL or source-story URL has already been imported.
- Keeps HTTPS, response-byte, file-type, dimension, decoded-pixel, draft-only, and no-overwrite guards.
- Adds a dry-run-first `wp lunara-dispatch source-images` repair command; `--commit` is required to backfill existing Dispatch drafts.

### 3.2.2 Same-second heartbeat repair

- Keeps a valid worker lock when MySQL reports zero changed rows because two heartbeats wrote the same second-level payload.
- Re-reads the authoritative lock row and accepts the no-op only when the same owner still holds an unexpired lock.

## Editorial Quality Gate

Dispatch keeps generated Journal entries in draft-oriented review mode and now records why generated sections fail the runtime quality gate. The gate rejects thin entries, weak feed-parser headlines, banned generic phrases, sections without a distinct Lunara angle, sections without reader-pull or human-stake signals, source-risk items without enough original judgment, and prose that leans too heavily into dead analyst/register language.

Dispatch-imported images also receive practical attachment alt text from the source item title when no alt text is already present.

## Secrets

Do not commit provider API keys, WordPress application passwords, option exports, or environment files. Runtime credentials belong in server configuration or WordPress options, not this repository.

## Verification

- Run PHP lint on `lunara-dispatch.php` and `includes/*.php` after edits.
- Confirm the Dispatch admin settings screen loads.
- Confirm public routes do not leak Dispatch admin/prompt content.
- Run automation in draft/no-publish mode first after prompt, image, source, or provider changes.

## 3.1.1 Source Runtime Hotfix

- Restores the missing Control Plane source normalizer used by the Dispatch settings screen and feed runtime.
- Prevents the legacy fallback path from recursively calling the unavailable Control Plane client.
- Adds regression tests for both Control Plane and legacy source loading.

## 3.1.0 Control Plane Integration

Dispatch now reads runtime configuration from LUNARA Journal Foundation when the Journal Control Plane is active.

- Target post type is forced to `journal`.
- Creation status is forced to `draft`.
- Provider, model, max tokens, schedule, sources, and prompts are consumed from `Journal → Control Plane`.
- Existing API key options remain stored separately and are never exported by the Control Plane.
- New Journal drafts receive Control Plane provenance metadata.
- The legacy Dispatch settings screen remains useful for diagnostics, manual runs, and API-key visibility, but runtime governance lives in the Control Plane.


## 3.2.0 Fast Journal Desk

Adds an asynchronous manual-run queue used by the private LUNARA GPT. `queue_manual_run()` schedules `lunara_dispatch_manual_requested`, spawns WordPress cron, and returns immediately. The actual run still uses the authoritative Control Plane and always creates Journal drafts.

## 3.2.1 Stabilized Journal Integration

- Keeps the scheduled worker aligned with each activated Journal Control Plane configuration.
- Uses an atomic owner-token lock, heartbeat, conditional release, run IDs, and bounded outcome history.
- Queues Settings runs asynchronously and sends every generated entry through Journal Foundation's same-process, draft-only ingest contract.
- Uses a source-stable idempotency key so retries reuse the verified Journal draft instead of creating duplicates.
- Requires Journal Foundation and fails closed when it is absent, deactivated, protocol-incompatible, or missing its ingest handler. Dispatch has no standalone Journal insert fallback.
- Bounds prioritized source input, provider payloads, remote response sizes, and image downloads.
- Resolves provider secrets from server constants or environment variables before legacy WordPress options; admin screens show presence only.
- Downloads the lead image exposed by the exact source story only after a draft passes editorial gates. Attribution and source provenance are retained, explicit license metadata is preserved when supplied, and image bytes, dimensions, decoded pixels, and existing featured images remain bounded/protected.
- Restores the packaged dynamic Journal blocks as editable inserter-visible blocks with route-scoped public styling.
- Retires the legacy Dispatch roundup splitter. Existing-content conversion belongs to Journal Foundation's read-only preview and explicit confirmation flow.

Recommended server secret names: `LUNARA_DISPATCH_CLAUDE_API_KEY`, `LUNARA_DISPATCH_OPENAI_API_KEY`, `LUNARA_DISPATCH_GEMINI_API_KEY`, and `LUNARA_DISPATCH_GROK_API_KEY`.
