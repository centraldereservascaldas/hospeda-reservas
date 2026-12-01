# Collaboration and universal states

**Type:** component family. **Owner:** `UXI-COMP-COLLAB`. **Applies:** shared work, ownership, comments, presence, conflicts, and common system states. **Does not apply:** social features added without a task need.

## Shared work

Make ownership and edit scope visible where they affect decisions. Distinguish saved, saving, unsaved, conflict, and stale content. Preserve local work during recoverable network or concurrency failures. Explain whose change is being kept and provide a deliberate resolution path; do not silently overwrite. Comments and mentions should identify the referenced item and provide a route back to it.

### Choose a concurrency policy

Choose per data boundary and operation, based on what the system can actually enforce. Do not imply a lock, merge, history, or recovery mechanism that the product does not provide.

| Policy | Use when | Show and preserve |
| --- | --- | --- |
| **Block concurrent editing** | A value must remain internally consistent, concurrent changes cannot be safely combined, or permission/ownership rules allow only one editor. Prefer a short, scoped lease only if the system can enforce expiry and recovery. | Who is editing and what is locked, whether access is view-only, what happens when the lock expires, and a way to recover abandoned work. A lock is not authorization: recheck permission when saving. |
| **Merge automatically** | Changes are independent or the data has a well-defined merge rule, and the backend can detect and persist that merge. Field-level edits may merge when fields do not overlap; structured collections need stable item identity and explicit ordering semantics. | Which changes were combined, any resulting value/order, and whether the merge was accepted. Preserve a path to inspect or undo only when the system truly supports it. |
| **Resolve manually** | Changes overlap, affect consequential data, or have no safe deterministic merge rule. | Keep both the local draft and latest saved version. Identify changed fields and authors when known; let the user choose or edit a resolution, then save against the latest version. If access expired, require renewed authorization before committing. |

Use the impact of the data and action to select among these policies. Authorization-sensitive changes (roles, ownership, visibility, consent) require a fresh permission check and must not be merged in a way that broadens access implicitly. Irreversible or externally consequential operations should not be auto-merged or replayed on retry; show the result or uncertainty and provide a supported recovery or escalation path. Reversible, low-impact edits can favor nonblocking merge when semantics are clear. When merge safety or system capability is unknown, preserve both versions and resolve explicitly.

### Failure and recovery scenarios

- **Same field edited by two people:** detect the version mismatch; keep both values available and explain the choice required. Do not let last response arrival silently decide the winner.
- **Different fields edited concurrently:** combine only if the system supports field-level conflict detection and the fields are independent. Otherwise present the conflict without claiming a merge.
- **Permission or ownership changes during an edit:** retain the local draft, mark it unsaved, and explain that access changed. Revalidate authorization at commit; never let an old editing session bypass a new restriction.
- **Connection drops during save:** distinguish a confirmed save from an unknown outcome. Keep the draft and reconcile with the server before retrying, especially for non-idempotent or external actions.
- **Reconnect after stale/offline work:** fetch the latest version, compare it with the draft, then apply the chosen policy. Do not replay stale writes blindly. Preserve the draft across refresh/navigation when supported; otherwise warn before leaving when possible and state clearly whether the draft is only available in the current session.
- **Lock holder disconnects or abandons the page:** release only according to a real expiry/recovery rule. Communicate when the lock can be reclaimed; do not leave other editors blocked indefinitely.

## Universal state design

For each surface, consider initial, loading, populated, empty, filtered-empty, partial, success, error, offline/degraded, permission-limited, stale/conflict, and recovery where applicable. State what happened and the next useful action. Keep status persistent when a transient toast would disappear before the user can act. Avoid using color or animation alone.

## Validation

Test simultaneous same-field and independent-field edits under each supported policy; verify no silent loss and that the displayed winner matches persisted data. Exercise permission revocation during editing, lock expiry and abandoned sessions where locking exists, save timeout with both committed and uncommitted outcomes, reconnect with stale drafts, duplicate retries, and delayed/out-of-order responses. Confirm drafts survive recovery, authorization is checked at commit, and non-idempotent actions are not replayed ambiguously. Also test keyboard operation, accessible announcements, and return-to-context behavior. Collect only collaboration signals needed for the task and respect privacy/retention rules.

## Related

See [collaboration and handoffs](../foundations/collaboration-and-handoffs.md), [interaction and states](../foundations/interaction-and-states.md), and [validate and report](../workflows/validate-and-report.md).
