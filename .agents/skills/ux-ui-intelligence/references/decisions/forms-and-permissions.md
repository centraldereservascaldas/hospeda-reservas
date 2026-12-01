# Forms and permissions

**Type:** decision matrix. **Owner:** `UXI-DEC-FORMS`. **Applies:** deciding what to collect and how to expose configuration/access controls. **Does not apply:** replacing server-side validation or authorization.

| Decision | Prefer | Reconsider when |
| --- | --- | --- |
| Ask for data | Only fields necessary for this task or a justified future use. | Optional data is presented as required or purpose is unclear. |
| Validation | Inline and near the field, with summary for complex forms. | Error only appears after data is lost or cannot be associated to its field. |
| Permission control | Explicit scope, affected resource, and consequence. | User cannot predict who gains or loses access. |
| Save behavior | Match risk and user expectation; show durable state. | Autosave hides conflict or explicit save causes unnecessary loss. |
| Destructive change | Preview/undo when feasible; confirm only when consequence warrants. | Confirmation is compensating for unclear wording or weak recovery. |

Test data minimization, labels, error recovery, keyboard, unsaved state, role-limited access, and server/client agreement.

## Contrastive cases

- A three-way plan choice may be visible radios; a country list of hundreds may need a searchable combobox; an unconstrained company name should remain text.
- A destructive access revoke can show affected people and provide a safe preview; adding a second confirmation after a clear reversible review may add friction without reducing uncertainty.
- Do not add an onboarding checkbox to “accept” informational guidance; consent must be meaningful and tied to a real choice.
- Do not expose an advanced filter builder unless repeat users actually need composition beyond the available basic filters.
