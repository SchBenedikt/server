# Differential parity contract (#187)

`bin/parity-contract.php` drives one fixed script of API operations against
any host that mounts the core contract and writes a canonical JSON document.
Two hosts are behaviourally equivalent for the covered surface when their
documents compare equal — this is the standalone side of the cross-host
fixture work described in [parity-fixtures.md](parity-fixtures.md).

## Running it

Against a disposable standalone instance:

```shell
php bin/migrate.php
php bin/seed-fixture.php --accounts=6 --posts=30 --follows=2 \
  --likes --boosts --seed=187
php -S 127.0.0.1:4173 -t public public/index.php &

php bin/parity-contract.php \
  --base-url=http://127.0.0.1:4173 \
  --actor=fx-actor-0001 --password='Fixture!Passw0rd-187' \
  --label=standalone --database=sqlite \
  --out=/tmp/contract-standalone.json
```

`bin/e2e-serve.php` can provide the same disposable instance for manual
runs. The contract needs a seeded `fxp-*` post authored by a different
fixture actor; pass `--post=` to pin one explicitly.

## What the document contains

- `provenance` — tool, host label, database driver, PHP version, the pinned
  `alohasocial/core` reference from `vendor/composer/installed.json`, the
  dataset marker, and the reference revisions the document is meant to be
  diffed against (`ContractRunner::NEXTCLOUD_REF` pins
  `AlohaSocial/social@4cbec36a5f02ad46b2aae8a1d08f60f9ce02b34a`, the same
  snapshot core's parity inventory uses).
- `steps` — every request as `{name, method, path, status, body}` where
  `body` is the normalized JSON response (or `null` for non-JSON answers).

Covered steps: instance document, capabilities document, form login, app
shell bootstrap, home timeline page 1 and cursor page 2, public timeline,
social counts, seeded post read/replies/likes/boosts, post
create/read/edit/history/reply, like/unlike and boost/unboost with the
follow-up collection reads that prove the *visible* state changed, reply
and post deletion with the confirming reads, and an anonymous timeline
request that must stay 401.

The write steps clean up after themselves — the reply and the created post
are deleted before the run ends — so re-running the contract on the same
instance produces an identical document and leaves the seeded graph
untouched (verified: the `--digest-out` document is byte-identical before
and after a contract run).

## Normalization

The document is only comparable because volatile values are rewritten:

- every `*_at` timestamp and ISO-8601-looking string becomes `<timestamp>`;
- the instance origin becomes `<origin>`;
- the two post ids the run itself creates become `{created}` and `{reply}`;
- the seeded target appears as `{seeded}` inside the steps that address it.

`provenance.created_at` and `provenance.origin` are always excluded from
`--expect` comparisons; `--ignore=a.b,c.d` adds dotted paths (`*` matches
one segment) for host-specific fields such as
`steps.*.body.instance.stats`.

## The `--expect` gate and failure artifacts

```shell
php bin/parity-contract.php --base-url=… --expect=reference.json \
  --artifact-dir=/tmp/contract-artifacts
```

Exit 0 when the run matches the reference; exit 1 with a list of diverging
paths otherwise. On divergence the artifact directory receives
`expected.json`, `actual.json` and `diff.json` — the evidence bundle for a
parity bug report. `tests/ParityContractTest.php` pins determinism across
runs, the migration gate below, the diff semantics and the artifact layout
against the in-process front controller.

## Migration gate

Schema changes must not move the contract. The procedure (also exercised in
`testContractSurvivesReapplyingMigrations`):

```shell
php bin/parity-contract.php --base-url=… --out=/tmp/before.json
php bin/migrate.php
php bin/parity-contract.php --base-url=… --expect=/tmp/before.json
```

## Pinned versions and known limits

- Nextcloud reference: `AlohaSocial/social@4cbec36a5f02ad46b2aae8a1d08f60f9ce02b34a`
  (published docs/contracts via `gh api`; the app is not checked out here).
- Core: `dev-main` at the reference recorded in each document's provenance
  (`ec4d43b6fb2c64ca757e529fbe769fefef2fe21f` at the time of writing). Steps
  that hit routes absent from the pinned contract record their real status
  (e.g. `/api/v1/capabilities` answers 404 on this pin) — that is contract
  data, not a tool failure.
- Local content only: no remote peers, so federation outcomes are covered by
  `bin/federation-smoke.php` and `bin/user-journey-smoke.php`, UI journeys by
  the Playwright suite, and the seeded graph itself by the digest contract.
- Login, the CSRF bootstrap and `/login` are standalone-host shapes; a
  Nextcloud-side exporter will need its own session adapter before the same
  document can be produced there.
- Bench numbers stay in `--bench-out` artifacts from `bin/seed-fixture.php`;
  this tool records behaviour, not timings.
