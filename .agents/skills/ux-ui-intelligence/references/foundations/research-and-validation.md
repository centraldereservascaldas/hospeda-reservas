# Research and validation

**Type:** foundation. **Owner:** `UXI-FND-RESEARCH`. **Applies:** selecting proportionate research and validation methods. **Does not apply:** implying a method is representative or causal beyond its design.

## Choose proportionate methods

Start with the decision and available context, not a research method. For a clear, low-risk UI issue in an established system, inspect the current implementation and verify the relevant task and states; existing evidence may be enough for a practical recommendation. Use a task observation when the uncertainty is whether people understand or complete the flow; use technical or accessibility checks when the uncertainty is implementation behavior. A controlled experiment is an optional method for a suitable causal comparison, not a default deliverable or a prerequisite for recommendations. If evidence is missing, state the assumption and recommend a proportionate next check.

- Review prior research, support reports, product behavior, and analytics when accessible and authorized.
- Use contextual inquiry or interviews to understand goals, language, constraints, and workarounds.
- Use task-based usability sessions to observe completion, hesitation, mistakes, and recovery.
- Use surveys for questions that need breadth, not as a substitute for observing behavior.
- Use analytics for frequency and funnel patterns while checking instrumentation, sample, and missing events.
- Use expert review to identify plausible risks when direct user evidence is unavailable; label it as expert inspection.

For each finding, identify method and evidence, explain interpretation separately, state limitations, and set confidence. Small qualitative studies reveal interaction problems but do not establish population prevalence. Define the decision the research must support before selecting a method.

Other useful methods include moderated/unmoderated usability tasks, contextual inquiry, diary/longitudinal study for repeated behavior, concept tests for comprehension, first-click/tree tests for findability, card sorting for grouping hypotheses, cognitive walkthroughs for learnability, accessibility testing with assistive technologies, and instrumentation analysis for frequency. Select methods based on the question; a method's familiar label does not guarantee rigor.

### Sampling, ethics, and synthesis

Recruit people who perform the relevant task or face the relevant constraints; state who is missing. Do not use a fixed participant count as a universal threshold. Sample needs depend on method, heterogeneity, risk, and decision. Minimize sensitive data, obtain informed participation, protect recordings, and do not treat employee convenience samples as customers. Keep raw observations separate from themes and recommendations. Preserve contradictory cases and alternative explanations.

### Measures and triangulation

For task studies, define success, critical errors, recovery, assistance, and abandonment before sessions. Time-on-task is meaningful only with task comparability and accuracy; faster completion can reflect a shortcut that misses requirements. Combine qualitative observation with telemetry or surveys only when their coverage, instrumentation, and privacy are understood. Triangulation can raise confidence when methods address the same question, but does not erase bias shared by the methods.

### Online controlled experiments

Use an A/B test only when a product decision can be randomized ethically and the event data can support the comparison. Before launch, define the decision and estimand, randomization unit, eligible population, primary outcome, guardrails, minimum practically important effect, analysis window, and stopping rule. Check instrumentation and assignment balance, including sample-ratio mismatch, before interpreting outcomes. Estimate sample size and power from baseline rates, variance, allocation, and the chosen effect; do not reuse a fixed duration or sample count as a universal rule. Report uncertainty and practical importance, address multiple comparisons and post-hoc segments, and document missing or excluded data. A statistically detectable change may be too small to matter, while a noisy null result may not establish equivalence. A/B tests estimate the effect of a change under their design; they rarely explain why people struggled, so pair them with task research when the decision needs causal mechanism or recovery detail.

The [Larsen et al. review](https://doi.org/10.1080/00031305.2023.2257237) covers statistical and operational pitfalls in online controlled experiments at scale. Apply it as methodological guidance for product experiments, not as a sample-size prescription or a replacement for small-sample usability methods.

## Make validation decision-relevant

When comparing designs, define the same task and success/error criteria in advance, counterbalance presentation order where feasible, and record assistance and recovery separately from completion time. Recruiting only experienced staff can conceal first-use or accessibility barriers. A formative task study generates hypotheses about why participants struggle; do not interpret a few observed successes as population-level conversion or a causal experiment. The [NIST methods catalog](https://www.nist.gov/itl/iad/human-centered-technologies/methodology) describes method purposes, not a universal sampling prescription.

Write neutral tasks that describe a goal without telling participants which control to use. Define observable success, failure, recovery, and the evidence to collect. Test the riskiest assumption with the smallest credible method. State how evidence could change the design. Set success criteria before testing and avoid changing them after results are known without documenting why.

## Related

See [human behavior and cognition](human-behavior-and-cognition.md), [evaluation and validation](evaluation-and-validation.md), and [validate and report](../workflows/validate-and-report.md).
