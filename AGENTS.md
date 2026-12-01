# manza-php

PHP SDK for the Manza API. It replays the cassettes that **manza-ruby**, the reference implementation, records and ships on each release; it never talks to a live API in tests. Same interactions, same assertions as every other SDK in the family.

## Stack

| Concern | Tool | Notes |
|---|---|---|
| Language | PHP ≥ 8.2 (`composer.json`) | CI runs a single version, 8.3 (`ci.yml`); there is no version matrix |
| HTTP | Guzzle ^7.8 | `Manza\Client::request()`; swap via the `httpClient` constructor argument |
| Test runner | PHPUnit ^11 | `phpunit.xml.dist`, `failOnRisky` + `failOnWarning` |
| Cassette replay (tests) | `tests/CassetteReplayHandler.php` + `symfony/yaml` | Guzzle handler reading manza-ruby's VCR YAML |
| Lint / format / typecheck | none configured | No php-cs-fixer, phpstan or psalm; `composer validate --strict` is the only static gate |
| Package registry | Packagist (`manza/manza-php`) | Reads git tags via the GitHub hook; no OIDC, no publish token |
| Release | `bin/release` | manza SDK release kit; repo-specific bits in `scripts/version` + `scripts/release-check` |

## Public API surface

```php
use Manza\Client;
use Manza\TransferAuthorization;
use Manza\Webhook;
use Manza\Exception\ApiException;
use Manza\Exception\PlanLimitReachedException;

$manza = new Client(apiKey: 'sk_live_...');   // or MANZA_API_KEY

$manza->entity->get();
$manza->accounts->list();                     // returns Manza\Page; ->next() for more
$manza->beneficiaries->create([...]);
$manza->beneficiaries->listExternalAccounts($beneficiaryId);
$manza->beneficiaries->getExternalAccount($beneficiaryId, $externalAccountId);
$manza->beneficiaries->createExternalAccount($beneficiaryId, [...]);
$manza->payeeTrustRequests->create([$externalAccountId]);
$manza->payeeTrustRequests->get($id);
$manza->payments->create([... 'client_reference' => 'po_1']);   // transferDrafts: deprecated alias (subclass), same paths
$manza->payments->get($id);                   // authorization: status, refusal_reason
$manza->transferAuthorizer->get();            // singular; kind not_found when none is enrolled
$manza->webhookDeliveries->list($endpointId, status: 'failed');   // get($id), retry($id); webhookEndpoints->retryFailed($id)
$manza->webhookListeners->create(events: []);  // beta; stream($listener) is a Generator of ListenerEvent / ListenerClosed; close($id)

// Webhooks: raw body + any header form ($_SERVER, PSR-7, Symfony); \InvalidArgumentException on failure
$event = Webhook::constructEvent($rawBody, $_SERVER, $secret);   // Webhook::verify(...): bool, Webhook::sign(...)

// Machine authorization (v2): sign from your own record, never from the server's signature_input_v2
$input = TransferAuthorization::signatureInput(paymentId: ..., nonce: ..., amount: ..., currencyCode: ..., accountId: ...,
    payee: TransferAuthorization::payeeFor(externalAccountId: ...), clientReference: ..., transferMethod: ...);
$signature = TransferAuthorization::sign($secret, $input);   // lowercase hex HMAC-SHA256
$manza->payments->authorize($draftId, $authorizationId, $signature);  // blank signature -> \InvalidArgumentException
$manza->payments->decline($draftId, $authorizationId, 'reason');      // reason optional

try { $manza->payments->create([...]); }
catch (PlanLimitReachedException $e) { $e->limitKind; $e->current; $e->max; }   // a 422 plan cap, kind validation
catch (ApiException $e) { if ($e->kind === 'conflict') { $e->paymentId; } }
```

Resources: `accounts`, `beneficiaries`, `checkoutSessions`, `customers`, `entity`, `invoices`, `payeeTrustRequests`, `paymentLinks`, `payments` (`transferDrafts` is its deprecated alias), `transferAuthorizer`, `webhookDeliveries`, `webhookEndpoints`, `webhookListeners` (beta; scope `webhook_listeners:write`). `Manza\WebhookEvents` and `Manza\Reversal` hold constants for open strings, never enums.

`examples/transfer_authorizer/` is a runnable authorizer (`php -S`), creator and preflight; its classes load through an `autoload-dev` entry and `.gitattributes` keeps it out of the package. Its tests live in `tests/Examples/`.

- `Manza\Page`: cursor-based pagination (`data`, `hasMore`, `nextCursor`, `next()`), hard cap of 100 per page (`Page::MAX_PER_PAGE`)
- Errors: **one** class, `Manza\Exception\ApiException`, discriminated by `$e->kind`, never by status code. Its two subclasses: `PlanLimitReachedException` (since 2.0), a 422 `type` `plan_limit_reached` of kind `validation` carrying `limitKind` (the API's `kind`, renamed because `$kind` is the discriminator), `current` and `max`; and `EntityRestrictedException` (since 2.1), a 403 `type` `entity_restricted` of kind `forbidden` (staff keep the entity read-only). Eight kinds; with `ConnectionException` and `ConfigurationException` that makes the family's ten error types, and the two subclasses add no new kinds (the other SDKs count them as their eleventh and twelfth error classes): `authentication` (401), `forbidden` (403), `not_found` (404), `validation` (400, 422), `conflict` (409, carries `paymentId`), `rate_limit` (429, carries `retryAfter`), `server` (5xx), `api` (anything else). Transport failures throw `ConnectionException`, bad configuration throws `ConfigurationException`.
- Snake-case wire format: responses are associative arrays with the API's keys, no typed models. **No auto-camelCasing.**

## How to work in this codebase

1. **Tests come first.** Every change to `src/` ships with a test. Cassette-replay tests are the contract; they enforce the same wire format across Ruby, TS, PHP and the rest.
2. **Use the SDK's primitives.** `Manza\Page`, `ApiException::$kind`, `Client::encodePath()` for URL construction, `Client::request()`/`listPage()` for HTTP, `FixtureIds::id()` in tests. Don't hand-roll Guzzle calls or string-interpolate paths.
3. **Snake-case stays.** Response keys are wire format. We don't camelCase them.
4. **Keep `composer validate --strict` and PHPUnit green.** There is no linter; match the surrounding style (`declare(strict_types=1)`, readonly properties, named arguments) and don't add suppressions.

## Critical rules

- **Never call a live Manza API** from tests, scripts or Claude sessions. Tests replay manza-ruby's cassettes only. Live staging calls create real transfers and approval requests for the team. Only manza-ruby records cassettes; a feature that needs a cassette that does not exist is a manza-ruby change first.
- **Cassette contract.**
  - Cassettes come from the manza-ruby release pinned in `scripts/fetch-cassettes.sh` (`v2.1.0`; `cassettes-vX.Y.Z.tar.gz`; bump the pin deliberately, `latest` resolves the newest tag); they land in `tests/fixtures/cassettes/` (git-ignored).
  - They are recorded against `https://ma.manza.dev`; the replay handler ignores the host.
  - Load one cassette per test: `payments/authorize` vs `authorize_same_key` (and `authorize_bad_signature`), and `create` vs `create_duplicate`, share method + URI, so loading both makes the first one win.
  - The four authorize cassettes match the body minus `signature` (`CassetteReplayHandler::clientIgnoringSignature()`).
  - Every other cassette matches method, path, query (key order ignored) and **semantic JSON body** (decoded, string keys sorted, list order kept; non-JSON bodies compare byte for byte).
  - Cassette responses carry no `Content-Length`; the handler synthesises a response with only `Content-Type`.
  - `tests/FixtureIds.php` must stay identical to manza-ruby's `spec/support/fixture_ids.rb` (same env var names, same placeholders).
  - The listen stream (server-sent events) has no cassette: `tests/WebhookListenerStreamTest.php` runs it against `tests/Support/SseStubServer.php`, a child PHP process on a local socket. It must keep proving that an absolute `stream_url` on another host sends the key only to the client's base URL.
- **Hosts.** Default `https://ma.manza.finance` (Morocco), South Africa `https://za.manza.finance`, staging and cassettes `https://ma.manza.dev`. Env vars are `MANZA_API_KEY`, `MANZA_BASE_URL`, `MANZA_API_VERSION`; the `ZAZU_*` names are read as a deprecated fallback (one-time `E_USER_DEPRECATED` warning) in 1.x and 2.0. Fixture env vars are `MANZA_FIXTURE_*` with no fallback.
- **Public API breaks are deliberate.** A break is named in `CHANGELOG.md` and released as a major version, never slipped into a minor.
- **The error model is shared across the SDK family.** Adding an error kind means coordinating manza-ruby and manza-ts at minimum; `conflict` is one of the eight `ApiException::$kind` values and carries `paymentId` for 409 responses.
- **Signer.** `TransferAuthorization` builds the v2 input only (`manza.transfer-authorization.v2|…|client_reference|transfer_method`) and must keep reproducing the three fixed vectors in `tests/TransferAuthorizationTest.php` (mirrors manza-ruby's `spec/manza/transfer_authorization_spec.rb`). Never sign the server's `signature_input_v2` blindly: build it from your own record of the draft. Clients pinned to `Manza-Version: 2026-03-27` are verified v1 and stay on 1.x.
- **Release.** `bin/release` is byte-identical across the SDK repos and never edited in place. Repo-specific logic lives in `scripts/version` (reads/writes `Client::VERSION`) and `scripts/release-check` (fetch cassettes, composer validate, install, phpunit). `release.yml` fails the release unless the tag equals `Client::VERSION`. Packagist has no trusted publishing and this repo holds no secret: the package syncs from GitHub tags, so the Packagist repository URL must point at `getmanza/manza-php`. Verify it at https://packagist.org/packages/manza/manza-php if versions stop appearing.
- **The repo moved from `getzazu` to `getmanza`, and from `zazu-php` to `manza-php`.** Remotes and URLs must say `getmanza/manza-php`; the Packagist package is `manza/manza-php` (the old `getzazu/zazu-php` is abandoned in favour of it). The old `Zazu\` namespace is gone; only the `ZAZU_*` env fallback remains.
- **Snake-case wire format.** API request/response bodies use snake_case. Don't transform them.
- **Never escape backticks in PR bodies.** With `<<'EOF'` (single-quoted heredoc) the shell passes everything through verbatim. See "PR descriptions" below.

## PR descriptions

Write PR description bodies in plain Markdown. **Do not escape backticks** with `` \` `` — GitHub renders `` \` `` literally as a backslash followed by a backtick, producing output like `` \`Manza\Page\` `` instead of the monospace `Manza\Page` the reader expects.

The usual cause is writing the description inside a bash heredoc (`gh pr create --body "$(cat <<'EOF' ... EOF)"`) and then reflexively escaping every backtick because of shell-quoting muscle memory. With `<<'EOF'` (single-quoted delimiter) the shell does NOT interpret anything inside the heredoc — backticks, dollars, and backslashes all pass through verbatim. So write them exactly as you want them rendered:

```bash
# Good — renders as `Manza\Page` in monospace
gh pr create --body "$(cat <<'EOF'
Uses the `Manza\Page` helper.
EOF
)"

# Bad — renders as \`Manza\Page\` literally in the PR body
gh pr create --body "$(cat <<'EOF'
Uses the \`Manza\Page\` helper.
EOF
)"
```

Same rule for code blocks — write triple-backticks unescaped. The single-quoted heredoc delimiter is doing all the shell-escaping work. If you find yourself typing `` \` `` inside a PR body, stop and remove the backslash.

## Striving for excellence

These are the Karpathy guidelines we apply on every change. They reduce common LLM coding mistakes.

### 1. Think before coding

Don't assume. Don't hide confusion. Surface tradeoffs.

- State your assumptions explicitly. If uncertain, ask.
- If multiple interpretations exist, present them — don't pick silently.
- If a simpler approach exists, say so. Push back when warranted.
- If something is unclear, stop. Name what's confusing. Ask.

### 2. Simplicity first

Minimum code that solves the problem. Nothing speculative.

- No features beyond what was asked.
- No abstractions for single-use code.
- No "flexibility" or "configurability" that wasn't requested.
- No error handling for impossible scenarios.
- If you write 200 lines and it could be 50, rewrite it.

Senior engineer test: would they call this overcomplicated?

### 3. Surgical changes

Touch only what you must. Clean up only your own mess.

- Don't "improve" adjacent code, comments, or formatting.
- Don't refactor things that aren't broken.
- Match existing style, even if you'd do it differently.
- If you notice unrelated dead code, mention it — don't delete it.
- Remove imports/variables/methods that *your* changes orphaned. Don't remove pre-existing dead code unless asked.

### 4. Goal-driven execution

Define success criteria. Loop until verified.

- "Add validation" → "Write tests for invalid inputs, then make them pass"
- "Fix the bug" → "Write a test that reproduces it, then make it pass"
- "Refactor X" → "Ensure tests pass before and after"

For multi-step tasks, state a brief plan with verification at each step.

## Development workflow

Commands are the ones in `.github/workflows/ci.yml`. CI uses PHP 8.3; local PHP may be newer (the last full run here was on 8.5.11, green).

```bash
# One-time setup
scripts/fetch-cassettes.sh        # the pinned manza-ruby release (v2.1.0); or scripts/fetch-cassettes.sh v1.2.0
composer install --no-interaction --prefer-dist

# Daily loop
vendor/bin/phpunit tests/ResourcesTest.php   # while iterating
vendor/bin/phpunit                           # full suite
composer validate --strict                   # the only static check CI runs

# Release (after PR merge, from a clean, up-to-date main)
bin/release list        # last releases + what patch/minor/major would give
bin/release --dry-run   # version + changes since the last tag, publishes nothing
bin/release minor       # or patch (default), major, an explicit 0.4.0; --force re-creates
# → bumps Client::VERSION, runs scripts/release-check, pushes main, publishes the GH release
# → release.yml fails the release when the tag does not match Client::VERSION
# → Packagist picks the tag up via its GitHub hook
```

## Workflow

- **Verify:** `composer validate --strict` · `composer install --no-interaction --prefer-dist` · `vendor/bin/phpunit` (no linter, formatter or typechecker; `scripts/fetch-cassettes.sh` first when `tests/fixtures/cassettes/` is missing)
- **Specs:** fast loop `vendor/bin/phpunit tests/<File>Test.php`; full suite `vendor/bin/phpunit` (replay: no network); two worktrees at once: yes, each fetches its own cassettes
- **CI:** required none; job `test` (`ci.yml`, PHP 8.3), check `cubic · AI code reviewer`; full suite on the PR; failure report none
- **Review bot:** cubic; push back, citing this file, on mocks instead of cassettes, camelCased wire keys, speculative abstractions
- **Merge:** squash — `gh pr merge <PR> --squash --delete-branch`; fallback after the gate: `--admin` for the required approving review
- **PR contract:** `## Summary` (`Closes #N`), `## Fable validation` (verdict, Not verified), `## Test plan`; backticks unescaped; labels none; screenshots none
- **Conflicts:** `CHANGELOG.md` — both sides under `## [Unreleased]`, main's first; `src/Client.php` `VERSION` — main's; `bin/release`, `release.yml` outside its `test` job — main's (release kit); cassettes are fetched, never committed
- **Worktree setup:** `scripts/fetch-cassettes.sh` · `composer install --no-interaction --prefer-dist` (`composer.lock` is gitignored); undo none
- **Release:** `bin/release [patch|minor|major|X.Y.Z]` from a clean, current main → `release.yml`; changelog `CHANGELOG.md`, `[Unreleased]` headed `## [X.Y.Z]` by hand; lockfiles none
- **Main health:** `gh run list --workflow ci.yml --branch main --event push --limit 1 --json conclusion,headSha`
- **Upstream:** libraries we own `getmanza/*`, `zoolutions/*` (release kit); scrub none

## Agent commands

Plugin (`.claude/settings.json`): `/flow:lfg`, `/flow:plan`, `/flow:follow-through`, `/flow:finish-prs`,
`/flow:github-review-pr` (`-failures`, `-comments`; cubic's threads included), `/flow:review-pr`,
`/flow:tdd`, `/flow:debug-flaky`, the `flow:fable-validator` agent. No local commands.

**Models.** Sessions run on `opus` with `fable` as the advisor (`.claude/settings.json`); consult it
before choosing an approach, a public API, a dependency, anything irreversible, and when a failure
repeats. Every spawned agent names its `model:`; one that does not runs on `sonnet`
(`CLAUDE_CODE_SUBAGENT_MODEL`), never on the session's model.

## Cross-SDK contract

`manza-ruby` is the reference implementation:

- Records cassettes against `https://ma.manza.dev`
- Ships them as a release tarball (`cassettes-vX.Y.Z.tar.gz`) on each version
- All other SDKs (`manza-ts`, `manza-python`, `manza-go`, this one, `manza-crystal`, `manza-elixir`, `manza-rust`) replay these cassettes in their own test harness

If the contract breaks (e.g., a new request shape), it's a coordinated change across at least two repos: manza-ruby and manza-php (and manza-ts).

## Repository links

- Ruby SDK (reference): https://github.com/getmanza/manza-ruby
- TypeScript SDK: https://github.com/getmanza/manza-ts
- This repo: https://github.com/getmanza/manza-php
- Packagist: https://packagist.org/packages/manza/manza-php
