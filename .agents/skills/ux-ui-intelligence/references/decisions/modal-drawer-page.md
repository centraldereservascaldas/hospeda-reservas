# Modal, drawer, or page

**Type:** decision matrix. **Owner:** `UXI-DEC-SURFACE`. **Applies:** placing a secondary or interruptive task. **Does not apply:** choosing a pattern solely to save a route or engineering work.

| Signal | Dialog/modal | Drawer | Full page |
| --- | --- | --- | --- |
| Task scope | Short, focused decision that blocks continuation. | Secondary task benefits from retaining spatial context. | Complex, multi-step, URL-addressable, or space-intensive task. |
| User continuity | Interruption is justified and reversible. | Context on the underlying page is useful. | User needs stable navigation, history, or substantial content. |
| Risk | Keep scope narrow; show consequences and a clear cancel path. | Prevent ambiguity about whether background state changed. | Preserve route, draft state, and return path. |

On narrow screens, a drawer may need to become a full-screen route. Validate keyboard and focus behavior, dismissal, return context, scroll, and unsaved data before selecting the pattern.

## Contrastive cases

- A two-choice confirmation with clear consequence may fit a dialog; a multi-step access policy editor needs a page with URL, explanation, and review state.
- A one-line filter may stay inline. Don't open a drawer just to change one obvious value.
- A help tip that can remain adjacent may need no overlay at all. Avoid overlay layering for content that can be part of the page.
- A destructive action should not always produce a modal. If reversible and narrow in scope, an undo with clear persistent confirmation may be safer and faster; if not reversible, state scope and consequence before commitment.

**Related:** [navigation and overlays](../components/navigation-and-overlays.md).
