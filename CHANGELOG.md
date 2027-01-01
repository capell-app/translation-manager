# Changelog

All notable changes to `capell-app/translation-manager` will be documented in this file.

## Unreleased

- Your own wording for Navigation, Publishing Studio, Media Library, Agent Bridge, Shop Storefront, the themes and Filament is saved where the site reads it. Wording saved for these packages before is in a folder such as `lang/vendor/capell-app-navigation`: save it again, or rename the folder to `lang/vendor/capell-navigation`.
- Duplicating a language fills only what the target language is missing. An entry that does not pass the checks is left out and listed as missing, and the rest is copied.
- Readiness counts include wording saved since the queue worker started. A scan that nobody works on says so, and a new one can be started.
- Polish, Japanese and other languages can have the number of plural forms they need, and `:Attribute` counts as `:attribute`, for your own translations and for AI suggestions.
- CSV files open in Excel with the right letters, and files saved in a German Excel can be imported.
- XLIFF 2.0 has an export button.
- Translations use the model chosen on the AI settings screen unless `CAPELL_TRANSLATION_MANAGER_AI_MODEL` names another. OpenAI switches `gpt-4o`, the former default, off on 14 January 2027: take it out of the `.env` file if it is there. When the AI service refuses, the screen says why.
- Translations that cannot be saved or imported, and languages that cannot be added, say why, or show a short reference to pass on.
- A line that ends in a letter such as "х" or "à" keeps that letter when a PO file is imported.
- The AI command that translates selected keys needs the Translation Manager permission.
- Saved and imported words reach visitors at once. Pages that HTML Cache had stored kept the old words until they ran out.
- AI translations now add their tokens to the AI generation history, so the AI spending limits count them towards the monthly budget and daily limit.
- Removed the AI Orchestrator producer-owned request-budget dependency; translation generation retains token limits and review workflow controls.

- Reconciled the completed improvement plan, including typed AI Orchestrator registration, request-local source discovery memoization, and accepted residual risks for large export memory, per-source write permissions, bundled locales, and concurrency hardening.

### 2026-06-03

- Rewrote the package and marketplace descriptions around the file-based language editor, stale-key detection, safe override writes, and optional AI drafting.
- Replaced the API-version-only health check with diagnostics for the admin surface, service bindings, and required configuration.
- Added tests for the health diagnostics and updated manifest copy expectations.

- Prepared package metadata and documentation for ongoing Capell 0.0.x package work.
