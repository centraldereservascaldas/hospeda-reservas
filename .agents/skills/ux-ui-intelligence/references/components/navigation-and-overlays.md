# Navigation and overlays

**Type:** component family. **Owner:** `UXI-COMP-NAV`. **Applies:** moving among product areas and presenting temporary focused tasks. **Does not apply:** platform-level navigation constraints outside the product's control.

## Navigation

Use labels that match user vocabulary and distinguish destinations from actions. Show current location and preserve meaningful context when users enter a detail view. Keep hierarchy shallow enough to scan; when a destination is hard to find, test labels and grouping rather than adding another menu level by default.

## Overlay choice

Use a menu for a short set of immediate commands, a popover for contextual lightweight controls, a dialog for a focused decision that must be resolved before continuing, and a drawer for a secondary task that benefits from retaining page context. Use a full page when the task is complex, needs a stable URL, or benefits from more space. Consult [modal, drawer, or page](../decisions/modal-drawer-page.md) before selecting a pattern.

## States and accessibility

Provide clear opening trigger, accessible name, focus entry, keyboard behavior, dismissal, and focus return. Escape should dismiss a dismissible temporary surface; clicking outside must not be the only exit. Do not trap focus in a nonmodal surface. A modal must prevent interaction with background content and communicate its title/instructions. Ensure nested layers have a predictable close order and do not cover required validation or status.

For a modal dialog, move focus into the dialog, keep Tab/Shift+Tab within it, provide a visible close/cancel action, and return focus to the trigger or the next logical workflow target when the dialog closes. Set modal semantics only when the background is actually inert for pointer and keyboard users. Choose initial focus based on content: for long/structured content, focus a static heading or introduction; for irreversible actions, a least-destructive control may be appropriate. Do not announce a long structured dialog as one undifferentiated description.

## Responsive and validation

Menus and drawers must work with touch, zoom, and narrow viewports without clipping. If an overlay becomes a full-screen task on mobile, preserve a clear back/close action and entered state. Validate keyboard-only completion, screen-reader name/role/state, focus return, and long content.

## Related

See [interaction and states](../foundations/interaction-and-states.md), [modal, drawer, or page](../decisions/modal-drawer-page.md), and [review interface](../workflows/review-interface.md).
