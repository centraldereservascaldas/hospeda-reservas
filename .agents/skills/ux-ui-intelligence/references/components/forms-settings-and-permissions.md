# Forms, settings, and permissions

**Type:** component family. **Owner:** `UXI-COMP-FORMS`. **Applies:** collecting information, configuring behavior, or managing access. **Does not apply:** backend authorization architecture; the interface must still reflect and never replace it.

## Forms

Ask only for information needed at this step. Group related fields, label units and formats, explain unusual requirements before entry, and validate at the point where correction is possible. Preserve entered values after recoverable errors. Distinguish optional from required fields and explain consequences of irreversible submission.

## Settings and permissions

Group settings by user goal and consequence. Make current value, scope, and effect clear. For access controls, distinguish role, capability, and resource scope in the product's vocabulary. Show who or what is affected before broad changes, enforce permissions on the server, and provide a safe preview/undo when possible. Do not make destructive defaults or ambiguous toggles.

## States and validation

Cover initial, dirty, saving, saved, validation error, server error, permission denied, conflict, and recovery. Decide explicitly whether edits autosave or require Save; consult [autosave, save, or undo](../decisions/autosave-save-undo.md). Test keyboard sequence, labels, error association/announcement, long values, unsaved navigation, duplicate submission, and role-limited visibility. Validate that UI affordances agree with authoritative access behavior.

Illustrative case: an administrator changing a teammate's access should see the target, resource scope, current role, proposed role, and resulting capability before applying a high-impact change. A low-risk personal preference may be changed immediately if its effect and saved state are clear. Do not add the same review step to every setting by default.

## Related

See [interaction and states](../foundations/interaction-and-states.md), [forms and permissions](../decisions/forms-and-permissions.md), and [review interface](../workflows/review-interface.md).
