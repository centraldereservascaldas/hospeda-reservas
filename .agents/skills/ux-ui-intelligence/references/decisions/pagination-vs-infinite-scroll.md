# Pagination versus infinite scroll

**Type:** decision matrix. **Owner:** `UXI-DEC-PAGING`. **Applies:** loading large or growing result sets. **Does not apply:** choosing without considering result access and return behavior.

| Signal | Favor pagination or explicit load more | Favor continuous loading |
| --- | --- | --- |
| Users need | Jump to a known position, compare pages, revisit exact results. | Keep scanning a feed with low value in exact position. |
| State | URL/share/back navigation and deterministic page boundaries matter. | New items can append without disrupting current reading. |
| Accessibility/performance | Need predictable result counts and bounded DOM. | Loading can remain keyboard and screen-reader understandable. |

Avoid moving content under the user. Preserve position on return, expose progress/end state, and ensure keyboard users can reach the load control. Virtualization can reduce DOM load but must retain meaningful accessibility and focus. Define what happens when the dataset changes during pagination.

## Contrastive cases

- Search results and admin records usually benefit from explicit pagination or “Load more” with stable URL/position because people revisit and compare results.
- A chronological media feed may justify continuous append if new items do not reorder the current reading location and users can still reach page/footer controls.
- A collection small enough to show comfortably needs no pagination controls.
- If a product adds virtualization and infinite scroll together, validate focus, browser find, assistive technology position, and return navigation; removing visible page controls is not automatically simpler.
