# Audit a component

**Type:** workflow. **Owner:** `UXI-WF-COMPONENT`. **Use when:** reviewing or standardizing a reusable component. **Do not use for:** a one-off element with no plausible reuse.

1. State the component's user-facing purpose and tasks it supports.
2. Inspect existing product usage and identify shared behavior versus legitimate variation.
3. Specify anatomy, content rules, variants, and initial/loading/empty/error/success/disabled/focus/permission/reduced-motion states as relevant.
4. Check keyboard, names/labels, contrast, zoom/reflow, touch, performance, and responsive behavior.
5. Define appropriate and inappropriate use, alternatives, composition limits, and migration/deprecation needs.
6. Identify measures or tasks that can validate usability and adoption; adoption alone is not quality.
7. Record an owner, evidence, confidence, open decisions, and version/review date.

For content stress checks, trace representative values to their actual input, schema or API constraints. Where permitted, inspect empty, single-item and large collections, long names, translations, missing or delayed values, and error recovery at supported viewport and zoom settings. Do not manufacture impossible values or expose real private data. Record which states were rendered and which were inferred from code.

**Output:** component contract, state/accessibility checklist, use/avoid guidance, examples, and validation plan. Reuse existing design tokens and implementation conventions.
