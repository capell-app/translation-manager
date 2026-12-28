# Changelog

All notable changes to `capell-app/translation-manager` will be documented in this file.

## Unreleased

- A line that ends in a letter such as "х" or "à" keeps that letter when a PO file is imported.
- The AI command that translates selected keys needs the Translation Manager permission.
- AI translations now add their tokens to the AI generation history, so the AI spending limits count them towards the monthly budget and daily limit.
- Removed the AI Orchestrator producer-owned request-budget dependency; translation generation retains token limits and review workflow controls.

- Reconciled the completed improvement plan, including typed AI Orchestrator registration, request-local source discovery memoization, and accepted residual risks for large export memory, per-source write permissions, bundled locales, and concurrency hardening.

### 2026-06-03

- Rewrote the package and marketplace descriptions around the file-based language editor, stale-key detection, safe override writes, and optional AI drafting.
- Replaced the API-version-only health check with diagnostics for the admin surface, service bindings, and required configuration.
- Added tests for the health diagnostics and updated manifest copy expectations.

- Prepared package metadata and documentation for ongoing Capell 0.0.x package work.
