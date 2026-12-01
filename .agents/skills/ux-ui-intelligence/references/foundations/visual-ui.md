# Visual UI

**Type:** foundation. **Owner:** `UXI-FND-VISUAL`. **Applies:** hierarchy, composition, typography, density, responsive presentation. **Does not apply:** evaluating usability from aesthetics alone.

Use this module for hierarchy, composition, typography, density, responsive screens, and component presentation.

## Establish hierarchy

Start with the purpose of the specific surface: a marketing page may need to explain and persuade, an operations screen must support accurate repeated work, and a reading surface prioritizes comprehension. The same product can contain several such surfaces. Choose the visual direction from the actual content, audience, brand and current interface; reuse the existing system for an incremental refinement. Treat visual reference libraries and anti-pattern checklists as starting hypotheses, not universal recipes or evidence that a task became easier.

For a new surface or a requested broad redesign with an open brief, a short visual direction can connect task, observed product identity, content hierarchy, typography, color and composition, plus uncertainties and how to inspect the result. Keep it proportional: an existing settings-page adjustment can use the current components without a separate art-direction artifact. A marketing hero may need a distinct visual hypothesis; an administration table may need density and scanability first. Validate with realistic content at supported sizes, not aesthetic preference alone.

Make the reading order and primary action apparent through grouping, alignment, spacing, typography, contrast, and restrained emphasis. Every visual distinction should help people scan, compare, understand state, or act. Avoid decorative noise that competes with task-critical information.

Check realistic content: long names, localized dates, missing values, large counts, multi-line labels, and dense data. Ensure important information does not disappear at narrow widths or high zoom. An icon-only action needs an accessible name and a sufficiently familiar visual meaning.

Review type hierarchy and reading order with the longest likely labels, translated content, user text scaling, and narrow reflow. Check whether headings and alignment still expose grouping, whether numbers and units remain comparable, and whether keyboard/screen-reader order follows the visual task order. Localization can change line breaks and control size; RTL can change directional relationships. Treat line length, font size, and density as context-dependent variables to inspect, not universal pixel rules.

Use grouping, proximity, alignment, size, weight, and color as a coherent hierarchy. Color contrast and semantic color must hold across themes and states; don't communicate status through hue alone. Distinguish density choices from information deletion: compact layouts can suit expert high-frequency work when labels, spacing, and targets remain usable. Do not add cards, borders, badges, or section headings when grouping and text already communicate the relationship.

## Choose patterns in context

Choose a component based on the task, number and type of options, frequency, risk, and device. Prefer established platform and product conventions when they help recognition. Use tables for comparison and scanning when columns remain meaningful; use cards or stacked layouts when the content relationship needs more room. Preserve equivalent information and actions across breakpoints.

For data-dense work, prioritize consistent row structure, readable alignment, visible column labels, sorting/filter state, pagination context, and reachable row actions. Do not compress text until it becomes hard to scan.

## Responsive review

When a rendered interface is available, inspect the actual result at representative supported sizes and states, including realistic long/localized content, keyboard focus and reduced motion. Record the viewport, environment and evidence; a source-only review or screenshot cannot verify every interaction. If rendering is unavailable, report that limitation rather than claiming a visual pass.

Check the smallest supported viewport, touch use, keyboard and zoom reflow, sticky regions, virtual keyboard overlap, and content that wraps. Do not assume desktop layouts simply shrink into mobile. Keep primary actions reachable without obscuring content or focus.

Check reflow at 320 CSS pixels where applicable, 200% text zoom, browser zoom, RTL, long translated content, forced colors/high contrast, and orientation changes. Adapt information priority and interaction pattern by task; don't arbitrarily remove data/actions to fit a breakpoint. Avoid sticky elements that obscure focus, error messages, or virtual keyboards.

Follow the current design tokens and component library. Treat aesthetic judgments as proposals to compare and validate, not as evidence of usability by themselves.

## Related

For dense tables, compare the same real task at supported widths: preserve column labels and row identity, allow meaningful horizontal exploration or a detail view, and keep the active cell and focus visible. Check visual order against DOM reading and keyboard order; do not hide critical actions merely to remove scrolling. Validate with realistic long values, RTL, text resizing, and forced colors rather than judging a single polished screenshot.

See [visual systems and engineering](visual-systems-and-engineering.md), [collections and data grids](../components/collections-and-data-grids.md), and [review interface](../workflows/review-interface.md).
