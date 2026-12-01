# Motion or stillness

**Type:** decision matrix. **Owner:** `UXI-DEC-MOTION`. **Applies:** deciding whether to animate a state change. **Does not apply:** selecting implementation parameters before purpose is clear.

| Motion may help when | Prefer stillness or restraint when |
| --- | --- |
| It clarifies cause/effect, spatial continuity, orientation, or state. | It delays frequent work, adds decoration, or competes with attention. |
| The transition communicates a meaningful relationship. | Users need immediate response or repeated control use. |
| The user can interrupt and reduced-motion preserves meaning. | Motion flashes, loops, causes disorientation, or cannot be interrupted. |

First state the purpose and the information motion communicates. Preserve essential status in text/state, respect reduced-motion preference, and test rapid repetition and interruption. See [motion design](../foundations/motion-design.md).

## Contrastive cases

- A brief transform that shows a row moving into an adjacent group may explain continuity; simply replacing a search result set should usually update promptly without travel motion.
- A save result can be stated in text/status. No celebratory animation is needed for every repeated save.
- A destructive action may benefit from a clear state change and undo; a long shake or pulsing warning adds delay and distraction.
- When users filter a dense table repeatedly, preserve position and focus; do not animate rows sliding into new positions if it makes comparison harder.
- If reduced motion is enabled, keep the same state information and action, with no essential information encoded only in the transition.
