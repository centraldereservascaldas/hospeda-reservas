# Design Markman source import

- Repository: `murilloimparavel/aiox-scraping`
- Imported path: `squads-filtered/design-markman/`
- Source commit: `1b7a97ec51abc0d1354557523da9cc2c849be4f6`
- Import date: `2026-11-27`
- Contents: all 198 files present in the selected squad directory at that commit, preserved in `source.zip`
- Retrieval: GitHub CLI (`gh repo clone`) with sparse checkout and blob filtering
- Squad metadata declares `MIT`; the upstream repository API did not report a root license file

Only the selected squad directory is present in the source archive. Its scripts and external tool recipes were downloaded as source material and were not run. Review them before any future use.

Repository-specific workflow guidance is in [`../workflows/design-system.md`](../workflows/design-system.md), which adapts relevant practices to this skill's users. That workflow and the host project's rules take precedence over upstream paths, frameworks, agents, metrics, scripts, and automation assumptions. See [`dependencies/README.md`](dependencies/README.md) for missing external references and manifest gaps.
