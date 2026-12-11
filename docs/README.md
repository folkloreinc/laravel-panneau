# laravel-panneau 5

`folklore/laravel-panneau` is the Laravel half of Panneau, Folklore's toolkit for admin panels and content management. Version 5 ships together with `@panneau/*` 5 under the name "Panneau 5".

Most of the architecture is shared with the frontend. It is documented in [`panneau-js/docs`](https://github.com/folkloreinc/panneau-js/tree/v5.x/docs):

- [overview and goals](https://github.com/folkloreinc/panneau-js/blob/v5.x/docs/README.md);
- [architecture](https://github.com/folkloreinc/panneau-js/blob/v5.x/docs/architecture.md);
- [protocol](https://github.com/folkloreinc/panneau-js/blob/v5.x/docs/protocol.md): the definition and HTTP API this package implements;
- [roadmap](https://github.com/folkloreinc/panneau-js/blob/v5.x/docs/roadmap.md);
- [migration](https://github.com/folkloreinc/panneau-js/blob/v5.x/docs/migration.md);
- [shared decisions](https://github.com/folkloreinc/panneau-js/tree/v5.x/docs/decisions).

This folder covers the Laravel side.

| Document | Content |
|---|---|
| [current-state.md](current-state.md) | Audit of `laravel-panneau` v1.3 and v1.4 before Panneau 5 (2026-10-14) |
| [architecture.md](architecture.md) | How the package implements the protocol: resources, fields, HTTP layer, auth, media, install |
| [migration.md](migration.md) | Laravel steps to migrate a project from v1 |
| [admin-checklist.md](admin-checklist.md) | The conventions of a complete admin (dashboard, icons, switches, publication aside, tabs, view action…), with the PHP that declares them and when each applies |
| [panels.md](panels.md) | Several panels in one app: declaring a panel, what it inherits, its routes, who gets in |
| [mcp.md](mcp.md) | Setting up the MCP server of the agents in an existing project, with Sanctum or Passport, and troubleshooting |
| [public-api-proposal.md](public-api-proposal.md) | Decided for #345, implemented in 5.0.0-alpha.35 and 5.0.0-alpha.36: which members of the field classes and `ItemSerializer` are public API at 5.0, with decision 0034 |
| [decisions/](decisions/) | Laravel-specific decision records |
| [roadmap.md](roadmap.md) | The Laravel side of the plan of 5.0 |

Tracking issue: [#35](https://github.com/folkloreinc/laravel-panneau/issues/35), the index of [roadmap.md](roadmap.md). Overall plan: [folkloreinc/panneau-js#6](https://github.com/folkloreinc/panneau-js/issues/6). Releases: [CHANGELOG](../CHANGELOG.md).
