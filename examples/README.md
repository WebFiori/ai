# Examples

Usage examples for the WebFiori AI library. Each example is self-contained in its own folder with a README explaining what it demonstrates and how to run it.

## Prerequisites

Install dependencies from the project root:

```bash
composer install
```

For Google/Gemini examples, see the [Google Cloud Setup Guide](GOOGLE_SETUP.md).

Set your API keys as environment variables:

```bash
export OPENAI_API_KEY="sk-..."
export GCP_PROJECT_ID="my-project"
export GCP_LOCATION="us-central1"
export GCP_ACCESS_TOKEN="ya29...."
```

## Examples

| # | Example | Description |
|---|---------|-------------|
| 01 | [Basic Chat](01-basic-chat/) | Simple chat completion with OpenAI |
| 02 | [Streaming](02-streaming/) | Real-time token-by-token streaming with a web UI |
| 03 | [Google (Gemini)](03-google/) | Chat with Google Gemini models |
| 04 | [Conversation](04-conversation/) | Multi-turn conversation with persistent history |
| 05 | [Embeddings](05-embeddings/) | Generate and compare text embeddings |
| 06 | [Image Generation](06-image-generation/) | Generate images from text prompts with a web UI |
| 07 | [Tool Calling](07-tool-calling/) | AI-invoked functions with a live demo |
| 08 | [Error Handling](08-error-handling/) | Error handling patterns and retry strategies |
| 09 | [Testing](09-testing/) | Using FakeHttpClient for unit testing |
| 10 | [Caching](10-caching/) | Response caching to reduce costs and latency |
| 11 | [Context Window](11-context-window/) | Token counting and context window management |
| 12 | [Health Checks](12-health-checks/) | Verify provider availability before sending requests |
| 13 | [Metrics](13-metrics/) | Emit structured metrics for monitoring (DataDog, Prometheus, etc.) |
| 14 | [PII Redaction](14-pii-redaction/) | Redact sensitive data from logs and metrics for GDPR/HIPAA compliance |
| 15 | [Audit Logging](15-audit-logging/) | Structured audit trail of all AI operations for compliance |
| 16 | [Multi-Modal](16-multi-modal/) | Images, documents, audio and video in chat messages |
| 17 | [Structured Output](17-structured-output/) | Force JSON responses with optional schema validation |
| 18 | [Status Events](18-status-events/) | Real-time progress tracking via SSE or callback |
| 19 | [RAG](19-rag/) | Retrieval-Augmented Generation — ingest documents, retrieve, and chat |
| 20 | [Provider Fallback](20-provider-fallback/) | Automatic failover across multiple providers for resilience |
| 21 | [Interactions API](21-interactions-api/) | gemini-3.5-flash+ with step-based responses, built-in thinking, and stateless multi-turn |
| 22 | [Model Aliases](22-model-aliases/) | Logical names ('fast', 'smart') that map to provider-specific model IDs |
| 23 | [Model Router](23-model-router/) | Intelligent routing across providers — rule-based, strategy-based, and tool-based |
| 24 | [Recording & Replay](24-recording-replay/) | Record real API responses once, replay in CI without API keys |
| 25 | [Agent Tool](25-agent-tool/) | Delegate tasks to specialist AI sub-agents as tools |
| 26 | [Agent Memory](26-agent-memory/) | Persistent learning via RAG-backed memory |
| 27 | [RAG Providers](27-rag-providers/) | Provider-agnostic RAG with local, Google, and Bedrock backends |
| 28 | [Profile Inheritance](28-profile-inheritance/) | JSON-based profile inheritance via `extends` with configurable merge strategies |
| 29 | [Context Usage](29-context-usage/) | Structured context window usage snapshot (used/max/remaining/percentage) for gauges and pre-send warnings |
| 30 | [Domain Boundaries](30-domain-boundaries/) | Guardrails that short-circuit off-topic requests before any provider call |
| 31 | [Mid-Loop Truncation](31-mid-loop-truncation/) | Keep context bounded during tool chains by re-applying the window strategy between tool iterations (pairing-safe) |
| 32 | [SQL Server Vector Store](32-sqlserver-vector-store/) | Store and query embedding vectors in Microsoft SQL Server via `SqlServerVectorStore` (synthetic vectors, no API key) |
| 33 | [Request Cancellation](33-cancellation/) | Abort in-flight requests with a `CancellationToken` — non-streaming, streaming (partial via `onCancel`), and tool-loop |
| 34 | [Streaming Tool Loop](34-streaming-tool-loop/) | Stream a response while the model calls tools; only the final answer streams, with optional synthesis on the iteration cap |
| 39 | [Multi-Agent Runs](39-multi-agent-runs/) | Delegate to agents with `AgentTool`: nested usage and cost, tagged status events, limits, final answers, per-request tools and run hooks (FakeHttpClient, no API key) |
| 40 | [Parameters a Model Refuses](40-refused-parameters/) | `UnsupportedParameterException`, `dropOptions` per model, `RETRY_WITHOUT_REFUSED_HINTS`, and streaming HTTP errors (FakeHttpClient, no API key) |
| 41 | [Suspend and Resume](41-suspend-resume/) | A tool asks the user a question: pause the tool loop, store a signed state, resume with the answer, confirm before acting, several questions, streaming (FakeHttpClient, no API key) |
| 42 | [A Time Budget for a Run](42-run-time-budget/) | `RUN_TIME_LIMIT`: skip new work and answer once the budget is spent, agents cut short, `RUN_TIME_SCOPE` across a pause, the hard stop with a cancellation token, and streaming (FakeHttpClient, no API key) |
