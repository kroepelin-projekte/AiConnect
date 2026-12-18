# Changelog

## 3.0.1
- **Security fix** in the parsing of Word documents and page content during indexing. Reported
  privately; thanks to the reporters. All installations should update.
- **After updating:** run *Update* for the plugin. The next harvester run re-reads every object
  once. As a precaution, we recommend rotating the API keys in the `.env` file.
- Fixed: **`stream()` booked no tokens and checked no budget.** A streamed answer reports its usage
  only in its last chunk; it is now recorded once the stream has been read to the end, per round
  of a tool-calling loop, and the monthly, weekly and global limits are checked before the request
  as in `chat()`. New: `tests/Manual/stream.php`, which shows whether the platform sends the usage
  of a streamed answer and whether it was booked.
- The methods of `AiConnectModelInterface` are documented.

## 3.0
- **The AI platform is no longer built in.** Its address and API standard are read from the `.env`
  file, next to the keys, as `AICONNECT_PLATFORM_BASE_URL` and `AICONNECT_PLATFORM_API`
  (`openai_compatible`, the default). There is **no default address**: an existing installation has
  to add `AICONNECT_PLATFORM_BASE_URL` to its `.env` file, and until it does the plugin reports
  itself inactive and the *Plattform und Modell* tab names the missing line. `docs/env.example` is a
  commented template.
- **Model lists are downloaded from the platform** (`GET /v1/models`) with the new *Modellkatalog
  abrufen* button, and kept until the next download. Before the first download, the chat and
  embedding model are entered as text. No request ever waits for the download.
- **Model settings hold plain model ids.** The provider prefix (such as `"Provider: "`) is removed by setup step 11 and,
  until then, by every reader; nothing fails on an old value. The usage tables are not rewritten.
- **Symfony AI 1.0.0-BETA1** (from 0.12), `mcp/sdk` 0.9.
- Renamed: the provider-specific adapter classes are now `Chat\ChatModel`, `Chat\ChatPlatform`
  and `ImageModelCatalog`. The plugin's own model catalogue class in Symfony's namespace is gone. Consumers that only call
  `getPlatform()->getModel()` are unaffected.
- **The two API keys have moved out of the database and into a file.** The platform key and the
  Qdrant key are read from `<client data dir>/AiConnect/.env` as `AICONNECT_PLATFORM_API_KEY` and
  `AICONNECT_STORE_API_KEY`, through `vlucas/phpdotenv` and the wrapper
  `AiConnect\Config\Secrets`. In `ilSetting` they sat in clear text in the `settings` table,
  which put them in every database dump, every replica and every copy of production somebody made
  to reproduce a bug.
- **The values never reach the process environment.** The array-backed repository is used
  deliberately: `putenv()` would hand the keys to every subprocess ILIAS spawns and show them in
  `phpinfo()`, and on a multi-client installation one client's key would still be set while the
  next is served.
- **The two password fields are gone from the configuration.** The *Einstellungen* tab now reports
  the file instead — where it is, whether it could be read, which of the two variables arrived and
  whether the file is world-readable — and prints the lines to create when something is missing. It
  never prints a key.
- **Nothing is migrated automatically.** An installation that upgrades keeps working only once the
  file is there; until then `ilAiConnectPlugin::isActive()` returns false, which is the same state
  as an installation with no key configured. Keys still in the settings table are announced as a
  message with a *Schlüssel aus der Datenbank löschen* button next to it; their values are **not**
  rendered anywhere — the message names the two `settings` rows that hold them instead.
- New: `tests/Manual/secrets.php`, the same state from a shell and without a browser — useful in a
  deploy script, and on an installation whose cron runs as a different user than the web server it
  is the only thing that shows a file the one can read and the other cannot. It prints no key.
- **Any number of MCP servers, configured in the administration.** They live in a table
  (`kpg_aico_mcp_server`, database step 8) instead of four `ilSetting` keys, and every tool of every
  active server is registered for every `Model` in `AiConnect\Tools\Tool`'s constructor — so every
  consumer plugin has them without a line of code, exactly as with the built-in tools.
- **Each remote tool is a tool of its own.** The plugin asks the server `tools/list` and registers
  each entry under `mcp_<prefix>_<tool>` with the server's own description and its `inputSchema`
  unchanged. What it replaces could not work: one generic `mcp_call_tool(tool_name, arguments)`,
  with `listTools()` called nowhere, so the model was never told what the server offered.
- **Two servers no longer collide.** Registering the `McpTool` *class* twice — which is what the old
  code would have done — puts both servers' tools under one key and maps every one of those names to
  whichever instance the toolbox saw last, with no error anywhere. One instance per server,
  registered by object, and a per-server name prefix that may not be used twice.
- **A tool call can no longer take a request down.** `addMcpTool()` used to connect inside the call,
  declare `ConnectionException` and catch nothing, in the constructor path of a `Model`. It is now a
  no-op kept for compatibility, nothing connects while a toolbox is built, and everything inside
  `McpTool` is answered with a sentence the model can read.
- **A new *MCP* tab** shows every server with its endpoint, its state, the size of its cached
  catalogue, when it was last checked and what went wrong if anything did; *Tools anzeigen*
  shows the names, descriptions and argument schemas the model is actually given. An **active
  server with an empty catalogue** — configured, switched on, contributing nothing — is called out,
  because it produces no error anywhere else.
- **The plugin configuration is five tabs** instead of one form with thirty fields: *Plattform und
  Modell*, *Suche und Index* (with the similarity search prompt and the two reset actions), *Tools*,
  *MCP* and *Token Verbrauch*, each with a single section. Every setting keyword is unchanged, so there is nothing to migrate, and each
  tab saves on its own — a save can no longer touch a value on a tab nobody was looking at.
- A configured single MCP server is **carried over** by the database step: `mcp_host` becomes the
  first row with its token and its active flag. The legacy keys are left in place rather than
  deleted.
- `mcp_timeout`, one global setting, replaces the SDK's 30-second handshake and 120-second request
  timeouts. Those are sensible for a command-line client and would let a dead server hold a chat page
  open for two minutes.
- New: `tests/Manual/mcp.php`. `wiring` and `forms` need no MCP server and no network at all and
  check the four things that otherwise fail silently — a runtime schema reaching the provider, two
  servers staying apart, a call going out under the server's own name, and the model's arguments
  surviving the argument resolver. `servers`, `check`, `tools`, `call`, `resolve` and `toolbox` work
  against a configured server.
- **A server can be restricted to roles** (*Zugelassene Rollen*, database step 9). Somebody without
  one of the selected global roles is not offered that server's tools at all: the check runs before
  registration, so the model is never told they exist, cannot mention them and pays no tokens for
  their descriptions; `McpTool` checks again before it connects. **Empty means everybody**, so
  nothing changes for a server configured before the column existed. Roles rather than an ILIAS
  permission because this plugin owns no repository object to hang an operation on — and unlike a
  vector search hit, which `ilAccess` checks again per row, this list is the only gate a remote tool
  has.
- Fixed, and found by the ILIAS setup build breaking: the `ilCtrl` stub the manual form test needs
  was declared at the top of `tests/Manual/mcp.php`. ILIAS's classmap covers `tests/` too, so the
  name was mapped to a script that bootstraps ILIAS as root, the artifact builder autoloaded it
  because it extends `ilCtrl`, and `composer dump-autoload` died with "Cannot redeclare function
  entry_point()". It lives in `tests/Support/StubCtrl.php` now, in a file that declares nothing else.
- The German labels say **Tool** rather than *Werkzeug*: the tab, the section, every byline and
  every tool description the model reads. The first tab is **Plattform und Modell** rather than the
  core's generic *Einstellungen*, and *Suche und Index* is one section instead of two — the
  similarity search prompt is the last field of it rather than a heading of its own.
- `forms` checks the edit path too, and that is what found it: the MCP tab read the server id
  through `$DIC->http()->wrapper()->query()`, which hands back a factory built once when the DIC
  was assembled and does not follow `saveRequest()`. It reads the same request the form does now.
- **A due-items tool, `ilias_due_items`.** Answers "what do I have to do?", "what is due?" and -
  the question it was built for - "which test do I have to sit today?", which had no answer in any
  tool before. It merges three sources ILIAS keeps apart: its own to-do list (exercise submissions,
  surveys, own drafts, the only place with a real deadline), the availability period of any
  repository object, and a test's **examination period**, which creates no calendar appointment and
  is invisible to the learning progress. Overdue entries are included and marked, and the wording
  follows the kind of date - a passed deadline is overdue, an availability that began is simply
  running.
- Inherited limit, stated rather than hidden: a **missed exercise deadline is not shown**, because
  ILIAS's own to-do list only returns what can still be submitted. The person's dashboard does not
  show it either.
- New commands in `tests/Manual/builtin_tools.php`: `due` runs the tool as any user, and
  `fixtures on|off` builds the four dated objects it needs to show anything - a test whose
  examination period closes today, an exercise with a deadline, a running and an expired
  availability - and removes exactly those again.
- **A page finder, `ilias_find_page`.** Answers "where do I find ...?" and "where do I configure
  ...?" with a page and a link: the entries of the asking user's own main menu, and - for
  administrators - the pages of the administration with the one-line description ILIAS keeps next to
  each of them. The menu comes from GlobalScreen, the administration from the repository tree with
  an RBAC check per node; an ordinary user sees no administration page at all. It replaces the
  hand-written `NavigationTool` stub in AiConnectChat, which had three hard-coded pages and a
  hard-coded `ref_id` and was never registered anywhere.
- It finds the **page**, not the individual setting: ILIAS has no register of settings. Where
  ILIAS's own wording misses the word people use - it calls the user administration *ILIAS-Konten*
  and never says "Benutzerverwaltung" - alias keywords in the plugin's language files supply it
  (`builtin_tool_pages_alias_<type>`). An installation can add its own names in the language
  administration; no code change, just *Reload Languages*.
- The built-in tools now check access with `checkAccessOfUser($user_id, …)` instead of
  `checkAccess(…)`. Same code path, but the check names the person it is about - which is what makes
  "does this user see something different?" testable rather than merely plausible.
- **Four tools every consumer plugin has without registering anything.** `AiConnect\Tools\Tool`
  adds them in its constructor, so no plugin has to call `addTool()` for them and none can forget:
  `ilias_current_datetime` (the current date, time, weekday, calendar week and time zone, in the
  user's own zone), `ilias_learning_progress` (the asking user's own progress with status,
  percentage, last change, path and link), `ilias_calendar_appointments` (their own calendar for a
  period around today, recurring appointments included) and `ilias_mail_search` (a search in their
  own ILIAS mailbox, subject or message text). None of it is in the vector index and none of it
  ever will be - the index holds content many people share, these four answers belong to one person.
- None of the four takes a user id: the user comes from the session, so there is no way for a model
  to ask about somebody else. The learning progress tool checks the three ILIAS privacy settings and
  `ilAccess` per object, the calendar shows exactly the calendars the user's own calendar page shows,
  and the mailbox query is fixed to the asking user. The three personal tools are not registered for
  the anonymous account.
- New configuration section **Eingebaute Tools** with one checkbox per tool. All four are on
  unless an administration unticks one, so nothing has to be configured; the switches exist because
  every tool costs its description in tokens on every request, and because the mail tool sends
  message excerpts to the AI provider.
- The recommended system prompt gained a paragraph about the four tools - above all that the model
  has no clock of its own. An installation that saved its own prompt keeps it; the recommendation
  under the field shows the new text.
- New command-line helper `tests/Manual/builtin_tools.php`, which runs each tool as any user
  (`--as=<login>`) and lists what the model is actually offered - six tools for a normal user, two
  for `anonymous`.
- **Optional weekly token limit per user.** A second gate in front of every model call, expressed as
  a share of the monthly budget (default 30%) so that it follows the monthly figure instead of
  drifting out of step with it. Counted over the ISO calendar week, Monday to Sunday. A request has
  to pass the monthly *and* the weekly limit; switched off, nothing changes. Two new settings,
  `weekly_token_budget_active` and `weekly_token_budget_percent`, and no new table - the weekly sum
  comes from the daily rows `kpg_aico_token_usage` has always held.
- **New profile tab "KI-Nutzung".** A user sees their own consumption as two progress bars side by
  side - the week on the left, the month on the right - each with the period it covers, the limit
  and what is left. Without a weekly limit there is only the month. It reads only, and only for the
  user of the current request; somebody else's usage stays in the administration overview.
- New command-line helper `tests/Manual/budget.php`: the stored budget settings and the limits
  that follow from them, one user's consumption for the month and the week, and a way to switch
  the weekly limit on or off without the configuration form.
- `BudgetExceededException` now carries `$period` (`month` or `week`), so a consumer can say "try
  again on Monday" rather than "try again next month". The constructor signature and the default
  message are unchanged.
- Fixed: the configuration form offered 20000 as the default monthly budget while the model adapter
  fell back to 10000, so an installation that had never saved the form was told one figure and got
  another. Both now read `BudgetConfig::DEFAULT_MONTHLY_BUDGET`.
- The harvester now listens to ILIAS. An object moved to the trash, purged or unlinked leaves the
  index in the request that deleted it; an object created, renamed, moved, restored or copied - and
  a forum that got a post - is written on a work queue instead. Nothing is embedded in a web
  request.
- New cron job **AiConnect - DataHarvester (event queue)**, every five minutes by default, which
  indexes what is on that queue. It is the same harvester run restricted to a list of references,
  not a second indexing path, and it does not sweep.
- New table `kpg_aico_index_queue` (`DatabaseUpdateSteps::step_7()`). Its primary key is the
  reference id, so it cannot grow past one row per object however busy the installation is.
- The events are a latency improvement and never the authority: the full hourly run and its orphan
  sweep still decide what is in the index, because the components that hold the content - COPage,
  Wiki, LearningModule, File, Blog, ContentPage - raise no events at all.
- `plugin.xml` declares the three components listened to. It only takes effect after the ILIAS
  setup rebuilds its artifacts; reactivating the plugin is not enough.
- New command-line helper `tests/Manual/index_queue.php` for the queue and the immediate removal.
- **Security:** the scripts in `tests/Manual` now refuse anything that is not a command line
  invocation. They authenticate as root and sit under the ILIAS document root, and PHP fills `$argv`
  from the query string in a web request, so they were reachable over HTTP as root - including
  `hybrid_search.php recreate`, which drops the vector collection. `tests/.htaccess` and
  `vendor/.htaccess` deny both directories as a second lock.
- Hybrid retrieval: every indexed chunk now carries a character-trigram sparse vector next to its
  embedding, and one Qdrant request searches both and fuses them by rank. A word fragment or a word
  inside a German compound ("dokum" in "Projektdokumentation") is found again, which a purely
  semantic search could not do.
- `symfony/ai-qdrant-store` replaced by `AiConnect\Store\HybridQdrantStore`; the bridge cannot
  express named or sparse vectors in any released version.
- `VectorSearchHit` gained `$fused_score` and `$lexical_score`; `$score` still means a cosine
  similarity. `min_score` now applies to the semantic half only, so a hit found by its title is no
  longer discarded because something else embedded better.
- The chatbot's similarity-search tool searches the same hybrid index, with no change of its own.
- New administration action "Recreate Vector Collection", which also clears the index table. The
  configuration screen and the cron job now say so when the collection predates the hybrid schema.
- Unit tests (PHPUnit) and a command-line helper for exercising the search against a live
  installation, `tests/Manual/hybrid_search.php`.
- **Key figures above the two usage tables.** The tables say what was spent; they cannot answer the
  three questions an administrator arrives with, because each needs a comparison no table draws.
  *Laufender Monat* puts the month against the one before it with the LLM and the embedding half
  apart; *Budgets* counts the users whose next request will be refused - which nothing in ILIAS said
  before, since a refused user sees a message and nobody else ever learns of it; a twelve-month bar
  chart and two per-plugin/per-model charts say where it goes; and *Signale aus dem
  Anfrage-Protokoll* reads `kpg_aico_token_usage_log`, which was written from the start and read by
  nothing: truncated answers, rounds per request, tool calls and thinking tokens.
- The charts are the **Kitchen Sink bar chart** (`$f->chart()->bar()`), which is ILIAS's own
  Chart.js. No library, no JavaScript and no template of this plugin's own.
- `AiConnect\Usage\UsageStatistics` holds every query and returns value objects; `AiConnect\Config\UsageDashboard`
  draws them and knows no SQL. The split is what makes `tests/Manual/usage_stats.php` possible - an
  administration screen that disagrees with its own database is the one fault that cannot be
  diagnosed from inside the browser.
- A fault in the figures **cannot take the tab down**: the block is built inside a try/catch and
  degrades to one failure message, because the tables are the record and the figures are only a
  reading of it.
- Where a figure explains a *budget* it is computed exactly as the budget check computes it - LLM
  only, calendar month, ISO week - so "2 users at their limit" always means two users who will be
  refused. Where a figure explains a *bill*, every usage type counts.
- The month names of the summary table come from ILIAS instead of a German list of this plugin's
  own, so the table is no longer German on an English installation.
- Fixed: **the monthly token usage table counted LLM calls only.** It filtered on
  `usage_type = 'LLM'` while the daily table right below it lists every type, so the embedding
  tokens of a harvester run - by far the larger figure on an indexing day - were missing from the
  monthly totals with nothing saying so. The per-user budgets still exclude embeddings on purpose;
  this table is the installation's total spend and now shows all of it.

## 1.0 - Initial Release
- Initial implementation of the AiConnect plugin for ILIAS.
- Added basic functionality for data harvester integration.
