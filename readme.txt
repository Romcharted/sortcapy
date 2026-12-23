=== SortCapy – Smart Anti-Spam & Form Sorting ===
Contributors: romcharted
Tags: anti-spam, spam protection, contact form spam, comment spam, form routing
Requires at least: 6.9
Tested up to: 7.2
Requires PHP: 8.1
Stable tag: 0.1.0
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Smart anti-spam for contact forms and comments. SortCapy also sorts each message by intent and routes it to the right person.

== Description ==

Spam filters answer one question: spam or not. SortCapy reads the message. Quote requests go to sales, support questions and complaints to support, urgent messages are flagged, and spam never reaches your inbox.

They filter, SortCapy understands. It works next to Akismet, CleanTalk or Antispam Bee: keep them if you like them.

= 1. Stops spam in your forms and comments =

* Forms: Contact Form 7, WPForms, Fluent Forms, Forminator, Ninja Forms and Formidable Forms.
* Comments, WooCommerce product reviews, bbPress forums and BuddyPress activity.
* Spam goes to each plugin's own spam folder, without its notification e-mails. Nothing is deleted.
* Fake accounts are refused at registration (WordPress, WooCommerce, BuddyPress).

= 2. Sorts each message by intent =

* Form messages are sorted into quote request, support, complaint, job application, spam and other out of the box. Rename them, or add your own in one sentence each.
* On top of its category, a message can get independent labels, such as Urgent: a quote request can be urgent too.
* Confident decisions are applied; the others wait for you in a review queue. Every correction is kept and measured.

= 3. Routes it =

* E-mail the right person for each category.
* Label it: in the e-mail subject, and as a column and a filter on the usual WordPress screens.
* Deliver, hold, publish or mark as spam.
* Call a signed webhook for your CRM or helpdesk.

= 4. Dashboard and cost preview =

* Volume per category, accuracy measured on your corrections, cost and speed.
* Clean up existing comments, posts and accounts in bulk, with a cost estimate before you start.

= 5. Your provider, your key =

* Jev by TypeSafe AI (directly, or through OpenRouter, Vercel AI Gateway or Cloudflare), Clef by Cloudflare, or Gemini Decision by Google (through OpenRouter, Vercel AI Gateway or Google AI Studio).
* Settings compare the models side by side: input and output price, context and the inputs each accepts.
* Bring your own API key. A demo mode shows every screen before you have one.
* A decision costs a few thousandths of a cent: SortCapy uses a decision model that answers typed questions, not a chatbot.

= 6. Custom sources for any other text =

* Create a custom source in SortCapy > Integrations: a name, what to decide, your categories and their actions, e-mails, a signed webhook and labels.
* Feed it from your theme or plugin with one line of PHP, from the REST API, or from Zapier, Make and n8n through a WordPress ability.
* The answer gives the category, the confidence and the action to take; doubts wait in the review queue.

= 7. A catalog of sources by other developers =

* SortCapy > Catalog lists plugins from WordPress.org that add a source to SortCapy, and shows the source plugins you already have, with what they miss.
* Installing one is your choice: WordPress installs it from WordPress.org when you click Install, and you activate it with a second click. Nothing is installed or activated for you.

= The Capy promise =

* No nags and no ads in your admin.
* Free and open source. You only pay your AI provider, with your own key.
* Light: its scripts and styles load only on SortCapy's screens, never for your visitors.
* Content is sent only to the AI provider you choose, for the sources you turn on. Personal form fields are masked, and nothing is sent to the plugin's author unless you agree to share anonymous usage statistics.

Also included: WooCommerce order fraud scoring and order labels, product and post sorting into categories and tags, privacy tools (export, erasure, retention), and a French translation.

Developers: each source of content is a small class that declares its questions, hooks and actions. See docs/sources.md and the example Source plugin in the GitHub repository.

== External services ==

SortCapy sends content to a decision model, through the one provider you choose in SortCapy > Settings, to sort it. Nothing is sent before an API key is set (in the settings, in wp-config.php or, on a multisite network, by a super admin) or you turn on the WordPress AI connector. In demo mode, nothing is sent at all.

SortCapy sends nothing to its author by default. If you tick "Share anonymous usage statistics" (unticked by default), the site sends a short summary once a week to SortCapy's website, `https://sortcapy.romain-sonnet.fr/plugin/usage`, run by the plugin's author, to decide what to improve first. It contains the versions of SortCapy, WordPress and PHP, the site language, whether the setup was finished and a key is set (never the key), the provider and model, the built-in sources and features that are on, the number of other sources, the number of decisions and corrections over seven days as ranges such as "1-100", and how you heard about SortCapy if you answered. It never contains texts, names, e-mail addresses, the site's name or address, nor an identifier. "See what is sent" shows the exact content before you decide, and unticking the box stops it at once. [Privacy policy](https://sortcapy.romain-sonnet.fr/en/privacy/).

= Providers =

* TypeSafe AI (https://typesafe.ai), for Jev. Endpoint: https://api.typesafe.ai — [Privacy policy](https://typesafe.ai/legal/privacy-policy) — [Terms](https://typesafe.ai/legal/mca) — [Data processing agreement](https://typesafe.ai/legal/data-processing)
* OpenRouter (https://openrouter.ai), for Jev and Gemini Decision. Endpoint: https://openrouter.ai/api — [Privacy policy](https://openrouter.ai/privacy) — [Terms](https://openrouter.ai/terms) — [Data collection](https://openrouter.ai/docs/guides/privacy/data-collection). By default SortCapy asks for zero data retention and denies data collection. Gemini Decision 1 is served outside zero data retention: choosing it turns that option off, after you confirm.
* Vercel AI Gateway (https://vercel.com/ai-gateway), for Jev and Gemini Decision. Endpoint: https://ai-gateway.vercel.sh — [Privacy policy](https://vercel.com/legal/privacy-policy) — [Terms](https://vercel.com/legal/terms) — [Zero data retention](https://vercel.com/docs/ai-gateway/security-and-compliance/zdr), an option that Gemini Decision 1 does not support. By default SortCapy disallows prompt training.
* Cloudflare (https://www.cloudflare.com), Workers AI and AI Gateway, for Jev and Clef. Endpoint: https://api.cloudflare.com/client/v4/accounts/YOUR_ACCOUNT_ID/ai/run — [Privacy policy](https://www.cloudflare.com/privacypolicy/) — [Terms](https://www.cloudflare.com/terms/) — [Data processing addendum](https://www.cloudflare.com/cloudflare-customer-dpa/). By default SortCapy asks AI Gateway to log only the metadata of a request, not its content.
* Google AI Studio, Gemini API (https://aistudio.google.com), for Gemini Decision. Endpoint: https://generativelanguage.googleapis.com — [Privacy policy](https://policies.google.com/privacy) — [Terms](https://aistudio.google.com/docs/terms). With billing turned on, Google does not use the texts to improve its products and keeps them for a limited time to detect abuse (also when OpenRouter or Vercel serve Gemini Decision 1). Use such a key: on the free tier, Google uses the texts for its products, people may read them, and its terms do not allow sites used in the European Economic Area, Switzerland or the United Kingdom.
* Your WordPress AI connector (WordPress 7.0 or later), only if you click "Use the WordPress AI connector" and have no SortCapy key: the same texts go to the AI provider set up in Settings > Connectors (OpenAI, Anthropic, Google…), under its own terms and privacy policy. SortCapy never reads that provider's key.

Requests go over HTTPS, with your key in a header and "SortCapy" with its version as user agent, without your site's address.

= What is sent, and when =

Every source is off by default. Once you turn one on, its new items are sent as they arrive, and again if the provider could not be reached or a moderator asks to classify them again. Each request holds the site language, the source's question, its categories and labels with their descriptions, and:

* Comments and product reviews (not those of moderators or of the post's author): the text, whether it is a reply, its number of links, the title, type and categories of the post or product, and a review's star rating.
* Forms (Contact Form 7, WPForms, Fluent Forms, Forminator, Ninja Forms, Formidable Forms), for the forms you choose: the form title, the site name and the submitted fields. Fields recognised as personal by their type, name or label (e-mail, phone, name, address, website, birth date, file, identifier) are sent as "[provided]". Hidden fields, anti-spam tokens and consent boxes are left out.
* Registrations (WordPress, WooCommerce "My account", BuddyPress): the form used, the site name, the username typed with its length and its numbers of digits, symbols and consecutive consonants, the domain of the e-mail address (never the address) and the host of the website, if the form asks for one. Never the password or the profile fields. Accounts created at checkout are not sent.
* Posts and custom post types, when first published or scheduled: the content type, title, excerpt and text, the terms already set and the terms to choose from, with their descriptions. Custom fields are sent only if you check them; values that look personal are masked.
* WooCommerce products, when first published: the same, plus the product type, price and attributes.
* The editor panel, only when an author clicks "Suggest terms": the same data as for a post, as it stands on screen, even unsaved.
* WooCommerce orders placed at the checkout: signals computed on your site. They are the store, billing, shipping and IP address countries and whether they match; the total, the currency and the comparison with the store's average; the products (name, quantity, category); guest or account, its age and earlier paid orders; the type of e-mail domain (disposable, webmail or other); whether a company, a coupon or a note was given and whether both addresses are the same; the discount, the payment and shipping methods, the hour and the type of checkout; and the numbers of orders from the same IP address and of failed or cancelled orders of the customer in 24 hours. Never a name, a postal or e-mail address, a phone number or an IP address. If you define order labels, the customer's note is sent too (500 characters at most), with e-mail addresses, phone numbers and the order's names and addresses masked.
* bbPress topics and replies: the text, whether it is a topic or a reply, its number of links, the forum and topic titles and the topic tags.
* BuddyPress activity: the text with @-mentions masked, whether it is an update or a reply, its number of links, the component and the name of a public group (never of a private or hidden one).
* Custom sources, when your code, the REST API or an automation tool sends an item: the source's name, the text and the values sent with it. E-mail addresses, phone numbers and values whose name looks personal are masked.

Some requests start only from an action of yours:

* Testing the connection or a key: a fixed sentence and one question, nothing from your site.
* Estimating or running a bulk job: the data listed above for each item you select. An estimate sends at most 25 of them.
* Classifying a text through the sortcapy/classify ability (WP REST API or an AI agent): that text as it was given, unmasked.

Authors' and visitors' names, e-mail addresses, IP addresses and user agents are never added to a request. **What people write in a text is sent as they wrote it**, personal details included, except where masking is mentioned above. Texts are cut at the source's "Maximum text length" (2,000 characters for posts and products, 4,000 for the others by default) and at what the model reads.

= Images =

Off by default. If you turn on "Send images to the model" for a source and your model reads images (Clef, or Gemini Decision on OpenRouter or Google AI Studio), these images go to the same provider: photos of a product review (stored by Customer Reviews for WooCommerce), the featured image of a post, image files sent with Contact Form 7 or Forminator, and those a plugin adds with the `sortcapy_item_images` filter. At most 1 to 4 per item, resized (768 pixels by default, 1,024 at most), without their metadata (camera, location), sent inside the request and never as a link. SortCapy keeps no copy, only how many were sent.

= Shadow model =

Off by default. If you turn it on, a share of new items (10 % by default) is also sent, with the same data, to a second model you choose, possibly at another provider of the list above, to compare the two. Its monthly cost is capped ($1 by default).

= Webhooks =

Only if you enter an address, which you choose. SortCapy then sends it a signed request with your site's address, the source, the result (category, labels, confidence, status, action) and the date, plus:

* for a form: the form's identifier and title and the entry number, never the submitted fields;
* for an order: its identifier and number, never the customer or the note;
* for a custom source: the item number and your own reference, never the text.

= WordPress.org =

The Catalog page sends no request. If you click Install there, WordPress downloads that plugin from WordPress.org.

= What stays on your site =

SortCapy stores the model's answers, a SHA-256 fingerprint of what was sent, the model, the cost and the time taken, not the text. Only custom sources keep their masked text, for 15 days by default, or longer while an item waits for review.

== Installation ==

1. Upload the plugin folder to `/wp-content/plugins/`, or install the zip from Plugins > Add New > Upload Plugin.
2. Activate SortCapy from the Plugins screen.
3. Open SortCapy > Settings, choose a provider and enter its API key, or define it in wp-config.php (recommended), for example: `define( 'SORTCAPY_OPENROUTER_API_KEY', 'your-key' );`. For Cloudflare, also enter your account ID (or define `SORTCAPY_CLOUDFLARE_ACCOUNT_ID`); the API token, with the Account › Workers AI › Read permission, can be defined as `SORTCAPY_CLOUDFLARE_API_TOKEN`. For Google AI Studio, the key can be defined as `SORTCAPY_GOOGLE_API_KEY`.
4. Click "Test connection".

== Frequently Asked Questions ==

= Does SortCapy send my content anywhere? =

Only to the provider you chose, and only for the sources you turn on: see External services for the exact fields. The author's name, e-mail address, IP address and user agent are never added; for registrations, the username and the domain of the e-mail address are sent. A text is sent as it was written, so personal details typed in it go too.

= Can SortCapy suggest categories while I write? =

Yes. With the "Posts and custom post types" source on, a SortCapy panel in the block editor, next to Categories and Tags, suggests terms for the draft on screen when you click "Suggest terms", with their probability and an "Add" button. Nothing is applied or saved for you. Each click is one request to your provider (the panel shows the cost); there are at most 10 per person every 10 minutes and 200 a day per site. Turn it off with "Suggest in the editor" in the source's settings.

= Can SortCapy read the photos of a review or the files sent with a form? =

Yes, if you turn on "Send images to the model" for that source and choose a model that reads images (Clef on Cloudflare, or Gemini Decision on OpenRouter or Google AI Studio). The option is off by default and greyed, with the reason, for the other models. Images are resized and stripped of their metadata before they leave your site, and SortCapy keeps none of them. See External services.

= Can I try SortCapy without an API key? =

Yes: choose "See the demo" in the setup assistant, or turn on Settings > Demo mode. The dashboard, the review queue and bulk jobs show sample data with pre-computed results; nothing is sent to a provider and nothing on your site changes. Saving a key turns the demo off.

= How long does SortCapy keep its data, and how do I handle a GDPR request? =

The detailed answer of the model is kept 15 days, decisions and finished bulk jobs 90 days, reviews (no text, no personal data) without limit; change it in Settings > Data and privacy. A daily task purges older rows. Tools > Export Personal Data and Tools > Erase Personal Data include what SortCapy stored about an e-mail address, and Settings > Privacy > Policy Guide has a suggested text for your privacy policy. Deleting the plugin erases everything it stored, unless you turn that option off.

= What happens when the provider is down? =

Comments are held for moderation, never approved, and classified again automatically once the provider answers. A moderator's own comments are never held. Registrations are accepted and marked for review, never refused, and classified again in the background. Posts are published as usual (or saved as "Pending" if you turned on "Hold for review") and get their term once the provider answers. Form messages are delivered to the form's usual address, unchanged, and the outage is logged: no message is lost. Forum topics and replies wait as pending, like comments, and are classified again automatically. BuddyPress activity is published as without SortCapy (BuddyPress has no moderation queue) and classified again in the background. BuddyPress sign-ups go on as usual (the activation e-mail is sent) and are marked for review; they are not classified again automatically. If the provider refuses the key (revoked, no credit left), SortCapy pauses its calls for five minutes so visitors do not wait for a refused request, and says so in Site Health and on its screens; saving the fixed key resumes them at once.

= Can a genuine form message be blocked as spam? =

Only when the model is at least 85 % sure (the automatic threshold of the source). Below that, the message is delivered with "[Spam?]" or "[To review]" at the start of the subject. Contact Form 7 messages blocked as spam stay in Flamingo's spam folder if Flamingo is active, and Fluent Forms keeps them in its Spam tab, so a reviewer can restore them; WPForms Lite keeps no entries, and the visitor reads a neutral message asking to try again or write another way. For Forminator, Ninja Forms and Formidable Forms you choose, in the source's settings, whether a spam is kept without notification (the default: Forminator's spam status, a labelled Ninja Forms submission, Formidable's Spam tab) or refused with that neutral message. Every message blocked as spam is listed on SortCapy > To review under "Blocked as spam".

= Can SortCapy cancel or block a WooCommerce order? =

No. SortCapy never cancels, refunds or blocks an order, and the customer's checkout never waits for it. It adds a private note with a risk score to new orders. When the model is at least 85 % sure an order paid online is risky, and the order is still Processing, it is put On hold, without any e-mail to the customer, until someone checks it on SortCapy > To review; confirming that the order is legitimate puts its status back. Unpaid orders (cash on delivery, bank transfer, cheque) and orders whose status someone already changed only get the note. You can turn the hold off and keep only the notes.

= Can SortCapy classify the content I already have? =

Yes, in SortCapy > Existing content: choose a source, a status and a period, and SortCapy counts the items and measures the cost on a sample of them before you start. The job runs in the background, even once you close the page, and can be paused, resumed or cancelled. Only comments waiting for moderation change status; posts and products get their term in "Add" mode; existing orders get a note and risky ones are listed for review, without any status change; existing accounts only get a label.

= Which model should I choose? =

Jev 1.16 on OpenRouter is the default: one key, no waitlist, zero data retention and a low price ($0.042 per million input tokens). The default thresholds were calibrated with the version before, Jev 1.14, which stays available; a site that already used it keeps it until you switch. Cloudflare offers Jev 1.14 and its own Clef models, which read longer texts (Clef and Clef Omni) or cost a little less (Clef Flash). Gemini Decision (1 and 2), by Google, reads much longer texts (262,144 tokens) at $0.10 per million input tokens, through OpenRouter, Vercel or Google AI Studio. SortCapy > Settings compares the models of each provider side by side (input and output price, context, accepted inputs), and the selected model's price is used for estimates and costs. If you switch to Clef or Gemini Decision, watch the review queue for a few days: their confidence is not the same as Jev's.

= Can I compare two models before switching? =

Yes. In SortCapy > Settings, turn on a shadow model: a second model (Jev 1.14 next to Jev 1.16, for instance) classifies a share of your real traffic again, in the background, without deciding anything, within a monthly cap. SortCapy > Accuracy then shows both side by side on the same items (agreement, accuracy on the items you checked, calibration, latency and cost) and switches in one click, after a confirmation; the previous model becomes the shadow model, so you can switch back.

= Where is my API key stored? =

If you define it in wp-config.php, nowhere else. Otherwise it is encrypted (libsodium) with a key derived from your site's security keys before being saved, and it is never displayed again: SortCapy only shows a short fingerprint.

= Does SortCapy work on multisite? =

Yes. Activate it on one site or on the whole network. Each site keeps its own settings, sources, decisions and data. A super admin can enter one network key in Network Admin > SortCapy, encrypted, which every site without a key of its own uses (a site's own key always wins); a `SORTCAPY_*_API_KEY` constant in wp-config.php also serves every site. From the same screen, super admins see each site's provider, decisions and cost, and clean up existing content on several sites at once: each site estimates and runs its own job, the total cost is shown before anything starts, and the run can be paused or stopped everywhere. New sites are set up automatically, a deleted site loses its SortCapy tables, and deleting the plugin removes SortCapy from every site (each one keeps its data if it asked to). Privacy requests are handled per site, like in WordPress itself.

= Can I use the AI provider I set up in WordPress? =

Yes, on WordPress 7.0 or later, if you have no SortCapy key: SortCapy > Settings offers "Use the WordPress AI connector", the provider you set up in Settings > Connectors. It is billed by that provider on your account (SortCapy shows the tokens, not a price) and uses its default model. A general model only says how sure it is, so its decisions stay suggestions in the review queue until you check "Let the connector act on its own". Jev, through a SortCapy key, remains the recommended choice: it returns measured probabilities.

= Can I sort text that no supported plugin sends? =

Yes, with a custom source (SortCapy > Integrations > New custom source). Give it a name, say what to decide in one sentence, then set its categories, e-mails, webhook and labels like any source. Send it text with `sortcapy_classify( 'custom_your_source', $text )` from your theme or plugin, with `POST /wp-json/sortcapy/v1/sources/custom_your_source/items` and an application password, or with the sortcapy/submit ability from Zapier, Make or n8n. The answer says what to do with the text (accept, reject or ask a human); "How to send items" on the source's card shows ready-to-copy examples. A limit of items per hour protects your AI credit. For Zapier, Make or n8n, create a dedicated user with the "SortCapy integration" role (it may only send items) and give the tool an application password of that user.

= Does the catalog contact WordPress.org? =

Not by itself. The list of source plugins ships with SortCapy and is updated with each release, so the Catalog page sends no request when you open it. Only when you click Install does WordPress download that plugin from WordPress.org, exactly as in Plugins > Add New, with the same checks: you need the right to install plugins, plugin installation must be allowed on the site (DISALLOW_FILE_MODS), and on a multisite network only a network administrator installs plugins.

= Can an AI agent use SortCapy? =

Yes. SortCapy registers five WordPress abilities: classify a text, send an item to a custom source, read the statistics, read the rules of a source and change them. With the MCP Adapter plugin, an agent such as Claude or Cursor connected to your site can answer "How much spam did my contact forms stop this week?". The agent acts as the WordPress user it connects with: statistics need the review capability, the rest the SortCapy management capability. Classifying a text through an agent applies nothing and is billed by your AI provider like any classification; an agent can change thresholds and categories, but never turn a source on or off. Setup: docs/abilities.md in the plugin's GitHub repository.

== Screenshots ==

1. The dashboard: spam stopped, messages per category, accuracy, cost and speed (sample data of the demo mode).
2. The review queue: what the model was not sure of, to confirm or correct in one click (sample data).
3. Sources: turn on sorting for each form plugin, comments, registrations and more.
4. The categories of a source: what each one means, what to do with it and who receives it.
5. Quality: how often the model was right, and the thresholds SortCapy suggests from your corrections (sample data).
6. Bulk: clean up existing content, with a cost estimate before you start (sample data).
7. The block editor panel: categories and tags suggested for the draft on screen (sample suggestions).

== Changelog ==

= Unreleased =

The full list is in CHANGELOG.md, in the plugin's GitHub repository.

* Comments, product reviews, bbPress and BuddyPress: spam and abuse are sorted as they are posted.
* Forms: Contact Form 7, WPForms, Fluent Forms, Forminator, Ninja Forms and Formidable Forms messages are sorted by intent, labelled and sent to the right person or to a signed webhook.
* Registrations: bots are refused, doubtful accounts wait for your approval.
* WooCommerce orders get a fraud risk score and your own labels.
* Posts and products are filed in your categories and tags, with suggestions in the block editor.
* Custom sources sort any other text, from PHP, the REST API or an automation tool. A catalog lists the sources of other developers.
* Providers: OpenRouter, TypeSafe, Vercel AI Gateway, Cloudflare, Google AI Studio, or your WordPress AI connector. Images are optional, and a shadow model compares two models on your own traffic.
* Review queue, dashboard, quality screen with suggested thresholds, weekly summary e-mail and bulk clean-up with a cost estimate.
* Setup assistant, demo mode, privacy tools, multisite, WP-CLI commands, abilities for AI agents and a French translation.

= 0.1.0 =
* Plugin foundations: bootstrap, Action Scheduler, capabilities, health REST endpoint and the React admin screen.
