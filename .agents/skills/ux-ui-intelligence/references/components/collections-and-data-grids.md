# Collections and data grids

**Type:** component family. **Owner:** `UXI-COMP-DATA`. **Applies:** structured records users scan, compare, sort, select, or edit. **Does not apply:** narrative collections where each item is primarily a standalone story.

## Select a representation

Use a table when repeated attributes, comparison, sorting, and row-level actions dominate. Use cards when each item needs a flexible hierarchy, rich preview, or touch-oriented action surface. Use a list for rapid recognition with a small set of attributes. Choose based on the actual task and data, not record count alone. Consult [cards versus table](../decisions/cards-vs-table.md).

## Data-grid behavior

For dense interactive grids, distinguish a semantic table from an application-style grid. Add grid keyboard conventions only when cell-level navigation/editing warrants the complexity. Keep column labels, sort direction, selected state, and row actions discoverable. If columns can be hidden or reordered, make the configuration reversible and preserve essential data on small screens.

### Table versus data grid

A **semantic data table** expresses row/column relationships and lets normal document navigation reach its links and controls. An **interactive data grid** is a composite widget with managed focus and arrow-key movement among cells; it can shorten tab sequences for dense, interactive data, but imposes more keyboard and screen-reader behavior, especially when cells contain editors or widgets that also need arrow keys. Use the grid pattern only if the task benefits from cell navigation, editing, selection, or spreadsheet-like operations. Do not add `role="grid"` to a static table. Follow WAI-ARIA APG Grid Pattern for focus, navigation, and editing conflicts.

### Selection, expansion, virtualization, and pagination

Row selection needs a clear scope: selected visible page, current query, or all matching records. State this before bulk actions. Expansion should reveal supplementary content that is useful in context; avoid nested tables that bury essential fields. Virtualization reduces rendered DOM for large lists but can disrupt browser find, screen-reader browse, focus retention, and row position semantics. Measure first and preserve accessible position/count and keyboard traversal. Pagination needs current position, result scope, stable sorting, and a defined response if records change between pages. Do not use infinite loading merely to remove a pagination control.

For server pagination, use deterministic sorting with a unique tie-breaker and reset/maintain page based on whether the collection changed. Virtualize only after measuring rendering or scrolling limits; ensure assistive technologies and keyboard navigation can reach rows and that row counts/positions remain understandable. Bulk selection must state whether it covers the current page or all matching records.

## States and validation

Include loading, empty, filtered empty, partial data, error, stale data, no permission, and overflow. Keep row actions reachable at keyboard and touch widths. Test realistic long values, missing fields, locale formats, zoom/reflow, sort ties, selection across pages, and recovery after a failed edit.

For sortable columns, maintain the selected direction and expose programmatic sort state such as `aria-sort` on the appropriate header. A status represented only by a color swatch must have a text equivalent. If a row has one primary destination and additional actions, keep them separately operable and named; avoid making an entire row a link around nested buttons.

## Example and validation

Illustrative case: a customer directory needs find-by-name, status refinement, and side-by-side scan of company/contact/status. A semantic table/list with a search/filter toolbar may fit better than cards. If each customer record is primarily browsed as a visual profile, cards may be clearer. Test the task “find customers needing follow-up, compare last contact date, open one record, then return to the same query” across keyboard, mobile, stale data, and a sort tie. The right pattern depends on observed task behavior and actual field density.

## Related

See [search and filtering](search-and-filtering.md), [cards versus table](../decisions/cards-vs-table.md), and [visual systems and engineering](../foundations/visual-systems-and-engineering.md).
