# Visual systems and engineering

**Type:** foundation. **Owner:** `UXI-FND-SYSTEMS`. **Applies:** reusable visual and interaction rules, tokens, components, implementation constraints, governance. **Does not apply:** forcing legitimate task or platform differences into uniform variants.

Use this module when creating, auditing, or evolving shared components, visual tokens, interaction conventions, or documentation.

## System boundaries

Inspect existing product evidence before describing a visual system: shipped components, tokens, screens and content have priority over a missing documentation file. Distinguish a scoped refinement, which follows the established direction, from an explicitly requested redesign. If documenting the system is useful and authorized, record observed rules and unresolved inconsistencies separately from proposed changes; do not invent an existing brand or force a new style onto the product.

A design system should make repeated product decisions easier and more consistent. Identify which decisions are shared across product surfaces and which legitimately vary by task or platform. Do not force every difference into a token or a component variant.

Start with repeated user-facing patterns and known inconsistency. Define component purpose, states, content rules, responsive behavior, accessibility expectations, and examples of appropriate use. Include empty, loading, error, disabled, focus, and reduced-motion behavior when applicable.

Choose the implementation layer from the task contract: reuse a primitive when behavior is simple and repeated; compose established primitives when the pattern recurs with a stable interaction contract; create a product-specific component when domain behavior, permissions, data handling, or recovery cannot be expressed clearly by composition. Do not add a wrapper solely to hide a few style differences. Document which layer owns semantics, keyboard behavior, validation, and responsive states so composition does not erase them.

Use primitive tokens for raw values and semantic tokens for roles such as text, surface, border, focus, and status when the product needs a stable theme or cross-component meaning. Keep aliases understandable and test contrast in actual states. Adopt an exchange format only when tool interoperability is a real requirement. The W3C Design Tokens Community Group report describes a format; it is not a mandate to use design tokens.

## Governance and adoption

Keep the system discoverable, owned, and versioned. State contribution and deprecation paths. Classify changes by observable compatibility with the consumers you support, publish migration guidance for breaking behavior, and retain a removal window where product constraints allow. Before deprecating, check usage and provide a migration path; after release, monitor migration errors and regressions. Carbon's versioning guide is one system-specific example, not a universal SemVer policy for every component library. Measure whether teams can find, understand, and use the system; adoption alone does not prove quality.

Set performance budgets from representative journeys and devices. Measure rendering, bundle cost, interaction latency, and large-collection behavior before adding memoization, virtualization, or animation optimization. A theoretically cheaper primitive is not automatically faster in the actual composition.

## Audit questions

Before a broad token or component migration, inventory consuming applications and supported platforms, compare old and new semantic roles and interaction states, and pilot a representative subset. Publish compatibility, migration and rollback guidance; check contrast, focus, localization and runtime regressions at consumer boundaries. Keep exceptions explicit where a shared abstraction would erase task-specific behavior. Measure migration progress and defects separately from user experience.

- Does the component name reflect a user-facing purpose?
- Are variants based on meaningful behavior rather than arbitrary styling combinations?
- Are design tokens and code components aligned?
- Can product teams compose the component without breaking accessibility or responsive behavior?
- Are platform-specific differences intentional and documented?
- Is the documentation sufficient to use the component correctly without reading its implementation?

## Related

See [visual UI](visual-ui.md), [collections and data grids](../components/collections-and-data-grids.md), and [audit a component](../workflows/audit-component.md).
