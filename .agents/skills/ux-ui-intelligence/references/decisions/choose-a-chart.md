# Choose a chart

**Type:** decision matrix. **Owner:** `UXI-DEC-CHART`. **Applies:** visualizing quantitative or temporal data for a decision. **Does not apply:** adding charts for decoration.

| Question | Candidate | Check |
| --- | --- | --- |
| Compare values across categories? | Bar/dot plot | Readable labels, common baseline, manageable categories. |
| Show change over ordered time? | Line/area only when continuity and aggregation are valid | Time interval, missing periods, scale, and uncertainty are visible. |
| Show composition? | Stacked bars or part-to-whole view | Parts sum meaningfully; avoid hard-to-compare segments. |
| Need exact lookup or many dimensions? | Table | Sorting, units, and accessible headers may be more useful. |

Avoid 3D and misleading truncated axes. State units, time window, source/update time, and missing data. Use color redundantly with labels or shape. Validate whether the chosen view answers the decision question accurately; provide a table or text summary when exact values matter.

## Contrastive cases

- Compare monthly revenue trends: a line can show time pattern; use a table if the task is to retrieve exact monthly values.
- Compare values across a small set of categories: a sorted bar chart may be clearer than a pie; use text/table if only a few exact figures matter.
- A dashboard with one metric and no comparison may need a number and definition, not a chart.
- Don't add a second axis to force unrelated measures into one chart. Separate views or align them in a table when scales/units differ.
- Missing data is not zero. Show a gap/unknown state and explain source timing.

**Related:** [charts and dashboards](../components/charts-and-dashboards.md).
