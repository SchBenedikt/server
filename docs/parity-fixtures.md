# Cross-host parity fixtures (#187)

`bin/seed-fixture.php` builds a deterministic synthetic social graph so the
standalone server and the Nextcloud host can be compared behaviourally and
performantly without real federation traffic.

## Seeding

```shell
php bin/update.php                       # fresh instance: migrate first
php bin/seed-fixture.php \
  --accounts=20 --posts=120 --follows=3 \
  --likes --boosts --seed=187 \
  --digest-out=/tmp/graph.json \
  --bench --bench-out=/tmp/bench.json
```

| Option | Meaning |
| --- | --- |
| `--accounts=N` | Fixture accounts `fx-actor-0001`… (default 20) |
| `--posts=N` | Posts distributed over the actors; some are replies, carry content warnings, `de`/`en` languages or unlisted visibility |
| `--follows=K` | Local follow edges per actor (a ring) |
| `--likes`, `--boosts` | Add favourite/boost interactions through the core services |
| `--seed=S` | PRNG seed (default 187); every generated value derives from it |
| `--digest-out=FILE` | Write the semantic graph digest described below |
| `--bench`, `--bench-out=FILE` | Time home/public timeline reads (warmup + best of three) and record a JSON artifact |
| `--dry-run` | Print the plan without writing |

Re-running with the same arguments is idempotent: existing accounts, posts,
follows, likes and boosts are skipped or reused, never duplicated. Fixture
accounts sign in with password `Fixture!Passw0rd-<seed>`.

## The graph digest

`--digest-out` writes canonical JSON describing the resulting graph:

- `actors` — fixture handles, sorted;
- `posts` — every `fxp-*` post with author, visibility, reply parent,
  content warning, language and its like, boost and reply counts;
- `follows` — local follow edges as `follower`/`followed` handles;
- `dataset` — the parameters the graph was built with;
- `core`, `php`, `database` — provenance so results are only compared like
  for like.

Actor references are handles with the instance origin stripped and post ids
are the deterministic fixture ids, so the same `--seed` on another host —
for example the Nextcloud app — must produce the same document. `created_at`
is the wall-clock stamp of the run and is the only field allowed to differ.

`tests/SeedFixtureDigestTest.php` pins this contract: identical digests on
independent instances, idempotent re-runs and divergence across seeds.

## Comparing two hosts

1. Run the same command on both instances and keep both digest files.
2. Remove `created_at` from each and diff — any other difference is a real
   behavioural divergence to investigate.
3. Compare `bench-out` artifacts for read-path timings; they record the
   pinned Core reference, PHP version, database driver and dataset
   parameters, so numbers are only meaningful within the same provenance.

Digest comparison is adapter-neutral: it reads the semantic tables, not a
database dump, so SQLite and PostgreSQL runs of the same seed are directly
comparable.

The behavioural half of the contract — API reads and writes over a live
host, normalization, the `--expect` gate and failure artifacts — lives in
[parity-contract.md](parity-contract.md) (`bin/parity-contract.php`).

## CI coverage

`.github/workflows/parity-fixtures.yml` runs the server-side half on every
relevant change: it boots a disposable seeded instance, runs
`bin/parity-contract.php` twice and requires the second document to match
the first through `--expect` (the determinism gate), and uploads the graph
digest, benchmark artifact and contract document for inspection. Comparing
that document against a *second* host — a Nextcloud Social deployment or a
Core reference instance — still needs that host reachable from CI; until
then the cross-host diff is run manually per
[parity-contract.md](parity-contract.md).

Because fixture accounts sign in with the publicly known password
`Fixture!Passw0rd-<seed>`, `bin/seed-fixture.php` refuses to write to a
non-loopback `ALOHASOCIAL_INSTANCE_URL` unless `ALOHASOCIAL_FIXTURE_ALLOW=1`
is set explicitly for a disposable host.

## Limits

- The fixture exercises local content only; federation behaviour needs real
  peers.
- Bench numbers are single-host, single-process timings — useful for
  regression detection, not production SLOs.
- Digest equality proves the *seeded graph* matches; it does not prove API
  responses or UI rendering match — those need their own contract tests.
