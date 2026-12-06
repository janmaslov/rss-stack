# Project brief: self-hosted RSS curation

## Goal
Manage feeds in FreshRSS and read a tailored, full-text news feed in NetNewsWire or another reader. Routine maintenance should mainly involve subscriptions, the interest policy, and application updates.

## Environment
Unraid with Compose Manager Plus; residential IP; Intel i7-13700K, 32 GB RAM, RTX 3080 10GB.

## Proposed stack
- **FreshRSS + SQLite:** official container for subscription management, article storage, and curated RSS output; no separate database service.
- **Crawl4AI:** browser-based full-text retrieval for feeds that need enrichment.
- **Local inference service:** preferably efficient decision models; llama.cpp is a candidate.
- **Existing FreshRSS LLM Classification extension + small adapter:** expose the extension’s Chat Completions interface, translate requests to the decision-model API, and return its expected JSON tags.

## Integration and behavior
- Add a small FreshRSS extension that calls Crawl4AI **before classification**.
- Keep FreshRSS core and the existing LLM extension unmodified.
- Allow independent scraping and classification choices per feed: **pass-through, enrich only, filter only, or both**.
- Preserve native full-text feeds; bypass model calls entirely for feeds marked “always keep.”
- Maintain one editable interest policy defining what to keep or drop.
- Publish accepted articles plus always-keep feeds for external readers.

## Maintenance goals
Use upstream images and documented APIs, minimize additional services, cache repeated work, and make failures visible without losing original content. Seek best-effort Cloudflare/Anubis resilience; protection handling cannot be guaranteed maintenance-free.

**Status:** proposed integration to build and validate; no complete ready-made connector has been established.

Technical references: [Crawl4AI](https://github.com/unclecode/crawl4AI), [LLM extension](https://github.com/FreshRSS/Extensions/tree/main/xExtension-LlmClassification), [FreshRSS RSS publishing](https://freshrss.github.io/FreshRSS/en/users/user_queries.html).
