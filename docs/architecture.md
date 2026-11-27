# Architecture and integration contract

MBS-11031 separates authorisation, lifecycle, collection and presentation. This document records the contract for the parallel implementation; it is not an executed verification report.

## Boundaries

- `local\report_access`: shared object-level checks for lists, direct endpoints, exports and mutations.
- `local\report_manager`: the only interactive mutation boundary; transactions and report locks protect generation changes and task queueing. Resolve it with `di::get(report_manager::class)`.
- `scope_builder` and `data_collector`: course-only selection, current source authorisation, global budgets and per-author attribution.
- `local\provider\*`: one provider per source type (`mod_forum`, `block_ai_chat`). A provider lists its selectable sources, collects them, validates the snapshot of its own data and maps source IDs. A new source type needs a provider and an entry in `source_registry`.
- `task\process_analysis_task`: orchestrates one run of the queued actor; the steps live in `local\run` (see [Execution of a run](#execution-of-a-run)).
- `local\ai_backend` / `local\ai_request_provider`: public AI Manager request API, not a direct connector or HTTP client. `request()` returns a `local\ai_result`; nothing outside the adapter reads `prompt_response`.
- `local\config`: typed access to the plugin settings, resolved with `di::get(config::class)`.
- `exception\*`: typed failures; `retryable_exception` carries the transient error codes, `source_exception` and its subclasses the source failures.
- `local\report_exporter`: clean prompt/result presentation shared by the detail page and downloadable formats.
- `privacy\provider` and `local\log_store`: creator/subject discovery, separated exports and public AI-Manager data wiping.

## Required public APIs

`report_manager::save(stdClass $data, scope_builder $scope, ?int $reportid = null): int` validates course scope and creates/updates a report and its task atomically. The course comes from the scope; posted ownership/status fields are not trusted. Existing reports keep their owner. `save` uses the create capability and ownership policy on edits.

`report_manager::rerun(int $reportid): void`, `cancel(int $reportid): void` and `delete(int $reportid): void` enforce their own access checks, not just checks in the calling page. Re-run uses `rerun`; cancel/delete use `delete`. Privacy and course deletion use the separately authorised lifecycle entry point `delete_for_privacy(int $reportid): void` rather than granting an interactive caller a bypass.

The UI already calls `report_access::require_view($report)` and `require_manage($report, $capability)`. The exact policy is:

- read = course access **and** `view` **and** (owner **or** sharing **or** `viewall`);
- mutate = course access **and** action capability **and** (owner **or** `manageall`).

Sharing never permits mutation. `viewall` never permits mutation. `manageall` does not grant `view` or the action capability. Default raw-data access for editing teachers and managers is preserved; it remains an additional check on an otherwise readable report. List filtering must occur before counts/pagination, not after fetching private rows.

The request adapter must accept the AI Manager's options array:

`ai_request_provider::perform_request(string $purpose, string $prompt, string $component, int $contextid, array $options = []): local_ai_manager\local\prompt_response`.

The worker passes `singleprompt`, `report_ai_analysis`, the report's course context and `['itemid' => $reportid]`. There is no `timeout` option and no unconditional `forcenewitemid` on re-run. The Behat adapter uses this signature; missing options support is an integration failure, not something tests silently ignore.

## Execution of a run

`process_analysis_task::execute()` only calls named steps. The classes in `local\run` hold the logic:

| Class | Responsibility |
| --- | --- |
| `run_lifecycle` | State transitions of the generation (start, sources, partial results, completion, failure) under the report lock |
| `actor_guard` | Access checks of the queued actor |
| `prompt_builder` | Instruction prefix and prompt budget |
| `analysis_mode` | Strategy for splitting requests and assembling the result: `aggregated_mode`, `individual_mode` |
| `response_logs` | AI Manager logs of the run, anonymised after each response and in `finally` |
| `failure_policy` | Classification of failures: retryable, obsolete, error code |

```mermaid
sequenceDiagram
    participant T as process_analysis_task
    participant L as run_lifecycle
    participant M as analysis_mode
    participant B as ai_backend
    T->>T: get_run(), acquire_locks()
    T->>L: start(), restore_scope()
    T->>B: require_available()
    T->>L: assert_access()
    T->>T: collect()
    T->>M: prepare()
    T->>L: store_sources()
    T->>B: require_quota()
    loop each request of the mode
        T->>L: assert_snapshot(request payload)
        T->>B: request()
        T->>M: store_result()
    end
    T->>L: assert_snapshot(full payload)
    T->>L: complete()
    Note over T,L: on failure: failure_policy decides, then store_failure()
```

A new analysis mode is a new `analysis_mode` subclass selected in `analysis_mode::for_scope()`.

### Two retry mechanisms

1. **Typed transient failures** (`retryable_exception`): `run_lifecycle::store_failure()` queues a new task for the same generation with an increased `retry_count`. This is bounded by the `retry_on_failure` setting and `config::MAX_RETRIES`.
2. **Busy locks**: if the run or request lock is held, the task throws `locktimeout` and the Moodle task runner retries it with its own fail delay. This is not counted against `retry_on_failure`; a retry after a finished run is a harmless no-op.

## Atomic runs

Persist `runversion`, `action`, `resultformat`, `truncated` and `legacydata` in `report_ai_analysis_reports`. Each task's custom data includes `reportid` and `runversion`, and `set_userid()` identifies the actual requesting actor, not automatically the report owner. `action` distinguishes the permission needed for save/create versus re-run.

1. Lock the report for a short state transition.
2. Validate access and legal status; reset result, source copies, failure fields, completion time, retry count and model/usage/duration metadata for a new run.
3. Increment the generation and write report/task/initial attribution within one delegated transaction.
4. Release the lock before external processing. Do not hold a database transaction across a network request.
5. Recheck existence, current generation, actor/course/source permissions and AI availability before collection/request and before accepting results.
6. Write final state and attributable data only for the still-current generation.

Cancel and deletion invalidate queued work. An old response, duplicate task or retry cannot overwrite a cancelled or newer generation. Removing a queued task does not stop an already transmitted request; generation checks reject its late result. Failed writes must not reapply a partly mutated success record. `execution_time` is a whole-number duration compatible with PostgreSQL's integer field.

Only typed response codes for transient failures are retryable, not arbitrary exception text containing “timeout”. Retry count is bounded by the configured maximum and hard maximum of three; delay is `60 * 2 ** (retry_count - 1)`. Consent, lost access, invalid scope, empty data/results and source failures are not transient retry reasons. Quota/rate-limit feedback is visible; accepting terms is an explicit user action, not an automatic retry loop.

## Collection and individual mode

The canonical scope contains `courseid`, `analysis_mode` and a `filters` object with `sources`, `participants`, `roles`, `groups` and optional `timerange: {start, end}`. Omitted participant filtering means all permitted active participants; an explicitly stored empty list means none. User/group/role filters are intersections. Sources resolve within the one course, with module/block visibility and source permissions applied for the actual executing user.

The forum provider returns only allowed posts by selected authors; the time range qualifies threads using visible selected-author posts. Other allowed selected-author posts in those threads may be outside the range. The chat provider reads bounded, undeleted `chat` entries through the public log API; its fifth boolean argument means `includedeleted`, not sort direction. Request options/history are not included. Missing foreign-prompt/date permissions must not be bypassed by report rights or tenant access.

`max_records_per_analysis` counts posts and chat request log entries across all providers and users. The hard record cap is 10000, not a per-user multiplier. Per-message and scan bounds must set `truncated`; provider errors must fail explicitly. The worker additionally caps the **complete** prompt, including system/user instructions, at 1000000 Unicode characters. The raw-copy bound of 500000 is independent of that request bound.

`data_collector::get_user_data()` returns source text keyed by actual author ID. Aggregated mode sends one request formatted thread by thread (`data_collector::format_for_ai()` over the whole payload, posts numbered with a reply-to reference). Beyond the prompt budget whole trailing threads are omitted; only a single thread that alone exceeds the budget is cut. All authors of the included threads are recorded; their subject copy contains their own contributions, not a prefix of the request. Individual mode issues one request per author with nonempty data, stores that author's source/result in `report_ai_analysis_users`, and stores combined presentation HTML in the parent (`resultformat = FORMAT_HTML`). It must not fall back to one class-wide request. Before the first request, the number of authors is checked against `max_individual_subjects` and the remaining quota must cover all pending requests. Before each individual request, only that author's captured payload is revalidated (participant lists are reused within the run); the complete payload is revalidated with fresh participant lists before completion. Each finished individual result is persisted at once; a retry of the same generation keeps it, together with its token usage, model and execution time, and only requests authors without a result, while a terminal failure clears all results. Attribution remains even when raw storage is disabled; `source_data` and `ai_result` can be null.

## Privacy and safe presentation

The participant table has a unique report/user association and fields `reportid`, `userid`, nullable `source_data` and nullable `ai_result`. Initial queued attribution must survive until the worker refines it to actual included authors. Discovery must cover both creators and mapped subjects. Legacy maps are conservative and saved during migration; do not infer away historical subjects from current enrolment or automatically delete historical content.

AI Manager logs identify the executing actor, not every analysed author. Therefore report cleanup uses the component/context/report linkage and the manager's public `data_wiper`, anonymising text/identifiers while preserving statistics. Privacy deletion of an inseparable aggregate removes the affected report through the locked lifecycle and invalidates pending work. Normal course deletion also uses this cleanup path. Privacy exports never return the parent aggregate or other people's data to a subject or merely because the requester created the report.

Prompts are untrusted Markdown/plain text; purpose responses are already HTML. Both are cleaned with the report context, with no `noclean` trust exemption. Plain-text mode converts purpose HTML to text rather than displaying tags. Standalone HTML and JSON presentation exports omit creator email. Failed exports contain classified user-facing errors; technical detail obeys Moodle's developer/debug-display gates. Privacy exports omit technical diagnostics even when debugging is enabled.

Copyright © 2026 ISB Bayern. Author: Dr. Peter Mayer. GNU GPL v3 or later.