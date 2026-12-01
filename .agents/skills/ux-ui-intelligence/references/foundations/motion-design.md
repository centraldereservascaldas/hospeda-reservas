# Motion design

**Type:** foundation. **Owner:** `UXI-FND-MOTION`. **Applies:** motion that may improve feedback, orientation, focus, continuity, or understanding. **Does not apply:** adding animation as decoration without a task purpose.

Use this module when motion is requested or when it could improve feedback, orientation, focus, continuity, or understanding.

## Decide whether motion helps

Name the user-facing purpose before selecting an effect. Motion may confirm an action, show a spatial relationship, communicate state, preserve context, or explain a process. If it adds delay or distraction without improving understanding, leave the interface still.

Consider interaction frequency. Frequently used controls should respond immediately or with minimal motion. Reserve more elaborate choreography for infrequent, meaningful transitions. Users must not wait for decorative movement before continuing.

## Shape the movement

Choose the property, distance, origin, duration, and easing to fit the component, platform, and task. Prefer opacity and transform when they communicate the change without expensive layout work. Use springs when gesture momentum or interruption matters, not as a default flourish. Coordinate several elements only when their sequence communicates hierarchy or cause and effect; otherwise let related elements move together.

Motion must be interruptible when users can act again. Entry and exit should preserve spatial logic. Follow the project's existing motion tokens and animation library; avoid adding dependencies for small transitions.

Use duration and easing as implementation variables that depend on distance, component size, input modality, frequency, and system motion settings. A motion token is a starting constraint, not proof of perceived speed. Transform/opacity may avoid repeated layout or paint in a given implementation, but browser/device costs vary; profile before optimizing and do not apply `will-change` indiscriminately. Stagger only when sequence communicates grouping or cause/effect; repeated list entrance choreography can slow scanning.

Do not add a transition just because a state changes. Immediate state updates are preferable for high-frequency filter/search interactions when motion delays the result or changes spatial position unexpectedly. A brief state cue may help with destructive/success feedback if it does not delay the next action.

## Technique choices

| Technique | Use when | Avoid or replace when |
| --- | --- | --- |
| Crossfade | Old and new content occupy the same role and no spatial relationship needs explanation. | The fade delays a frequent update, hides a loading gap, or makes the active state unclear; replace with an immediate update. |
| FLIP layout transition | A layout change repositions identifiable items and tracking their movement helps preserve context. FLIP measures first/last geometry, applies an inverse transform, then animates to the final layout. | The list changes rapidly, reorders without user intent, or the relationship is obvious; use stable ordering or no motion. Measure layout reads/writes and rendering cost. |
| Shared-element / container transform | Navigation moves from a recognizable item into its detail, and continuity helps explain that relationship. Browser View Transition and Android shared-element APIs are implementation-specific examples. | The destination changes task context, the shared identity is ambiguous, or focus/reading order is lost. A snapshot transition does not manage programmatic focus; update focus and announce the destination independently. |
| Shared axis / fade through | A platform's established pattern communicates related navigation direction or a change between distinct content states. These names are specific to Material guidance. | Direction implies a hierarchy that does not exist, or rapid state changes make the sequence misleading. A direct replacement can be clearer. |
| Stagger | A short sequence explains grouping or cause and effect. | Repeated rows enter one by one and slow scanning, interaction, or assistive-technology comprehension. Group movement or render still. |
| Gesture-driven / scroll-driven | Motion continuously reflects a direct manipulation or a meaningful scroll relationship and can be interrupted. | It hijacks scrolling, hides content, requires precise motor control, or has no still equivalent. Provide non-gesture controls and preserve a reduced-motion alternative. |

Treat techniques as options, not requirements. Material Container Transform, Shared Axis, and Fade Through are documented platform patterns, not universal HCI rules. The [FLIP example](https://developers.google.com/web/shows/supercharged/season-2/flip-microtip-2-supercharged), [same-document View Transition guidance](https://developer.chrome.com/docs/modern-web-guidance/guides/ui-behaviors/same-document-transitions), and [Android shared-element documentation](https://developer.android.com/develop/ui/compose/animation/shared-elements) describe implementations, not evidence that an effect improves every task.

## Specify an interaction before choosing parameters

For each meaningful transition, write a compact contract:

1. **Trigger and purpose:** identify the action and what the movement helps the person understand. If the purpose is already clear, consider an immediate update.
2. **Start and end states:** name the element, its identity, position, visibility, and the actual data state before and after. Keep status and errors available independently of the animation.
3. **Timing and easing:** use existing tokens first. Compare a direct change, a restrained transition, and the product default at realistic interaction frequency. Tune distance and easing together; do not hold user input until decoration finishes.
4. **Interruption:** decide what happens on a second activation, cancellation, navigation away, or a new server response. Transition from the current visible state to the latest valid state; avoid replaying stale feedback or letting animation completion overwrite newer data.
5. **Access and fallback:** define the reduced-motion state, focus destination, keyboard/pointer behavior, and a usable immediate update when the animation API is unavailable. Preserve meaning and control in every variant.
6. **Validation:** observe task completion, comprehension, focus, rapid repetition, and recovery on representative devices; profile actual frame and input behavior. Record what was observed and what remains a hypothesis.

For example, opening a customer detail view may benefit from continuity when the same record remains identifiable. Rapidly filtering a customer table usually benefits from stable focus and immediate results; animating every row can make comparisons harder. A failed save should present its error and recovery immediately, even if an exit transition is interrupted. These are starting hypotheses to validate in the product, not universal timing rules.

## Easing and interruption in practice

Easing controls how velocity changes, so choose it to communicate the interaction: direct manipulation should track input closely; a settling element can decelerate toward its destination; a departing element should not suggest that an operation completed before the system confirms it. Springs can express momentum, but excessive overshoot can make controls feel unstable. Test reversal during movement and repeated activation with both slow and fast network responses. When a transition is cancelled, remove obsolete visual layers and retain the latest authoritative state, focus, and recovery path.

## Web implementation and choreography

- **Choose the smallest mechanism:** use an existing CSS transition for a simple state change, keyframes for a defined sequence, or Web Animations API when playback control is needed. Consider an existing animation library when its interruption, gesture, or layout capabilities solve an actual requirement; compare bundle cost, lifecycle, and project conventions before adding one.
- **Coordinate the group:** identify the element that carries the meaning and keep supporting content still or moving together unless sequence clarifies causality. A panel and staggered children can compound delay. Check when each control becomes visible, focusable, and operable, including while closing.
- **Cancellation is a state transition:** for Web Animations API, `cancel()` clears animation effects and can reject the current `finished` promise with `AbortError`. Handle cancellation explicitly and keep the durable application state independent of animation completion. Verify behavior against [MDN's API documentation](https://developer.mozilla.org/en-US/docs/Web/API/Animation/cancel).
- **Reduced motion is contextual:** offer a still update when appropriate; a short fade may help some people but is not universally safe or required. Avoid global duration overrides that silently break lifecycle assumptions. Test the actual final state and controls when the preference changes or an effect is disabled.
- **Measure rather than promise a frame rate:** inspect layout, paint and compositing on representative devices. A transform can reduce layout work but may still incur rasterization, memory, or compositing cost. Profile with browser tools and investigate unexpected layout shifts; automated audits alone do not cover every JavaScript animation. See [web.dev performance guidance](https://web.dev/articles/animations-guide).

For an existing motion system, first inventory repeated interactions, triggers, durations, and interruption behavior. Compare the same flow at normal speed, reduced motion, slow network, and rapid input. Prioritize confusing or blocking motion by task impact; record whether the finding is observed or a design hypothesis. A keyboard shortcut may need an instant response, but input method and usage frequency alone do not prove that all animation is harmful.

## Interaction patterns and lifecycle

| Situation | Contract and choice | Verify |
| --- | --- | --- |
| Dialog, menu, or drawer enters/exits | Preserve the component's native or established focus, dismissal, and background interaction contract. An element at `opacity: 0` can remain focusable and clickable; decide explicitly when it becomes interactive and when focus returns. | Open, close, reopen during exit; test Escape, keyboard focus, pointer, and reduced motion. Do not wait indefinitely for `transitionend`: transitions can be cancelled or absent. |
| Drag, reorder, or swipe | While tracking, keep the object and related feedback consistent with input; define cancellation, bounds, and the outcome after release. For reorder, expose the resulting position and offer an equivalent non-drag operation where required. | Reverse or cancel mid-gesture, touch and keyboard alternatives, state after persistence failure, and focus after reordering. |
| Scroll-linked or reveal | Separate content from decorative motion; the content must remain readable without script or if media fails. Avoid trapping scroll or making the primary task depend on a precise gesture. | Reverse scroll, resize, route away, reduced motion, missing JavaScript/media, and touch; clean up observers and listeners. |
| Lottie, video, or animated illustration | Consider a media asset only when an authored visual sequence provides value beyond a simpler UI state; compare player support, asset size, decoding, lifecycle and fallback with the project's existing stack. | Pause/stop controls where applicable, loading and failure, accessible equivalent for meaningful information, reduced-motion still state, and device performance. Do not assume a format is always smaller or a player always faster. |
| Data updates, loading, and status | Keep the actual state, value, and action legible without animation. Avoid motion that suggests completion before a response; preserve reading position during repeated updates. | Empty, pending, success, failure, delayed response, stale response, no-motion state, and assistive-technology announcements without excessive repetition. |

Native CSS features such as [`transition-behavior`](https://developer.mozilla.org/en-US/docs/Web/CSS/Reference/Properties/transition-behavior) and `@starting-style` can support transitions of discrete states, but compatibility varies. Confirm supported browsers and ensure the final state works without the effect. A visual snapshot transition is not an accessible name, focus strategy, or live status.

For WCAG 2.2 SC 2.2.2 (Level A), check the actual conditions: automatically moving, blinking, or scrolling content that lasts more than five seconds and appears alongside other content needs a pause, stop, or hide mechanism unless essential. Automatically updating information has separate conditions and may instead allow control of its update frequency; the five-second condition does not apply to that branch. Check [the normative criterion](https://www.w3.org/TR/WCAG22/#pause-stop-hide), and distinguish it from SC 2.3.3 (AAA). Test controls with keyboard and preserve access to the underlying information.

## Motion review and evidence

Record the revision and environment, target task, viewport, input method, motion preference, and whether observations came from source, browser emulation, physical device, or participants. Walk entry, active, exit, error, and recovery states. For each issue capture trigger, observable behavior, user impact, location, reproduction, proposed change, and a validation check. A still screenshot cannot establish interruption, timing, or frame rate; label missing runtime checks. Avoid inventing visual evidence or a quality score from source inspection alone.

## Accessibility and performance

Respect `prefers-reduced-motion`. Remove nonessential travel, parallax, looping, and stagger while preserving state information and control. Use a still or restrained fade where suitable. Never rely on animation alone to communicate an essential status. Check focus and pointer behavior while motion is active, and profile costly or repeated effects on representative devices. WCAG 2.2 SC 2.3.3 is AAA and concerns animation triggered by interaction; it is distinct from the OS preference pattern and is not a blanket AA criterion. The WCAG criterion is normative; MDN and platform docs describe implementation.

Respect platform-level reduce-motion settings and any product-specific motion control. Avoid flashing and continuous motion without a user need. For auto-updating data, explain changes without continuously moving the display; preserve the user's reading/focus position.

## Review checklist

For data-heavy workflows, compare the proposed transition with a static state at normal and reduced motion. Verify that repeated updates preserve the reader's focus and position, that errors remain visible, and that a visually delayed exit does not leave invisible controls operable. A smoother frame is not evidence of improved comprehension; observe the task and recovery separately.

- Is the purpose apparent?
- Does motion start promptly and finish before it becomes an obstacle?
- Can the user interrupt or reverse it?
- Does the sequence remain clear when triggered rapidly?
- Does reduced-motion mode preserve meaning and control?
- Does the implementation fit existing tokens, tools, and performance constraints?

Avoid universal timing numbers. Start with the product's motion system and validate perceived speed in context.

## Related

See [motion or stillness](../decisions/motion-or-stillness.md), [interaction and states](interaction-and-states.md), and [review interface](../workflows/review-interface.md).
