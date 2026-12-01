# Inbox and messaging

**Type:** component family. **Owner:** `UXI-COMP-INBOX`. **Applies:** queues of conversations, notifications requiring triage, or work items with ownership and status. **Does not apply:** composing long-form content without queue management.

## Variants and task fit

- **Shared inbox/triage queue:** work is assigned, prioritized, snoozed, escalated, and resolved. Requires a clear source of truth for ownership and status.
- **Messaging thread:** chronological exchange with sender, timestamp, delivery/read state where useful, and quoted/replied context. Use when people need to continue a conversation; avoid inventing read receipts or presence if they create pressure without task value.
- **Notification inbox:** accumulated events that can be revisited, grouped, marked read, or acted on. Keep it distinct from an urgent real-time alert.
- **Email-style mailbox:** folders/labels, search, selection, and bulk operations are useful when users manage many durable messages. Avoid copying email metaphors when the product has different lifecycle semantics.
- **Support/case queue:** exposes status, customer/context summary, priority, assignee, and next action. The detail pane should preserve the queue's search/filter/scroll context.

Before choosing a variant, identify whether the unit is a message, conversation, case, or event; whether items are personal or shared; whether new activity changes ordering; and what counts as read, assigned, or resolved. Do not add unread badges or extra priority states unless users can act on them.

## Triage model

Make the queue's unit, ownership, status, and next action explicit. Distinguish unread, unassigned, waiting on the team, waiting on another person, and resolved only when those states change action. Put the most decision-relevant preview and timestamp in a stable scan order. Let people filter by actionable criteria and see active filters.

## States and behavior

Cover first-use empty, filtered empty, populated, loading, stale, failed, permission-limited, assigned, snoozed, and resolved states as relevant. Keep selection and bulk actions understandable. Before destructive or broad bulk changes, show scope and offer undo when feasible. Preserve scroll/selection when opening an item and provide a clear return to the same queue context. New activity should not silently reorder the current item while the user is acting.

For composers, cover draft, sending, sent, failed, retrying, offline, attachment-upload, and permission states. Preserve unsent content across recoverable failures. Make retry safe against duplicate sends; show when an attachment or message is still pending. If the thread changes while open, announce new content without stealing focus or moving the reading position unexpectedly. Support copy/paste, keyboard reply, and accessible names for send/attachment actions.

## Alternatives and validation

Use a compact list for rapid scanning; use a split view when users repeatedly inspect many items and the viewport supports both list and detail. Use a timeline only when event order itself explains the work. On small screens, make list/detail navigation explicit and preserve return context. Validate with a realistic triage task, including duplicate messages, stale updates, no-match filters, keyboard navigation, concurrent assignment, delivery failure, and an interrupted task. Measure completion, mis-triage, recovery, and time only against a defined baseline. Do not optimize for raw items processed if that increases harmful misrouting or context switching.

## Related

See [collections and data grids](collections-and-data-grids.md), [interaction and states](../foundations/interaction-and-states.md), and [review interface](../workflows/review-interface.md).
