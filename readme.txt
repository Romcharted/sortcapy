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

**Early development.** This version only contains the plugin foundations: no content is classified yet.

SortCapy adds an AI classification engine to WordPress. Sources (comments, contact forms, registrations, posts…) send each new item to Jev, a bounded decision model by TypeSafe AI, which answers typed questions (spam or not, category, tone) with a confidence score. Confident decisions are applied automatically; the others wait in a review queue, and every correction is kept to calibrate the thresholds.

* Bring your own API key: TypeSafe AI, OpenRouter or Vercel AI Gateway.
* Extensible: each Source declares its questions, hooks and actions.
* Human in the loop: review queue, bulk actions, feedback.

== External services ==

TODO: to be written with the Jev client (a later development lot), before any data leaves the site.

This section will list, for TypeSafe AI, OpenRouter and Vercel AI Gateway: what is sent (the text of the classified item only), when it is sent, and links to each service's terms of use and privacy policy.

The current version (0.1.0) does not connect to any external service.

== Installation ==

1. Upload the plugin folder to `/wp-content/plugins/`, or install the zip from Plugins > Add New > Upload Plugin.
2. Activate SortCapy from the Plugins screen.
3. Open the SortCapy menu.

== Frequently Asked Questions ==

= Does SortCapy send my content anywhere? =

Not in this version. Classification arrives in a later version and will be documented in the External services section.

== Changelog ==

= 0.1.0 =
* Plugin foundations: bootstrap, Action Scheduler, capabilities, health REST endpoint and the React admin screen.
