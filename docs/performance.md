# Performance

What SortCapy adds to a request that classifies something in real time, and how fast bulk jobs go through large volumes. Measured on 2026-11-10 with `tools/perf.php`, on the wp-env test site.

## Setup

- **Machine.** AMD Ryzen 7 9700X (16 threads), 15 GB of RAM, WSL 2 (Ubuntu 24.04).
- **Software.** Docker with wp-env 12: WordPress 7.1.4, PHP 8.3, MariaDB, no persistent object cache.
- **Plugins.** The test site runs every plugin the Sources support at once: WooCommerce, BuddyPress, bbPress, six form plugins, ACF and MCP Adapter. A WP-CLI process starts at about **200 MB**, before SortCapy does anything.
- **Provider.** The E2E mock (`tests/e2e/fixtures/sortcapy-e2e-jev-mock.php`) answers every Jev request at once, so nothing leaves the machine. `tools/perf.php` adds a delay before it answers (the "latency" below), and answers a cURL timeout when the delay is longer than the request's own timeout.
- **Real provider.** A short real run used Cloudflare from the development site (50 calls, see below).

```bash
# Test site; `mock=1` stores the mock's test key when the site has none.
W="npx wp-env --config=.wp-env.test.json run cli wp eval-file wp-content/plugins/sortcapy/tools/perf.php"
$W realtime n=100 latency=0,300,1000,4000 mock=1
$W seed comments=10000 posts=2000
$W bulk source=comments status=pending per_request=10 latency=500 mock=1
$W bulk source=posts status=publish per_request=1 latency=500 max_minutes=3 mock=1
$W bulk source=posts status=publish per_request=10 latency=500 mock=1
$W clean   # deletes what the commands above created and puts the settings back
```

## Real time: a visitor posts a comment

Each run posts 100 comments through `wp_new_comment()`, as a visitor, with the Comments Source off, then on. One comment in five is spam. The times cover the whole of `wp_new_comment()`, WordPress' own work included.

| Comments Source | Provider latency | Mean | p50 | p95 | SQL queries per comment | Outcome |
| --- | --- | --- | --- | --- | --- | --- |
| off | n/a | 31 ms | 31 ms | 37 ms | 11 | all held for moderation (WordPress' default) |
| on | 0 ms | 29 ms | 32 ms | 35 ms | 50 | 80 approved, 20 spam |
| on | 300 ms | 318 ms | 338 ms | 347 ms | 50 | same |
| on | 1,000 ms | 1,013 ms | 1,040 ms | 1,058 ms | 50 | same |
| on | 4,000 ms (beyond the timeout) | see below | | | 29 | all held, classified again later |

- **SortCapy itself adds no measurable time.** The 39 extra queries are the settings, the decision row, the meta mirror and the statistics. Spam is even faster than a published comment: WordPress sends no notification for it.
- **The provider sets the wait.** It is its latency plus about 10 to 40 ms.
- **A provider that never answers.** The real-time call has a 2.5 s timeout and a 3 s budget.
  - The first comment waits **2.56 s**: one attempt, no retry, since less than 0.5 s would be left.
  - The failure opens the circuit breaker, so the next 99 comments wait **17 to 20 ms** and stay pending. They are classified again in the background once the provider is back.
  - Before these measures, a retry got a full 2.5 s of its own, and the first comment waited **5.4 s**. The retry now gets only what is left of the budget.

### With a real provider

25 calls from the development site to Cloudflare Workers AI, with the model Clef Flash, from France:

| | Mean | p50 | p95 | Max |
| --- | --- | --- | --- | --- |
| Comment posted, Source on | 255 ms | 199 ms | 343 ms | 1,302 ms |

The decisions came back as 14 approved, 5 spam and 6 suggestions left for a human (below the automatic threshold). With Jev on Cloudflare, the account used answered `402 payment_required`, in 1.0 to 2.1 s: those comments were held, as on any provider error.

## The WordPress AI connector

With AI Provider for OpenAI, checking whether a connector can generate text (`is_supported_for_text_generation()`) calls `GET https://api.openai.com/v1/models`. Neither the AI Client nor the provider plugin caches the answer.

Before these measures, every request that classified through the connector made that call. The answer is now kept in a transient: 10 minutes when a connector is available, 1 minute when none is. The transient is emptied when a `connectors_…` option or a plugin changes.

| | HTTP calls to check the connector |
| --- | --- |
| Before, every request | 1 |
| After, first request | 1 |
| After, the next requests | 0 (0.5 to 1.2 ms) |

## Bulk jobs: 10,000 comments and 2,000 posts

- **How each batch ran.** A batch is what one Action Scheduler action does: up to 50 objects, a 15 s budget. Here the batches ran one after the other in one process, as `wp action-scheduler run` does.
- **Provider latency.** 500 ms for every request.
- **Pause and resume.** Each job was paused once after its first batch. A run while paused handled 0 objects, and the job then resumed.

| Source | Objects | Per request | Requests | Duration | Throughput | Batch (p50 / p95) | SQL queries per batch |
| --- | --- | --- | --- | --- | --- | --- | --- |
| Comments (pending) | 10,200 | 10 | 1,020 | 13 min 55 s | 733 / min | 4.2 s / 4.4 s | 2,474 |
| Posts (published), sample of 3 min | 363 | 1 | 363 | 3 min 2 s | 119 / min | 15.2 s / 15.5 s | 498 |
| Posts (published), the rest | 1,792 | 10 | 180 | 1 min 50 s | 981 / min | 3.1 s / 3.2 s | 1,005 |

- **Requests decide the duration.** Ten posts per request goes 8 times faster than one per request, for the same latency. One post per request fills the 15 s budget of a batch with about 30 posts.
- **Each comment costs about 49 queries.** It covers the read, the decision, the meta mirror and the status change. Each post costs about 20.
- **Memory stays flat with Action Scheduler.**
  - Run back to back in one process, peak memory grew from 200 MB to 283 MB over the 205 batches of the comments job. That is WordPress' in-memory object cache keeping every comment it has read.
  - `wp action-scheduler run` empties that cache every 50 actions (`ActionScheduler_DataController::free_memory()`). Measured on 2,000 comments (41 batches), the peak was 218 MB without it and **206 MB** with it (`flush=1`).
  - A batch run by WP-Cron is a request of its own anyway.

## What is not measured here

- A persistent object cache (Redis, Memcached), which would save part of the reads.
- Several bulk jobs at once on different Sources: their batches share the Action Scheduler queue.
- Real provider latency for Jev: the TypeSafe, OpenRouter and Vercel endpoints were not called, and the Cloudflare account used could not run it.
