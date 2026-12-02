# 0035: The upgrade from 1.x is capped, and the public API of 5.0 is small

- Status: proposed
- Date: 2026-12-02
- Amends: [0013](0013-upgrade-from-1x.md)
- Issues: [#345](https://github.com/folkloreinc/laravel-panneau/issues/345), [#348](https://github.com/folkloreinc/laravel-panneau/issues/348), [#386](https://github.com/folkloreinc/laravel-panneau/issues/386)

## Context

The package grows faster than its projects need. Most of the recent issues come from code reviews by agents, not from projects.

- **The upgrade.** Twelve issues on `panneau:install --upgrade`, `--check` and the Rector rules (#348, #355 to #365) came from reviews, almost all on 1.x patterns that no project being migrated has shown. The upgrade serves about 18 projects, migrated one at a time by an agent that reads the [migration guide](../migration.md), checks every resource page and fixes the rest by hand. Each rule for a case no project has costs code and tests in a tool that will be removed. [#390](https://github.com/folkloreinc/laravel-panneau/pull/390) already removed its extension point, for the same reason.
- **The public API.** Rule 4 of `AGENTS.md` listed what is public, but not what decides it. [#345](https://github.com/folkloreinc/laravel-panneau/issues/345) settled it for the field classes (["Public API"](../architecture.md#public-api)): as small as possible. [#386](https://github.com/folkloreinc/laravel-panneau/issues/386) applies it to the repositories, the registry and `Filter`.

## Decision

- **A fix of the upgrade needs a project.** A Rector rule, a `--check` finding or a fix of the upgrade is added only for a pattern seen in the code of a real project being migrated. Its issue or pull request names the project and quotes the code.
- **No hypothetical 1.x cases.** A pattern found by reading this package's code, or by imagining what a site might have written, justifies no issue, no rule and no fix. Code reviews don't open issues on the upgrade.
- **Rare cases are left to the migration.** A case that is rare, or that one project has, gets a `// TODO(panneau-5)` in the converted code, or a note in the migration guide. The agent that migrates the project, with the workspace's migration skill, does the rest by hand.
- **The upgrade has no public API**, and is removed from the package once the 1.x projects are migrated. Its classes are `@internal`.
- **The semver promise of 5.0 is small.** It covers what a site writes or configures: the methods of `Resource` meant to be overridden, the builders of fields, filters, actions and layout, contracts such as `ResourceRepository`, config keys and events, and what the protocol requires. Everything else is `@internal` (or `private`, or `final`) until a real project needs it, and becomes public when a project asks, not in advance. The member-by-member line is [#345](https://github.com/folkloreinc/laravel-panneau/issues/345) and [#386](https://github.com/folkloreinc/laravel-panneau/issues/386), in [`architecture.md`](../architecture.md#public-api).

0013 still holds for how the upgrade works (read, never run; backups; `--check` at every step). This decision only bounds what it covers.

## Consequences

- Open issues on hypothetical 1.x cases, without a project, are out of scope. They are closed, or kept until a project shows the pattern.
- The migration of a project can need more work by hand. That work is done once, by the agent that migrates it, rather than kept in the package.
- A site that needs an `@internal` member asks for it in an issue. Making it public is additive; the reverse would need a major release.
