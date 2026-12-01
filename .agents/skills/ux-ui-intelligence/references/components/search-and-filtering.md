# Search and filtering

**Type:** component family. **Owner:** `UXI-COMP-SEARCH`. **Applies:** finding records or content in bounded or server-backed collections. **Does not apply:** global web search ranking or authorization design; consult the product's search/security requirements.

## Search and filter variants

- **Inline search field:** immediate query for a known collection. Keep its scope and clear action obvious; omit a clear button if browser/platform behavior already makes clearing simple and discoverable.
- **Autocomplete/typeahead:** suggests values while typing. State whether suggestions are accepted values or free text. Use APG combobox behavior only when users navigate/select suggestions; don't change a plain search input into a combobox for decoration.
- **Faceted filters:** refine by categorical values, often multi-select. Show selected values and result impact; avoid facets with unstable, unintelligible labels or values that expose restricted data.
- **Advanced filter builder:** composes field/operator/value expressions. Use for repeatable, multi-criteria tasks where operators matter; avoid exposing query grammar for occasional/simple use. Offer understandable human-readable chips or summary.
- **Saved view:** persists a named query/filter/sort configuration. Use when people repeat the same view or share a workflow. Avoid if users rarely return or shared defaults would surprise others; define ownership and permissions.
- **Command/quick switcher search:** finds destinations, entities, or commands from one launcher. Keep result types and scope clear; do not conflate navigation, record search, and destructive commands in an indistinguishable list.

Before adding another search box, filter chip, or advanced panel, verify that the current search cannot support the task and that the distinction is meaningful to users. Prefer one clear entry point when scopes can be communicated without ambiguity.

## Choose the interaction

Start from the task vocabulary, searchable fields, identifiers people know, collection size, query cost, access scope, and whether users must compare or act on multiple results. Keep search scope visible. Offer suggestions only when they are relevant and lead to useful results. Sorting changes order, not membership.

Use live filtering when the result set is small, bounded, and refresh is fast. For advanced filters or expensive queries, provide draft criteria and an explicit apply action. Applied criteria should remain visible, removable one by one, and resettable. Combine distinct filter categories with AND by default; values inside one multi-select category may use OR when that matches the task.

## States and behavior

- Empty query: explain scope when it is not obvious; don't display misleadingly incomplete local results as the whole collection.
- Typing/loading: keep input responsive; indicate delayed results without hiding the prior query.
- Results: show count when reliable, preserve useful sort and page context, and make active criteria visible.
- No match: distinguish no data from no matches; preserve the query and offer edit/reset or broaden-scope actions.
- Error/offline/partial: explain whether results may be incomplete and give retry or recovery.
- Permission-limited: never imply that hidden records can be discovered by changing client-side filters.

For small, fully loaded bounded collections, client-side filtering may be simplest. Make clear it searches the complete local collection, not only the visible subset. For large, paginated, frequently changing, or access-scoped data, apply search and filters server-side across the full authorized set. Validate and allowlist criteria on the server; query parameters do not grant authorization.

Define the search contract: searchable fields, tokenization/normalization, partial versus exact matching, identifier behavior, sort/ranking, duplicate handling, access scope, and whether the query is retained. Don't promise fuzzy matching, typo tolerance, or cross-field search unless implemented and tested. Exclude sensitive fields from indexing/suggestions where policy requires it.

For server-backed search, calibrate debounce from measured latency, typing behavior, and task urgency. Cancel in-flight work when possible, or ignore stale responses whose query/filter key is no longer current. An older response must not replace results for the latest query. Use deterministic ordering with a stable unique tie-breaker. Reset pagination when criteria change. Preserve criteria in the URL when it supports refresh, back/forward, or sharing, and synchronize controls with URL and server state. Keep loading/result feedback visible without unnecessarily blocking input.

On narrow screens, expose filters in a reachable panel, show applied criteria near results, and preserve the route back to results. Support keyboard operation, clear labels, focus visibility, and announced result updates where appropriate.

## Measurement and review

Establish a baseline before targets. Track p95 end-to-end latency for representative queries, redundant or superseded requests, task completion/success, and search errors or abandonment. Define acceptance thresholds for the product and task; do not invent universal cutoffs. Review query privacy and retention with the applicable product policy.

## Contrastive examples

- A bounded list of 30 preloaded clients with one name field may need only an inline search and a clear empty state; adding a filter drawer, save-view system, and explicit Apply button can add steps without solving a real problem.
- A server-paginated case queue with date/status/assignee needs server-side filters, visible applied criteria, stable order, and page reset on query change; client-filtering only the current page would silently mislead.
- An open-ended city selector may need autocomplete; a three-choice status field is usually clearer as radios/select. A command palette is not a replacement for either if the user is entering data.

## Related

See [interaction and states](../foundations/interaction-and-states.md), [search versus browse](../decisions/search-vs-browse.md), and [review interface](../workflows/review-interface.md).
