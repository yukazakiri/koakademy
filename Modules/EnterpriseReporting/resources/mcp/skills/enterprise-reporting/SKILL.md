---
name: enterprise-reporting
description: Multi-school consolidated enrollment reporting workflow gated by the enterprise.consolidated-reports capability.
---

# EnterpriseReporting MCP Workflow

1. Read `module://enterprise-reporting/licensed-schools` to see which schools are both accessible to the caller and licensed for `enterprise.consolidated-reports`.
2. Call `enterprise-reporting-summary-tool` with optional `school_ids`, `school_year`, and `semester` filters.
3. Never include or probe unlicensed schools; report every returned metric verbatim.
