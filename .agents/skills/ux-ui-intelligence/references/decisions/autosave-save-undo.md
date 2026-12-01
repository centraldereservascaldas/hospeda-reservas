# Autosave, save, or undo

**Type:** decision matrix. **Owner:** `UXI-DEC-SAVE`. **Applies:** persistence and reversibility for edits. **Does not apply:** data durability guarantees; those must match the system contract.

| Signal | Favor explicit Save | Favor autosave | Favor undo/reversible action |
| --- | --- | --- | --- |
| User expects | A deliberate commit or review before applying. | Continuous low-risk edits with clear saved status. | Quick actions where immediate feedback matters and reversal is cheap. |
| Risk | High impact, multiple related fields, or external side effects. | Low-risk, frequent edits with reliable recovery. | Common mistakes can be reversed within a clear window. |
| System behavior | Draft/dirty state and conflict handling can be shown. | Saving, saved, error, offline, and conflict states are visible. | Undo restores the prior state and reports when it cannot. |

For all patterns, preserve work after recoverable failures and prevent duplicate submission. Do not present “saved” before durable confirmation from the system. Validate interruption, navigation, network loss, concurrent edits, and recovery.

## Draft resumption and review

Resume a draft at the next useful incomplete point when the user is continuing the same task, the draft is still valid under the current rules, and the system can restore it for the same authorized identity. Make its status and last-saved point clear; do not imply persistence beyond what the system confirms. If identity, role, or permission changed, re-check access before showing or saving draft data and explain any blocked or unavailable state without exposing it.

Return to review or confirmation when the user is about to commit consequential, externally visible, or hard-to-reverse changes, or when identity, scope, or permissions affect what will happen. Show the material choices and consequences using current authoritative data; require renewed confirmation if relevant data or authorization changed since review. A resumed draft may still need review before submission. Do not force review for routine low-risk continuation when nothing material changed.

Verify by resuming as the same user, after sign-in as another identity, and after a role or permission change; confirm data is neither leaked nor silently submitted. Test stale drafts and changed rules or source data, and ensure the user can distinguish restored work from a final committed result.

## Contrastive cases

- A low-risk profile preference with reliable persistence may autosave and show a durable saved state; a multi-field tax filing should let the user review and submit deliberately.
- A reversible archive can apply immediately with undo; permanent deletion usually needs consequence clarity and possibly a confirmation/recovery strategy.
- A toggle that silently triggers an external purchase should not look like a casual autosaving preference.
- A Save button adds no value when every keystroke is already durable and users can see it. Autosave adds no value if the backend cannot preserve drafts or report failure truthfully.
