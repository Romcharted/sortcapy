# The Source catalog

SortCapy > Catalog lists plugins by other developers that add a [Source](sources.md) to SortCapy, so a site owner can find them and install them in a few clicks. This page explains how the catalog works, what it takes to be listed and how a submission is reviewed.

## How it works

- **The list ships with SortCapy.** It is `catalog/sources.json`, updated with each SortCapy release. SortCapy never downloads it: a list fetched from a server would be an external service (consent, an "External services" entry in the readme), and wordpress.org guideline 8 forbids "using third party services to manage regularly updated lists of data" unless the service allows it. A Source also needs a SortCapy version that knows its Source API, so shipping the list with SortCapy loses nothing.
- **Only wordpress.org plugins.** An entry names a wordpress.org slug, never a URL or a file. WordPress itself installs the plugin, through its own route `POST /wp/v2/plugins`, which downloads from wordpress.org only (guideline 8: no "installing plugins, themes, or add-ons from servers other than WordPress.org's").
- **The user decides.** Install and Activate are two separate clicks, and nothing is installed or activated automatically. The page contacts nothing when it is displayed: it makes no `plugins_api()` call and shows no rating or install count (guideline 7). "View on WordPress.org" is a plain link.
- **No advertising.** No notice, no badge and no promotion outside SortCapy > Catalog, no sponsored order, no affiliate or tracking link (guideline 11). The order of the list is the order of the file.
- **WordPress checks the rights.**
  - Installing needs `install_plugins`. `map_meta_cap()` refuses it when `DISALLOW_FILE_MODS` is set, and on a multisite network to anyone but a super admin.
  - Activating needs `activate_plugins`.
  - The catalog only reports these rights (`permissions` in `GET /sortcapy/v1/catalog`) and says why a button is missing.
- **Multisite.**
  - A super admin installs the plugin for the whole network, as everywhere in WordPress.
  - Activate activates it on the current site; network activation stays in Network Admin > Plugins.
  - A site administrator sees the catalog read-only.
- **Installed source plugins.** The page also lists every installed plugin that declares `Requires Plugins: sortcapy` or registered a Source, listed or not, with:
  - its Sources and the requirements they miss;
  - the Sources SortCapy refused, and why;
  - the plugins of its `Requires Plugins` header that are missing.

  A Source is tied to its plugin by the file of its class.

The REST route is `GET /sortcapy/v1/catalog` (`manage_sortcapy`): `entries` (with `state` `not_installed`, `inactive` or `active`, `plugin`, the identifier of the core routes, and `api_ok`), `installed`, `built_in`, `api_version` and `permissions`.

### Adding entries on a site

The `sortcapy/catalog/entries` filter receives the shipped entries and may add some, for example an agency's own Source plugins. Added entries go through the same checks, so they are wordpress.org slugs too:

```php
add_filter(
	'sortcapy/catalog/entries',
	static function ( array $entries ): array {
		$entries[] = array(
			'slug'        => 'acme-forms-for-sortcapy',
			'name'        => 'Acme Forms for SortCapy',
			'description' => 'Sorts Acme Forms entries.',
			'author'      => 'Acme',
		);
		return $entries;
	}
);
```

### An entry

```json
{
	"slug": "acme-forms-for-sortcapy",
	"name": "Acme Forms for SortCapy",
	"description": "Sorts Acme Forms entries by intent and stops their spam.",
	"author": "Acme",
	"sources": ["acme_forms"],
	"integrates_with": [{ "name": "Acme Forms", "slug": "acme-forms" }],
	"min_api": "1.9",
	"tags": ["forms", "contact-form"]
}
```

| Field | Rule |
| --- | --- |
| `slug` | The wordpress.org slug: lowercase letters, digits and single hyphens, at most 100 characters. |
| `name`, `author` | Plain text, at most 100 characters. |
| `description` | Plain text in English, at most 300 characters, written by the maintainers at review. The plugin's own page is translated by translate.wordpress.org. |
| `sources` | Identifiers of the Sources it adds (`^[a-z0-9_]{1,32}$`), at most 10. |
| `integrates_with` | The plugins it works with: `name`, and `slug` when they are on wordpress.org (the catalog then says whether they are active). At most 10. |
| `min_api` | The lowest Source API version it needs (its `min_core_version()`): Install is disabled on an older SortCapy. Default `1`. |
| `tags` | Search words (lowercase, hyphens), at most 10. |

An entry with an invalid field is left out whole, and `tests/Unit/Catalog/CatalogTest.php` fails if the shipped file holds one.

## Getting a Source listed

### Conditions

1. The plugin is **published and approved on wordpress.org**, under a GPL-compatible licence.
2. It is **free and complete**: no feature locked behind a payment or a trial (guideline 5), not a front for products sold elsewhere (guideline 6). A paid plugin it integrates with is fine (a Source for Gravity Forms, for example).
3. Its header has **`Requires Plugins: sortcapy`**, and its `min_core_version()` names the Source API it really needs.
4. Its name and slug follow the **"X for SortCapy"** format: a slug may not begin with another project's name (guideline 17).
5. It has been maintained over the last 12 months, and supports the WordPress and PHP versions SortCapy supports.

### Submitting

Open a [Source submission issue](https://github.com/Romcharted/sortcapy/issues/new?template=source-submission.yml) on GitHub. The form asks for the slug, the Source identifiers, the Source API version, the plugins it works with, a short description and the maintainer, and it asks you to tick the checklist below.

Start from the [example plugin](../examples/example-source-for-sortcapy) (`examples/example-source-for-sortcapy` in this repository): it is a complete, tested Source to copy.

### Review checklist

A maintainer installs the plugin on the wp-env site (`npm run env:start`) with SortCapy and goes through:

**Contract**

- [ ] The identifiers are stable, valid (`^[a-z0-9_]{1,32}$`) and taken by no other Source.
- [ ] `requires()` lists every plugin the Source needs; the Source is greyed out without them.
- [ ] `min_core_version()` matches the methods it uses (see the version table of the [Source guide](sources.md)).
- [ ] The Source is disabled by default, and nothing happens before the owner turns it on.

**Data**

- [ ] `Item::$state` holds the text and its context only: no e-mail, IP address, user agent, name or URL (or they are masked, like `PersonalData::scrub()`).
- [ ] `personal_objects()` is implemented if the objects belong to people (privacy exporter and eraser).
- [ ] No external call besides SortCapy's own, or it is documented in "External services" with consent.

**Decisions** (the five rules of the Source guide)

- [ ] An `error` is never more permissive than the site without SortCapy.
- [ ] `suggested` is cautious: destructive actions become a hold.
- [ ] `pending_review` holds for a human.
- [ ] `apply_later()` acts only if the object is still in the state the fallback left it in.
- [ ] `apply_review()` applies the reviewer's choice as is.

**Review**

- [ ] `can_review()` checks the object's own capability.
- [ ] `preview()` shows plain text, escaped by the core.

**Code**

- [ ] Every string is translatable with the plugin's own text domain; output is escaped, input sanitized, forms have nonces.
- [ ] Plugin Check passes without errors.
- [ ] The class extending `SortCapy\Sources\Source` is loaded on `sortcapy/register_sources` (SortCapy may load after the plugin).
- [ ] Uninstalling removes the plugin's own data only.

**Try it**

- [ ] With the E2E mock or a real key: a clear item is decided automatically, an unsure one is suggested or held, an outage holds, a reviewer's correction is applied.
- [ ] The plugin appears under "Installed source plugins" in SortCapy > Catalog with its Sources and no refusal.

Once the checklist passes, the maintainer opens a pull request that adds the entry to `catalog/sources.json` (and links it from the issue). The entry ships with the next SortCapy release.

### Removal

An entry is removed, in the next release, when the plugin:

- is closed on wordpress.org;
- has had no update for 12 months;
- has a known security flaw left unfixed;
- no longer meets the conditions above.

The author is told on the submission issue first, when possible.
