# Design Markman dependency audit

This audit checks cross-file references from the selected `squads-filtered/design-markman/` subtree at commit `1b7a97ec51abc0d1354557523da9cc2c849be4f6`. The complete selected subtree is preserved in the adjacent `../source.zip` archive. The paths below describe upstream gaps, not missing files from the downloaded subtree.

## Included references

The selected subtree contains 198 source files across checklists, data, docs, protocols, scripts, tasks, templates, and workflows. Relative Markdown links were checked. All internal links resolve except four links in `docs/UPGRADE_PLAN.md` that point outside the selected subtree.

## Referenced files unavailable at the pinned source revision

`docs/UPGRADE_PLAN.md` references these paths at the upstream repository root. They are absent from the complete Git tree at the pinned commit and the GitHub Contents API returned 404 for the expected `docs/research/` directory, so they could not be imported:

- `docs/research/2026-02-16-tailwind-shadcn-design-system-componentization/02-research-report.md`
- `docs/research/2026-02-16-tailwind-shadcn-design-system-componentization/03-recommendations.md`
- `docs/research/2026-02-16-tailwind-shadcn-design-system-componentization/04-brad-frost-ai-design-systems.md`
- `docs/research/2026-02-16-ux-writing-governance-ds-ai/meeting-insights-2026-02-16.md`

The upstream `squad.yaml` declares eight agent definition files under `agents/`, but the selected subtree contains no `agents/` directory. The full source repository contains similarly named agents under sibling squads such as `design-elite` and `design-squad-sav`. Those are different squad artifacts and were not substituted or copied. The imported manifest and config preserve the routing metadata; they do not include executable agent prompts for those missing files.

## Interpreting other paths

Many task and workflow files name workspace inputs, generated outputs, optional package commands, or monorepo paths such as `workspace/`, `outputs/`, `squads/design/`, and CI scripts. These are execution-environment assumptions rather than static cross-links in the selected subtree. They are retained in the upstream source for context, but must be checked against the target project before use. The adaptation for this skill is in [`../../workflows/design-system.md`](../../workflows/design-system.md).

## Recheck before use

When the source is refreshed, repeat the relative-link and manifest-file checks. Record a new source commit, keep the prior import traceable, and review any newly available dependencies before treating them as authoritative. Do not run imported scripts as part of this audit.
