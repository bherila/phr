# AGENTS.md

Instructions for AI coding agents working in this repo. `README.md` is the primary
reference for architecture, local setup, and available validation commands.

This is the repo's only agent instruction file. Claude Code and Codex both read it
directly, so don't add a `CLAUDE.md` (removed in #371).

## Validation workflow

- Run heavy validation in CI: full PHPStan, full Pint, full test suites, and
  mutation or coverage runs. Run these locally only when the user explicitly
  requests local execution.
- Keep local checks short and focused: relevant tests, formatting or linting of
  changed files, and targeted browser verification. Push a focused candidate
  promptly so CI can run the expensive jobs.
- Required CI results on the exact candidate commit are the validation gate.
  Inspect actual mutation artifacts when a green advisory job can hide escaped
  mutations. Do not weaken checks or deadlines to make a candidate pass.

These workflow preferences supersede older guidance requiring heavy local runs
or all repository checks before committing.

## Cloud sessions

**Claude Code cloud sessions:** the `SessionStart` hook in `.claude/settings.json` runs `cloud-repo-bootstrap` (installed by the cloud environment's setup script). It seeds `.env`, installs `vendor/` from this repo's prebuilt bundle (`.github/workflows/cloud-vendor.yml` uploads one per `composer.lock` to the `cloud-vendor` draft release), sets `APP_KEY`, runs pnpm, and prints a `[cloud-repo-bootstrap]` status report. Trust that report. In the cloud never run `composer install`/`update` against the network and never call `add_repo` for a dependency repository: the cloud GitHub proxy refuses GitHub archive downloads for repositories not attached to the session, and each `add_repo` is a manual permission grant. If the report says there is no bundle for this lock, push `composer.lock` (the workflow runs on it) and rerun `cloud-repo-bootstrap --force`. Keep the `cloud-vendor` release a draft: publishing it would create a tag and fire release workflows.

## Parallel git worktrees

Needed whenever you run agents or validation (PHPUnit, PHPStan) in more than one
git worktree of this repo at once. Do not symlink the main checkout's `vendor/` into the worktree
— it is silently wrong. Composer's `vendor/composer/autoload_psr4.php` derives
`$baseDir` from `dirname(dirname(__DIR__))`, and PHP resolves `__DIR__` through
symlinks to the real target, so a symlinked `vendor/` anchors autoloading to
the main checkout regardless of which worktree required it. PHPUnit then runs the
worktree's tests against the main checkout's unmodified sources — a false green,
not a loader error, so nothing in the test output flags it.

Instead give the worktree a real `vendor/` directory of per-package symlinks, with
real copies of the handful of entries that anchor path resolution (same
no-network-install constraint as "Cloud sessions" above — this only rearranges the
existing bundle, never reinstalls it):

```
cd "$WT"
SRC=$(git rev-parse --path-format=absolute --git-common-dir)/..   # the main checkout
SRC=$(cd "$SRC" && pwd)
cmp -s "$SRC/composer.lock" composer.lock || echo 'composer.lock differs — see below'
mkdir vendor
for e in "$SRC"/vendor/*; do
  n=$(basename "$e")
  case "$n" in composer|bin|autoload.php) continue;; esac
  ln -s "$e" "vendor/$n"
done
cp -r "$SRC/vendor/composer" vendor/composer
cp -r "$SRC/vendor/bin"      vendor/bin
cp    "$SRC/vendor/autoload.php" vendor/autoload.php
cp    "$SRC/.env" .env
```

`$SRC` is derived from git rather than hard-coded, so the recipe works wherever the
repository is cloned. Every path below is relative to it.

If the `cmp` reports a difference, stop: the worktree declares dependencies the
shared bundle does not contain, so PHPUnit and PHPStan would validate against the
wrong versions and report misleading results. Either work from a worktree whose
`composer.lock` matches the main checkout, or get a bundle built for that lock (see
"Cloud sessions" above) before constructing these links.

`vendor/composer`, `vendor/bin`, and `vendor/autoload.php` must be real copies (a
few MB); everything else stays a symlink so the worktree doesn't pay the full 215MB
vendor bundle cost.

**Mandatory verification — do this every time, before trusting any test run in the
worktree.** The failure mode above is silent: "I ran the tests and they passed"
proves nothing, because a symlinked `vendor/` produces exactly that outcome while
testing the wrong sources. Run this one-liner in the worktree and confirm the path
it prints is inside the worktree, not `$SRC`:

```
php -r 'require "vendor/autoload.php"; $r = new ReflectionClass("App\\Models\\User"); echo $r->getFileName(), "\n";'
```

`php -d memory_limit=1G vendor/bin/phpunit` runs correctly against the worktree's
own sources under this layout.

`vendor/bin/phpstan` does not, by default: it fatals with `Cannot redeclare class
ComposerAutoloaderInit…`, because the phpstan phar resolves the shared real
`vendor/composer` path and double-loads the autoloader. Fix: also make
`vendor/phpstan` a real copy (`rm vendor/phpstan && cp -r "$SRC/vendor/phpstan" vendor/phpstan`,
~27MB). With that copy in place, `vendor/bin/phpstan analyse` runs clean and
correctly reports errors in the worktree's own edited files.

`vendor/bin/paratest` fails the same way, for the same reason: also make `vendor/brianium`
a real copy (`rm vendor/brianium && cp -r "$SRC/vendor/brianium" vendor/brianium`, ~240KB).

Nothing under `$SRC/vendor` may be modified by this recipe (only read
from), and it never runs `composer install`/`update` or `pnpm install` — see
"Cloud sessions" above for why.

## Databases

PHR runs on MariaDB in production and SQLite in the default test suite. PostgreSQL is
supported too. CI runs the PHP suite on MariaDB 10.11, production's version
(`backend-tests-mariadb`), and on PostgreSQL (`backend-tests-postgres`); both jobs gate
deploys. Write SQL that works on all three, branching on the driver when it can't, and
tests whose own assumptions (identifier quotes, transactional DDL, column sizes) hold on
all three: a test matching logged SQL compares `Tests\Support\Database\QuotedSql::of()`. README covers running the suite on PostgreSQL and MariaDB locally.

## Concurrent writes

A model read earlier in a request is a snapshot. Before a write that depends on it (a
child under a parent, a version comparison, a review status, a dirty check, a delete),
re-read the row under its lock in the same transaction with
`App\Support\PHR\PhrRowLock`: `refresh($model)` for the row itself, `parent($child,
'relation')` for its parent. Both refuse (404) a row deleted, or retracted, since it was
read. Compare versions only on the locked copy. Lock a parent before its children, the
order deletes take. Lock single rows by key: PostgreSQL refuses `FOR UPDATE` with
aggregates, `DISTINCT`, `GROUP BY`, or on the nullable side of an outer join.

Test each such write with an interleaving: let it read the row, change the row as another
request would (a query, or a `retrieved` listener that fires once for a read inside an HTTP
request; see `PhrConcurrentWriteTest`), then let it continue and assert it is refused or
re-based. SQLite has no row locks, so the test exercises the re-read, and it must fail
without it.

That the lock is held is a second test, with two sessions: use
`Tests\Support\Database\UsesSecondConnection` (examples in `PhrRowLockSerializationTest`).
Pause the write's transaction right after it takes its lock (`pauseAfter`), run the
competing write on the second connection (`runOnSecondConnection`), and assert it waited
and was refused (`assertWaitedForLock`), then that the final rows are consistent. Every
lock wait there is bounded (one second on the second session). These run on MariaDB and
PostgreSQL in CI and skip on SQLite. Check that the test fails with the lock removed.

## Storage rules

Any PHR file may be on an object store (`PHR_STORAGE`, see `docs/storage.md`), so never
assume a stored object is a local file: use `Storage` streams, or `LocalObjectFile` for a
reader that needs a seekable path. `->path()` does not fail on an object store, and neither
a local disk nor `Storage::fake` catches it. Test such code with `UsesObjectStoreDisks`.
`LocalDiskAssumptionsTest` lists every local-file call in `app/`. A new key column belongs
in both `PhrStorageMap` and `PhrStorageVerifier::sources()`. Browser uploads have two
transports, chosen by `PHR_STORAGE` alone, and `tests/e2e/phr-direct-uploads.spec.ts` reaches
both. Anything talking to the store about uploads goes through `UploadUrlSigner`.

Which store an installation uses is a fact about that deployment. Check it with the command in
`docs/storage.md` ("Which choice an installation is using"). Never infer it from
`PHR_STORAGE` being unset, from `PHR_DICOM_R2_*` values being present, or from the
`r2_key` column name. Both stores are supported; one is just not in use on a given
installation.

## Frontend rules

- Inline image previews must gate on a browser-decodable allowlist — use
  `isBrowserPreviewableImage` from `resources/js/phr/documents/browserImagePreview.ts`
  (png/jpeg/gif/webp/avif/apng/bmp/svg), never `mime_type.startsWith('image/')`.
  HEIC/HEIF/TIFF documents render as a broken `<img>` in non-Safari browsers; types
  outside the allowlist must fall back to the download / open-file prompt instead.
- The Imports page routes a ZIP to the DICOM upload only through `isDicomZip`
  (`resources/js/phr/uploads/dicomZip.ts`). Don't route by "contains a `.dcm`":
  Epic EHI and MyChart exports can carry DICOM media and belong to the export intake.

## PR review

After the initial review, let finding severity determine whether to run another
Codex review:

- **P0/P1 findings:** fix confirmed P0/P1 issues on the same PR branch, push the
  updated candidate, then re-request Codex review. While making those fixes, you
  may opportunistically fix related P2+ findings. Repeat the fix/push/review cycle
  only while P0/P1 findings remain.
- **Only P2+ findings:** do not start another fix/push/review cycle solely for
  these findings. Defer them to follow-up work; do not request another review
  merely because the PR head changed.
- **Remaining P2 findings:** create or update one consolidated follow-up issue
  for the PR. Start its title with `P2:` and explicitly state `Priority: P2` in
  the body. Include links to the PR and each finding, the impact, and acceptance
  criteria. Link the issue from the PR and affected review threads. Any P3+
  notes included in that issue must retain their actual priority.
- **Finding disposition:** inspect issue comments, review submissions and inline
  comments. Reply with the fixing commit or the follow-up issue and deferral
  rationale; resolve affected threads after that disposition is recorded.
- **Merge gate:** require successful CI for the exact candidate commit and no
  merge conflicts. This severity policy does not waive required checks or allow
  unresolved P0/P1 issues to merge.

- A bot comment reading "You have reached your Codex usage limits for security
  reviews" is scoped to **security reviews only** and says nothing about code-review
  availability. Disregard it when judging whether a code review ran, and never report
  "no review" or "out of quota" on the strength of it.
- Checking whether a review landed means checking all three endpoints — findings
  usually arrive as inline review comments, not issue comments:
  - `gh api repos/<owner>/<repo>/issues/<n>/comments` — issue-level comments
  - `gh api repos/<owner>/<repo>/pulls/<n>/reviews` — review submissions
  - `gh api repos/<owner>/<repo>/pulls/<n>/comments` — inline review comments, where
    findings appear
- A 👀 reaction means a review is in progress; wait for it. Absence of issue comments
  proves nothing.
