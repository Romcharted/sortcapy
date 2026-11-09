# Abilities API and MCP

SortCapy registers one ability with the WordPress Abilities API, `sortcapy/classify-text`. Through the [MCP Adapter](https://wordpress.org/plugins/mcp-adapter/), AI agents such as Claude or Cursor can use it as a tool: "classify this text the way SortCapy would".

## What WordPress provides (checked in the code)

Checked in WordPress 7.1.4 (`wp-includes/abilities-api.php`, `wp-includes/abilities-api/`, `wp-includes/rest-api/endpoints/class-wp-rest-abilities-v1-*.php`) on 2026-11-08:

| Piece | Since | Notes |
| --- | --- | --- |
| `wp_register_ability( $name, $args )` | 6.9.0 | Only during the `wp_abilities_api_init` action. Required: `label`, `description`, `category`, `execute_callback`, `permission_callback`. Optional: `input_schema` and `output_schema` (a subset of JSON Schema draft 4, the REST API's), `meta`. |
| `wp_register_ability_category( $slug, $args )` | 6.9.0 | During `wp_abilities_api_categories_init`; the category must exist before its abilities. Core registers `site` and `user`. |
| `meta.annotations` | 6.9.0 | `readonly`, `destructive`, `idempotent` (true, false or null): hints for tools, also used by the REST API to pick the HTTP method. |
| `meta.show_in_rest` | 6.9.0 | Exposes the ability under `wp-abilities/v1`. |
| `meta.public` | 7.1.0 | High-level flag that seeds `show_in_rest` (and the MCP Adapter's own flag). On 6.9 and 7.0 it does nothing in core, so SortCapy also sets `show_in_rest` and `mcp.public`. |
| `wp_get_abilities( $args )` filters | 7.1.0 | By category, namespace or meta, e.g. `array( 'mcp' => array( 'public' => true ) )`. |
| REST: `GET /wp-abilities/v1/abilities`, `GET /wp-abilities/v1/categories`, `/wp-abilities/v1/abilities/{name}/run` | 6.9.0 | `run` checks the HTTP method against the annotations: `readonly` → GET (input in the query string), `destructive` and `idempotent` → DELETE, otherwise POST (input in the JSON body). |

SortCapy requires WordPress 6.9, so the API is always there; the registration code still checks that the functions exist.

## `sortcapy/classify-text`

Classifies a given text with the provider and model selected in SortCapy > Settings. It **applies nothing and stores nothing**: no decision row, no meta, no log line, no statistics. The text goes to the provider, the answer comes back, and that is all.

**Input** (JSON object):

| Field | Required | Description |
| --- | --- | --- |
| `text` | yes | The text to classify, at most the number of characters the selected model reads (`Settings::text_limit()`). |
| `source` | one of the two | Identifier of a SortCapy source (`comments`, `posts`, `registrations`, `cf7`…): its categories, instructions, labels and thresholds are used. |
| `categories` | one of the two | 2 to 20 objects `{ "id", "description" }`, checked like a source's categories: identifier of 1 to 32 lowercase letters, digits or underscores, unique; description of 1 to 500 characters. |
| `instructions` | no | With `categories`: what to decide, at most 500 characters ("Choose the category that best describes the text." by default). |

**Output**: `label`, `confidence` (0 to 1), `probabilities`; with a source, `status` (`auto`, `suggested` or `pending_review`: what the source would do with that confidence), `action` (the action of the chosen category, never applied here) and `flags` (the source's labels the model set); then `provider`, `model` (the version that answered), `prompt_version`, `input_tokens`, `cost_nanos` (billionths of a US dollar) and `latency_ms`.

The state sent holds the text, the site language and, with a source, the object type. Real-time classification sees more fields (title, number of links, form name…), so its answer can differ slightly.

### Annotations: not destructive, idempotent, but not read-only

```php
'annotations' => array(
	'readonly'    => false,
	'destructive' => false,
	'idempotent'  => true,
),
```

- **Not destructive, idempotent**: the ability changes nothing on the site; calling it twice with the same text has no further effect. (The model is not fully deterministic, so the confidence may move a little from one call to the next.)
- **Not read-only**, on purpose, for two reasons:
  1. WordPress' REST controller makes a read-only ability answer **GET only**, with the input in the URL query string (`?input[text]=…`). The text to classify would then end up in the web server's access logs, proxies and browser history. With `readonly` false, the REST API takes **POST** with the text in the body.
  2. Each call is a paid request to the AI provider, which spends the site's credit: it is not free of side effects outside WordPress.

### Permission

Only users with `manage_sortcapy` (administrators by default), the capability that already guards bulk jobs, because each call spends the site's credit. Reviewers (`review_sortcapy`) cannot run it.

### Errors

| Code | When |
| --- | --- |
| `sortcapy_demo_mode` (409) | The demo mode is on: no simulated answer, add an API key first. |
| `sortcapy_not_configured` (409) | No key for the selected provider. |
| `sortcapy_empty_text`, `sortcapy_text_too_long` (400) | No text, or longer than the model reads. |
| `sortcapy_source_or_categories`, `sortcapy_invalid_categories` (400) | Neither or both of `source` and `categories`, or invalid categories. |
| `sortcapy_source_not_found` (404) | Unknown source. |
| `sortcapy_<kind>` (502) | The provider failed (`authentication`, `payment_required`, `rate_limited`, `timeout`…), with the same message as the settings screen; the circuit breaker and the retries are the client's. |

### Calling it

From PHP:

```php
$result = wp_get_ability( 'sortcapy/classify-text' )->execute(
	array(
		'text'   => 'Cheap watches, click here!',
		'source' => 'comments',
	)
);
```

From the REST API (logged in, or with an [application password](https://make.wordpress.org/core/2020/11/05/application-passwords-integration-guide/)):

```bash
curl -u admin:"xxxx xxxx xxxx xxxx xxxx xxxx" \
  -H 'Content-Type: application/json' \
  -d '{"input":{"text":"When does the shop open on Sunday?","categories":[{"id":"question","description":"The customer asks something."},{"id":"complaint","description":"The customer is unhappy."}]}}' \
  https://example.com/wp-json/wp-abilities/v1/abilities/sortcapy/classify-text/run
```

## Exposing it to Claude or Cursor with the MCP Adapter

The [MCP Adapter](https://github.com/WordPress/mcp-adapter) is the official WordPress package that turns abilities into MCP tools. Checked with **MCP Adapter 0.7.1** (wordpress.org plugin `mcp-adapter`, requires WordPress 6.9 and PHP 7.4, tested up to 7.1.4).

1. Install and activate it: Plugins > Add New > "MCP Adapter", or `wp plugin install mcp-adapter --activate`.
2. SortCapy's ability is public (`meta.public` and `meta.mcp.public`), so the adapter's default server, `mcp-adapter-default-server`, offers it through its three tools: `mcp-adapter-discover-abilities`, `mcp-adapter-get-ability-info` and `mcp-adapter-execute-ability` (with `ability_name: "sortcapy/classify-text"` and the input above).
3. Connect your client, as a user who has `manage_sortcapy`.

### Over STDIO with WP-CLI (same machine as WordPress)

Claude Desktop (`claude_desktop_config.json`), Cursor (`.cursor/mcp.json` or `~/.cursor/mcp.json`) and other clients that start a process:

```json
{
  "mcpServers": {
    "my-site": {
      "command": "wp",
      "args": [
        "--path=/path/to/wordpress",
        "mcp-adapter",
        "serve",
        "--server=mcp-adapter-default-server",
        "--user=admin"
      ]
    }
  }
}
```

Claude Code:

```bash
claude mcp add my-site -- wp --path=/path/to/wordpress mcp-adapter serve --server=mcp-adapter-default-server --user=admin
```

On this repository's development site (Docker), replace `wp --path=…` with `npx wp-env run cli wp`, run from the repository.

### Over HTTP (remote site)

The adapter serves `/wp-json/mcp/mcp-adapter-default-server`. Clients that only start processes go through the `@automattic/mcp-wordpress-remote` proxy, authenticated with an application password:

```json
{
  "mcpServers": {
    "my-site": {
      "command": "npx",
      "args": [ "-y", "@automattic/mcp-wordpress-remote@latest" ],
      "env": {
        "WP_API_URL": "https://example.com/wp-json/mcp/mcp-adapter-default-server",
        "WP_API_USERNAME": "admin",
        "WP_API_PASSWORD": "xxxx xxxx xxxx xxxx xxxx xxxx"
      }
    }
  }
}
```

Keep the application password out of shared files; revoke it in Users > Profile when you no longer need it.

### Checked on the development site

With MCP Adapter 0.7.1 on WordPress 7.1.4, `wp mcp-adapter serve --server=mcp-adapter-default-server --user=admin` lists `sortcapy/classify-text` in `mcp-adapter-discover-abilities` and returns its schemas in `mcp-adapter-get-ability-info`. Both wp-env sites install the adapter (`.wp-env.json`, `.wp-env.test.json`); it is a tool of the development environment, not a dependency of SortCapy.

## Privacy and cost

- The text is sent to the selected provider exactly as for a real-time classification (see "External services" in `readme.txt`): never stored by SortCapy, never logged.
- Each call is billed by the provider (about $0.00001 per short text with Jev); an agent looping on the tool spends credit. The circuit breaker stops calls while the provider refuses them.
- An agent with this tool can classify any text you give it; it cannot change thresholds, apply actions or read the decisions.
