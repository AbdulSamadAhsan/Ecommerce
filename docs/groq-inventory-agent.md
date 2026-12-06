# Groq inventory agent

Set `GROQ_API_KEY` in the Laravel server environment and refresh cached configuration with `php artisan config:cache`. The default Groq model is `llama-3.3-70b-versatile`. To select another model that supports tool calling, set `GROQ_MODEL`.

Sign in with an existing Admin account and choose **Groq inventory agent** in the sidebar. Try “Which five products need reordering?” or “Show recent movements for SKU HEAD-1 in warehouse MAIN.” Public registration leads to customer signup.

Each submission sends one question and the report definition to Groq. Laravel validates the tool call and reads the figures locally. Reports show catalog quantities across the store, recorded stock balances for a named warehouse, or entries from the stock movement ledger. The agent has read-only access and returns up to 25 rows.

Each admin can submit five questions per minute and 25 per rolling day by default. Set `GROQ_INVENTORY_DAILY_QUESTIONS` to change the daily allowance. Use a shared Laravel cache for these limits across application servers.
