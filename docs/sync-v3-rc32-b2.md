# RC3.2 B2 — Observability

Base: `d1d8f6c` (B1). Local development only; no production deployment, cron change, membership admission, checkpoint schema change, budget change or mutation policy change.

## Contract

- Retain the JSONL schema number, existing event types, run IDs, decision codes, stop reasons, counter meanings and routine-log suppression. `RECORD_DECISION.diagnostic` is additive and captures only allowlisted reasons, lookup operation, candidate counts, conflict types/peer count, blocking reasons, write outcome summaries and sanitized exception context. `RUN_ERROR.diagnostic` and CLI error diagnostics preserve the allowed component/operation and known inner cause.
- Never serialize arbitrary engine results or exception messages; unknown codes become `unclassified_exception` / `unclassified_reason`. No tokens, request/response bodies, emails, phones, matched values, peer identifiers, stack traces or filesystem paths in the new diagnostic fields. Existing CAPISoft ID stays unchanged. Diagnostic lists are bounded to 16 entries.
- Retain the previous exception inside `ApiFailure` for in-process diagnostics. Do not print exception chains. A known cause is not proof of a production root cause; generic and unclassified errors remain possible.
- A legacy yield still requires a numerically higher priority (smaller number). An adaptive gate with `adaptive_reason` can report an effective target 1–4, including a peer or protected lane, or null when the target is unavailable. Emit `PRIORITY_YIELD` with `priority_basis=effective` and the sanitized adaptive reason. No change to arbitration, admission, limits or deferral decision. Invalid targets fail closed. Older consumers must tolerate additive fields and `to_priority=null` on adaptive events.
- The checkpoint's existing reason and backoff remain untouched. Diagnostic subreasons are not admission evidence. Lookup misses, malformed responses, rate limits and ambiguous identities remain distinct.

## Acceptance

Run `php new/qa/qa-sync-v3-rc32-b1.php`, `php new/qa/qa-sync-v3-rc32-b2.php` and the original 15-suite regression. B2 QA uses the real logger, LaneRunner gate handling and coordinator adapter with synthetic inputs; resolver tests use injected HTTP fixtures. It does not certify the full production adaptive arbitration path or establish the historical root cause of every `coordination_error`. Test same-priority yield vs strict legacy, invalid targets, nested causes, preserved fail-closed behavior, record diagnostic redaction, ambiguity, no identifiers, and budget exhaustion. Validate compatibility of external audit readers before deployment. Additional causes may require future allowlist extensions; keep them unknown instead of exposing raw text.
