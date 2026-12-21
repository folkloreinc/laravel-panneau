# 0043: Actions answer reviews from `review()`, and read their files with `ActionValues::file()`

- Status: proposed
- Date: 2026-12-21
- Implements: [panneau-js decision 0145](https://github.com/folkloreinc/panneau-js/blob/v5.x/docs/decisions/0145-reviewing-an-action-before-it-runs.md)
- Issue: [#471](https://github.com/folkloreinc/laravel-panneau/issues/471)

## Context

[panneau-js decision 0145](https://github.com/folkloreinc/panneau-js/blob/v5.x/docs/decisions/0145-reviewing-an-action-before-it-runs.md) adds the review of an action to the protocol: with the values of its parameters, the action says what it will do, as rows in a table, before it runs. An import is the first use: it shows what it read, and the lines that will fail or be skipped.

An import reads a file. Without direct uploads (no S3 storage), the app sends it in `multipart/form-data`, and the action receives an `UploadedFile` in its values. `ActionValues` only read direct uploads (`upload()`), so an action had to know which of the two it got.

## Decision

- **`Action::supportsReview()`**, false by default, declares `"review": true`. **`Action::review(Collection $items, ActionValues $values, ActionReview $review): ActionReview`** answers a review. It runs where `handle()` would, after the same validation of the parameters and the same selection, with its context set. The default throws a `LogicException`, so that an action that opts in without it fails loudly.
- **`ActionReview`** is a builder, as `ActionResult` is: `columns()`, then `row()`, `failed()` and `skipped()` in the order the rows were read, `blocked()` and `message()`. It counts the summary from the rows, and keeps the first `ROW_LIMIT` (500) of them, with `total` above, and past them the rows that will fail or be skipped, up to as many again: the person sees what to fix wherever it is in the file, and the answer stays bounded. Cell values are scalars or null; enums, dates and stringable objects are written as strings, and anything else throws, so that a mistake shows in development rather than as a cell the app can't show.
- **`RunAction`** answers `review` after the validation, and never calls `handle()` for it. A review of an action that doesn't opt in, or with `dryRun` (which comes before the values), is a `400`.
- **`ActionValues::file()`** gives an `ActionFile` for both ways a file arrives: a completed direct upload of the user, or a file of the request. `upload()` stays, for an action that needs the upload itself.
- **Agents.** `run_action` doesn't review: its confirmation keeps its dry run or its count.

## Consequences

- A project's import is an action with a `File` parameter, a `review()` and a `handle()` that share how they read the file. `handle()` refuses what `review()` blocks: the app doesn't send the review again before the run.
- The built-in `ImportAction`, when it comes, answers reviews the same way.
