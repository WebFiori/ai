# Development Guide

This document describes the development workflow and conventions used in this repository.

It adds the rules of this repository to the organization-wide guide in WebFiori/.github: [AI_ONBOARDING.md](https://github.com/WebFiori/.github/blob/main/AI_ONBOARDING.md), which describes how to take an issue from the issue list to a merged pull request (branching from `dev`, clarifying, ADRs, tests, coverage, commits, the pull request and its checklist). Follow both. Where this document is more specific, for example on examples or live tests, it applies.

When you find a bug that the current issue is not about, open a separate issue for it as that guide describes (step 9), instead of fixing it on the same branch.

## Workflow

Every feature follows this pattern:

### 1. Plan

Before writing any code, clarify the design with the team. Key questions to answer:

- What problem does this solve?
- What are the edge cases?
- Where does it integrate with existing code?
- Does it need a new interface or can it extend an existing one?
- Does it follow the zero-dependency principle?

### 2. ADR

Significant architectural decisions get an ADR in [WebFiori/docs](https://github.com/WebFiori/docs/tree/main/adr).

Create the ADR **before** implementation. Use the template at `adr/0000-template.md` in that repo.

ADRs should document:
- **Context** — why this decision was needed
- **Decision** — what was decided, with code examples
- **Alternatives Considered** — what was rejected and why
- **Consequences** — what becomes easier or harder

### 3. Feature Branch

Work on a branch made from an up-to-date `dev`. Pull requests target `dev`, and `main` only receives releases.

```bash
git fetch origin
git checkout dev && git merge --ff-only origin/dev   # bring dev up to date
git merge --no-edit origin/main                      # bring in release commits (changelog, version)
git push origin dev                                  # only if dev is now ahead of origin/dev
git checkout -b feat/<issue-number>-<short-name> dev
```

- Use `feat/` for features and `fix/` for bug fixes.
- Never commit directly to `dev` or `main`, and never force push them.

### 4. Implementation

- Follow existing code style and conventions
- Match the patterns used by existing classes (interfaces, traits, DTOs)
- Zero external dependencies — no new `require` entries in `composer.json`
- Add `use` statements alphabetically in imports

### 5. Tests

Tests are **not optional**. Every feature or fix must have:

- Unit tests for all new classes
- Integration tests through the provider layer using `FakeHttpClient`
- Tests for both `chat()` and `streamChat()` when the change touches a path both have
- Edge case coverage (empty input, null values, error paths)
- A `verify.php` script in `examples/` that runs end-to-end without a real API key (see step 6)

For a bug fix, write the test first and run it to see it fail for the reason in the issue.

**Tests must check the logic, not only pass.** Assert the values the code computes and what it passes on, cover both sides of every condition, and prove the tests can fail: change the code on purpose in a few places (flip a condition, change a constant, remove a call) and check that a test fails each time. Restore the code afterwards.

**Coverage of new and changed code must be 100%.** Every new or changed statement must be executed by a test. Untouched existing code is not the target.

```bash
composer test            # the full suite
composer test-coverage   # the suite plus clover.xml; needs pcov or Xdebug
```

If the local PHP has no coverage driver, use a container with pcov:

```bash
docker build -t wf-ai-cov - <<'DOCKER'
FROM php:8.4-cli
RUN pecl install pcov && docker-php-ext-enable pcov
DOCKER
docker run --rm -v "$PWD":/app -w /app wf-ai-cov php vendor/bin/phpunit -c tests/phpunit.xml --coverage-clover clover.xml
```

Then compare `clover.xml` with `git diff -U0 origin/dev` and make sure no new or changed line has a count of 0.

Known failures that are not caused by your change:

- `Http/CurlMultiCancellationTest` needs a local HTTP test server and fails with "Couldn't connect to server" without one.
- `RecordingReplayTest::testFixtureCatalogSaveThrowsOnWriteFailure` fails when the tests run as root (for example in a Docker container), because the write it expects to fail succeeds.

Compare with a run on `dev` before treating a failure as your own.

### 6. Example

Every feature gets an entry under `examples/`:

- `examples/NN-feature-name/verify.php` — runnable verification using `FakeHttpClient`
- `examples/NN-feature-name/README.md` — explains usage, options, and edge cases
- Update `examples/README.md` to add the new entry to the table

`NN` is the next free number. Run every example with:

```bash
composer verify-examples
```

### 7. Live Tests

`live/` holds scripts that call the real provider APIs. They are not part of `composer test` and cost money, so run them when a change touches a provider, a request format, or behavior that `FakeHttpClient` cannot show (caching, streaming, cancellation timing).

**Credentials.** Keys live in `keys/`, which is ignored by git. Never commit keys or paste them into code, tests or logs. `keys/env.sh` exports the variables the scripts read:

| Variable | Used for |
|----------|----------|
| `OPENAI_API_KEY`, `OPENAI_MODEL` | OpenAI |
| `ANTHROPIC_API_KEY`, `ANTHROPIC_MODEL` | Anthropic |
| `BEDROCK_API_KEY`, or `AWS_ACCESS_KEY_ID` and `AWS_SECRET_ACCESS_KEY`; `AWS_REGION`, `BEDROCK_MODEL` | Bedrock |
| `GCP_KEY_PATH`, `GCP_PROJECT_ID`, `GCP_LOCATION`, `GEMINI_2_MODEL`, `GEMINI_3_MODEL`, `GEMINI_4_MODEL` | Google (Vertex AI) |

**Running.**

```bash
source keys/env.sh && composer live              # every suite
source keys/env.sh && composer live -- bedrock   # one suite
source keys/env.sh && php live/18-cached-tokens.php
```

`live/run.php` lists the suites. Run it without a known suite name to print them.

**Adding a live test.**

- Create `live/NN-feature-name.php` with the next free number. Start with a docblock that names the feature, the ADR or issue, and the usage line, then `require_once __DIR__.'/helpers.php';`.
- Use the client builders in `live/helpers.php` (`gemini2Client()`, `openaiClient()`, `anthropicClient()`, `bedrockClient()` and the others), so credentials and models come from the environment.
- Wrap each check in `run('label', function () { ... })`. Return `false` or throw to fail. Group checks with `section()`.
- Behavior a provider does not guarantee (a cache hit, for example) should print a warning and pass, not fail.
- Register the script in the `$suites` array of `live/run.php`.
- Keep the requests small, so a full run stays cheap.

### 8. Code Style

```bash
composer check-cs   # report problems
composer fix-cs     # fix them
```

The installed php-cs-fixer dependencies need PHP 8.4. On an older PHP, run it in a container:

```bash
docker run --rm -v "$PWD":/app -w /app php:8.4-cli php vendor/bin/php-cs-fixer fix --config=php_cs.php.dist <files>
```

Apply the fixer to the files you added and to the code you changed. Some existing files are already flagged (mostly for method ordering). Do not reformat code you did not touch, so the diff stays reviewable.

### 9. Docs

- Update docblocks of every public class and method you add or change.
- User docs live in [WebFiori/docs](https://github.com/WebFiori/docs) as `ai-*.md` pages. Update the pages that describe the behavior you changed. A new page also needs an entry in the AI list of `index.md`.
- Describe breaking changes and how to migrate.
- Keep the ADR from step 2 in line with what was built. Amend it when the implementation differs from the design.

### 10. Commit

Use [Conventional Commits](https://www.conventionalcommits.org/):

```
feat(scope): short description

- Bullet points for key changes
- Keep it factual and specific

Closes #issue-number
```

Common scopes: `agents`, `anthropic`, `audit`, `bedrock`, `cache`, `cancellation`, `context`, `fallback`, `google`, `http`, `metrics`, `openai`, `redaction`, `resilience`, `run`, `status`, `streaming`, `tools`, `usage`

- Use `Closes #n` or `Fixes #n` for the issue the commit resolves, and `Refs #n` for an issue it only works toward.
- Stage only the files that belong to the change.
- A large feature may be several commits on one branch, one per step.

### 11. Pull Request

```bash
git push -u origin feat/<issue-number>-<short-name>
gh pr create --base dev --title "feat(scope): description" --body-file pr.md
```

Fill in the [pull request template](https://github.com/WebFiori/.github/blob/main/pull-request-template.md) from WebFiori/.github. The description must include:
- Summary of changes
- How to test / verify, including what was not verified
- Breaking changes (if any)
- The checklist, with every item done before it is ticked
- `Closes #issue-number`

---

## Code Conventions

### Zero Dependencies

The library has no runtime dependencies beyond PHP's built-in extensions (`curl`, `json`). Do not add any.

If you need functionality that would typically require a library, implement a minimal version inline or design an interface that developers can implement with their preferred library.

### Interface-First Design

New capabilities should be defined as interfaces first:

- `CacheInterface` — pluggable cache backends
- `HttpClientInterface` — pluggable HTTP transport
- `ConversationStorageInterface` — pluggable conversation storage
- `ContextWindowStrategyInterface` — pluggable truncation strategies

This lets developers swap implementations without changing their code.

### Decorator Pattern for HTTP

HTTP middleware (retry, rate limiting) wraps the `HttpClientInterface` via the decorator pattern. New HTTP-level concerns should follow this pattern rather than adding logic to `AbstractClient`.

### Trait Pattern for Cross-Cutting Concerns

Observability features (logging, metrics, audit, redaction) are implemented as traits mixed into `AbstractClient`:

- `LoggerTrait` — logging via callback
- `MetricsTrait` — metrics events via callback
- `AuditTrait` — structured audit entries via callback

New observability features should follow this pattern.

### Provider Implementation

All providers extend `AbstractClient` and implement the abstract methods:

| Method | Purpose |
|--------|---------|
| `buildChatRequest()` | Build HTTP request for chat |
| `buildStreamChatRequest()` | Build HTTP request for streaming chat |
| `buildEmbedRequest()` | Build HTTP request for embeddings |
| `buildImageRequest()` | Build HTTP request for image generation |
| `parseChatResponse()` | Parse HTTP response into ChatResponse |
| `parseEmbedResponse()` | Parse HTTP response into EmbeddingResponse |
| `parseImageResponse()` | Parse HTTP response into ImageResponse |
| `handleErrorResponse()` | Map HTTP errors to typed exceptions |
| `healthCheck()` | Verify provider availability |

### Response DTOs

Response DTOs (`ChatResponse`, `EmbeddingResponse`, `ImageResponse`) are immutable value objects. New fields should be added as optional constructor parameters with `null` default to preserve backward compatibility.

---

## Testing Conventions

### FakeHttpClient

Use `FakeHttpClient` to test provider behavior without real API calls:

```php
$fakeHttp = new FakeHttpClient();
$fakeHttp->addResponse(new HttpResponse(200, [], json_encode([...])));
$provider->setHttpClient($fakeHttp);
```

### verify.php

Every feature has a `verify.php` that:
1. Uses `FakeHttpClient` (no API key needed)
2. Runs assertions with clear ✅/❌ output
3. Demonstrates all key scenarios from the README

### Test Structure

Tests live in `tests/WebFiori/Tests/Ai/`. Add tests to the existing class that covers the feature. Larger areas have their own folder:

- `Run/` — run context, nested agent runs, events, limits, final results
- `Tool/` — tools, `AgentTool`, agent profiles and memory
- `Streaming/` — the streaming tool loop
- `Cancellation/` — cancellation
- `Context/` — context window strategies
- single files such as `CacheTest.php`, `MetricsTest.php`, `ToolCallingTest.php` for the rest

Create a new class only when no existing one fits.

Each test class covers:
1. The feature's own classes (unit tests)
2. Integration with the provider (`OpenAIClient` + `FakeHttpClient`)

---

## Architecture Decision Records

ADRs live in [WebFiori/docs/adr](https://github.com/WebFiori/docs/tree/main/adr). The [index](https://github.com/WebFiori/docs/blob/main/adr/README.md) lists all of them with their status. AI ADRs have titles that start with "AI:". Read the ones for the area you change before starting.

When you write a new ADR, take the next free number from the files in `adr/`, not from the index alone: some numbers were used twice.
