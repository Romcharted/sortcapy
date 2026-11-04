=== SortCapy ===
Contributors: romcharted
Tags: comments, spam, moderation, forms, ai
Requires at least: 6.9
Tested up to: 7.1
Requires PHP: 8.1
Stable tag: 0.1.0
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

AI sorting for comments, form submissions, registrations and posts, powered by the Jev decision model.

== Description ==

**Early development.** This version contains the plugin foundations and the connection to Jev (provider, API key, connection test): no content is classified yet.

SortCapy adds an AI classification engine to WordPress. Sources (comments, contact forms, registrations, posts…) send each new item to Jev, a bounded decision model by TypeSafe AI, which answers typed questions (spam or not, category, tone) with a confidence score. Confident decisions are applied automatically; the others wait in a review queue, and every correction is kept to calibrate the thresholds.

* Bring your own API key: TypeSafe AI, OpenRouter or Vercel AI Gateway.
* Extensible: each Source declares its questions, hooks and actions.
* Human in the loop: review queue, bulk actions, feedback.

== External services ==

SortCapy relies on Jev, a decision model by TypeSafe AI, reached through one provider that you choose in SortCapy > Settings. Nothing is sent before you enter an API key.

In this version, data is sent only when you click "Test connection" in the settings or run `wp sortcapy key test`: a fixed test sentence and one yes/no question. No content of your site, no e-mail address, IP address or user agent is sent. Later versions will send the text of the items you choose to classify, and this section will list exactly which fields.

The API key travels only in the Authorization header over HTTPS. The request's user agent is "SortCapy/<version>", without your site's address.

* TypeSafe AI (https://typesafe.ai), endpoint https://api.typesafe.ai — Privacy policy: https://typesafe.ai/legal/privacy-policy — Data processing agreement: https://typesafe.ai/legal/data-processing — Terms: https://typesafe.ai/legal/mca
* OpenRouter (https://openrouter.ai), endpoint https://openrouter.ai/api — Privacy policy: https://openrouter.ai/privacy — Terms: https://openrouter.ai/terms — Data collection: https://openrouter.ai/docs/guides/privacy/data-collection . By default SortCapy asks OpenRouter for zero data retention endpoints and denies data collection.
* Vercel AI Gateway (https://vercel.com/ai-gateway), endpoint https://ai-gateway.vercel.sh — Privacy policy: https://vercel.com/legal/privacy-policy — Terms: https://vercel.com/legal/terms — Zero data retention: https://vercel.com/docs/ai-gateway/security-and-compliance/zdr . By default SortCapy disallows prompt training.

SortCapy sends no usage or tracking data to its author.

== Installation ==

1. Upload the plugin folder to `/wp-content/plugins/`, or install the zip from Plugins > Add New > Upload Plugin.
2. Activate SortCapy from the Plugins screen.
3. Open SortCapy > Settings, choose a provider and enter its API key, or define it in wp-config.php (recommended), for example: `define( 'SORTCAPY_OPENROUTER_API_KEY', 'your-key' );`
4. Click "Test connection".

== Frequently Asked Questions ==

= Does SortCapy send my content anywhere? =

Only when you test the connection, and only a fixed test sentence. Classification arrives in a later version and will be documented in the External services section.

= Where is my API key stored? =

If you define it in wp-config.php, nowhere else. Otherwise it is encrypted (libsodium) with a key derived from your site's security keys before being saved, and it is never displayed again: SortCapy only shows a short fingerprint.

== Changelog ==

= Unreleased =
* Jev client for TypeSafe, OpenRouter and Vercel AI Gateway, with retries and a circuit breaker.
* Settings screen: provider, encrypted API key or wp-config.php constant, pinned model, privacy options, connection test.
* WP-CLI: wp sortcapy key test|set|delete.

= 0.1.0 =
* Plugin foundations: bootstrap, Action Scheduler, capabilities, health REST endpoint and the React admin screen.
