# Navigation, menus, and command palettes

**Type:** component family. **Owner:** `UXI-COMP-NAV-PATTERNS`. **Applies:** moving among destinations or invoking commands. **Does not apply:** turning every navigation tree into a composite ARIA widget.

## Pattern definitions and choice

| Pattern | Technical purpose | Use when | Avoid / alternative |
| --- | --- | --- | --- |
| Breadcrumb | Hierarchical links to parent locations, with current page. | Deep hierarchy where back-to-parent is useful. | Avoid if hierarchy is shallow or breadcrumb duplicates another clear route. |
| Tabs | Switch among peer views in the same context. | Views are mutually exclusive and users benefit from fast local switching. | Avoid for sequential steps, distinct destinations needing URLs, or hidden primary content. Use links/steps/page navigation. |
| Disclosure/accordion | Expand/collapse supplementary content. | Users need selective access to grouped detail. | Avoid hiding essential content or creating long nested accordion chains. |
| Navigation menu | Links to destinations; standard tab navigation remains familiar. | Grouped destinations need compact display. | Don't use `role=menu` for ordinary site navigation unless providing application-menu keyboard model. |
| Menu button/context menu | Compact command list attached to a trigger/context. | Several commands share a clear object or location. | Avoid hiding the only route to high-frequency/critical action. Provide keyboard menu behavior per APG. |
| Command palette | Searchable keyboard-driven command launcher. | Expert/high-frequency workflows with known commands and discoverable shortcuts. | Avoid as only route for essential actions, for users without shortcuts, or when command scope is opaque. Provide visible alternative navigation. |
| Skip link | Direct route to main content/regions. | Keyboard users would otherwise traverse repeated navigation. | Do not hide focus or remove target. |

Command palettes need clear scope, grouped results where useful, command verbs, shortcut labels, empty/no-match and permission-hidden states, keyboard navigation, Escape/return focus, and confirmation for high-impact commands. Don't expose inaccessible actions or make destructive action activation one keystroke away without clear context/reversibility.

Menus, dialog, and combobox are distinct APG patterns. Choose based on input, value selection, command semantics, and focus model. Avoid custom role=menu for a list of navigation links because arrow-key and focus management become additional obligations. Keep current destination and active filter/view state visible.

For a command menu, the trigger communicates expanded/collapsed state and the menu items follow the APG keyboard model (arrow navigation, activation, Escape and focus return). For ordinary navigation links, preserve link semantics and normal browser tab navigation. A dialog takes focus into its labeled content and constrains background interaction only when modal; a nonmodal popover must not leave keyboard focus obscured behind it. A command palette is often a dialog containing a search input and results, but its exact semantics depend on its behavior; do not assume one ARIA role fits every palette.

## Responsive behavior and validation

Persistent navigation may collapse into a menu button at narrow widths, but preserve orientation and a reachable route back. Test keyboard, screen reader name/expanded/selected state, focus return, touch, browser zoom, RTL, long labels, and nested menu closure. For command palettes test no result, duplicate names, disabled permission, loading remote commands, and shortcuts that conflict with platform/assistive technology.

For tabs, expose the selected tab and its associated panel, keep focus order predictable, and use the APG keyboard pattern when implementing the tab widget. Arrow keys move among tabs; Home/End may move to first/last according to the pattern. Automatic activation is suitable only when panel changes are immediate; when activation incurs noticeable latency, manual activation avoids making arrow-key exploration trigger waits. A group of ordinary destination links should stay links instead of becoming tabs.

**Related:** [navigation and overlays](navigation-and-overlays.md), [modal, drawer, or page](../decisions/modal-drawer-page.md), [WAI-ARIA APG patterns](https://www.w3.org/WAI/ARIA/apg/patterns/).
