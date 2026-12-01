# Charts and dashboards

**Type:** component family. **Owner:** `UXI-COMP-CHARTS`. **Applies:** monitoring or comparing measures to support a defined decision. **Does not apply:** decoration or metrics without a user action or question.

## Start from a question

State the decision or comparison each chart supports. Choose the simplest encoding that fits the data type, time range, comparison, and precision required. Use a table or text summary when exact values or lookup matter more than visual pattern recognition. Avoid implying causality from correlation or hiding units, denominators, missing periods, or uncertainty.

## Dashboard composition

Group measures by task and relationship. Label units, time window, comparison baseline, and update status. Make filters and their effects visible. A summary should not hide a meaningful anomaly or incomplete data. Let users reach the underlying records when the next action requires detail.

## States, accessibility, and validation

Provide loading, no data, no permission, stale, partial, and failed states. Do not rely on color alone; provide labels, shapes, patterns, or text as appropriate. Offer an accessible summary or table when chart interactions or visual patterns carry essential values. Test with real ranges, zero and negative values, missing periods, long labels, keyboard, screen reader, zoom, and color-vision variation. Validate against the decision task, not aesthetic preference alone.

Illustrative case: an operations dashboard with a single late-order count may need a number plus definition and an actionable list, not a decorative trend chart. A multi-week trend can use a line chart only if time intervals and missing data are represented accurately. Confirm that users can move from the summary to the records that explain it.

## Related

See [choose a chart](../decisions/choose-a-chart.md), [visual systems and engineering](../foundations/visual-systems-and-engineering.md), and [validate and report](../workflows/validate-and-report.md).
