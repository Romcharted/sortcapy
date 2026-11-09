# Abilities and MCP: SortCapy for AI agents

SortCapy registers five **abilities** with the WordPress Abilities API (WordPress 6.9+). An ability is a typed function with an input schema, an output schema and a permission check, reachable in three ways:

- from PHP: `wp_get_ability( 'sortcapy/stats' )->execute( array( 'days' => 7 ) )`;
- over the REST API: `/wp-json/wp-abilities/v1/abilities/{name}/run`;
- from an AI agent (Claude, Cursor…) through the **MCP Adapter** plugin, which turns abilities into tools of the Model Context Protocol.

SortCapy does not ship MCP Adapter and does not depend on it: install it only if you want to connect an agent. The abilities work without it (PHP, REST).

| Ability | What it does | Permission | Annotations | HTTP verb |
| --- | --- | --- | --- | --- |
| `sortcapy/classify` | Classifies a text, applies nothing | `manage_sortcapy` | readonly false, destructive false, idempotent true | `POST` |
| `sortcapy/stats` | Volumes per Source and category over N days | `review_sortcapy` | readonly true, destructive false, idempotent true | `GET` |
| `sortcapy/get-rules` | Reads the rules of the Sources | `manage_sortcapy` | readonly true, destructive false, idempotent true | `GET` |
| `sortcapy/update-rules` | Changes the rules of one Source | `manage_sortcapy` | readonly false, destructive true, idempotent false | `POST` |
| `sortcapy/submit` | Sends an item to a custom Source (lot 18 bis): stores it, classifies it and runs its e-mails, webhook and labels | `classify_sortcapy` | readonly false, destructive false, idempotent false | `POST` |

All five are in the `sortcapy` ability category and set `meta.public`, `meta.show_in_rest` and `meta.mcp.public` (WordPress 7.1 reads `public`; 6.9 and 7.0 need the two others).

## Permissions

The abilities follow the REST API of SortCapy:

- `sortcapy/stats` needs `review_sortcapy`, like SortCapy > Dashboard and `GET /sortcapy/v1/stats`: a moderator who reviews decisions can ask an agent for the figures.
- The three others need `manage_sortcapy`, like SortCapy > Sources and SortCapy > Settings:
  - `classify` spends the site's credit at the AI provider on each call;
  - `get-rules` shows the configuration;
  - `update-rules` changes what is applied to the site.

Administrators have both capabilities. An agent acts as the WordPress user it connects with: an application password of a moderator only gives it `sortcapy/stats`.

## Why these annotations and verbs

WordPress picks the HTTP method of `/run` from the annotations:

- `readonly` abilities take `GET`, with the input in the query string;
- abilities that are both destructive and idempotent take `DELETE`, with the input in the query string too;
- every other ability takes `POST`, with the input in the JSON body.

The annotations follow from that:

- **`classify` is not readonly**, although it changes nothing: as a readonly ability, the text to classify would travel in the URL and end up in server and proxy logs. It also spends credit on each call. It is still non-destructive and idempotent.
- **`update-rules` is destructive**: it replaces the list of categories or labels and changes what is applied automatically to the site. MCP clients that read the annotation ask before running it.
- **`update-rules` is declared non-idempotent** although sending the same rules twice gives the same result. In WordPress 7.1.4, `WP_REST_Abilities_V1_Run_Controller::validate_request_method()` decides the method:
  - `readonly` gives `GET`;
  - otherwise, `destructive` and `idempotent` together give `DELETE`;
  - anything else gives `POST`.

  `GET` and `DELETE` read the input from the query string, so a destructive and idempotent `update-rules` would carry the categories in the URL. Declaring it non-idempotent keeps a `POST` with a JSON body. `GET` and `DELETE` are refused with HTTP 405 `rest_ability_invalid_method`, as an integration test checks.

## `sortcapy/classify`

Classifies a text with the provider and model selected in SortCapy > Settings, either with the questions of a Source or into categories you give. **Nothing is applied and nothing is stored**: no decision, no meta, no log. The text is sent to the provider, as in real time, and forgotten. In demo mode, or without an API key, the ability answers a clear error (HTTP 409) and no simulated result.

**Input**

| Property | Type | Notes |
| --- | --- | --- |
| `text` | string, required | Up to the text limit of the selected model. |
| `source` | string | A Source identifier (`comments`, `cf7`, `posts`…): its categories, instructions, labels and thresholds are used. |
| `categories` | array of `{id, description}` | 2 to 20 categories when no Source is given, checked like a Source's (identifier `^[a-z0-9_]{1,32}$`, unique, description 1 to 500 characters). |
| `instructions` | string | What to decide, with `categories` (at most 500 characters; a generic instruction by default). |

Give either `source` or `categories`, not both (HTTP 400 otherwise).

**Output**

| Property | Type | Notes |
| --- | --- | --- |
| `label`, `confidence`, `probabilities` | string, number 0–1, object | The category chosen, its confidence and the probability of each category. |
| `source` | string or null | The Source used. |
| `status` | string or null | With a Source: `auto` (its action would be applied), `suggested` (the cautious version of it) or `pending_review` (held for a human). |
| `action` | string or null | With a Source: the action of the chosen category, **never applied** by this ability. |
| `flags` | object | With a Source that has labels: the labels set, with their probability. |
| `provider`, `model`, `prompt_version` | string | The model version that answered and the hash of the questions sent. |
| `input_tokens`, `cost_nanos`, `latency_ms` | integer | Cost in billionths of a US dollar. |

The state sent holds only the text, the object type (with a Source) and the site language. Real-time classification sees more fields (author, post title…), so its answer can differ slightly.

## `sortcapy/stats`

How many items each Source classified over the last days, per category, and how many were acted on automatically, cautiously or held for a human. It reads `Review\Stats::volumes()`, like `wp sortcapy stats --by=category`. It returns counts only: no text, no object, no person.

**Input** (optional): `days` (integer, 1 to 365, 7 by default) and `source` (a Source identifier; an unknown one is a 404).

**Output**

```json
{
  "period": { "days": 7, "since": "2026-11-03T00:00:00+00:00", "until": "2026-11-09T13:31:23+00:00" },
  "sources": [
    {
      "id": "cf7",
      "label": "Contact Form 7",
      "decisions": 41,
      "errors": 0,
      "categories": [
        { "id": "spam", "label": "Spam", "decisions": 29, "auto": 27, "suggested": 1, "pending_review": 1 },
        { "id": "quote", "label": "Quote request", "decisions": 8, "auto": 8, "suggested": 0, "pending_review": 0 }
      ]
    }
  ]
}
```

Days follow the site's time zone, today included. Decisions without a category (failed calls) are counted under the category `""`.

## `sortcapy/get-rules`

The rules of the Sources, so that an agent can explain them or prepare a valid `update-rules` call.

**Input** (optional): `source`. Without it, every registered Source is returned.

**Output**: `{ "sources": [ … ] }`. Each Source has:

- `id`, `label`, `description`;
- `enabled`, `available`, and `missing` (the plugins it needs that are not active);
- `rules`:
  - `auto_threshold`, `review_floor` and `category_thresholds`;
  - `categories` (`id`, `label`, `description`, `action`, `options`);
  - `flags` and `options`;
- `outcomes`: the actions a category can apply;
- `categories_editable`: false when the categories are the terms of a taxonomy;
- `flag_actions` and `max_flags`.

The `rules` have the same shape as `settings` in `GET /sortcapy/v1/sources`.

## `sortcapy/update-rules`

Changes the rules of one Source. **Only the rules given change.** `categories` and `flags` are replaced as whole lists. The answer is the Source after the change, as `get-rules` returns it.

**Input**

- `source`, required;
- any of `auto_threshold`, `review_floor`, `category_thresholds`, `categories`, `flags` and `options`.

These are the same properties, bounds and checks as `POST /sortcapy/v1/sources/{id}`:

- the JSON Schema is shared (`Sources\SettingsSchema`);
- the Source's own rules are checked by `SourceSettings::from_array()`, through `Sources\SettingsUpdate`;
- examples of checks: the review threshold may not exceed the automatic one, an action must be one of the Source's `outcomes`, and there are 2 to 20 categories with unique identifiers.

An invalid value is refused with HTTP 400 and nothing is saved.

**`enabled` is refused.** Turning a Source on or off starts costs and automatic actions on the site, so it stays a choice made by a person in SortCapy > Sources. Sending `enabled` returns HTTP 400 with the code `sortcapy_enabled_not_allowed` and a message saying where to do it. Before WordPress 7.1, which added the `wp_ability_validate_input` filter, the input schema refuses it with WordPress' generic message.

## `sortcapy/submit`

Sends an item to a custom Source, created in SortCapy > Sources (lot 18 bis). Unlike `classify`, the item is stored (masked), its decision recorded, and the Source's e-mails, webhook and labels run: it is what Zapier, Make or n8n call to feed a Source. Same checks and answer as `POST /sortcapy/v1/sources/{id}/items` and `sortcapy_classify()`; see [sources.md](sources.md#custom-sources-lot-18-bis).

**Input**

- `source` (required): the custom Source's identifier, `custom_…`;
- `text` (required): masked before it is sent or stored;
- `context`: up to 20 label => value pairs (text, number, yes/no), 1,000 characters each;
- `reference`: your own identifier, 191 characters at most;
- `mode`: `sync` (default, classified within 20 s) or `async` (answered at once with status `queued`).

**Answer:** `item_id`, `reference`, `source`, `status` (`queued`, `error`, `auto`, `suggested`, `pending_review`, `reviewed`), `queued`, `category`, `confidence`, `action` (`accept`, `reject`, `review`, null without a decision), `labels`, `done` (`emails`, `webhook`, `review`), `decision_id`, `model`, `latency_ms`, `created_at`.

It needs `classify_sortcapy`: create a dedicated user with the **SortCapy integration** role (`read` and `classify_sortcapy` only, created on every site and removed on uninstall) and an application password for it, rather than using an administrator's password (step by step: [sources.md](sources.md#zapier-make-or-n8n-a-dedicated-user)).

**Annotations.** `submit` stores an item, so it is not readonly and runs with `POST`, the text in the JSON body. It is not destructive (it adds an item and changes nothing that exists) and not idempotent (each call is a new item, a new decision and possibly new e-mails). Per the rule of WordPress 7.1.4 described above, an ability that is both destructive and idempotent would run with `DELETE` and carry its input in the URL: `submit` is neither, and must stay so. Refused with HTTP 409 when the Source is disabled, in demo mode or without a provider, 400 for an invalid input, 404 for an unknown Source and 429 beyond the Source's items per hour.

## Calling the abilities over REST

Use an [application password](https://make.wordpress.org/core/2020/11/05/application-passwords-integration-guide/) of the user the calls should run as:

```bash
# Readonly: GET, input in the query string
curl -u 'admin:xxxx xxxx xxxx xxxx xxxx xxxx' \
  'https://example.com/wp-json/wp-abilities/v1/abilities/sortcapy/stats/run?input[days]=7'

# Not readonly: POST, input in the JSON body
curl -u 'admin:xxxx xxxx xxxx xxxx xxxx xxxx' -H 'Content-Type: application/json' \
  -d '{"input":{"text":"Best online casino bonus!","source":"comments"}}' \
  'https://example.com/wp-json/wp-abilities/v1/abilities/sortcapy/classify/run'
```

`GET /wp-json/wp-abilities/v1/abilities?category=sortcapy` lists them with their schemas.

## Connecting an agent through MCP Adapter

[MCP Adapter](https://wordpress.org/plugins/mcp-adapter/) (tested with 0.7.1) is the official WordPress plugin that serves abilities over MCP:

1. Install and activate it from Plugins > Add New (search for "MCP Adapter").
2. Its default server, `mcp-adapter-default-server`, exposes three tools that reach every public ability, SortCapy's included:
   - `mcp-adapter-discover-abilities`, to list the abilities;
   - `mcp-adapter-get-ability-info`, which gives an ability's schemas and annotations;
   - `mcp-adapter-execute-ability`, which runs one.
3. The ability's own permission is checked on each call, for the WordPress user the agent connects as.

Through the default server, the client sees the three generic tools, not one tool per ability. The agent learns each ability's annotations from `mcp-adapter-get-ability-info`. Whether the client asks before running `sortcapy/update-rules` therefore depends on the client: Claude asks before each tool call unless you allowed the tool for the session.

### Over STDIO (WP-CLI, same machine)

The client starts WP-CLI, which answers MCP on its standard input and output:

```bash
wp --path=/path/to/wordpress mcp-adapter serve --server=mcp-adapter-default-server --user=admin
```

`--user` is the WordPress account the agent acts as. On the development site of this repository (`npm run env:start`), the same command runs in the wp-env CLI container:

```bash
docker exec -i $(docker ps -qf 'name=^wp-env-sortcapy-[0-9a-f]+-cli-1$') wp mcp-adapter serve --server=mcp-adapter-default-server --user=admin
```

### Over HTTP (remote site)

The endpoint is `https://example.com/wp-json/mcp/mcp-adapter-default-server`. It needs a logged-in user with the `read` capability, and then the ability's own capability. Desktop clients reach it through the `@automattic/mcp-wordpress-remote` proxy with an application password:

```json
{
  "mcpServers": {
    "sortcapy-site": {
      "command": "npx",
      "args": ["-y", "@automattic/mcp-wordpress-remote@latest"],
      "env": {
        "WP_API_URL": "https://example.com/wp-json/mcp/mcp-adapter-default-server",
        "WP_API_USERNAME": "admin",
        "WP_API_PASSWORD": "xxxx xxxx xxxx xxxx xxxx xxxx"
      }
    }
  }
}
```

### Claude

- **Claude Desktop**: Settings > Developer > Edit Config opens `claude_desktop_config.json`. Add one of these servers under `mcpServers`:
  - the HTTP one above;
  - or, over STDIO: `{ "command": "wp", "args": ["--path=/path/to/wordpress", "mcp-adapter", "serve", "--server=mcp-adapter-default-server", "--user=admin"] }`.

  Then restart Claude.
- **Claude Code**:

  ```bash
  claude mcp add sortcapy -- wp --path=/path/to/wordpress mcp-adapter serve --server=mcp-adapter-default-server --user=admin
  ```

  Or, for the HTTP proxy, `claude mcp add-json sortcapy-site '<the JSON server object above>'`.

### Cursor

Add the same `mcpServers` object to `.cursor/mcp.json` in your project, or to `~/.cursor/mcp.json` for every project, then enable the server in Cursor Settings > MCP.

### Sentences an agent can run

- "How much spam did my contact forms stop this week?"
  1. `sortcapy/get-rules` lists the form Sources: `cf7`, `wpforms`, `fluentforms`, `forminator`, `ninja_forms` and `formidable`.
  2. `sortcapy/stats` runs with `{ "days": 7 }`.
  3. The agent adds up the `spam` category of those Sources: `auto` was stopped automatically, `suggested` and `pending_review` were held.
- "Is 'Get 50% off replica watches' spam for my comments?": `sortcapy/classify` runs with `{ "text": "…", "source": "comments" }`.
- "Hold more comments for review: raise the automatic threshold of spam to 0.95": `sortcapy/update-rules` runs with `{ "source": "comments", "category_thresholds": { "spam": 0.95 } }`.

## Cost and privacy

- Each `sortcapy/classify` call is billed by the AI provider, like a real-time classification. The text goes to the provider selected in SortCapy > Settings, under the conditions listed in the readme's "External services".
- `sortcapy/classify` sends the text exactly as the agent gives it. The form Sources replace personal fields (e-mail, phone, name…) with `[provided]` before sending them (`Sources\Forms\PersonalData`), but nothing masks the text of this ability. An agent should not send names, e-mail addresses or phone numbers that do not need to be classified.
- `stats` and `get-rules` call no provider.
- An agent connected to your site sees what its WordPress user may see. Use an account with only the capabilities it needs, and revoke its application password when you are done.

## Tests

- Unit tests: `tests/Unit/Abilities`.
- Integration tests: `tests/Integration/AbilitiesTest.php` and `ClassifyAbilityTest.php`. They cover:
  - registration and annotations;
  - permissions per role;
  - the HTTP verbs;
  - the same refusals as `POST /sources/{id}`;
  - that nothing is written by `classify`.
- End-to-end test: `tests/e2e/lot16-abilities.spec.ts`. It covers the REST API, and MCP over HTTP with MCP Adapter 0.7.1, which the wp-env sites install (`.wp-env.json`, `.wp-env.test.json`).
