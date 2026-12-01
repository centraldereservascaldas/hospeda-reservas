# Human behavior and cognition

Use this module when user goals, cognition, physical context, accessibility needs, or behavioral assumptions could change the design decision.

**Type:** foundation. **Owner:** `UXI-FND-HUMAN`. **Applies:** interpreting goals, mental models, attention, memory, perception, and context. **Does not apply:** diagnosing or generalizing an individual from a heuristic or demographic label.

## Frame the task

Describe the user group based on evidence, the goal in their words where available, the context and constraints, the success condition, and the uncertainties. If details are missing, label assumptions rather than inventing personas or needs.

Look for the user's mental model: what objects they believe exist, how they think those objects relate, what they expect after an action, and how they recognize success. Explore it through prediction questions, think-aloud tasks, contextual observation, or vocabulary/card-sorting work when suitable. Misunderstanding may come from a mismatch in terminology, grouping, sequence, visibility, or system feedback. Treat these as hypotheses to check.

## Choose proportionate methods

- Inspect prior research, support reports, product behavior, and analytics when accessible and authorized.
- Use contextual inquiry or interviews to understand goals, language, constraints, and workarounds.
- Use task-based usability sessions to observe completion, hesitation, mistakes, and recovery.
- Use surveys for questions that need breadth, not as a substitute for observing behavior.
- Use analytics for frequency and funnel patterns while checking instrumentation, sample, and missing events.
- Use expert review to identify plausible risks when direct user evidence is unavailable; label it as expert inspection.

For each finding, identify the method and evidence, explain the interpretation separately, state limitations, and set confidence. Small qualitative studies reveal interaction problems but do not establish their population prevalence.

## Cognitive principles as questions

Cognitive load, memory, attention, perception, feedback, mapping, signifiers, and choice can help shape a review. Ask what information must be remembered, what competes for attention, how a control signals its effect, and whether feedback makes system state clear. Avoid reducing people to a single “law” or importing lab results without checking task and context.

Use behavior design ethically. Make consequences clear, allow meaningful refusal, and avoid dark patterns that exploit urgency, confusion, defaults, or social pressure.

Consider physical, social, language, device, environmental, and situational context. Treat disability access as a design requirement and recognize that needs vary across people and situations. Do not infer an individual's abilities or preferences from a category.

### Use models as lenses, not shortcuts

- **Recognition and memory:** can the user recognize relevant options or must they recall a code/name? Search, recent items, and visible context can help, but each adds maintenance and privacy costs.
- **Attention and signal:** does emphasis help distinguish the next action, or add competing alerts? Repeated banners and badges can lose salience.
- **Choice and decision time:** more choices can increase search/decision work in some tasks, but collapsing choices can hide useful options or make the path longer. Selection-set structure and familiarity matter. Treat Hick-Hyman law as a model with assumptions, not a mandate to remove options.
- **Feedback and mapping:** can the user predict what the control affects and confirm the system registered the action?
- **Cognitive load:** identify information the user must hold in working memory, externalize stable context, and remove irrelevant steps. Do not claim a cognitive-load reduction without observing the task.
- **Error and recovery:** prevent high-cost slips where possible; preserve reversibility and a path to recover from understandable mistakes.

### Diagnose memory, findability, and understanding separately

These problems can look alike in a failed task, but call for different changes. Treat the distinctions as working hypotheses and check them against the task and observed behavior.

| Likely source of difficulty | What to look for | A fitting design direction | A useful check |
| --- | --- | --- | --- |
| **Memory / recall:** the person knows what to do but must retain or retrieve information, such as a code, prior choice, or where they left off. | The person can explain the task but loses a value across steps, after an interruption, or on return. | Keep stable context visible, preserve a recoverable draft, or offer an authorized history/recent item. Avoid storing sensitive data or adding reminders without a clear need. | Interrupt and resume a realistic task; observe what must be reconstructed, omissions, and mistaken selections. |
| **Findability:** the needed item or action exists, but its location, label, or grouping is hard to discover. | The person describes the intended item correctly but searches the wrong category, scans past it, or uses terms absent from the interface. | Revisit labels, grouping, navigation, search scope, and route visibility. Adding explanations will not fix a misplaced destination by itself. | Use a neutral first-click, tree-test, or search task with representative vocabulary; record destination and recovery. |
| **Understanding:** the person finds the control or information but has a different interpretation of its meaning, consequence, state, or relationship to the goal. | They choose the control but predict the wrong outcome, misread a status, or cannot explain what will happen next. | Clarify the concept, object, consequence, state, or feedback at the decision point; use an example or preview when it resolves a real ambiguity. | Ask for a prediction before action and an explanation after; compare predicted and observed outcomes, including errors and recovery. |

Do not infer a memory deficit from a missed item, or an understanding problem from a navigation detour. The same behavior can have several causes, including terminology, interruption, access constraints, or system failure. If evidence points to more than one cause, test the candidate explanations rather than forcing a single diagnosis.

### Human-AI interaction, when a feature uses AI

Apply these prompts only where an AI system makes, ranks, generates, or recommends something that affects the user's task. They are research-informed design guidance, not universal interface requirements. Microsoft's [Guidelines for Human-AI Interaction](https://www.microsoft.com/en-us/research/wp-content/uploads/2019/01/Guidelines-for-Human-AI-Interaction-camera-ready.pdf) organize considerations around initial expectations, interaction during use, errors, and adaptation. Translate relevant guidance into product-specific behavior and evaluate it with the people and stakes involved.

- **Uncertainty:** communicate limitations or uncertainty when it changes how the person should interpret or act on an output. Do not add a confidence score unless it is calibrated and meaningful for the task; a number can imply precision the system does not support.
- **Review and control:** make generated or recommended content inspectable before consequential use, show its relevant source or scope when available, and keep the user's decision and responsibility clear. Use confirmation, preview, or human review in proportion to impact and reversibility.
- **Correction:** provide a practical way to edit, reject, refine, or report a poor result where the workflow supports it. Preserve user edits and context; do not imply that feedback immediately changes the model unless that is true.
- **Failure and fallback:** state when the AI feature is unavailable, incomplete, or unable to help, and offer a truthful next step such as retry, manual completion, or escalation when available. Do not silently substitute an unverified result or let a stale response overwrite newer user work.

Evaluate with realistic tasks that include plausible errors, ambiguous inputs, delayed or unavailable output, and user correction. Observe whether people notice limitations, can verify the parts that matter, recover without losing work, and correctly understand what the system did. Measure consequential error and recovery as well as task completion; tailor measures and thresholds to the product risk rather than assuming a universal confidence or accuracy target. For cognitive and learning accessibility prompts that may apply to AI output and controls, see the supplemental W3C guidance in [Human factors and inclusive context](#human-factors-and-inclusive-context); it is not a WCAG conformance standard.

### Human factors and inclusive context

Separate knowledge of the task from knowledge of the interface. Novices may need labels and examples; experts may benefit from shortcuts, but essential tasks still require a visible route. Validate shortcuts and adaptive behavior rather than assuming expertise. Consider permanent, temporary, and situational access needs, language proficiency, motor accuracy, low vision, cognitive variation, interruptions, assistive technology, and constrained networks. Avoid turning any disability or age category into a uniform persona.

For cognitive and learning accessibility, use the W3C [Making Content Usable](https://www.w3.org/TR/coga-usable/) note as supplemental pattern guidance beyond WCAG, not as a conformance standard. Treat its examples as prompts to test clear purpose, predictable behavior, support for errors and memory, and understandable language with people facing the relevant barriers. A pattern example is not population evidence; check whether it helps in this product and task.

## Plan validation

When a task is interrupted, observe what information people must reconstruct: current step, record identity, unsaved input, and the next action. Preserve a recoverable draft and visible context where authorized; do not infer that a warning or automatic resume is always useful. Compare task resumption, mistaken record selection, and recovery with realistic interruption scenarios. Treat distraction and memory explanations as hypotheses, not diagnoses. W3C's [cognitive accessibility guidance](https://www.w3.org/WAI/WCAG2/supplemental/objectives/o5-user-focus/) is supplemental, not a WCAG success criterion.

Write neutral tasks that describe a goal without telling participants which control to use. Define observable success, failure, recovery, and the evidence to collect. Test the riskiest assumption with the smallest credible method. State how evidence could change the design.

## Related

See [research and validation](research-and-validation.md), [journeys and information architecture](journeys-and-information-architecture.md), and the [validate and report workflow](../workflows/validate-and-report.md).
