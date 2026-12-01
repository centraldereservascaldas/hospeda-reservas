# Feedback, notifications, and onboarding

**Type:** component family. **Owner:** `UXI-COMP-FEEDBACK`. **Applies:** communicating system status, outcomes, attention needs, and first-use guidance. **Does not apply:** adding banners, tours, or badges without a user decision they support.

## Choose the pattern

| Pattern | Definition / task | Use when | Avoid / alternative |
| --- | --- | --- | --- |
| Inline status | Message adjacent to affected content/control. | State or correction is local. | Don't move a local field error into a global toast. |
| Error summary | Page-level linked list of validation errors plus field messages. | Long or multi-field form needs a way to locate errors. | For one nearby error, keep clear field-level error; GOV.UK service guidance uses summary plus field errors for validation. |
| Toast/snackbar | Brief transient status, often nonblocking. | Confirmation is low-risk, recoverable, and no immediate response is needed. | Avoid for critical errors, irreversible outcomes, or status users may miss; use persistent inline/banner/page state. |
| Notification banner | Persistent page/service-level message. | Users need relevant context that is not the current control's inline state. | Don't use for validation; avoid multiple competing banners or repeated low-value alerts. |
| Confirmation page/state | Stable completion state after a journey or important action. | The user completed a task and needs durable confirmation or next steps. | Avoid substituting a transient toast for a meaningful completion record. |
| Progress/status | Indicates queued, running, complete, failed, or indeterminate work. | Work takes long enough to affect expectation or next action. | Don't invent percentages when progress cannot be measured. |
| Empty state | Explains no content/result and suggests an appropriate next action. | First-use, filtered-empty, or genuinely empty state. | Don't add a large illustration/tutorial if a concise message suffices. |
| Onboarding | Just-in-time instructions, checklist, sample, coach mark, tour, or staged setup. | A task has prerequisites users cannot infer and the guidance helps them complete it. | Do not add an obligatory tour for familiar or self-evident tasks; prefer in-context help, defaults, examples, or no extra layer. |

## Attention, timing, and access

Choose live-region behavior based on urgency and whether focus should move. An alert is assertive and should be reserved for urgent information; frequent assertive alerts interrupt. A status can be announced without moving focus when the user can continue. Do not assume `role="alert"` is the right solution for every toast/banner. Ensure the message stays available long enough, can be revisited if consequential, and does not obscure keyboard focus (WCAG 2.2 focus-not-obscured).

Distinguish success, warning, error, neutral information, and progress through words/icons/structure, not color alone. Persistent notification surfaces should not cover focused controls at supported viewports or zoom. Provide dismissal only when dismissal is safe, and don't make required information disappear before use.

## Decide timing and guidance from the task

Choose the smallest attention mechanism that still lets the person notice, understand, and act at the right time. Ask what changes if the message is missed, whether it remains true after navigation, and whether several events share one useful action:

- **Immediate alert:** use assertive interruption only when delay could cause harm, loss, or a time-sensitive mistake. A routine save finishing while the person continues editing usually needs a polite status, not an alert.
- **Persistent status:** keep durable or actionable facts near the affected work, or in a service-level banner when they affect the whole page. A failed import with a retry action should remain available; a temporary “copied” acknowledgement usually need not.
- **Grouped notification:** group repeated, related events when users need the combined state or one shared action. For example, several background uploads can appear as one progress summary with per-file failures available on expansion. Keep distinct urgent issues individually visible; grouping them can hide which item needs attention.
- **No added guidance:** leave a familiar, self-explanatory path alone when defaults, labels, and recovery already make the next step clear. Do not add onboarding just to announce a feature.
- **Contextual help:** add a short explanation at the point of uncertainty when one choice or prerequisite needs explanation, such as defining an unfamiliar permission beside its selector. This avoids making users remember a separate tour.
- **Onboarding:** use a checklist, sample, or staged setup when several prerequisites form a new workflow and users benefit from completing them in sequence. Make it skippable or resumable when safe, and show progress and a way back. A first-use empty state with one clear action may be enough instead of a tour.

These are contextual choices, not fixed rules. For example, a single delayed report may need a persistent progress state and retry, while a burst of completed low-risk background jobs may be grouped into a quiet summary. If an action is destructive or the user must decide before proceeding, an alert alone is not a substitute for the relevant choice or confirmation.

## Performance and states

Use persistent inline state for durable facts, transient feedback for ephemeral acknowledgement. Avoid repeatedly re-rendering or announcing the same status during polling. For asynchronous tasks show transition and recovery, preserve the task context, and make retry safe/idempotent where possible. Include loading, delayed response, duplicate event, stale status, error, retry, offline, dismissed, and permission cases as relevant.

## Example and validation

Example: after changing a list filter, update result count inline or in a polite status region; if none match, keep filters visible and offer reset. For a service-wide outage, a page banner may be appropriate. After an application submission, use a stable confirmation state with reference/next step. Check observable evidence available in the implementation: message persistence across navigation where required, focus visibility at supported viewport sizes and zoom, live-region semantics and duplicate announcements, and whether retry or recovery reaches a coherent state. A task walkthrough can expose missed states or unnecessary interruptions; it does not establish that users notice or understand the message. Report user comprehension or interruption rates only when they were actually studied, and otherwise label them as questions to validate.

**Related:** [interaction and states](../foundations/interaction-and-states.md), [collaboration and universal states](collaboration-and-universal-states.md), [review interface](../workflows/review-interface.md).
