# AiConnect - ILIAS Plugin Documentation

**Table of Contents**

- [🚀 API Documentation](#-api-documentation)
- [🔎 Vector Search](#-vector-search)
- [🧲 Content Provider](#-content-provider)
- [✅ Rate Limiter and Cache](#-rate-limiter-and-cache)
- [📶 Database Seeder for Token Usage](#-database-seeder-for-token-usage)

## 🚀 API Documentation

```php
$prompt = 'Was ist E-Learning?';

$ai_connect = \ilObjectPlugin::getPluginObjectByType('kpg_aiconnect');
if (!$ai_connect instanceof \ilAiConnectPlugin || !$ai_connect->isActive()) {
    return;
}
// isActive() is false without the platform's URL and API key, and both are read from
// <client data dir>/AiConnect/.env rather than from ilSetting - so an installation whose file is
// missing or unreadable looks exactly like one where the plugin was never switched on. That is
// deliberate: a consumer has one question to ask, and this is it.

// getPlatform() takes no platform name any more: there is one, and the .env file says which. An
// argument is still accepted and ignored. getModel() takes an optional model id, as the platform
// spells it ("mistralai/Mistral-Nemo-Instruct-2407") - without the "<Platform>: " prefix of
// earlier versions, which is still accepted and removed.
$model = $ai_connect->getPlatform()->getModel();

try {

    $result = $model
        ->addSimilaritySearchTool()
        ->prompt(new PluginIdentity($this->plugin->getPluginName()), $prompt);

} catch (\AiConnect\Usage\BudgetExceededException $e) {
    // Budget exceeded: user friendly message
} catch (\Exception $e) {
    // Handle other exceptions
}
```


A plugin first retrieves a `Model` from the `Platform`.  
The model can optionally be configured with additional capabilities before sending the actual prompt.  
Each request includes a `PluginIdentity` so usage can be attributed to the calling plugin.

```mermaid
sequenceDiagram
    actor Dev as Plugin Code
    participant P as Platform
    participant M as Model
    participant I as PluginIdentity
    participant AI as AI Backend

    Dev->>P: getModel()
    P-->>Dev: Model


    opt optional tool setup
        Dev->>M: addTool(...)
        Dev->>M: addSimilaritySearch()
    end

    Dev->>I: new PluginIdentity(pluginName)

    Dev->>M: prompt(I, prompt)
    M->>AI: execute request
    AI-->>M: response
    M-->>Dev: result
```

### Structured Output

Instead of parsing free text, a consuming plugin can hand `promptForObject()` a plain DTO instance to be filled in from the model's response. The object's class shape (public, typed properties - PHP doc comments on them are used as field descriptions) becomes the schema the model is asked to answer with, and the response is deserialized back onto that same instance.

```php
final class PageContent
{
    public string $title;
    /** Short one or two sentence teaser for the page. */
    public string $teaser;
    /** @var string[] */
    public array $sections;
}

$page_content = new PageContent();

try {
    $page_content = $model->promptForObject(
        new PluginIdentity($this->plugin->getPluginName()),
        'Erstelle eine Seite zum Thema "Photosynthese" für Schüler der 7. Klasse.',
        $page_content,
    );
} catch (\AiConnect\StructuredOutput\StructuredOutputException $e) {
    // the model's response could not be parsed into PageContent - user friendly message / retry
} catch (\AiConnect\Usage\BudgetExceededException $e) {
    // Budget exceeded: user friendly message
} catch (\Exception $e) {
    // Handle other exceptions
}
```

This is prompt-based rather than relying on a provider's native "guided decoding" (strict JSON-schema enforcement server-side): none of AiConnect's currently configured models are known to reliably enforce it, so `promptForObject()` works with any chat model, at the cost of no hard grammar guarantee - a malformed or incomplete response surfaces as a `StructuredOutputException` rather than a guaranteed-valid object. Write DTOs with that in mind (defensive defaults, or a catch that falls back to free text) and keep them focused - deeply nested or very large schemas are harder for the model to fill in correctly.

### Built-in tools — what every model already has

A consumer plugin gets six tools without registering anything, and without being able to forget
them. They are added in `AiConnect\Tools\Tool`'s constructor, so every `Model` returned by
`getPlatform()->getModel()` has them from the moment it exists:

| Tool name | Answers |
|---|---|
| `ilias_current_datetime` | The current date, time, weekday, calendar week and time zone, in the user's own zone |
| `ilias_learning_progress` | The **asking user's own** learning progress: status, percentage, last change, time spent, path and link, filterable by status and title |
| `ilias_calendar_appointments` | The **asking user's own** calendar for a period around today: personal, course, group, session and exercise appointments |
| `ilias_mail_search` | A search in the **asking user's own** ILIAS mailbox, by subject or message text |
| `ilias_find_page` | Where a page of this ILIAS is: the asking user's own main menu entries, and - for administrators - the administration pages with the topics each one covers |
| `ilias_due_items` | What is due for the asking user, overdue included: their open tasks with deadlines, the availability periods of objects, and the examination periods of tests |

They exist because none of it is in the vector index and none of it ever will be: the index holds
content that many people share, and these four answers belong to one person and to this minute. A
chatbot without them answers "what have I still got open?" out of a similarity search, which cannot
know, and answers "is that deadline past?" out of whatever year was in the model's training data.

Three things a consumer should know and nothing it has to do:

- **None of them takes a user id.** The user comes from the session. There is no argument by which
  a model could ask about somebody else, which is why there is nothing for a consumer to guard.
  The three personal tools are not registered at all for the anonymous account.
- **The permissions and the privacy settings are checked here.** Every learning progress row goes
  through `ilAccess::checkAccess('read', ...)` in this request, and the three ILIAS settings that
  govern whether a learner may see their own progress are checked before a row is read. The
  calendar shows exactly the calendars the user's own calendar page shows.
- **An administration can switch each of them off**, on the *Tools* tab of the plugin
  configuration. All six are on unless somebody unticks one, so nothing has to be configured for
  them to work. A consumer must not assume a tool is there - the model simply has one tool fewer,
  which is a situation it handles on its own.

`ilias_find_page` is the one worth knowing a little more about, because what it can and cannot do
is easy to misread. It answers with the **page**, never with an individual setting: ILIAS has no
register of settings - a setting is a label a GUI class builds at runtime - so nothing anywhere
records which page `max_upload_size` lives on. What carries the search is the one-line description
ILIAS keeps next to every administration page, plus alias keywords in this plugin's language files
(`builtin_tool_pages_alias_<type>`) for the pages ILIAS words differently from everybody else. An
installation whose people ask for a page by a name of their own can add that name in the language
administration, and it takes effect after *Reload Languages* with no code change.

`ilias_due_items` is the answer to questions with a date in them, and it exists because no other
tool has one: a test with an examination period creates no calendar appointment, the learning
progress knows a test's status and not its dates, and the similarity search finds a test by what is
written in it, to which "heute" means nothing. One limit is inherited from ILIAS and worth knowing:
a **missed exercise deadline is not in ILIAS's own to-do list**, because only what can still be
submitted appears there - so the tool shows what the person's dashboard shows. The overdue entries
it does show are availability and examination periods, which it works out itself.

The system prompt is what decides whether the model reaches for them. The recommendation in the
plugin configuration says so in as many words; a consumer that passes its own `$system_prompt` to
`prompt()` should say something equivalent, above all that the model has no clock of its own and
has to ask for the date before it reasons about "today" or "next week".


### MCP tools — also there, and also nothing to do

An installation can configure any number of **MCP servers** on the *MCP* tab of the plugin
configuration, and every tool of every active server is registered for every `Model` exactly as the
built-in ones are. A consumer plugin does not call anything and does not have to know whether a
server exists.

What arrives is the server's own tools, one each, under the name `mcp_<prefix>_<tool>` — not one
generic "call an MCP tool" entry. The description the model reads is the server's own, optionally
with a sentence the administration put in front of it, and the argument schema is the server's
`inputSchema` unchanged.

Four things a consumer should know:

- **`addMcpTool()` does nothing.** It is kept on `Model` and on `Tool` so that older code still
  compiles. Before milestone M it connected to a single configured server *inside the call*, could
  throw a `ConnectionException` into the consumer's request, and registered one tool the model had
  no way to use.
- **A remote tool never throws.** A server that is unreachable, a tool that fails and a tool called
  with the wrong arguments all come back as a sentence for the model, not as an exception. A
  consumer sees a slightly different answer, never a failed request.
- **A tool call costs a network round trip inside the request.** It is bounded by the
  administration's `mcp_timeout` (15 seconds unless raised), and a server that has failed once is
  not tried again in the same request.
- **The tool list is not a contract.** It changes when an administrator configures a server,
  switches one off, refreshes a catalogue, or restricts one to a set of roles — so two users of the
  same consumer plugin can be offered different tools. A consumer must not assume any particular
  tool is present, which is the same rule as for the built-in ones.
- **A server can be restricted to roles**, and that restriction is the only one there is. Unlike a
  vector search hit, which `ilAccess` checks again for every row in every request, a remote tool has
  no ILIAS permission concept behind it: whatever the server answers, the asking person gets. The
  check runs before registration, so a user without the role is never told the tool exists.

`Model::maxToolCalls()` scales with the number of registered tools, so a server contributing ten
tools raises the ceiling on how many rounds one question may take. Worth knowing when reading a
token bill.

### Budgets - what `BudgetExceededException` means

Every model call passes two per-user gates before anything reaches the platform: the **monthly**
token budget, and - when the administration has switched it on - a **weekly** share of it, counted
over the ISO calendar week. A request has to pass both, so an exception can mean either.

There is nothing for a consumer to implement. Catching `BudgetExceededException` and showing a
message of your own is the whole contract, and that is unchanged. If you want to say *when* the user
may try again, the exception now carries which limit refused it:

```php
} catch (\AiConnect\Usage\BudgetExceededException $e) {
    $message = $e->period === \AiConnect\Usage\BudgetExceededException::PERIOD_WEEK
        ? $this->plugin->txt('budget_exceeded_week')   // "... again on Monday"
        : $this->plugin->txt('budget_exceeded_month'); // "... again next month"
}
```

The user can see both figures themselves under *Einstellungen » Profil » KI-Nutzung*, so a message
that merely says "budget exhausted" is still a complete answer.

Note that the check **reserves** what a request may cost - the estimated input plus the `max_tokens`
you asked for - rather than what it did cost, which is only known afterwards. Raising `max_tokens`
for one call therefore makes that call harder to afford, which is deliberate.

## 🖼️ Image Generation

Text-to-image, for a plugin that wants a picture from a description: a course header, an
illustration for a page. It is optional in every sense:

- the platform may offer no image model;
- the administration may have left it off, which is the default;
- the current user may not have one of the allowed roles, which is only the administrator by
  default.

All three answer the same way, `isAllowed() === false`, and a consumer hides its button. Nothing
here is required of any plugin.

A complete, working consumer is the demo in the *AiConnectTest* plugin,
`AiConnectTest\ImageDemoPage`. Open any ILIAS page with `&kpg_aict_image=1` to reach it. It
duck-types the feature, builds its form from `constraints()`, shows `status()`, catches all three
exceptions, and shows the label under every picture.

```php
/** @var ilAiConnectPlugin $ai */
$generator = $ai->getImageGenerator();

if (!$generator->isAllowed()) {
    return; // no button
}

$status = $generator->status();            // display only
$text = sprintf('Sie können diesen Monat noch %d Bilder erzeugen.', $status->remaining());

$constraints = $generator->constraints();  // what the configured model accepts
// $constraints->max_images, ->sizes (or ->min_side/->max_side/->side_step), ->formats

try {
    $images = $generator->generate(
        new \AiConnect\PluginIdentity('MyPlugin'),
        'A lighthouse at dusk, watercolour',
        new \AiConnect\ImageGeneration\ImageRequest(count: 1, size: '1024x1024'),
    );
} catch (\AiConnect\ImageGeneration\ImageLimitExceededException $e) {
    // $e->scope is 'user' or 'global', $e->remaining how many would still have been possible.
    // It extends BudgetExceededException, so an existing budget catch keeps working.
} catch (\AiConnect\ImageGeneration\ImageGenerationNotAllowedException $e) {
    // $e->reason: inactive | unavailable | anonymous | role
} catch (\AiConnect\ImageGeneration\InvalidImageRequestException $e) {
    // size, count or format outside $constraints, or an empty prompt - nothing was sent
}

foreach ($images as $image) {
    // $image->bytes, ->mime_type (image/png or image/jpeg), ->extension(), ->toDataUri()
    // $image->label  "Mit KI erzeugt (FLUX.1-schnell)" in the user's language
    // $image->marked whether the machine-readable marking is in the bytes
}
```

### `status()` shows, `generate()` decides

`status()` is for a sentence like the one above and nothing else. `generate()` computes the same
figures again when it is called and refuses on those. A request for more pictures than are left is
**refused whole**, before anything is sent: the provider bills every picture it generates, so there
is no partial answer. With `new ImageRequest()` a consumer always gets one picture in the model's
default size.

### Pictures are counted in pictures

The limits are a number of pictures per user per month, plus an optional one for the whole
installation. The token budget is not touched: a picture is not counted in tokens, and
`BudgetExceededException` from a chat call and `ImageLimitExceededException` from a picture are two
different pots.

### Marking a picture as AI-generated

AiConnect writes the machine-readable half itself: an XMP packet with IPTC
`DigitalSourceType = trainedAlgorithmicMedia` in every PNG and JPEG it hands out. The consumer
cannot switch it off.

The **visible** half is the consumer's job, because only the consumer knows where the picture
appears. Show `$image->label` as a caption or byline wherever the picture is shown.

The embedded marking is lost when a picture is re-encoded. If you scale or convert it, write it
again:

```php
$bytes = \AiConnect\ImageGeneration\ImageProvenance::mark($scaled, $image->model, $image->label) ?? $scaled;
```

### What AiConnect does not do

- **It stores no picture.** Whether one becomes an IRSS resource, a file object or nothing at all
  is your decision.
- **It keeps no prompt.** The usage log has no prompt column.
- **It never takes a user id.** The user is the one of the current request, as everywhere else.

## 🔎 Vector Search

Read access to the Qdrant collection the DataHarvester maintains, **without** involving a language
model. A query is embedded and compared against the indexed content; what comes back are ILIAS
objects, not generated text. This is what a search box needs and it costs one embedding call rather
than a completion.

The search is **hybrid**: the same query runs semantically (against the embeddings) *and* lexically
(as character trigrams, against a sparse vector stored next to every chunk), and Qdrant fuses the two
ranked lists itself. A consumer does not have to do anything to get that, and specifically **does not
need a second, lexical retrieval of its own** — see "Scores" below for what comes back.

```php
use AiConnect\PluginIdentity;
use AiConnect\Search\VectorSearchException;
use AiConnect\Search\VectorSearchRequest;

global $DIC;

$ai_connect = $DIC['component.factory']->getPlugin('kpg_aiconnect');
if (!$ai_connect instanceof \ilAiConnectPlugin || !$ai_connect->isActive()) {
    return; // AiConnect is absent or has no API key - hide the feature
}

$search = $ai_connect->getVectorSearch();
if (!$search->isAvailable()) {
    return; // the vector store is switched off or unconfigured - hide the feature
}

try {
    $hits = $search->search(
        new PluginIdentity('YourPlugin'),
        new VectorSearchRequest(
            query: 'Wie melde ich mich für einen Kurs an?',
            limit: 10,
            object_types: ['crs', 'file'], // empty = every indexed type
            min_score: 0.45,
        )
    );
} catch (VectorSearchException $e) {
    // the embedding call or the store request failed; the detail is already in the AiConnect log
}

foreach ($hits as $hit) {
    // $hit->ref_id, ->obj_id, ->type, ->type_name, ->title, ->description, ->url, ->chunk_text
    // $hit->path           where the object sits, e.g. "ILIAS > Kurs Projektmanagement > Material"
    // $hit->offline        whether the object was offline when indexed - see below
    // $hit->score          cosine similarity of the matched chunk
    // $hit->lexical_score  how much of the query occurs literally in it, 0.0 .. 1.0
    // $hit->fused_score    the rank fusion that decided the order - see "Scores"
    // $hit->matchedLexically()

    // A hit can be one *part* of an object - see "Sub-documents" below
    // $hit->sub_title      "Baiserhaube", or null when the hit is the whole object
    // $hit->sub_url        deep link to that part, or null
    echo $hit->displayTitle();   // "AiConnect Testwiki > Baiserhaube", or just the object title
    echo $hit->targetUrl();      // the deep link where there is one, the object's URL otherwise
}
```

### Sub-documents - when a hit is a *page*, not an object

Six types are indexed as **several** documents: one for the object itself and one for each of its
parts. A search can therefore return the same object more than once, each time naming the part that
matched and linking straight to it.

| Type | One document per | `sub_title` looks like |
|---|---|---|
| `wiki` | page | `Baiserhaube` |
| `glo` | term | `Blindbacken` |
| `lm` | page | the page's title |
| `blog` | published posting | `Rhabarber richtig schaelen` |
| `frm` | thread | `Warum faellt mein Baiser zusammen` |
| `dcl` | record | `Ansprechpartner: Datenschutz` (the table, then its leftmost value) |

| Field | For a wiki page | For a file, a course, a session … |
|---|---|---|
| `$hit->ref_id` | the **wiki's** reference id | the object's |
| `$hit->title` | the **wiki's** title | the object's |
| `$hit->url` | the wiki | the object |
| `$hit->sub_title` | `Baiserhaube` | `null` |
| `$hit->sub_url` | the page's goto link | `null` |

Two consequences for a consumer:

1. **Use `displayTitle()` and `targetUrl()`** rather than choosing between the fields yourself. They
   handle the case a hand-written fallback always gets wrong: a part that exists but has no title or
   no linkable target - a wiki page without a name - which has to behave like an absent one instead
   of producing a trailing separator or a link to nowhere.
2. **`limit` counts documents, not objects.** A result list that wants one row per object groups the
   hits by `ref_id` itself and asks for a correspondingly larger limit. That is the way round it is,
   deliberately: a wiki with three good pages has three good answers, and only the consumer knows
   whether its list wants to show them or fold them.

Every hit written before sub-documents existed, and every hit from a type that is not split, has
`sub_title` and `sub_url` at `null`. Code that ignores both fields keeps working unchanged.

### What the caller does not have to do

| Concern | Handled where |
|---|---|
| Embedding the query with the configured model | inside `search()` |
| Attributing the embedding tokens to the caller | `PluginIdentity` passed to `search()`, recorded as usage type `Embedding` |
| Not paying twice for the same phrase | `QueryVectorCache`, keyed by model + query |
| Restricting the search to what the user may see | `roles` prefilter **and** an `ilAccess::checkAccess('read', …)` per hit |
| Collapsing the many content chunks of one document into one result | Qdrant's grouped query on `external_document_id`. Note *document*, not object - see "Sub-documents" |
| Removing the indexer's own object header from the excerpt | `chunk_text` is returned stripped - see below |
| Finding a word *fragment*, or a word inside a German compound | the lexical half of the hybrid query, inside Qdrant |
| Merging a semantic and a lexical result list | Qdrant's reciprocal rank fusion; the returned list is already fused |

### `path` - where the object sits

`$hit->path` is the object's place in the repository at indexing time, as a readable chain of
ancestor titles ending in the object itself: `ILIAS > Kurs Projektmanagement > Materialien`. It is
written by the harvester from `ilTree::getNodePath()`, so it is subject to the same staleness as
every other payload field - an object moved since its last indexing run still shows its old place
until the harvester has seen it again.

It is **empty** for a hit whose point was written before this field existed. Treat it as optional and
render nothing rather than an empty separator when it is.

The same chain is stored as reference ids in the payload key `path_ref_ids` (root first). It is not
on the hit, because no consumer needs it yet; it is there so that restricting a search to a subtree
can later be a plain payload filter rather than a new retrieval path.

### `offline` - and why an offline object can be a hit at all

Offline objects are indexed rather than left out, because an author or administrator can open one
and wants to find it. A caller never has to act on the flag to stay safe: `search()` runs
`ilAccess::checkAccess('read', '', $ref_id)` for every hit, and ILIAS answers false for an offline
object unless the user has `write` on it - centrally, in `ilAccess::doActivationCheck()`, before any
per-type check. So a user who may not see an offline object cannot receive it as a hit.

`$hit->offline` is therefore a **label**, for the author who *can* see it. Show it as such, or
ignore it.

### `chunk_text` is content, not metadata

The DataHarvester writes a fixed header in front of every object's indexed text:

```
Title: Buch_Projektdokumentation.pdf
Description:
Type: file
Location: ILIAS > Kurs Projektmanagement > Materialien

Inhalt:
```

That header is there for the embedding's benefit, and it earns its place: removing it from the index
was tried and measurably *worsened* relevance, because it dampens objects with little content of
their own instead of letting them answer every query. It is of no use to a consumer, though - every
field in it is already a field of the hit - and for a near-empty object the header *is* the whole
chunk, so a caller quoting `chunk_text` as an excerpt would show a block of metadata instead of a
reason the object matched. `search()` therefore strips it, and a hit whose chunk was nothing but the
header comes back with an empty `chunk_text`.

The match is literal against the format the harvester produces, not a general "looks like a
key-value line" rule. A document whose own first line happens to read `Titel: …` keeps it, and if the
harvester's format ever changes the header reappears - visibly wrong, rather than silently eating
the first lines of somebody's content.

### Permissions

Two different mechanisms, and only one of them is trusted:

- The **`roles` payload filter** reflects which roles had read access when the object was last
  indexed. It can be stale between harvester runs, and it exists purely so a query does not have to
  score content the user almost certainly may not see.
- The **RBAC check** on every surviving hit is the authority. It runs per request against live
  permissions. `read` is used, not `visible`, because a hit carries a snippet of the object's
  content and `visible` does not entitle a user to that.

A consumer therefore never has to add its own access check, and must not cache results across users.

### Scores

Three numbers come back, because a hybrid search has no single "relevance": it asks two questions
that are not measured in the same unit, and then orders by a third that is derived from neither.

| Field | What it is | Comparable across queries? |
|---|---|---|
| `$score` | cosine similarity of the matched chunk | yes, within one embedding model |
| `$lexical_score` | the fraction of the query's character trigrams that occur in that chunk: 1.0 means all of them, 0.0 means none | yes - it needs no model and no corpus to interpret |
| `$fused_score` | the reciprocal rank fusion that decided this hit's position | **no.** It is built from ranks, so it says nothing about quality |

Rules of thumb: show `$score`, order by the order the list already has, and use
`$hit->matchedLexically()` when you want to explain *why* something is in the list. Never show
`$fused_score` as a relevance figure and never threshold against it.

The order is **stable**: the same query against an unchanged index returns the same list in the
same order, so it can be cached and paginated. Fused scores tie constantly - they are rank sums -
and where they do, the hit with the higher lexical coverage comes first, then the higher cosine,
then the lower point id. Before that tie-break existed the order came straight out of Qdrant and
two identical requests could disagree about first place.

`$score` has no absolute meaning - it is only comparable within one embedding model, and even
unrelated text scores well above zero. Measured on `BAAI/bge-m3` with a small German collection:

| Query against indexed German content | Score |
|---|---|
| Exact topic match | 0.63 |
| Same word with one typo | 0.62 |
| Same topic phrased differently | 0.58 |
| Unrelated but real content | 0.33 - 0.44 |
| Gibberish | 0.43 |

So a cutoff is not optional: without `min_score` every query returns a full page of whatever happens
to be closest. Around **0.45** separates real matches from noise for this model. Re-measure it if the
embedding model changes.

**`min_score` reaches the semantic half only.** A hit the lexical half found survives it whatever its
cosine is, and that is deliberate: a title the user can read with their own eyes has no similarity to
be far below anything, and discarding it because some *other* object embedded well would throw away
the one result they can verify themselves. The lexical half has a floor of its own, a fixed coverage
threshold, so "survived `min_score` lexically" means the words really are in the text rather than a
trigram or two being in common.

### Payload indexes

The fields used in filter clauses - `roles`, `ref_id` and `type` - are indexed in Qdrant. Without an
index Qdrant walks the payload of every candidate point to evaluate a filter and cannot use the
filter to prune the vector index. `AiConnect\Store\HybridQdrantStore::setup()` creates them if they are
missing, so an existing installation picks them up on its next harvester run; a collection that
already has them costs one extra `GET` per call.

### Collection schema

Each point carries **two named vectors**: `dense` (the embedding, 1024 dimensions, cosine) and
`sparse` (character trigrams). A collection created before that schema cannot be written to or
searched - Qdrant cannot add a vector field to a collection that holds points - and the plugin
configuration therefore has a **"Recreate Vector Collection"** action, which also clears the index
table so the harvester refills the empty collection. The configuration screen says so when it finds
an outdated collection, and the cron job refuses to run against one.

### After adding classes

ILIAS autoloads plugin classes through the **classmap** in the root `composer.json`, not through
PSR-4. New class files are invisible until the map is rebuilt:

```bash
composer dump-autoload
```

## 🧲 Content Provider

ContentProvider are classes that provide content to the AiConnect plugin for a specific ILIAS object content type.

New ContentProvider must be implemented in `classes/DataHarvester/Content/Provider`. The type must be added to the Enum.
Also the provider must be registered in `classes/DataHarvester/DataHarvesterCronJob.php`.

### Repository object plugins

A repository object plugin does **not** need to do any of that, and does not need to touch
AiConnect at all: every active `robj` plugin type is harvested automatically. Objects of the type
are indexed with their title, description, type name, URL and repository path, plus their COPage
page if the plugin registered one under its own type id in `copg_pobj_def`. That is enough to make
the object findable through the vector search and through the chatbot.

Two consequences worth knowing:

- **The plugin's type appears in the administration's list of indexed object types**, labelled with
  the plugin's own name, and can be unticked there like any other.
- **Deactivating the plugin removes its objects from the index** on the next harvester run, and
  reactivating it indexes them again. A deactivated plugin's objects cannot be opened, so they
  should not be findable - but on a large installation the re-index is not free.

### There is nothing for a plugin to implement, deliberately

A plugin whose objects carry content the fallback cannot see - its own tables, a page under a parent
type that is not the type id, anything with its own visibility rules - gets **metadata-only**
indexing, and that is the final answer rather than a stopgap.

AiConnect published an opt-in interface for this once (`AiConnect\Contract\ProvidesAiContent`, a
single method on the plugin class returning a content provider). It has been removed. The reason is
a standing rule for this plugin family and not a judgement about the interface: **another plugin
must never have to implement anything for its content to be recognised.** An interface AiConnect
publishes is an expectation AiConnect creates, even when implementing it is optional - and it also
means the plugin's code has to know AiConnect exists. Neither is wanted.

So the contract for a repository object plugin is the empty one:

- Install it and activate it. Its objects are indexed with their title, description, type name,
  URL and repository path, and are findable by all of them.
- If the plugin registers a COPage parent type under its own type id, its pages are indexed too,
  including the `<PluggedProperty>` values of any page component element on them.
- Content in the plugin's own tables is not indexed. The object is still findable; only its
  contents are not searchable.

If a plugin wants more than that, the way to get it is to put the text somewhere generic - a COPage
page, or a page component's property bag (see "Page component plugins" below) - not to implement an
AiConnect interface.

### `ProvidesSubDocuments` — when one object is several documents

An object whose parts a reader thinks of as separate things — pages, entries, records — can
contribute one document per part instead of one big one. Each part then gets its own entry in the
index, its own chunks, its own row in a result list and its own deep link, and editing one part
re-embeds one part rather than all of them.

This is a **second, optional** interface, so nothing written against
`ObjectContentProviderInterface` has to change. `AbstractContentProvider` already implements it with
a default that yields whatever `load()` returns, so a provider that extends it and ignores this
section behaves exactly as before.

```php
use AiConnect\DataHarvester\LoadedContent;

final class MyProvider extends \AiConnect\DataHarvester\AbstractContentProvider
{
    public function supports(string $obj_type): bool
    {
        return $obj_type === 'xmyp';
    }

    /** The object itself: its title, its description, its introduction. */
    public function load(int $ref_id): LoadedContent { /* … */ }

    /** @return iterable<LoadedContent> */
    public function loadParts(int $ref_id): iterable
    {
        yield $this->load($ref_id);

        foreach ($this->entryRows($ref_id) as $row) {
            yield $this->buildLoadedContent(
                ref_id: $ref_id,
                obj_type: 'xmyp',
                url: $this->getUrl($ref_id, 'xmyp'),
                title: $object_title,          // the OBJECT's title, not the part's
                description: $object_description,
                raw_text: /* … */,
                sub_id: (string) $row['id'],   // a stable ILIAS id
                sub_title: $row['title'],
                sub_url: $this->deepLinkFor($ref_id, (int) $row['id']),
            );
        }
    }
}
```

**Rules for a part**, on top of the four above:

5. **`sub_id` is a stable ILIAS id — never a title and never a position.** A title changes when the
   part is renamed and a position shifts when one is inserted; either makes unchanged parts look new
   and re-embeds the whole object.
6. **Yield the object itself as a part with `sub_id: null`.** Otherwise a search for the object's own
   name has nothing to match.
7. **Build `sub_url` from ILIAS's own goto helpers**, never by assembling a string. The formats have
   changed across releases. See `WikiContentProvider` (`ilObjWikiGUI::getGotoLink()`),
   `GlossaryContentProvider` (the `git` namespace) and `LearningModuleContentProvider` (the `pg`
   target) for the three worked examples. Return `null` rather than a guess — the hit then links to
   the object, which is what it did before.
8. **Prefer a generator.** It is what keeps the whole text of a large object out of memory at once,
   and it is the reason `max_content_chars` no longer has to truncate such an object.

`getSourceHash()` keeps its object-level meaning and its rule 3: it decides whether the object is
loaded at all. Only when it says something changed is `loadParts()` called, and the harvester then
compares each part against what it stored and embeds only what differs.

### Page component plugins — indexed without implementing anything

A COPage page component plugin needs **no** integration with AiConnect, and there is deliberately
nothing to implement, extend or declare. What decides whether its text reaches the index is where
the plugin keeps that text.

A `<Plugged>` element serialises into the page like this:

```xml
<Plugged PluginName="MyComponent" PluginVersion="1.0.0">
  <PluggedProperty Name="element_id">2696</PluggedProperty>
  <PluggedProperty Name="headline">Schnittfeste Füllung</PluggedProperty>
</Plugged>
```

Everything in that property bag is in `page_object.content`, so the harvester reads it with the
rest of the page. **A property value that reads as human text is indexed**; one that reads as
machinery is not. The rule is the value's shape, never its name — you may call your fields whatever
you like. A value is skipped when it

- carries no letter (`2696`, `1787131802`, `2026-09-03 22:02:30`, `0.19.0`),
- is serialised PHP or JSON (`a:1:{i:0;s:2:"92";}`, `{"mode":"cards"}`),
- is a hexadecimal digest or a UUID,
- is one token glued out of machine separators (`il__file_4711`, `not_set`, `a/path`, a URL,
  `theme#:#variant`),
- is a SCREAMING_SNAKE constant (`CONTAINER_CURRENT_RECURSIVE`).

Markup in a property is stripped, so a rich text field is indexed as its text. A single word is
kept — a headline may well be one.

What is **not** indexed is content the plugin keeps in its own tables, with only an id in the bag.
Reaching that would mean AiConnect calling the plugin's renderer inside the harvester's cron, which
it does not do: it would run foreign GUI code on a schedule, as whichever user the cron runs as.
So a plugin with substantial content of its own — versioned, reviewed, related to other rows — is
found by its page's title, description and location, and its text stays out.

Two things follow for a plugin author who wants their text in the index:

1. **Put it in the property bag** if it fits there. Nothing else is required, on either side: no
   interface, no class, no version dependency, and the plugin installs and runs identically on an
   installation without AiConnect.
2. **You get change detection with it.** A property lives in the page, so editing it moves
   `page_object.last_change` and the harvester notices on the next run. Text in your own table
   moves nothing the harvester can see, so even if it were read, an edit would not be picked up
   until the page itself was touched.

## ✅ Rate Limiter and Cache

ILIAS cache is necessary for rate limiting.
The cache can be Memcache or any other option that is supported by ILIAS.

config.json example:
```json
{
  "globalcache" : {
    "service" : "memcached",
    "components" : "all",
    "memcached_nodes" : [
      {
        "active" : true,
        "host" : "memcached",
        "port" : 11211,
        "weight" : 100
      }
    ]
  }
}
```

## 📶 Database Seeder for Token Usage
Fill the database with token usage test-data.
```bash
php setup/setup.php achieve AiConnect.usage_table_seeder 
```

Clear the database.
```bash
php setup/setup.php achieve AiConnect.truncate_usage_table 
```