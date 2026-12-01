# Reference index

Use this index to load only the material that fits the request. Start with one foundation or component page; add a decision matrix or workflow only when it resolves an actual choice or process need. Most focused tasks need one to four files.

## Route by goal

| Goal | Read |
| --- | --- |
| Understand goals, context, cognition, or mental models | [Human behavior and cognition](foundations/human-behavior-and-cognition.md) |
| Diagnose whether a task difficulty involves recall, findability, or understanding | [Human behavior and cognition](foundations/human-behavior-and-cognition.md); add [journeys and information architecture](foundations/journeys-and-information-architecture.md) for location/label issues, [interaction and states](foundations/interaction-and-states.md) for meaning/feedback issues, or [research and validation](foundations/research-and-validation.md) when evidence or method choice matters |
| Design an AI-supported interaction | Use the relevant prompts in [human behavior and cognition](foundations/human-behavior-and-cognition.md) only if AI output, ranking, or recommendations affect the task; add the relevant component/interaction reference and research guidance only when needed |
| Plan or assess interviews, usability tests, analytics, or research quality | [Research and validation](foundations/research-and-validation.md) |
| Map tasks, journeys, content structure, labels, or findability | [Journeys and information architecture](foundations/journeys-and-information-architecture.md), optionally [design a flow](workflows/design-a-flow.md) |
| Specify controls, feedback, errors, status, or recovery | [Interaction and states](foundations/interaction-and-states.md) |
| Improve visual hierarchy, responsive presentation, or design-system rules | [Visual UI](foundations/visual-ui.md), [visual systems and engineering](foundations/visual-systems-and-engineering.md) |
| Design or review themes (including dark mode), color tokens, or contrast across interface states | [Visual UI](foundations/visual-ui.md), [visual systems and engineering](foundations/visual-systems-and-engineering.md); add [evaluation and validation](foundations/evaluation-and-validation.md) when checking accessibility criteria or validating contrast in rendered states |
| Create, document, or evolve a product design system | [Design system workflow](workflows/design-system.md), plus only the relevant [visual UI](foundations/visual-ui.md), [visual systems and engineering](foundations/visual-systems-and-engineering.md), or component-family references. The workflow includes routes into the vendored Design Markman tasks, checklists, and protocols when needed. The skill taxonomy indexes UX/UI knowledge; it is not the product's component, token, or pattern catalog. A catalog or dedicated documentation page is optional and must not be required for a restricted request |
| Inspect the vendored Design Markman source and its dependencies | [Source overview](design-markman/README.md), [import notes](design-markman/IMPORT.md), and [dependency audit](design-markman/dependencies/README.md). The pinned upstream files are in `design-markman/source.zip`; read only the selected archive member needed for the task |
| Decide whether/how to animate | [Motion design](foundations/motion-design.md), [motion or stillness](decisions/motion-or-stillness.md) |
| Review an existing screen or journey | [Review an interface](workflows/review-interface.md), plus the matching family page |
| Review an entire existing project or application comprehensively | Use [Review an interface](workflows/review-interface.md) as a staged workflow: inspect source code first, inspect the rendered application when it is available, then report prioritized findings with evidence, locations, and verification limits. Keep the pass proportional to the requested breadth; if rendering is unavailable, complete the useful source review and mark visual/runtime checks not tested |
| Review a named screen, journey, component, or concern | Use [Review an interface](workflows/review-interface.md) within that scope, plus only the matching family or domain references; do not expand it into a project-wide audit |
| Standardize a reusable component | [Audit a component](workflows/audit-component.md), plus the matching family page |
| Validate a proposal or report results | [Evaluation and validation](foundations/evaluation-and-validation.md), [validate and report](workflows/validate-and-report.md) |
| Check interaction-specific WCAG requirements or design an experiment | [Evaluation and validation](foundations/evaluation-and-validation.md), [research and validation](foundations/research-and-validation.md) |
| Audit WCAG requirements or assistive-technology behavior | Start with [Evaluation and validation](foundations/evaluation-and-validation.md); add the matching component or workflow reference for the states in scope. Use the relevant WCAG criteria and AT checks, and report untested combinations and conformance limits |
| Choose tabs versus destination links | [Navigation, menus, and command palettes](components/navigation-menus-and-command.md) |
| Choose Save, autosave, or undo, or specify behavior when persistence status is unknown | [Autosave, save, or undo](decisions/autosave-save-undo.md), plus [Interaction and states](foundations/interaction-and-states.md) for status, failure, and recovery feedback |
| Prepare design/research/engineering handoff | [Collaboration and handoffs](foundations/collaboration-and-handoffs.md), optionally [collaboration and universal states](components/collaboration-and-universal-states.md) |

## Route by component family

| Family | Read |
| --- | --- |
| Search, live filtering, advanced filters, saved views, sorting, pagination | [Search and filtering](components/search-and-filtering.md), optionally [search versus browse](decisions/search-vs-browse.md), [pagination versus infinite scroll](decisions/pagination-vs-infinite-scroll.md) |
| Inbox, triage queues, messaging threads, composers, delivery states | [Inbox and messaging](components/inbox-and-messaging.md) |
| Navigation, dialogs, drawers, menus | [Navigation and overlays](components/navigation-and-overlays.md), optionally [modal, drawer, or page](decisions/modal-drawer-page.md) |
| Collections, cards, lists, tables, data grids, virtualization | [Collections and data grids](components/collections-and-data-grids.md), optionally [cards versus table](decisions/cards-vs-table.md) |
| Charts, dashboards, metrics | [Charts and dashboards](components/charts-and-dashboards.md), optionally [choose a chart](decisions/choose-a-chart.md) |
| Inputs, forms, validation | [Inputs and forms](components/inputs-and-forms.md), [forms, settings, and permissions](components/forms-settings-and-permissions.md), optionally [forms and permissions](decisions/forms-and-permissions.md) |
| Settings, save behavior, permissions | [Forms, settings, and permissions](components/forms-settings-and-permissions.md), optionally [forms and permissions](decisions/forms-and-permissions.md), [autosave, save, or undo](decisions/autosave-save-undo.md) |
| Shared editing, ownership, conflicts, universal states | [Collaboration and universal states](components/collaboration-and-universal-states.md) |
| Feedback, notifications, onboarding, empty states | [Feedback, notifications, and onboarding](components/feedback-notifications-onboarding.md) |
| Menus, command palette, contextual actions | [Navigation, menus, and command palettes](components/navigation-menus-and-command.md) |

## Ownership and terms

Each reference names its canonical owner and applicability boundary. The stable registry is [taxonomy.json](taxonomy.json); concept IDs, types, aliases, relations, status, review date and source metadata live there. The source checkout also includes a human-readable `SOURCES.md`; that repository-level file is not part of the standalone skill bundle.

Terms: HCI/IHC, UX, UI, component patterns, evaluation, and common English/Portuguese variants are indexed as aliases in the taxonomy. Six knowledge domains are represented by the foundation references: human factors; journeys/IA; interaction/components; visual UI/systems; motion; evaluation/accessibility/research operations. Split files keep routes focused; taxonomy domain keys group them without merging references. The skill responds in the user's language.

## Graph retrieval

For multi-component journeys, competing patterns, or trade-offs spanning domains, use the local graph to find bounded candidate references and contraindications. Run `python3 scripts/knowledge_graph.py search --query "bulk triage undo" --depth 2 --max-docs 4`; filter with `--domain`, `--type`, `--component-type`, `--intent`, or repeat `--relation`. The result explains relation paths and reading cost. Scores are ranking heuristics, not confidence. Read the returned Markdown references before recommending a design. For focused tasks, use the routes above directly. If Python is unavailable, use this index. Do not load generated/knowledge-graph.json into context.

Use `explain <ID-or-alias>` to inspect an item and its provenance, `path <FROM> <TO>` to check typed relationships and direction, and `section <ID-or-alias> --heading "Exact heading"` to read one bounded section. A returned `SEC:<reference>#<slug>` can be passed back to re-read that section; line locations are recalculated when Markdown changes. `diagnose` reports unresolved aliases, broken provenance, stale generated artifacts, hubs, and missing authored links. Missing contraindication documentation is a gap to investigate, not evidence that a pattern is safe. The source checkout includes an optional graph engineering report under `audit/`; it is not needed to run the installed skill.
