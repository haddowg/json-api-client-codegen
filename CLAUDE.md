# CLAUDE.md — executor playbook (json-api-client-codegen)

`haddowg/json-api-client-codegen` is the **dev-only CLI** that reads a JSON:API service's
OpenAPI 3.1 document and emits a typed PHP client for it. The generated code depends on
[`haddowg/json-api-client`](https://github.com/haddowg/json-api-client) at runtime; this package
is never installed in production, which is why it is a separate repo rather than a namespace
inside the runtime. It mirrors the split of `@haddowg/json-api-client` and
`@haddowg/json-api-codegen` on the TypeScript side.

## Where the design lives

The runtime repo is the authority on **what** gets generated: its `docs/` site describes the
emitted surface page by page, `docs/server-prerequisites.md` what it needs from the server,
`docs/json-api-ts-consistency.md` where it deliberately differs from the TypeScript client, and its
`docs/adr/` why. Its `examples/music-catalog` is this codegen's output for the music catalog,
committed and run end to end, so regenerate it there when the output moves. This repo's `docs/`
site (MkDocs, deployed to Pages by `docs.yml`) covers using the CLI and how the codegen reads the
document, `docs/adr/` its decisions, and `CONTEXT.md` its terms (linking core's and the runtime's
glossaries).

Read the runtime's docs before changing an emitter. Several of its decisions rule out designs that look
obviously correct, and each was verified against PHPStan level 9 rather than reasoned about.

## Gates (all green before anything lands)

```bash
npm install                              # the pinned server documents (needs a GitHub Packages token)
composer test                            # PHPUnit
vendor/bin/phpstan --memory-limit=1G     # PHPStan level 9
composer cs-check                        # PHP-CS-Fixer, PER-CS 2.0
composer phpstan-generated               # the generated output at level 9 (CI runs it on 8.4)
```

CI enforces all of them across PHP 8.3 / 8.4 / 8.5 x lowest/highest.

**The server documents are pinned, not committed.** The music catalog and core's contract
witness come from `@haddowg/json-api-symfony-specs` and `@haddowg/json-api-witness`, pinned to
exact versions in `package.json`. A server pull request's `0.0.0-pr.<n>.<sha>` may be pinned to
test against it, but `.github/scripts/check-pins` fails it on `main` and on a release pull
request. Hand-built documents stay in `tests/fixtures`.

**Emitter changes are proven by the generated-output diff, not by unit assertions on strings.**
Nothing commits the generated output (`build/generated-output`, written by `composer
generate-output`). CI generates it on a pull request's base and head and posts the diff, failing
until the `generated-output` label acknowledges it. **Read that diff**: it is the change in what
the codegen understood, and the label is the review (ADR 0015). The suite still proves that
generation is byte-for-byte deterministic, and the behaviour tests run the freshly generated code.

The generated output must itself pass PHPStan level 9. An emitter whose output only type-checks
by accident is a broken emitter.

## Conventions

- **Namespace** `haddowg\JsonApiCodegen\`; PHP `^8.3`. Binary at `bin/json-api-client-codegen`.
- **Conventional Commits** for every commit and PR title. PRs are squash-merged and
  release-please drives versioning, so a non-conforming title breaks the release. PR
  descriptions read as external-contributor prose. Follow `~/.claude/references/commits.md` and
  `~/.claude/references/pull-requests.md`. Rebase with `--force-with-lease`.
- Record architecture decisions as ADRs under `docs/adr/`, following [`docs/adr/ADR-FORMAT.md`](docs/adr/ADR-FORMAT.md).

## What this codegen assumes

**It targets documents emitted by `haddowg/json-api`.** There is deliberately no detection
layer, no structural fingerprinting, and no degraded generic mode: a second, permanently
less-tested code path was judged not worth it for a nice-to-have.

The document is read through a **typed reader**, never raw array access, so a missing structure
surfaces as `expected components.schemas.AlbumsResource.properties.type.const` rather than a
`TypeError` deep in an emitter. That is a consequence of how the reader is written, not a
detection feature, and it is the only reason a non-haddowg document fails legibly.

**Version compatibility** is a single monotonic integer, `info.x-generator.contract`, bumped by
the projector whenever the emitted structure changes. This codegen declares a supported
`[min, max]`: above `max` it warns that newer capabilities exist and were not generated, below
`min` it errors. The dangerous failure is silent under-generation against a newer server, and
this is the only thing that catches it. A feature-token list was rejected: it names what
changed, at the cost of two hand-maintained lists that must agree.

The supported range is `ContractCompatibility::MINIMUM` to `MAXIMUM`, currently `[24, 26]`.
Raise `MAXIMUM` only in the change that teaches the descriptor to read whatever the next contract
adds, and record a hard-to-reverse reading decision as an ADR. **Don't record contract history**
here, in the README, in docs or in a docblock ("contract 12 added…", "from contract 14…"):
describe what the descriptor reads now. The server's changelog says what each release added, and
the ADRs say why the descriptor reads it the way it does.

**Pagination warns rather than errors.** An unknown strategy, an unstamped member set outside the
canonical names, or an unstamped menu generates the endpoint unpaginated and reports a warning
through `Generator::warnings()`. This is the one deliberate exception to "unreadable is an error"
(ADR 0001), and it matches the TypeScript codegen.

## Emitter discipline

- **Output is one file per resource type plus a generated class map, committed to the consuming
  repo.** Files are named `resource-<type>.php` (a hyphen no class name can contain, so nothing
  collides on a case-insensitive filesystem), alongside `enums.php`, `errors.php`, `client.php`
  and the `autoload.php` map the consumer registers through `autoload.files`. The music-catalog
  document's default server is about 240 classes in 19 files. Emission is sorted and stable
  so a regeneration diff contains only genuinely changed types. See ADR 0004 in the runtime repo,
  and its `tests/Generated/MusicCatalog` artefact for the exact shape.
- **Every catalogued error code is emitted, core's included.** The runtime ships no code classes
  (runtime ADR 0021), so `errors.php` holds a class per code, a value class per declared `meta`
  (narrowed through the same `ReadModelEmitter::valueClass()` an attribute branch uses), and the
  `<Client>ErrorCodes::MAP` the runtime dispatches on.
- **Generate exactly what the contract permits.** An absent capability is an absent method, not
  a runtime guard. This is the rule the whole design rests on, and it means an emitter bug
  produces a wrong API surface rather than a wrong value.
- **Collision detection is required** where generated names meet user-chosen ones: the
  `create`/`update` static factories against attributes of those names, and filter methods that
  normalise to the same name (`artist.name` and `artistName` both give `whereArtistName`). Warn
  at build time and route the colliding member through a fallback.
- Reserved accessors take a **leading underscore**, which JSON:API guarantees can never begin a
  member name. See ADR 0002 in the runtime repo.
- **A document string reaches generated PHP through one helper per position**: `Php::string()`
  for a literal, `Php::docblock()`/`Php::comment()` (or `Php::docString()`/`Php::docKey()` for a
  literal type or shape key) inside a docblock, and `Identifier` before it becomes a name. Never
  escape at the call site.

## Names in docs, tests and fixtures

These packages are public. Write new docs, tests and fixtures in the music catalog's domain or
another neutral one. Never copy names or shapes from a real application you have seen in a bug
report or in its code: its entities, types, fields or routes. Some older docs and tests use an
advertising vocabulary (agencies, advertisers, publishers, user companies). Leave those as they
are, but don't add to them.

## Working with the siblings

`../json-api-client` is where the generated code's runtime lives, so a change to an emitted
shape lands in both repos together. `../json-api` and its adapters emit the documents this
reads; a structure this codegen needs but cannot find is usually a projector gap, and
`../json-api-client/docs/server-prerequisites.md` lists the outstanding ones. `../json-api-ts` is the other codegen: its descriptor
model is worth reading before inventing a new one, and any divergence is either deliberate and
recorded or an issue to raise there.
