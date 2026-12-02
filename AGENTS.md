# AGENTS.md

`folklore/laravel-panneau` is the Laravel half of Panneau, Folklore's toolkit for admin panels and content management. The React half is [`panneau-js`](https://github.com/folkloreinc/panneau-js) (`@panneau/*`).

**Language.** This is a public repository. Everything written here is in **English**: code, comments, docs, commit messages, issues and their comments, pull requests and reviews. Never copy private details from the projects that use this package (product plans, infrastructure, internal docs, client names). Report security problems privately through a GitHub security advisory, never in a public issue, PR or commit message.

## Branches

| Branch | What it is |
|---|---|
| `v5.x` | Panneau 5, in development, and the default branch. Read [`docs/`](docs/README.md) first. |
| `v1.4` | Maintenance of 1.4 (Laravel 11+). Fixes and security only. |
| `v1.3` | Maintenance of 1.3. Fixes and security only. |

Other branches aren't maintained. `v0`, `v1` and `v1.2` are frozen: old projects still require them, but they get no fixes, not even security ones.

**Projects use the maintenance branches in production.** Some still require `v1.3.x-dev` or `v1.4.x-dev`, so every push to those branches reaches them on their next `composer update`. Every change goes through a pull request.

## Panneau 5

- **Plan:** [`docs/roadmap.md`](docs/roadmap.md), in slices named by theme; [#35](https://github.com/folkloreinc/laravel-panneau/issues/35) is its index. The overall plan is [folkloreinc/panneau-js#6](https://github.com/folkloreinc/panneau-js/issues/6). Create a sub-issue of #35 when starting an item, and check it in the roadmap, with the release that ships it, in the pull request that closes it.
- **Architecture:** [`docs/architecture.md`](docs/architecture.md) and [`docs/decisions/`](docs/decisions/). The shared protocol and decisions live in [`panneau-js/docs`](https://github.com/folkloreinc/panneau-js/tree/v5.x/docs).
- **The protocol is the contract.** When the package needs something the protocol doesn't have, change the protocol first, in `panneau-js`.
- **Code status:** the v1 code is gone from `v5.x`. 5.0 is released as alphas; [`docs/architecture.md`](docs/architecture.md) marks what isn't built yet.
- **Changelog:** every pull request with a user-visible effect adds a line under `[Unreleased]` in `CHANGELOG.md`, with its issue number. A release moves it to a dated `[5.0.0-alpha.N]` section, with the `@panneau/*` version it goes with.
- **Decisions:** a decision is proposed in its pull request, and accepted when that pull request is merged.

## Rules for v5

1. **Secure by default.** Routes are opt-in, with middleware. Every operation is authorized by a Policy. Only validated data reaches a repository. Only declared fields are serialized.
2. **Resources are backed by repositories, not models.** Never assume Eloquent outside `EloquentRepository`. Items are any object.
3. **No static mutable configuration.** Settings come from config or the container.
4. **A small public API.** The semver promise of 5.0 covers what a site writes or configures: the methods of `Resource` meant to be overridden, the builders of fields, filters, actions and layout, contracts such as `ResourceRepository`, config keys and events, and what the protocol requires. Everything else is `@internal` (or `private`, or `final`) until a real project needs it. Make a member public when a project asks for it, not in advance. See [`docs/architecture.md`](docs/architecture.md#public-api) and [decisions/0035](docs/decisions/0035-capped-upgrade-and-small-public-api.md).
5. **The upgrade from 1.x is capped** ([decisions/0035](docs/decisions/0035-capped-upgrade-and-small-public-api.md)). `panneau:install --upgrade`, `--check` and the Rector rules (`src/Panneau/Upgrade`, `src/Panneau/Rector`) serve the projects being migrated, and nothing more.
   - Add a Rector rule, a `--check` finding or a fix only for a pattern seen in the code of a real project being migrated. The issue or the pull request names the project and quotes its code.
   - Don't chase hypothetical 1.x cases. A pattern found by reading this package's code, or by imagining what a site might have written, justifies no issue, no rule and no fix.
   - A rare case, or one of a single project: leave a `// TODO(panneau-5)` in the converted code, or a note in [`docs/migration.md`](docs/migration.md). The agent that migrates the project does the rest by hand.
   - Code reviews (structural, or across packages) don't open issues on the upgrade.
   - The upgrade has no public API, and is removed once the 1.x projects are migrated.

## Style

- PHP 8.3+ and Laravel 12+ (see [`docs/decisions/0006-supported-versions.md`](docs/decisions/0006-supported-versions.md)). Don't use language features newer than PHP 8.3.
- Typehint parameters, return values and properties.
- Format with [Laravel Pint](https://laravel.com/docs/pint) (`laravel` preset): run `composer format` before committing. CI runs `composer lint`.
- Static analysis runs with [Larastan](https://github.com/larastan/larastan): `composer analyse`. There is no baseline: fix errors, never ignore them.

## Tests

```bash
composer install
composer test
```

- PHPUnit with Orchestra Testbench. Fixtures live in `tests/fixture` (namespace `TestApp`).
- **Contract tests.** Every response under `/panneau/api` in the feature tests is checked against the protocol's `openapi.json` (copied in `tests/protocol`, refreshed with `tests/protocol/update.sh`). A test fails on an undocumented operation or status, or a body that doesn't match. The items of these responses are also checked field by field against their resource's definition (`tests/Concerns/ValidatesItemValues.php`): each value has the shape of its field's `type`, `localized` and `multiple`, in groups, repeaters and blocks, in every locale.
- **Conformance.** CI serves the fixture app (`testbench.yaml`) and runs `runConformance()` from `@panneau/protocol/conformance`, at the commit of `tests/protocol/VERSION`. To run it locally:

  ```bash
  vendor/bin/testbench workbench:build
  vendor/bin/testbench serve --port=8000 &
  tests/conformance/build.sh <panneau-js checkout> build/conformance.mjs
  node tests/conformance/run.mjs build/conformance.mjs http://127.0.0.1:8000/panneau/api
  ```

  `workbench:build` leaves a `.env` and a `database.sqlite` in Testbench's skeleton, which the tests ignore; `vendor/bin/testbench workbench:purge-skeleton` removes them.
- **Every change comes with tests.** A bug fix adds a regression test that fails without the fix.
- Before pushing, run `composer lint`, `composer analyse` and `composer test`, and say in the PR what you ran.

## Workflow

- Branch from the target branch: `feature/<issue>-<slug>`, `fix/<issue>-<slug>`, `docs/…`, `ci/…`, `refactor/…`, `chore/…`.
- Open a pull request with `Closes #<issue>` or `Part of #<issue>` and the list of checks you ran.
- GitHub Actions (`.github/workflows/ci.yml`) runs Pint, Larastan and the tests (PHP 8.3–8.5 × Laravel 12–13) on every pull request. **Merge only when CI is green.** Never skip, disable or weaken a test to get there.
