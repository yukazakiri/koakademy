---
name: school-notes-workflow
description: Reference workflow showing how KoAkademy extension modules expose school-scoped MCP tools, resources, prompts, and skills.
---

# SchoolNotes MCP Workflow

1. Read `module://school-notes/summary` for a fast count and recent sample of notes in the active school.
2. Call `school-notes-list-tool` with `limit` when you need a fuller list.
3. Never assume notes from another school are accessible; every query is strictly scoped to the caller's active school.
