# Inputs and forms

**Type:** component family. **Owner:** `UXI-COMP-INPUTS`. **Applies:** entering, selecting, editing, and submitting information. **Does not apply:** collecting fields “just in case” or replacing server-side validation.

## Pattern choices

| Pattern | Technical definition and task | Preconditions / avoid when | Alternatives and trade-offs |
| --- | --- | --- | --- |
| Text input | Single-line free text for a short value. Use when text is the natural answer; don't impose a select over an open-ended value. | Define expected format only if required. Avoid placeholder-only labels. | Textarea for multi-line; structured fields only when parsing/validation benefits outweigh added friction. |
| Number input | Numeric value with unit and valid range. | Use only when arithmetic/numeric constraints matter. Avoid for identifiers with leading zeroes, signs, or nonnumeric characters. | Text input with input mode and validation where the value is an ID. |
| Date input | Calendar picker, segmented input, or native date control for date entry. | Choose based on date range, locale, precision, and platform. Avoid forcing a calendar for distant dates or precise typed dates. | Text fields with format guidance; test locale and keyboard. |
| Select-only | Single choice from a bounded set; user cannot type arbitrary value. | Best when options are few enough to scan and labels distinct. Avoid long or frequently changing lists. | Radios for a short visible set; searchable combobox for large sets; text input for unbounded values. |
| Combobox/autocomplete | Text input associated with a popup of allowed or suggested values. | Use when users can type to narrow a known collection. Distinguish suggestion from accepted/required value. Avoid when a standard select or plain text is clearer. | WAI-ARIA APG supports listbox/grid/tree/dialog popup variants; use only the variant whose interaction is necessary. |
| Checkbox / radio | Checkbox represents independently selectable booleans/options; radio selects exactly one from a group. | State group label and selection consequences. Avoid checkbox for mutually exclusive choices or radio for many options. | Select/combobox for long lists; checkbox group only where multi-select is meaningful. |
| Switch | Immediate on/off setting with a persistent effect. | Use if toggling applies immediately and state is clear. Avoid where a user must stage multiple settings before Save. | Checkbox for form submission/staged choices. |
| File upload | Select or drop file with constraints, transfer state, and result. | State accepted type/size and whether upload occurs on selection or form submission. Avoid drag-only interaction. | File picker; direct capture where relevant. |
| Textarea | Multi-line free text. | Give relevant length/format expectation; avoid arbitrary limits unless system/task requires them. | Structured fields where downstream processing needs discrete data. |

ARIA semantics and keyboard behavior follow the chosen pattern. A combobox is not interchangeable with a menu button or listbox; see WAI-ARIA APG [combobox](https://www.w3.org/WAI/ARIA/apg/patterns/combobox/) and [patterns](https://www.w3.org/WAI/ARIA/apg/patterns/). Do not add ARIA roles to native controls without a concrete need.

For a custom combobox, expose an accessible name independent of its value, reflect popup visibility with `aria-expanded`, associate the popup, and use one coherent focus model (`aria-activedescendant` while DOM focus remains on the input, or actual focus movement when the selected pattern requires it). Keep focus distinct from selected value. Escape should close/cancel without silently replacing an accepted value; exact behavior follows the popup pattern. This is a substantial interaction contract, so a native select is preferable when it meets the task.

## Form behavior

Group related questions and reveal conditional fields only when their dependency is clear. Ask only for necessary data. Put a persistent label next to each input; placeholder text is a sample or hint, never the only name. State units, expected format, examples, required/optional, and why sensitive data is needed where appropriate.

Validate at the earliest point that is helpful and does not interrupt entry. Avoid announcing an error on every keystroke for incomplete input. On submit, preserve all entered data, identify each invalid field in context, summarize errors with links when a long form requires it, and focus the summary or first actionable error according to the product pattern. Match summary and field messages. Distinguish field error, service error, permission issue, and network failure.

Choose one page when the fields are short, users benefit from seeing dependencies together, and the page remains scannable. Use steps when a long task has meaningful phases, later questions depend on earlier answers, or users need a clear checkpoint; show progress and allow returning to earlier answers without losing them. Do not split a short, cohesive form just to reduce initial screen length, or use steps to hide required choices and their consequences. A step boundary is not a save guarantee: state when answers persist and what happens if the user leaves.

Verify both patterns with realistic completion and correction: in one page, users can find conditional fields and reach errors; in steps, users understand progress, revisit and correct prior answers, and recover after leaving at each boundary. Check keyboard and screen reader navigation, narrow viewports, and whether validation or a failed transition preserves entered data.

## States, recovery, accessibility, performance

Cover untouched, focused, filled, invalid, disabled/read-only, saving, saved, server error, conflict, and recovery states. Associate labels, hints, and errors programmatically. Support keyboard, zoom/reflow, touch, autofill, password managers, speech input, and screen-reader status. Avoid changing focus unexpectedly during validation. Keep error summaries near the start and field errors near correction points.

Do not add a custom searchable control unless the choice set or task justifies it; each custom composite brings keyboard and screen-reader complexity. For very large option sets, use server-backed lookup with minimum query scope, loading/no-result/error states, request cancellation/stale response handling, and rate/performance budgets. Never expose unauthorized options in suggestions.

## Example and validation

For date and time input, distinguish a known date from choosing availability on a calendar, and distinguish a calendar date from an instant with a time zone. Provide clear labels and examples, validate impossible dates without erasing entry, and specify ambiguous or nonexistent local times when scheduling across daylight-saving changes. A calendar picker is optional if direct entry better serves the task. GOV.UK's [date input guidance](https://design-system.service.gov.uk/components/date-input/) is a public-service pattern, not a universal date format.

Example: a customer form with country, tax identifier, and optional secondary contact. Country may be a select or searchable combobox depending on option volume and user task; tax ID remains text to preserve formatting; optional contact appears only when requested. This is a decision example, not a universal recipe.

Test completion with realistic data, errors at several fields, screen reader summary/field association, keyboard-only operation, narrow viewport, autofill, duplicate submit, server failure, and retained input. Track completion, correction loops, abandonment, and invalid-submit rate against a baseline; interpret each by task context.

**Related:** [forms, settings, and permissions](forms-settings-and-permissions.md), [forms and permissions](../decisions/forms-and-permissions.md), [autosave, save, or undo](../decisions/autosave-save-undo.md), [GOV.UK error summary guidance](https://design-system.service.gov.uk/components/error-summary/).
