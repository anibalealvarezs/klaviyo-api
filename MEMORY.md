# Klaviyo API Memory
## Scope
- Package role: Communication (SDKs)
- Purpose: This package operates within the Communication (SDKs) layer of the APIs Hub SaaS hierarchy, providing Klaviyo API client functionality.
- Dependency stance: Consumes `anibalealvarezs/api-client-skeleton` and serves the `klaviyo-hub-driver`.
## Local working rules
- Consult `AGENTS.md` first for package-specific instructions.
- Use this `MEMORY.md` for repository-specific decisions, learnings, and follow-up notes.
- Use `D:\laragon\www\_shared\AGENTS.md` and `D:\laragon\www\_shared\MEMORY.md` for cross-repository protocols and workspace-wide learnings.
- Keep secrets, credentials, tokens, and private endpoints out of this file.
## Current notes
- Branch: `feature/klaviyo` (release target TBD; `v1.28.0` is reserved for LinkedIn).
- Phase 0 plan approved at `D:\laragon\www\apis-hub\docs\klaviyo-analysis-and-implementation-plan.md` (supersedes `klaviyo_driver_implementation_plan.md`).
- **Stage 1 SDK rewrite complete (2026-12-26):** Replaced legacy `KlaviyoApi` (which had a fatal `performRequest()` signature incompatibility with `api-client-skeleton` and mixed retired revisions `2022-12-15.pre`, `2023-01-24`, `2024-06-15`).
- **Revision:** Single constant `KlaviyoApi::REVISION = '2026-10-15'` (latest verified GA revision).
- **Skeleton header pitfall:** `api-client-skeleton`'s falsy-200 and token-refresh retry paths drop per-request `$additionalHeaders`. `revision`, `Accept`, and `Content-Type` MUST stay in constructor `defaultHeaders`. Do not override `performRequest()`.
- **Skeleton 429 note:** `Client::performRequest()` checks `$e->getCode() == 429` directly on `RequestException`, so caller/driver layers should also inspect `KlaviyoErrorClassifier::classify()` to recognize `quota` (long `Retry-After` > 300s or daily limit).
- **Pagination & loop-guard contract:** `paginate()` extracts cursor from `links.next` (`page[cursor]` or `page_cursor`), checks `$shouldContinue()` before every fetch, throws `RuntimeException` on repeated cursors, and honors `$loopLimit`. `POST /api/metric-aggregates` cannot be paginated via GET `links.next` (405); `getAllMetricAggregatesAndProcess()` re-POSTs with `attributes.page_cursor`.
- **Error classifier categories:** `fatal_auth` (401/403), `not_found` (404), `fatal_request` (400/422), `retryable` (429 short `Retry-After`, 5xx), `quota` (429 with `Retry-After > 300s` or daily-limit message/code), `unknown`.
- **Verified API facts (2026-12-26):**
  - `GET /api/campaigns` requires `equals(messages.channel,'email'|'sms'|'mobile_push')`.
  - `POST /api/metric-aggregates` rate limit is 3/s burst, 60/m steady; max 1 year range per request; max 1 non-date filter; `filter` is an array of strings; Apple MPP `machine_open` cannot be filtered directly in `metric-aggregates`.
  - Reporting API (`campaign-values-reports`, `flow-values-reports`, `flow-series-reports`) requires `conversion_metric_id`, uses `data.attributes.results[]`, and has tight rate limits (~1/s burst, ~2/m steady, ~225/day).
  - `page[size]` caps: flows/actions/messages 50, profiles 100, events 200.
- Removed legacy files: `src/Classes/Metrics.php`, `src/Enums/{Metrics,Relationships,Sort,Unit,Measurement}.php`, `tests/Classes/MetricsTest.php`, `tmp.php`. Added `src/Support/KlaviyoFilter.php`, `phpunit.xml.dist`, `tests/Support/KlaviyoFilterTest.php`, and opt-in `tests/Integration/KlaviyoLiveTest.php`.
