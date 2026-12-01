# Cards versus table

**Type:** decision matrix. **Owner:** `UXI-DEC-CARDS-TABLE`. **Applies:** choosing a representation for repeated records. **Does not apply:** choosing before the actual task and data are known.

| Signal | Favor table/list | Favor cards |
| --- | --- | --- |
| Primary task | Compare shared attributes, scan many rows, sort, select, or edit. | Recognize items from images, narrative, or distinct attribute hierarchies. |
| Content | Stable fields and meaningful column alignment. | Variable content length or visual preview changes the decision. |
| Actions | Repeated row actions or bulk selection. | A small set of item-specific actions and spacious touch interaction. |
| Narrow screens | A few essential fields can remain understandable in a stacked list. | Flexible layout preserves the content relationship better. |

Check whether users need exact comparison, whether columns remain meaningful at supported widths, and whether cards create excessive scrolling or inconsistent alignment. A hybrid can use a table on wide screens and a labeled row/card on narrow screens, provided no essential information or action disappears. Do not choose based on record count alone.

Validate using a realistic find/compare/act task with long labels, missing values, sorting, keyboard, touch, and zoom. Measure task success and comparison errors against a baseline.

## Contrastive cases

- A customer directory with name, company, status, and frequent side-by-side comparison usually favors a table/list; a card grid would add scan distance and make matching attributes harder.
- A catalog of visually distinct products where imagery and a short description drive selection may favor cards; a table would flatten meaningful differences.
- A short list of three items does not need a table toolbar, density control, and pagination just because the data is tabular. A plain list may be enough.
- A dense desktop grid may become a stacked, labeled list on mobile. Do this only if users can still compare the required facts; otherwise support horizontal scroll or a focused detail view with a clear alternative.

**Related:** [collections and data grids](../components/collections-and-data-grids.md), [visual UI](../foundations/visual-ui.md).
