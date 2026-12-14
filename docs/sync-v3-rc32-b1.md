# Sync V3 RC3.2 — B1: Membership & diagnostic contracts

Baseline reviewed: `feature/sync-v3`, `7b6baea514e606d45f172ff04cb71544519f2dda`.
This block is additive. It is **not a deployable release**. No runner, configuration, logger, checkpoint, API budget or cron changes. No persistent storage, network access or production activation.

## Evidence and admission contract

- E1: existing project/date/stage partition, unchanged (since date 2026-01-01).
- E2: current source identity plus location-scoped destination evidence. B1 classifies a contact candidate, never a verified opportunity or authorization to write.
- E3: existing resolver, pipeline/owner/stage/status safeguards and post-write verification, unchanged.
- First integration target: `stage_historical` (P3) only, off by default, then shadow. P1/P2/P4 unaffected by membership admission. Diagnostic context may later apply to all lanes.
- `membership_not_found` means no identifier match within the complete, validated, sufficiently fresh inventory, not permanent absence. Never mark an opportunity resolved or synchronized on this outcome.
- `membership_candidate`: one contact matches at least one canonical identifier. The existing resolver still runs. Multiple destination candidates or source identity conflicts remain review cases; no identifier / incomplete / expired inventory remains unknown. Do not count these as negatives. No automatic creation or write bypass.
- `MembershipIdentity` reuses the existing canonicalization and project ID key. Tokens are HMAC-SHA256 scoped by location and field; source fingerprints are scoped by project+CAPISoft ID. Secret provisioning, rotation and private storage are future integration work. The key is not logged; no plaintext email or phone is retained in this index.
- `MembershipIndex` incrementally consumes validated contact pages. Stable total, unique IDs, scope, present additional collections, and a final empty page are required; an entirely empty inventory is conservatively unknown. API envelope/HTTP validation (including object-vs-array), cursor progress, request limits, and obtaining a truly unfiltered authorized inventory are caller obligations. Abort on any failure; no partial generation may be published. Missing primary values are treated as absent under the assumed GHL response contract; verify with production-like fixtures before enabling shadow. Stable total is not a transactional snapshot guarantee.
- The index is in-memory only. A candidate is returned by ID for later verification; HMACs and contact IDs are still sensitive operational data. Persist only in private storage after storage contract validation.

## Shadow policy

`MembershipPolicy::plan()` supports only `off` and `shadow`. `action` is always `reconcile_normally`. `would_defer` is a counterfactual, not a command to skip. The proposed review delay is 1h / 6h / 24h (cap), measured from the observation start. Reusing a generation never extends its deadline; a new negative before due does not increase the miss count; progression needs a fresh observation at/after the due time. Changed fingerprint starts a new sequence. A candidate or unknown never defers. Expired evidence never defers, irrespective of the planned review timestamp. Freshness TTL and review cadence are separate; the future shared inventory refresh must make evidence fresh enough for the proposed policy, and its cost must be measured. No blanket migration of the 218 IDs or existing checkpoint deletions.

## Diagnostics

`DiagnosticContext` returns allowlisted component, operation, diagnostic code, outer code and bounded HTTP status; inspect only a bounded exception chain, not raw exception messages in output. Unknown exceptions are `unclassified_exception`. `yieldContext()` illustrates nominal vs adaptive target validation, but is not an arbitration decision. Legacy logger's `invalid_yield_priority` is a source-supported hypothesis, not a certified cause of historical production errors. It is not fixed in this block. B2 must reproduce the actual logger/coordinator path, preserve safe underlying cause across exception translation and maintain current abort semantics; no broad suppression of logging errors.

## Execution

From repo root, after verifying branch and clean working tree:

```sh
 git apply --check rc32_b1_foundation.patch
 git apply rc32_b1_foundation.patch
 php -l new/lib/sync_v3/membership.php
 php -l new/lib/sync_v3/diagnostics.php
 php -l new/qa/qa-sync-v3-rc32-b1.php
 php new/qa/qa-sync-v3-rc32-b1.php
 git diff --check
```

Run the existing complete offline regression suite as well before committing. Expected new QA: 48 assertions, no external API requests or production writes, PASS. Packaging QA used PHP 8.4 with local fixtures of the existing normalization/IdentityIndex and ApiFailure contracts; full regression and PHP 8.1 compatibility testing remain required in the real checkout. No APIs in the new QA.

## Next blocks (not included)

- B2: wire diagnostic context into fixed logger schemas and existing error paths; preserve old event keys and audit compatibility. Reproduce adaptive same-priority/cross-project yield, out-of-range legacy priority, generic pending reason and nested coordinator errors. Separate confirmed functional fix from observability changes.
- B3: budget-governed, location-wide inventory adapter and atomic private evidence storage (single writer, locked publication, versioned schema, bounded size/TTL, key provisioning). No direct ungoverned API requests. Test incomplete pages, repeated cursor, quota, concurrent publication, clock drift, partial writes, stale key and recovery. Reuse one snapshot for the six CDMX projects. Measure cost and coverage.
- B4: P3 shadow integration and separate source/membership/reconciliation metrics; preserve pending/handoff state, never mark negative evidence as aligned. Test re-entry, newly eligible and terminal handoff, expired evidence, identity changes and all guardrails. Shadow first, compare RC3.1 baseline, then explicit authorization for pilot activation.
