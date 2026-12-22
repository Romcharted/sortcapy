# Translations

SortCapy's strings are in English, with the text domain `sortcapy`. The plugin ships its French translation in `languages/`; translate.wordpress.org packs, once the plugin is published there, are installed in `wp-content/languages/plugins/` and take precedence.

## Files

| File | Built by | Read by |
| --- | --- | --- |
| `sortcapy.pot` | `npm run i18n:pot` (`wp i18n make-pot`, PHP sources and `build/index.js`) | translators |
| `sortcapy-fr_FR.po` | `npm run i18n:update` (`wp i18n update-po`), then a translator | `i18n:compile` |
| `sortcapy-fr_FR.mo`, `sortcapy-fr_FR.l10n.php` | `npm run i18n:compile` | PHP strings (WordPress prefers `.l10n.php` since 6.5); WP-CLI 3 leaves the strings only scripts use out of them |
| `sortcapy-fr_FR-dfbff627e6c248bcb3b61d7d06da9ca9.json` | `npm run i18n:compile` (`make-json`, WP-CLI 3 or later) | strings of the admin app: the hash is the md5 of `build/index.js`, the path `wp_set_script_translations()` looks up |

WordPress loads the PHP translations just in time from the plugin's `Domain Path` (`/languages`): no `load_plugin_textdomain()` call is needed since WordPress 6.7.

## Workflow

1. Change strings in the code, then `npm run i18n:pot`.
2. `npm run i18n:update` adds the new strings to each `.po` (empty) and marks changed ones fuzzy.
3. Translate them (Poedit, or any editor), remove the fuzzy flags.
4. `npm run i18n:compile`.
5. `npm run i18n:check` (also part of `npm run check`) fails if a string is missing, empty or fuzzy, if a placeholder (`%s`, `%1$d`…) differs, if a string left the POT, or if a compiled file does not hold the same strings as its `.po`.

To see the French admin on the dev site, install WordPress' own language pack (`npm run env:cli -- wp language core install fr_FR`) and choose French in Users > Profile > Language. The E2E tests use the `sortcapy_e2e_locale=fr_FR` cookie of the test mu-plugin instead, which needs no download.

## French glossary

| English | French | Note |
| --- | --- | --- |
| Source | Source | the concept of the Source API keeps its name |
| Overview, To review, Integrations, Existing content, Accuracy, Settings | Vue d’ensemble, À vérifier, Intégrations, Contenu existant, Fiabilité, Réglages | menu entries |
| Review / review queue | Revue / file de revue | |
| accuracy | fiabilité | |
| Bulk / bulk job | En masse / traitement en masse, tâche | |
| Settings, Dashboard, Plugins, Posts | Réglages, Tableau de bord, Extensions, Articles | WordPress' own words |
| spam | indésirable | as in WordPress' Comments screen |
| decision, category, confidence | décision, catégorie, confiance | |
| feedback | retours (de revue) | |
| provider, API key, token | fournisseur, clé d'API, jeton | |
| threshold | seuil | |
| registration, account | inscription, compte | |
| form entry, message | entrée, message | |

Typography: a non-breaking space before `: ; ? ! %` and the currency sign, and inside « » quotes; the typographic apostrophe ’.
