# AiConnect - ILIAS Plugin

**Table of Contents**

- [📖 Introduction](#-introduction)
- [📦 Installation](#-installation)
- [💡 Activation](#-activation)
- [🔑 The API keys](#-the-api-keys)
- [🧭 Qdrant](#-qdrant)
- [💬 The two prompts](#-the-two-prompts)
- [🗂 What is indexed](#-what-is-indexed)
- [📄 License](#-license)

## 📖 Introduction

AiConnect is a foundational AI plugin designed to be reused by other AI plugins. It provides a global, unified interface
to Large Language Models (LLMs) so that plugins can integrate AI capabilities without having to implement or maintain
provider-specific client logic themselves.
The client code is highly abstracted and easy to use: instead of dealing with different APIs, authentication flows,
model naming conventions, or request/response formats, consuming plugins can rely on a clean, consistent interface and
focus on their actual feature logic (chat, summarization, content generation, classification, etc.).
In addition, token usage is tracked automatically. AiConnect stores consumption data transparently in the background,
making it easier to monitor costs, enforce limits, and analyze usage across the whole system—without requiring
additional bookkeeping in each plugin.

For a full, non-technical walkthrough of the plugin for administrators and end users, see the user
manual: [German](./docs/Benutzerhandbuch.de.md) / [English](./docs/Benutzerhandbuch.en.md).  
For more information on how to use AiConnect, have a look at the [🚀 API Documentation](./docs/API_DOCUMENTATION.md).  
Which data of which object type reaches the index is listed, in German, in
[docs/INDIZIERTE-DATEN.md](./docs/INDIZIERTE-DATEN.md).

## 📦 Installation

1. Launch a terminal instance running `bash` from the project's root directory.
2. Enter the following commands to proceed with the plugin installation.

**Create directories**

```bash
mkdir -p Customizing/global/plugins/Services/UIComponent/UserInterfaceHook
cd Customizing/global/plugins/Services/UIComponent/UserInterfaceHook
```

**Clone with SSH**

```bash
git clone git@github.com:kroepelin-projekte/AiConnect.git AiConnect
```

**Or clone with HTTPS**

```bash
git clone https://github.com/kroepelin-projekte/AiConnect.git AiConnect
```

**Run 'composer install' in the plugin directory.**

```bash
php /usr/local/bin/composer install
```

**Run 'composer du' in the project's root directory.**

```bash
cd /var/www/html
php /usr/local/bin/composer du
```

## 💡 Activation

1. Sign in to ILIAS with Administrator privileges.
2. Proceed to `Administration » Extending ILIAS » Plugins`
3. Locate the desired plugin, then select `Actions » Install`, and subsequently, `Actions » Activate`.

## 🔑 The API keys

The AI platform - its address, its API standard and its key - and the Qdrant key are **not** ILIAS
settings and are not entered in the plugin's configuration form. They are read from a file in the
client's data directory:

```
<client data directory>/AiConnect/.env
```

`<client data directory>` is `[clients] datadir` from `ilias.ini.php` plus the client id, so on a
default installation:

```bash
install -d -m 700 /var/iliasdata/default/AiConnect
cat > /var/iliasdata/default/AiConnect/.env <<'EOF'
AICONNECT_PLATFORM_API="openai_compatible"
AICONNECT_PLATFORM_BASE_URL="<the AI platform's base URL, e.g. https://platform.example.org>"
AICONNECT_PLATFORM_API_KEY="<the AI Platform API key>"
AICONNECT_STORE_API_KEY="<the Qdrant API key, see below>"
EOF
chmod 600 /var/iliasdata/default/AiConnect/.env
chown www-data:www-data /var/iliasdata/default/AiConnect/.env
```

The file has to be readable by the web server user **and** by the user the ILIAS cron runs as.
Where those are the same account - the usual php-fpm or Docker setup - the configuration GUI
already reports everything, because it runs as that account. Where they differ, one of the two
failures is silent: if only the cron user cannot read the file, the configuration looks healthy
and the harvester indexes nothing. Check it as that user:

```bash
sudo -u www-data php public/Customizing/global/plugins/Services/UIComponent/\
  UserInterfaceHook/AiConnect/tests/Manual/secrets.php
```

It prints where the file is, whether it could be read, its permissions and which variables arrived.
It never prints a key.

`docs/env.example` is the same template with a comment on every line.

| Variable | Required | |
|---|---|---|
| `AICONNECT_PLATFORM_API` | no | The API standard. Allowed: `openai_compatible` (any platform with OpenAI-style `/v1/chat/completions` and `/v1/embeddings`), which is also what an absent line means |
| `AICONNECT_PLATFORM_BASE_URL` | yes | `http(s)://…`, with or without a trailing `/v1`. **There is no default** |
| `AICONNECT_PLATFORM_API_KEY` | yes | |
| `AICONNECT_STORE_API_KEY` | no | Without it the similarity search and the harvester are off |

The address and the standard are in this file rather than in the configuration form because
whoever can change where requests go can send the key and every prompt elsewhere. No provider is
built into the plugin; the model lists are downloaded from the platform's `/v1/models` by the
*Download model catalogue* button.

Without `AICONNECT_PLATFORM_BASE_URL` or `AICONNECT_PLATFORM_API_KEY`, or with an unknown
`AICONNECT_PLATFORM_API`, the plugin reports itself inactive. The plugin configuration's *Platform and model*
tab reports the state of the file, and on an installation upgraded from a
version that kept the keys in `ilSetting` it says so and offers a button that deletes those rows.
It does not print them; the message names the two `settings` rows instead.

Read through `vlucas/phpdotenv` into an array-backed repository: the values are in no environment
variable, in no `$_ENV` and in no subprocess. See `AiConnect\Config\Secrets`.

## 🧭 Qdrant

The vector store is [Qdrant](https://qdrant.tech/). AiConnect talks to it over its REST API
directly - the `symfony/ai-qdrant-store` bridge was removed, because it cannot express a named
dense vector, a sparse vector, `prefetch` or fusion.

### Which version

|                        |                                                                      |
|------------------------|----------------------------------------------------------------------|
| Verified on            | **1.19.1** - the version this plugin was built and measured against  |
| Minimum for everything | **1.12**                                                             |
| Minimum to work at all | **1.10**, with the object-type filter degraded                       |
| Recommended            | the current `latest`, kept up to date; there is no upper bound known |

Where those bounds come from - AiConnect uses four Qdrant features and each has a release it first
appeared in:

| Feature                                              | Endpoint                                        | Since |
|------------------------------------------------------|-------------------------------------------------|-------|
| Named dense **and** sparse vectors in one collection | `PUT /collections/{c}`                          | 1.7   |
| Query API with `prefetch` and `{"fusion": "rrf"}`    | `POST /collections/{c}/points/query`            | 1.10  |
| Grouped and batched queries                          | `…/points/query/groups`, `…/points/query/batch` | 1.10  |
| Facet API, used for the list of indexed object types | `POST /collections/{c}/facet`                   | 1.12  |

Only the facet call is optional: `QdrantVectorSearch::getIndexedObjectTypes()` catches its failure
and returns an empty list, so on 1.10 and 1.11 everything works except that a caller asking for
the available object types gets nothing and has to fall back to its own list. Below 1.10 the
search itself fails.

The lower bounds are read off Qdrant's release history, not measured: the plugin has only been tested
with 1.19.x. Ask the running instance what it is:

```bash
curl -s -H "api-key: $QDRANT_API_KEY" http://localhost:6336/ | jq .version
```

### Updating it with Docker

```bash
docker compose pull qdrant && docker compose up -d qdrant
```

The storage lives in a named volume, so the collection survives the container being replaced.
Two things are worth doing around an update:

1. **Check the collection afterwards.** `tests/Manual/hybrid_search.php status` prints the schema,
   the point count and the payload indexes. Same numbers before and after means the update did
   nothing to the data, which is what an update should do.
2. **Do not pin `latest` in production.** Pin the version you tested with, so a `docker compose
   pull` does not move the store underneath a running installation. `latest` is fine for a
   development box and is what the compose file below uses.

Qdrant does not migrate a collection's *schema*. Nothing in an engine update needs it to - but a
change on this side that adds or renames a named vector does, and then the collection has to be
recreated: *Administration » Plugins » AiConnect » Configure » "Vektor-Collection neu anlegen"*,
followed by a full harvest.

### The `docker-compose.yml` service

```yaml
services:
  qdrant:
    image: qdrant/qdrant:v1.19.1        # pin in production; qdrant/qdrant:latest on a dev box
    container_name: "ilias_qdrant"
    volumes:
      - qdrant_data:/qdrant/storage     # the collection lives here and must be a named volume
    ports:
      - "6336:6333"                     # host:container - 6333 is Qdrant's REST port
    environment:
      QDRANT__SERVICE__API_KEY: "<a long random string>"
    restart: unless-stopped

volumes:
  qdrant_data:
```

Notes on each part:

- **`qdrant_data`** is the whole index. Without a named volume, `docker compose down` throws the
  collection away and the next harvester run has to re-embed everything, which costs real money.
- **The port** only has to be reachable from the ILIAS container. Publishing it to the host, as
  above, is convenient for `curl` and for the manual test scripts; on a server, leave the `ports`
  block out and let the containers talk over the compose network instead.
- **`QDRANT__SERVICE__API_KEY`** is not optional. Qdrant has no other authentication: anything that
  can reach the port can read and delete every vector. Set it here and put the same value into the
  `.env` file as `AICONNECT_STORE_API_KEY` (see [The API keys](#-the-api-keys)).
- **No `depends_on` on ILIAS is needed.** The plugin connects when it harvests or searches, and
  reports a clear error when the store is unreachable rather than failing at boot.

Then enter the host in *Administration » Plugins » AiConnect » Configure* (`http://qdrant:6333`
from inside the compose network, or `http://localhost:6336` from the host). The API key is not
entered there; it is read from the `.env` file.

## 💬 The two prompts

The plugin configuration has two text fields that are easy to confuse. They do different jobs, and
the recommended text for each is shipped as a language variable (`system_prompt_default`,
`similarity_search_prompt_default`), so it arrives in the language of the installation. It is used
in two places:

- **As the field's value** on an installation that has never saved one, so a fresh installation
  starts configured rather than empty. This is a *form* default, not a runtime fallback: what is
  already stored stays stored, including a deliberately empty prompt.
- **In the byline, as a code block**, always - which is the part that matters after the first save.
  A default is visible exactly once; the moment an administrator saves anything it is gone and
  there is no way back to it. A reset button would be the other answer and is the worse one: a
  second way to lose a prompt somebody spent an afternoon on, and one more piece of state to keep
  correct. In the byline the text is simply always there, to read or to copy from.

The byline is rendered as HTML - ILIAS's `setVariable()` does not escape, which is why `nl2br()`
works in the other bylines - so `<pre>` gives a real code block. The recommendation goes through
`htmlspecialchars()` rather than `nl2br()`, because `<pre>` keeps line breaks on its own and
escaping is what stops a prompt containing a `<` from breaking the page.

| Field                        | Who reads it                         | What it decides                       |
|------------------------------|--------------------------------------|---------------------------------------|
| **System Prompt**            | the chat model, on every request     | how the assistant answers             |
| **Similarity Search Prompt** | the chat model, when choosing a tool | **when** it searches the index at all |

### Why the similarity search prompt is not a system prompt

It is handed to `Toolbox::addTool()` as the tool's **description**. The model reads it to decide
whether this tool is the right one for the question in front of it. An empty description leaves it
guessing from the tool's name alone, and the usual symptom is a chatbot that answers plausible
nonsense from its training data instead of searching. So it should say what is in the index and in
which cases to look there.

### What makes a good system prompt here

The thing to write it against is what the tool actually returns. `AccessControlledSimilaritySearch`
hands the model one JSON object per matching chunk, carrying `title`, `sub_title`, `type_name`,
`url`, `sub_url`, `path`, `offline` and the text itself. A prompt that knows those keys gets three
things a generic one does not:

1. **A source the reader can check.** `title > sub_title` names the wiki *and* the page, the
   glossary *and* the term - which is the whole point of sub-documents.
2. **A link that works.** `sub_url` when it is there, `url` otherwise, and never one the model
   invented. `VectorSearchHit::targetUrl()` makes the same choice for consumers that use the
   search API directly.
3. **A location.** `path` is what answers "wo finde ich das", which is a large share of what people
   ask a platform assistant.

Two things to tell it *not* to do, both specific to this system:

- **Do not hedge about permissions.** The access check has already run, per hit, per request:
  everything the model receives is something the person asking may read. A model left to worry
  about it produces "sofern Sie berechtigt sind" on every answer.
- **Do not name authors.** Nothing the harvester writes contains them - forum posts, blog postings
  and sessions all have their author columns deliberately left out - so a model that names one is
  inventing it.

The rest is ordinary: answer in the language of the question, summarise rather than quote, and say
so when nothing was found instead of guessing. The shipped default does all of the above and is
meant to be adapted in tone and subject area, keeping the rules about sources, links and inventing.

## 🗂 What is indexed

Every object type the harvester walks, what it contributes and what is deliberately left out:
[docs/INDIZIERTE-DATEN.md](./docs/INDIZIERTE-DATEN.md) (German, written for administrators and for
whoever has to answer what the index contains).

## 📄 License

AiConnect is free software, licensed under the
[GNU General Public License version 3](https://www.gnu.org/licenses/gpl-3.0.html) (GPL-3.0-only),
the same license as ILIAS itself. The full text is in [LICENSE](./LICENSE).

The libraries installed through Composer keep their own licenses (MIT, Apache-2.0, BSD-3-Clause
and LGPL-3.0), all of them compatible with the GPL-3.0. The fonts in `docs/pdf/fonts` are
licensed under the SIL Open Font License, see [OFL.txt](./docs/pdf/fonts/OFL.txt).
