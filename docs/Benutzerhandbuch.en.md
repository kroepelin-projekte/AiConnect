# AiConnect – User Manual

This manual explains what the **AiConnect** plugin for ILIAS does, what users actually get to see
of it, and how it is set up and maintained as an administrator. It does not replace any of the
technical documents in the `docs/` folder — it introduces them and points to the right one at the
right place.

**Who should read what?** Anyone who only talks to the chatbot of some other ILIAS application
only needs [For Users](#for-users). Anyone installing, configuring or maintaining AiConnect should
also read [For Administrators](#for-administrators).

---

## Table of contents

1. [What AiConnect is – and is not](#what-aiconnect-is--and-is-not)
2. [Terms used in this manual](#terms-used-in-this-manual)
3. [For Users](#for-users)
4. [For Administrators](#for-administrators)
5. [Further reading](#further-reading)

---

## What AiConnect is – and is not

AiConnect is the **foundation** for AI features in this ILIAS installation. It connects to a
AI platform offering language and embedding models and to a vector database (Qdrant), manages the
credentials both need, and keeps a running count of how many tokens each person has consumed.

**AiConnect has no chat window of its own.** It is the engine in the basement, not the shop
window. Other ILIAS plugins — for example a chatbot that shows up somewhere as a tile or a side
panel — use AiConnect to ask the language model questions, to search this platform's content while
doing so, to have content such as texts or pictures generated (see
[Generating content](#generating-content)), and to book the resulting token usage correctly. Without such a second plugin, there is
almost nothing of AiConnect to see day to day — with two exceptions this manual explains: the
**AI Usage** tab in one's own profile, and the six built-in abilities that *every* chatbot built on
AiConnect automatically comes with.

Three things AiConnect does in the background:

- **It searches this ILIAS installation.** A component called the *harvester* regularly reads the
  content it is allowed to reach — courses, wikis, glossaries, files, forums and more — and stores
  it in a searchable form in a vector database. This is the basis of every content-based answer a
  chatbot gives about this platform. Other plugins can also **search this index directly**, without
  any language model — for a search field with a list of results, say (see
  [Direct search for other plugins](#direct-search-for-other-plugins)).
- **It talks to the language model and keeps track of what that costs.** Every request is logged
  with its model, timestamp, calling plugin and token count, checked against a monthly (and
  optionally weekly) per-person budget, and summarised in an administration dashboard.
- **It hands the language model extra tools to work with** — from the similarity search over this
  platform's content, to six built-in abilities that know something about the asking person or
  about the current time, plus any number of externally connected MCP servers.

---

## Terms used in this manual

| Term | Meaning here |
|---|---|
| **Token** | The unit language models are billed in. One token is roughly three to four characters. Everything the AI reads and writes counts — the question, the context handed to it and the answer, together. |
| **Embedding** | A conversion of text into a vector of numbers that captures its meaning well enough that similar content ends up close together. Every indexed piece of text gets one of these, and so does every search query — the search then looks for closeness, not for exact words. |
| **Vector search / similarity search** | Searching over these embeddings. AiConnect combines it with a classic word-level search (character trigrams), so a search term that only occurs literally is still found. |
| **Qdrant** | The database that holds the embeddings — the *vector collection*. It is separate from the ILIAS database and runs as its own service. |
| **Harvester** | The part of AiConnect that reads ILIAS objects, splits them into text chunks and writes them into Qdrant. Runs as a cron job. |
| **Tool** | An ability the language model can call on its own when it decides it needs to, instead of only answering from what it was trained on — e.g. "search the platform" or "what time is it". |
| **MCP server** | A service outside ILIAS that offers the AI its own, domain-specific tools, for example a lookup in an external system. |
| **RAG** *(Retrieval-Augmented Generation)* | The principle behind content-based answers: rather than guessing, the model first retrieves matching text passages and then answers based on them. |

---

## For Users

This section describes what happens when someone talks to a chatbot built on top of AiConnect —
regardless of which ILIAS plugin that chatbot actually lives in.

### What the assistant can answer

**Questions about the platform's content.** The assistant searches courses, groups, wikis,
glossaries, learning modules, files, forums, data collections and other object types, and answers
based on what it finds there — naming its source and giving a link that leads straight to the
matching spot (to a wiki page itself, for instance, not just to the wiki). If it finds nothing
relevant, it says so instead of guessing.

Importantly: **the assistant only ever shows what the asking person would be allowed to read
anyway.** Every result is checked against ILIAS's permission system — freshly, for every single
request, not just once when the content was indexed. If someone's read permission is withdrawn
afterwards, the affected content disappears from their answers immediately, with no re-indexing
needed. What actually reaches this searchable index in the first place — and what is deliberately
left out, such as test questions, survey answers or author names — is described under
[What ends up in the index?](#what-ends-up-in-the-index).

**Six built-in abilities that have nothing to do with the similarity search.** These answer things
that are not, and should not be, in the searchable content, because they change from day to day or
concern only one single person:

| Ability | Answers | Example question |
|---|---|---|
| **Date and time** | The current date, time, weekday and calendar week, in the user's own time zone. | "What's today's date?" |
| **Own learning progress** | Which courses, learning modules, tests and other objects the user has not started, is working on, has completed, or has failed. | "What do I still have open?" |
| **Own calendar appointments** | Appointments from the user's own calendar — personal appointments, course and group appointments, sessions, exercise deadlines — around today. | "When is my next appointment?" |
| **Search own ILIAS mail** | Messages in the user's own ILIAS mailbox, matched against a keyword in the subject or the text. | "What did my tutor write to me?" |
| **What is due – deadlines and periods** | Open tasks with a deadline, availability periods starting or ending soon, examination periods of tests — overdue ones included and marked as such. | "Which test do I have to sit today?" |
| **Find pages and administration pages** | The matching page of this ILIAS installation, with its link — entries of the user's own main menu, and, for administrators, pages of the administration. | "Where do I find my notes?", "Where do I configure full-text search?" |

Three things matter about these six abilities:

1. **They answer only questions about the asking person themselves.** There is no way to ask the
   assistant about someone else's learning progress, calendar or mail — it says plainly that it
   cannot do that.
2. **They show exactly what one would also see in the ILIAS interface itself** — nothing more. A
   calendar hidden in one's own calendar view stays hidden here too; an administration page is only
   mentioned if the asking person's role genuinely has access to it; learning progress respects the
   same privacy settings as the learning-progress page itself.
3. **Guests who are not logged in only get date/time and the page finder** — the other four
   abilities make no sense for a guest account and are not available to it.

An installation can switch off each of these six abilities individually; if one is off, the
assistant says so plainly rather than guessing or making something up.

**And, where set up: tools from external systems (MCP servers).** Some installations connect
additional, domain-specific information sources, such as a search over a parent organisation's
course catalogue. These tools behave like the built-in ones — the assistant only mentions them if
the asking person's role is permitted to use them — but they have no ILIAS permission model of
their own: whatever such an external service returns, the asking person receives unchecked. An
administration that sets one up should be aware of that and communicate it accordingly.

### What the assistant cannot and must not do

- It never names **authors** of forum posts, blog postings or session hosts — those are never read
  into the index in the first place.
- It never reveals anything from **tests, question pools or chat room history** — these three types
  are only findable by their title; their content never reaches the index, with no exception and no
  switch to turn that on.
- It never shows **anything the asking person is not allowed to read** — neither from the searchable
  content nor from the six personal abilities.
- It knows **nothing about other people** — no learning progress, appointment or message is ever
  looked up for anyone other than the person asking.

### Your own usage: Profile » AI Usage

Every request to the language model consumes tokens, and every person has a **budget** for that —
at least a monthly one, optionally also a weekly one, which is a fixed share of the monthly budget
(for example 30% of 20,000 tokens a month, i.e. 6,000 tokens a week). The week runs Monday to
Sunday; a request has to stay within both limits.

Under **Settings » Profile » AI Usage**, everyone can see their own consumption:

- **This week** and **This month**, side by side, each with its period, usage, limit and remaining
  amount. If no weekly limit is configured, only the monthly bar appears, at full width.
- A message once a budget is used up: *"Your monthly budget is used up. Tokens are available again
  on the first day of next month."* — or, for the week, a note pointing to the coming Monday, with
  the addition that the monthly budget is unaffected by it.
- The explanatory note: *"One token is roughly three to four characters. What is counted is what
  the AI reads and writes – your question, the context handed to it and the answer together."*
  Figures are updated after every request; a question asked moments ago may still be missing from
  them.

If the assistant suddenly stops answering, this tab is the first place to check — it says exactly
whether the week or the month is the reason.

Anyone allowed to generate pictures (see [Tab "Image generation"](#tab-image-generation)) sees a
third bar here, **Pictures this month**. Pictures are counted in pictures, not tokens, and do not
touch the token budget. Anyone who may not generate pictures does not see this bar.

---

## For Administrators

### Prerequisites

- A running **Qdrant** instance (works from version 1.10 on, recommended and tested: 1.19.x), with
  an API key set. Details, including running it under Docker, are in the
  [README](../README.md#-qdrant).
- An **AI platform with an OpenAI-compatible interface** (`/v1/chat/completions` and
  `/v1/embeddings`) and an API key for it. Which platform that is, the key file says; no provider is
  built into the plugin.
- Composer dependencies installed (`composer install` inside the plugin directory, followed by
  `composer dump-autoload` in the ILIAS root).
- A **key file** at `<client data directory>/AiConnect/.env` holding the platform's address and the
  API keys — see [The key file](#the-key-file). Without it the plugin reports itself as inactive.

### Installation and activation

1. Deploy the plugin under
   `Customizing/global/plugins/Services/UIComponent/UserInterfaceHook/AiConnect` (see the
   [README](../README.md#-installation) for the exact commands).
2. Sign in as an administrator and go to
   *Administration » Extending ILIAS » Plugins*.
3. Select AiConnect, then *Actions » Install*, followed by *Actions » Activate*.
4. Create the key file — see [The key file](#the-key-file). It is **not** entered through the user
   interface; the *Platform and model* tab only reports whether it was found and could be read.
5. Under *Administration » Plugins » AiConnect » Configure*, enter the remaining settings (see
   below) and save.
6. Activate both cron jobs, **AiConnect - DataHarvester** and **AiConnect - DataHarvester (event
   queue)**, under *Administration » Background Tasks* (see
   [The harvester and the cron jobs](#the-harvester-and-the-cron-jobs)).

After every change to `plugin.xml`, or after adding a new PHP class, `composer dump-autoload` in
the ILIAS root is required before ILIAS notices it at all. After adding a new language variable,
*Administration » Plugins » AiConnect » Actions » Reload Languages* has to be run as well —
otherwise the raw key shows up instead, e.g. `-profile_usage_tab-`.

### The key file

The AI platform's address, its API standard and the two API keys are **not stored in the
database** but in a file on the server:

```
<client data directory>/AiConnect/.env
```

The data directory is `[clients] datadir` in `ilias.ini.php`, and the client is the directory for
it inside — typically something like `/var/iliasdata/default/AiConnect/.env`. That puts the file
outside the document root, where no browser can reach it.

Contents:

```
AICONNECT_PLATFORM_API="openai_compatible"
AICONNECT_PLATFORM_BASE_URL="<the AI platform's address, e.g. https://platform.example.org>"
AICONNECT_PLATFORM_API_KEY="<the AI platform's API key>"
AICONNECT_STORE_API_KEY="<the Qdrant instance's API key>"
```

A commented template ships with the plugin: `docs/env.example`.

| Entry | Required | Meaning |
|---|---|---|
| `AICONNECT_PLATFORM_API` | no | The API standard the platform speaks. The only allowed value today is `openai_compatible` — any platform with OpenAI-compatible `/v1/chat/completions` and `/v1/embeddings`. Without the line, `openai_compatible` applies. Case and surrounding blanks do not matter; abbreviations such as `openai` are **not** recognised. An unknown value is reported on the *Platform and model* tab together with the allowed values. |
| `AICONNECT_PLATFORM_BASE_URL` | **yes** | The platform's address, with `http://` or `https://`. A trailing `/v1` is allowed and ignored. There is deliberately no default address. |
| `AICONNECT_PLATFORM_API_KEY` | **yes** | The platform's API key. |
| `AICONNECT_STORE_API_KEY` | no | The Qdrant instance's API key. Without it the similarity search and the harvester are switched off. |

Then set the permissions so that only the web server and the cron user can read it:

```
chmod 600 /var/iliasdata/default/AiConnect/.env
```

**Why a file and not the configuration form?** An API key is a bearer credential in clear text. In
the database it ends up in every database dump, every replica and every copy somebody made to
reproduce a bug — and nobody rotates the key afterwards, because nothing says the copy happened. A
single file can be protected with `chmod 600`, excluded from the backup or encrypted inside it.

The address and the API standard are not secret, but they are in the same file for another reason:
whoever can change the address can send the key and every user's request to another server. That
is for whoever runs the server to decide, not for whoever may use the plugin configuration.

A few more things worth knowing:

- The file is **read once per request**. A rotated key takes effect immediately; no restart is
  needed.
- **The cron user has to be able to read it too.** Where the web server and the cron run under the
  same account — the usual case — the tab already reports everything, because it runs as that
  account. Where they are two accounts and only the cron user cannot read the file, the user
  interface looks entirely healthy while the harvester indexes nothing. That can only be checked
  from the command line, as that user:
  `sudo -u <cron user> php public/Customizing/global/plugins/Services/UIComponent/UserInterfaceHook/AiConnect/tests/Manual/secrets.php`.
- **Without `AICONNECT_PLATFORM_BASE_URL` or `AICONNECT_PLATFORM_API_KEY`, or with an unknown
  `AICONNECT_PLATFORM_API`, the plugin reports itself as inactive** — the "AI Usage" profile tab
  then does not appear either. With only `AICONNECT_STORE_API_KEY` missing, everything
  but the similarity search and the harvester keeps working.
- The *Platform and model* tab shows, at the top, where the file is expected, whether it could be
  read, which entries arrived and whether the file is readable by everyone on the server. The
  address and the API standard are shown in full, **a key never is**.

#### Upgrading from an older version

**Since the version with a configurable platform**, an existing key file needs the line
`AICONNECT_PLATFORM_BASE_URL` added — until then the plugin reports itself as inactive, and the
*Platform and model* tab says which line is missing. Enter the address of the platform used so far, for
example `AICONNECT_PLATFORM_BASE_URL="https://platform.example.org"`. The chosen models are kept;
their names merely lose the provider prefix in front of them (such as "Provider: ").

**The keys in the database:**

Older installations held both keys in the configuration form and therefore in the database.
**Nothing is carried over automatically.** After the update, the *Platform and model* tab says that
keys are still in the database and offers a *Delete the keys from the database* button above it.

The old values are **not displayed** — a rendered page is read over a shoulder, cached by the
browser and kept in screenshots. If you do not still have the keys elsewhere, they are in the
database: table `settings`, module `ilAiConnectPlugin`, rows `platform_api_key` and
`store_api_key`.

So: copy the values into the file, reload the page, check that both variables are reported as
"set" — and then press the button. As long as they are in the database, they are in every dump of
it.

### The configuration, in detail

The configuration under *Administration » Plugins » AiConnect » Configure* is split into **six
tabs**, each with its own save button: **Platform and model**, **Search and index**, **Tools**,
**Image generation**, **MCP** and **Token Usage**.

#### Tab "Platform and model"

The state of the [key file](#the-key-file) is shown above the table. Neither the address nor the
API key is entered here.

Below it is the **Model catalogue** section. AiConnect asks the platform which models it offers
only when somebody clicks **Download model catalogue** — never during a chat request. The section
shows when the catalogue was last downloaded, how many models the platform reported and, if the
last download failed, why. A failed download keeps the previous catalogue.

- **Before the first download**, *Large Language Model* and *Embeddings Model* are text fields: the
  model id is entered as the platform's documentation spells it. That is also the way for platforms
  that offer no model list.
- **After the download** they are selects. The platform does not say whether a model is a language
  or an embedding model — AiConnect infers it from the name and offers only the matching models in
  each select. Picture models and models for speech, moderation or reranking appear in neither list.
  If a model the platform offers is missing from the list it belongs in, it has been misclassified —
  that can only be fixed in the plugin itself.
- **If the address in the key file changes**, AiConnect notices that the catalogue comes from the
  old platform and stops using it. The tab shows a failure message with the *Download model
  catalogue* button; until it is pressed, the configured models are sent to the new platform as they
  are. Then check the model selection. If the embeddings model changes in the
  process, the index has to be rebuilt.
- A saved model that is no longer in the catalogue stays selected, marked "(not in the model
  catalogue)", and is not overwritten on saving. AiConnect replaces the **language model** with the
  first one left on the next request; the **embeddings model** never, because a different
  embeddings model makes the whole index useless.

| Field | Meaning |
|---|---|
| **Large Language Model** | The model used for chat requests. The language models from the platform's model catalogue are offered; prices and properties are in the platform's documentation. |
| **Embeddings Model** | The model that turns text into vectors. **Important:** AiConnect creates the Qdrant collection with a fixed 1024 dimensions, so the embeddings model has to return vectors of exactly 1024 dimensions. A model with a different dimension count cannot be used, not even with a newly created collection. Switching it always means every object has to be re-indexed. |
| **Max tokens** | The maximum number of output tokens per answer. |
| **System Prompt** | The role the language model takes on, sent with every request. A recommended text ships with the plugin; it is tailored exactly to the similarity search's answer format (see below) and explicitly mentions the six built-in abilities. It can be adapted in tone and subject area; the rules about citing sources, giving a link and never inventing anything should stay in place. |
| **Monthly Token Budget per User** | How many tokens a person may consume per calendar month. 0 means: no AI requests at all. The counter resets on the first of every month. |
| **Additional Weekly Limit per User** | Optional. Additionally caps what **share** of the monthly budget may be spent within one calendar week (Monday to Sunday). Does not replace the monthly limit — a request has to satisfy both — and is always computed from the current monthly budget, so it adjusts automatically when that budget changes. |
| **Share of the monthly budget per week (%)** | The percentage for the weekly limit, e.g. 30%. Has to stay within an allowed range; a value outside it is rejected with an explanation. |
| **Global Monthly Token Limit** | An installation-wide ceiling, independent of any individual's limits — counts only language-model usage, not the harvester's embedding runs. |

A change to the embeddings model, and any setting affecting the vector collection itself, belongs
in spirit to the next tab — see the *Recreate Vector Collection* action there.

##### Generating content

Other plugins can have the language model do more than answer freely: they can have it generate
**content in a fixed shape** — a page with a title, a teaser and sections, for example, or the
questions for a test. The plugin specifies the structure it wants; AiConnect asks the model to
answer in exactly that shape and checks the answer before the plugin processes it further. What
matters for running it:

- **It is an ordinary language-model request.** It uses the *Large Language Model* configured
  above, counts against the monthly and, if active, the weekly budget of the person who triggers it,
  and against the global monthly limit, and shows up on the *Token Usage* tab under the calling
  plugin. That is the difference from the [direct search](#direct-search-for-other-plugins), which
  only costs embedding tokens.
- **The shape is not guaranteed.** The structure is given to the model as an instruction, but the
  provider does not enforce it. If an answer does not fit, the plugin gets an error instead of a
  half-filled result and can try again. The tokens spent are booked all the same.
- **AiConnect creates nothing in ILIAS itself.** It only returns the generated content. Whether and
  where it becomes a page, a test or anything else is up to the calling plugin — and so are the
  permissions that requires.
- **Pictures** are generated through a separate route, with their own limits and roles — see
  [Tab "Image generation"](#tab-image-generation).

How a plugin integrates this is described in the [API documentation](API_DOCUMENTATION.md), in the
*Structured Output* section.

#### Tab "Search and index"

This tab groups everything to do with the vector store and the harvester. Qdrant's API key is not
here but in the [key file](#the-key-file), as `AICONNECT_STORE_API_KEY`; if the similarity search is
switched on while that key is missing, the tab says so at the top.

| Field | Meaning |
|---|---|
| **Activate ILIAS Similarity Search** | Turns the vector search on or off for every plugin built on it. |
| **Host** | The address of the Qdrant instance, e.g. `http://qdrant:6333` inside a Docker network. |
| **Chunk Size** | The size of the text chunks an object is split into while being indexed. |
| **Indexed Object Types** | A multiselect of which ILIAS object types the harvester reads at all. Deselecting a type does not just stop indexing it — **everything already indexed under that type is removed from the vector store on the next run.** As long as nothing has ever been saved here, every type is read. An **empty** selection means "stop indexing everything", but **does not delete** the existing index. |
| **Index Forum Posts** | With this off, a forum stays findable by its title and thread subjects, but post text is left out of the index. Authors are never indexed either way. |
| **Max. File Size for Content Extraction (MB)** | Files above this size are not read, only indexed by title and description — protects against memory problems from a single large file. 0 = no limit. |
| **Max. Content Size per Object (Characters)** | An upper bound for the text collected per document (rule of thumb: 2,000–3,000 characters per book page). Since large objects were split into sub-documents per page, term, post or record, this applies per sub-document, not to a whole wiki at once. 0 = no limit. |
| **Similarity Search Prompt** | **Not an instruction to the chatbot** — it is the description of the "similarity search" tool for the language model, and it decides *when* the model bothers to search at all. Left empty, the model sees a tool with no description and calls it unreliably. A recommended text ships with the plugin. |

Two administration actions live on this tab, both asking for confirmation:

- **Truncate Index Table** — clears all of the harvester's bookkeeping; the next cron run treats
  every object as new and re-indexes it completely. Useful to force a clean restart without
  touching the vector collection itself.
- **Recreate Vector Collection** — deletes the collection and recreates it with the current schema;
  the index table is cleared in the same step. This is the only way to make a **schema change**
  effective (for example a new embeddings model with a different dimension count, or a new vector
  field) — Qdrant cannot add a field to a collection that already holds points. Afterwards, every
  piece of content has to be re-embedded, which costs tokens and takes time.

##### Direct search for other plugins

The similarity search is not only a tool for the language model. Other plugins can also query the
index **directly** — for a search field with a classic list of results, for example. No language
model is involved; the request goes through AiConnect straight to Qdrant. What matters for running
it:

- **Always hybrid.** Every search runs by meaning (embedding) and by character sequence (trigrams)
  at the same time, and Qdrant merges the two result lists. This also finds parts of words, such as
  a term inside a German compound word.
- **The same permissions as everywhere else.** Every hit is checked against ILIAS's permission
  system on every request. Nothing the person may not read appears in their results.
- **Low cost.** The only cost is the embedding tokens for the search term. On the *Token Usage* tab
  they are attributed to the calling plugin, and they are **not** counted against the searching
  person's own budget. If a shared cache is set up in the ILIAS cache configuration, the same search
  term is not embedded again for 15 minutes.
- **One switch for everything.** If *Activate ILIAS Similarity Search* is off, or a required setting
  is missing, such plugins hide their search instead of showing an error.

How a plugin integrates the search is described in the [API documentation](API_DOCUMENTATION.md).

#### Tab "Tools"

Here the six built-in abilities (see [What the assistant can answer](#what-the-assistant-can-answer))
can be switched on or off individually. **All six are on by default** — an installation that was
already running before they existed gets them automatically, because an absent setting counts as
"on".

Every active tool is described to the language model on **every single** request, costing a few
tokens each time — switching one off is worth it when an ability would have nothing to do on this
installation anyway (for instance the mail search, if the internal mail system is not used), or
when an installation deliberately does not want to send anything from its internal mail system to
the AI provider — the mailbox tool is the obvious candidate for that, since its search result
(sender, subject and an excerpt of at most 600 characters per message) travels to the provider as
text.

The "Find pages and administration pages" tool has one particularity: it only finds what ILIAS
itself describes using the terms a user actually typed. If someone searches with an in-house name
ILIAS does not use (for example "user management" for the page *ILIAS Accounts*), that name can be
added under *Administration » Languages* to the plugin variable
`builtin_tool_pages_alias_<page type>` — followed by *Reload Languages*. That is the intended path,
not a workaround.

#### Tab "Image generation"

Other plugins can have AiConnect **generate pictures from a text description**, for example a
header picture for a course. Where there is a button for it is up to each plugin. Whether it works,
who may use it and how many pictures are possible is set here.

The feature is **optional**. If the configured platform offers no image models, the tab shows only
a message, and nothing else AiConnect does is affected.

| Field | Meaning |
|---|---|
| **Enable image generation** | While unticked, nobody can generate pictures. **Default: off.** Updating AiConnect does not switch it on. |
| **Image model** | The model every plugin generates pictures with. AiConnect knows *FLUX.1-schnell* (one picture per request, three fixed sizes) and *FLUX.2-klein-4B* (up to ten per request, free sizes in steps of 16, JPEG or PNG); of those, it offers what the platform's model catalogue lists as well. |
| **Allowed roles** | Only people with one of these global roles can generate pictures. **Default: Administrator only.** Selecting nothing means nobody. This is the opposite of MCP servers, where selecting nothing means everybody. The anonymous account is always excluded, even when its role is selected. |
| **Pictures per user per month** | How many pictures one person may generate in a calendar month. Default: 20. A request for more pictures than are left is refused whole, before anything is sent to the provider. |
| **Total limit for all users per month** | Optional. A ceiling for the whole installation per calendar month, on top of the per-person limit. It puts an upper bound on the bill for pictures. |

Three things worth knowing:

- **Pictures are billed per picture, not by tokens.** That is why AiConnect counts them in
  pictures. People's token budgets are unaffected.
- **Every picture is marked as AI-generated.** AiConnect writes a machine-readable marking (IPTC
  metadata "trainedAlgorithmicMedia") into every PNG and JPEG file. The calling plugin also gets a
  caption such as *"Generated with AI (FLUX.1-schnell)"* for the visible marking. Whether it shows
  the caption is up to the plugin.
- **AiConnect stores neither pictures nor descriptions.** It only records who generated how many
  pictures with which model, and when.

#### Tab "MCP"

External **MCP servers** are configured here — services outside ILIAS that offer the AI their own
tools. Any number can be added; their tools then become **automatically** available to every plugin
built on AiConnect, with nothing to set up there.

When adding or editing a server:

| Field | Meaning |
|---|---|
| **Name** | For this overview only — the AI never sees it. |
| **Name prefix** | Goes in front of every tool name of this server, so two servers offering identically-named tools do not collide. Leaving it empty is fine; it is then derived from the name. |
| **Endpoint** | The server's HTTP address, starting with `http://` or `https://`. Only HTTP is supported. |
| **Access token** | Sent as `Authorization: Bearer …`; leave empty if the server needs no authentication. |
| **Active** | Only active servers' tools are offered to the AI. An inactive server keeps its credentials and its catalogue. |
| **Additional hint for the AI** | Put in front of every tool description of this server — this is where to say *when* an ILIAS user should be pointed at this tool, since the server's own descriptions only say *what* a tool does. |
| **Permitted roles** | Anyone without one of these roles is not offered this server's tools at all — the model is never even told they exist. Selecting nothing means everybody may use it. **This is the only access control an MCP server has** — unlike the vector index, nothing re-checks ILIAS permissions per result here; whatever the server answers, the asking person gets it unchecked. |

Two things that otherwise cause confusion:

- **A server's tool catalogue is not refreshed automatically.** It is fetched once when the server
  is added; a tool newly added on the server stays invisible until *Refresh catalogue* (or *Refresh
  all catalogues*) is used. That is deliberate — otherwise every chat message would first have to
  ask the server.
- **An active server with no catalogue delivers nothing at all, with no error anywhere.** The list
  points this out explicitly, which makes it the most important thing to check when an MCP server
  seems to be doing nothing.

One field shared by every server:

- **Timeout (seconds)** — how much longer, at worst, a chat request may take because of a tool
  call. Default: 15 seconds.

*Show tools* reveals, per server, exactly what the language model is actually given: the name on
the server, the name the AI uses, the description, and the JSON schema of its arguments.

#### Tab "Token Usage"

Shows every person's usage in detail (per user, model, calling plugin and day), plus a set of
derived figures above it: the current month against the previous one, how many people have hit
their monthly or weekly limit, a twelve-month history, the split of usage across plugins and across
models, and signals from the request log (for instance how many requests triggered tool calls). All
of these figures are computed from the same table shown underneath — there is no second data source
that could drift out of sync.

As soon as image generation is switched on, or pictures were generated this month, there is a
section of its own, **Pictures**. It shows how many pictures compared with last month, generated by
how many people, how many of them are at their picture limit, and the total limit as a bar when one
is set. Both tables gain a **Pictures** column. The token figures are unaffected.

The **Truncate Usage Table** action lives here too, with confirmation: it irrecoverably deletes all
recorded usage data; monthly budget tracking then restarts at 0 for everyone.

### The harvester and the cron jobs

Two cron jobs, under *Administration » Background Tasks*, get content into the index:

- **AiConnect - DataHarvester.** The regular, full run. It walks every object of every enabled
  type, compares a cheap fingerprint against the last run, and only re-reads what actually changed.
  It is the **authority**: it finds every change on its own, without any help from the ILIAS
  interface, and at the end of every run it sweeps up orphaned entries — objects that were deleted,
  purged for good, or whose type is no longer indexed.
- **AiConnect - DataHarvester (event queue).** A second, more frequently running job that reacts to
  a queue: as soon as an object is created, changed, moved or restored in ILIAS, it lands on that
  queue, and this job reads it within minutes instead of waiting for the next full run. A
  **deleted** object disappears from search immediately, within the same request that deleted it —
  no cron run needed for that.

Important for running this in practice: **the event job does not make the full run unnecessary.**
Not every change in ILIAS triggers an event — editing a wiki page, a learning-module page, a file, a
blog or a content page, for example, does not. A **newly created folder** does not announce itself
either: ILIAS raises no event for it, so it reaches the search with the next full run (renaming or
deleting a folder does go through the event path). Without the regular run, an edited wiki page
would never be re-read at all. Both jobs should be active; the event job only makes changes visible
*sooner*, not more *completely*.

After a change to `plugin.xml` — for instance after a plugin update touching the event mechanism —
the ILIAS setup has to be rebuilt once (`composer dump-autoload` in the ILIAS root does that);
merely reactivating the plugin is not enough.

### What ends up in the index?

The full, per-object-type breakdown lives in
[docs/INDIZIERTE-DATEN.md](INDIZIERTE-DATEN.md) (written in German, for administration and data
protection purposes). Three rules apply throughout:

1. **Nothing is indexed that a person could not also see in the interface.** Deactivated pages,
   posts awaiting moderation, censored posts, unpublished drafts and records from protected tables
   are all left out.
2. **The permission check decides afresh on every single request**, not just when content is
   indexed. The index does carry a role list as a fast prefilter, but what actually decides is
   `ilAccess::checkAccess('read', …)` per result and per person, on every request.
3. **Personal names are never indexed** — no authors of forum posts or blog postings, no contact
   details of session hosts, no submissions, no votes, no survey answers.

At a glance, what stays out with **no switch at all**: the content of tests and question pools
(the questions would come with their correct answers — the answer key, in an index whose whole
purpose is to answer questions) and chat room history. Everything else can be turned on or off
under *Indexed Object Types* on the *Search and index* tab.

An object switched **offline** stays in the index — deliberately, because `ilAccess` centrally
denies it to anyone without write access, so its authors can still find it and nobody else can. An
object in the **trash** loses its index entries on the next run and gets them back when restored;
an object **purged for good** is removed by the cleanup sweep.

### Data protection and permissions – the administration's perspective

- The four personal built-in abilities (learning progress, calendar, mail, deadlines) **store
  nothing.** They read at the moment the question is asked and use the result for that one answer
  only — nothing of it stays behind, either in the vector store or in any table of this plugin.
- When the language model calls a tool, that tool's answer travels to the **AI provider as text**.
  For the mailbox tool, that means sender, subject and an excerpt of the message text (at most 600
  characters per message). If an installation's internal mail system carries confidential
  correspondence, this is the point where a deliberate decision is due — see the mailbox tool's
  description on the *Tools* tab.
- **No tool — built-in or MCP — ever takes a user id as a parameter.** The asking person always
  comes from the session, never from an input. This is built in on purpose, so that no chatbot can
  accidentally become a reporting interface for other people's data.
- MCP servers, unlike the vector index, have **no ILIAS permission model of their own**. The
  *Permitted roles* setting per server is the only gate there is; anyone who has one of those roles
  gets the server's full answer, unchecked.

### Maintenance and troubleshooting

| Symptom | First thing to check |
|---|---|
| An object cannot be found at all | Is the cron job running? Is the object type ticked under *Indexed Object Types*? For a plugin object, also: is that plugin active? |
| A change still takes an hour to show up | Is the cron job *AiConnect - DataHarvester (event queue)* running? Was the ILIAS setup rebuilt after the last plugin update? |
| A deleted object is still findable | The next full run removes it in any case; until then, `tests/Manual/index_queue.php show` shows the state of the queue. |
| Something appears that must not appear | Report it immediately, with the object type and reference id — this is the failure category that actually hurts. |
| The "AI Usage" profile tab is missing | Is the plugin active, and is `AICONNECT_PLATFORM_API_KEY` in the [key file](#the-key-file)? Without a key the plugin reports itself as inactive. The *Platform and model* tab says what is wrong with the file. |
| The harvester indexes nothing while the user interface looks fine | Most likely the cron user cannot read the key file. Run `sudo -u <cron user> php .../tests/Manual/secrets.php`. |
| The plugin is suddenly inactive after an update | The keys were not carried over automatically, see [Upgrading from an older version](#upgrading-from-an-older-version). |
| The profile shows a raw key instead of text | Run *Administration » Plugins » AiConnect » Actions » Reload Languages*. |
| The chatbot suddenly stops answering at all | Budget exhausted? The affected person's *AI Usage* tab says whether it was the week or the month. |
| The chatbot does not know today's date | Is "Date and time" ticked on the *Tools* tab, and does the system prompt explicitly mention this tool? |
| An MCP server delivers nothing, with no error | Check the *MCP* tab: an active server with no tool catalogue delivers nothing — run *Refresh catalogue*. |
| The chatbot names the wrong page, or none, for "Where do I find …?" | The term used is probably missing from ILIAS's own descriptions. Add it under *Administration » Languages* to the plugin variable `builtin_tool_pages_alias_<type>`, then run *Reload Languages*. |

---

## Further reading

| Document | Content |
|---|---|
| [README.md](../README.md) | Installation, running Qdrant, the two prompt fields in detail |
| [docs/API_DOCUMENTATION.md](API_DOCUMENTATION.md) | How other plugins talk to AiConnect |
| [docs/INDIZIERTE-DATEN.md](INDIZIERTE-DATEN.md) | The complete breakdown of what each object type contributes to the index (German) |
