# Search versus browse

**Type:** decision matrix. **Owner:** `UXI-DEC-SEARCH-BROWSE`. **Applies:** helping users find items in a collection. **Does not apply:** search ranking implementation.

| Signal | Favor search | Favor browse/navigation |
| --- | --- | --- |
| User knows | A likely name, identifier, or query. | Category, sequence, or relationship but not exact term. |
| Collection | Large, diverse, or directly queried often. | Small, stable, exploratory, or naturally hierarchical. |
| Need | Direct retrieval, with useful scope and refinements. | Learning what exists, comparing categories, or serendipitous discovery. |

Combine them when users may either know the target or explore. Make scope visible, preserve query/filter state, and provide recovery from no matches. Search is not a substitute for understandable information architecture. Validate labels and findability with representative tasks. For implementation behavior, see [search and filtering](../components/search-and-filtering.md).

## Contrastive cases

- A frequently used customer directory with known names/IDs benefits from search and simple status filters.
- A first-use library with unfamiliar categories needs browse and descriptive group labels; a blank search box alone doesn't teach the structure.
- A short, complete set of four choices usually needs neither search nor advanced filters. Show the choices directly.
- If there are several independent scopes, don't combine all of them in a single launcher unless users can tell whether they are searching commands, pages, or records.
