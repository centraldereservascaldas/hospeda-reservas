# Interaction design and states

**Type:** foundation. **Owner:** `UXI-FND-INTERACTION`. **Applies:** control behavior, system feedback, errors, confirmation, reversibility, state design. **Does not apply:** choosing a component family without considering the task.

Use this module for control behavior, feedback, input, errors, confirmation, reversibility, and microinteractions.

## Specify the interaction

For each important action, identify the trigger, preconditions, immediate feedback, resulting state, and next available action. Make the mapping between a control and its outcome understandable. Keep labels and units near the controls they describe. Communicate validation and errors at the point of action, with a useful recovery path.

Prevent avoidable errors through clear constraints, safe defaults, and inline guidance. Do not add repeated confirmations to compensate for unclear design when an undo, preview, or reversible action can preserve user control.

### Interaction principles in use

- **Signifiers and affordances:** make possible actions perceivable; do not rely on hover or icon convention alone for unfamiliar/high-risk actions.
- **Mapping and feedback:** keep a control's scope and result predictable; report whether asynchronous work is queued, complete, or failed.
- **Constraints and validation:** prevent invalid states when constraints are clear, while supporting legitimate exceptions and correction.
- **Direct manipulation:** use when objects and actions can remain visible and reversible; avoid simulated direct manipulation if precision, scale, or accessibility suffers.
- **Modes:** make the active mode visible and easy to exit; avoid hidden mode switches with broad side effects.
- **Progressive disclosure:** defer optional complexity until relevant; keep essential settings and consequences discoverable.
- **Undo and reversibility:** favor when reversal is safe and truthful; do not promise undo for external or irreversible effects that cannot actually be reversed.

Treat these as questions, not named-law compliance. Prefer removing an unnecessary option, confirmation, or notification over adding a compensating help layer when the task remains clear and safe.

## Feedback and status

Confirm that an action registered. For asynchronous work, distinguish queued, processing, complete, and failed states when those differences matter. Keep status announcements accessible. Do not make success depend on color, motion, or a transient toast alone when the user needs a persistent record.

When an operation can outlive the response or connection, distinguish **queued** (accepted for later work), **processing** (work underway), **succeeded** (confirmed outcome), **failed** (confirmed failure), **unknown** (outcome not yet known), and **reconciled** (current outcome checked against the authoritative system). Use only states supported by the actual service contract. A timeout after submitting a deletion can leave the outcome unknown: say that confirmation is unavailable and offer a safe status check if supported, rather than claiming success/failure or encouraging a duplicate destructive submission. For retries, inspect actual idempotency and authorization; do not promise deduplication or undo that the service cannot provide. Validate delayed success, confirmed failure, lost response, repeated submission, reconciliation failure and keyboard/status announcements as applicable.

For forms, preserve user-entered data after recoverable errors. Explain the problem and the correction. Use progressive disclosure when it reduces irrelevant choices, but keep essential options discoverable.

### Interface language and recovery

Use the product's actual terminology consistently across a control, its confirmation and its outcome. Action labels should make the object and consequence clear when ambiguity matters: for example, “Delete customer” communicates more than “Confirm” in a destructive dialog. An error should say what failed and offer a truthful next action; include a cause only when known. Preserve entered work and distinguish an invalid field from an unavailable service. For an empty state, explain the condition and offer an action only when the user can actually take it. Do not invent counts, promises, policy, or a backend cause to make copy sound complete.

Use a recovery mechanism proportional to the impact, permissions and reversibility. WCAG 2.2 SC 3.3.4 (AA) covers pages that cause legal commitments or financial transactions, modify or delete user-controllable stored data, or submit user test responses. Within that scope it provides reversible, checked or confirmed alternatives; it does not mandate typing a confirmation phrase. SC 3.3.6 is a separate AAA criterion for pages requiring submission of information and provides the same alternatives. A typed phrase can be a product-specific choice, but neither criterion requires that particular interface. Check the [normative text](https://www.w3.org/TR/WCAG22/#error-prevention-legal-financial-data) for scope and avoid adding an extra step when a simpler applicable safeguard works.

## Interaction quality pass

Check keyboard and pointer operation, focus entry and return, repeated activation, cancellation, interruption, validation, and recovery. On touch devices, ensure targets and gestures are discoverable and do not conflict with platform navigation. Do not make hover the only way to reveal an action.

Motion can support feedback or continuity, but read [motion design](motion-design.md) before choosing an animation.

## Related

For shared or asynchronous actions, define whether feedback acknowledges a local edit, server acceptance, or completed external effect. Include duplicates, retry, cancellation and conflict handling; an optimistic visual update needs a truthful failure/recovery path. In a collaborative record, do not silently replace another person's changes: preserve the draft, communicate the conflict and offer an appropriate resolution route.

See [navigation and overlays](../components/navigation-and-overlays.md), [forms, settings, and permissions](../components/forms-settings-and-permissions.md), and [review interface](../workflows/review-interface.md).
