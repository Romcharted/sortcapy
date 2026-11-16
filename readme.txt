=== SortCapy – Smart Anti-Spam & Form Sorting ===
Contributors: romcharted
Tags: anti-spam, spam protection, contact form spam, comment spam, form routing
Requires at least: 6.9
Tested up to: 7.1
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

* Jev by TypeSafe AI (directly, or through OpenRouter, Vercel AI Gateway or Cloudflare), Clef by Cloudflare, or Gemini Decision 1 by Google (through OpenRouter, Vercel AI Gateway or Google AI Studio).
* Settings compare the models side by side: input and output price, context and the inputs each accepts.
* Bring your own API key. A demo mode shows every screen before you have one.
* A decision costs a few thousandths of a cent: SortCapy uses a decision model that answers typed questions, not a chatbot.

= 6. Custom sources for any other text =

* Create a custom source in SortCapy > Sources: a name, what to decide, your categories and their actions, e-mails, a signed webhook and labels.
* Feed it from your theme or plugin with one line of PHP, from the REST API, or from Zapier, Make and n8n through a WordPress ability.
* The answer gives the category, the confidence and the action to take; doubts wait in the review queue.

= 7. A catalog of sources by other developers =

* SortCapy > Catalog lists plugins from WordPress.org that add a source to SortCapy, and shows the source plugins you already have, with what they miss.
* Installing one is your choice: WordPress installs it from WordPress.org when you click Install, and you activate it with a second click. Nothing is installed or activated for you.

= The Capy promise =

* No nags and no ads in your admin.
* Free and open source. You only pay your AI provider, with your own key.
* Light: its scripts and styles load only on SortCapy's screens, never for your visitors.
* Content is sent only to the AI provider you choose, for the sources you turn on, with personal data masked. Nothing is sent to the plugin's author.

Also included: WooCommerce order fraud scoring and order labels, product and post sorting into categories and tags, privacy tools (export, erasure, retention), and a French translation.

Developers: each source of content is a small class that declares its questions, hooks and actions. See docs/sources.md and the example Source plugin in the GitHub repository.

== External services ==

SortCapy relies on a decision model, reached through one provider that you choose in SortCapy > Settings: Jev, by TypeSafe AI (through TypeSafe, OpenRouter, Vercel AI Gateway or Cloudflare), Clef, by Cloudflare (through Cloudflare only), or Gemini Decision 1, by Google (through OpenRouter, Vercel AI Gateway or Google AI Studio). Nothing is sent before you enter an API key, or turn on the WordPress AI connector described below.

Data is sent in two cases:

* When you click "Test connection" in the settings, "Test and save the key" in the setup assistant, or run `wp sortcapy key test`: a fixed test sentence and one yes/no question, no content of your site. The monthly cost shown by the assistant is computed on your site, without any request.
* When a source is turned on in SortCapy > Sources (all are off by default) and someone who is not a moderator posts a comment or a product review: the text of the comment (without markup, at most 4,000 characters by default, a setting of the source), whether it is a reply, the number of links it contains, the title, type and categories of the post or product, the star rating of a review, the site language, and the source's categories and their descriptions. If the provider cannot be reached, the same data is sent again later, when the comment is classified again. The same data is also sent when a moderator asks SortCapy to classify a comment again ("Reclassify" on the Comments screen or the Review page, or `wp sortcapy classify`).
* When the "Posts and custom post types" source is on and content of the chosen type is published or scheduled for the first time: the content type, the site language, the title, the text (the excerpt then the content, without markup, at most 2,000 characters by default, a setting of the source), the names of the terms the content already has in the chosen taxonomies, and the names and descriptions of the terms the model chooses from. The author is never sent. If you check custom fields in the source's settings (none are checked by default), their names and values are sent too, as text and within the same maximum length; fields that look personal (e-mail, phone, name, address…) are not offered, a value that looks personal is sent as "[provided]", and e-mail addresses in a value are replaced. Content with custom fields is sent about 30 seconds after it is published, once its fields are saved.
* When the "Suggest in the editor" setting of the "Posts and custom post types" source is on (it is, once the source is on) and an author clicks "Suggest terms" in the SortCapy panel of the block editor: the same data as at the first publication, taken from what the editor shows, even before it is saved, with the names of the terms checked on screen. Nothing is sent without that click, and SortCapy stores nothing about it but the number of requests of the day and their cost. With "Send images to the model" on and a model that reads images, the featured image chosen in the editor goes too, prepared as below.
* When the "Registrations" source is on and someone registers on wp-login.php or on the WooCommerce "My account" page: the form used, the site name and language, the username the visitor typed (not sent when WooCommerce builds it from the e-mail address) with its length and its numbers of digits, symbols and consecutive consonants, the domain of the e-mail address (for example "example.org", never the address itself), the host of the website if the form asks for one, and the source's categories and their descriptions. Accounts created at checkout are not classified.
* When the "WooCommerce products" source is on and a product is published for the first time (about 30 seconds later, once WooCommerce saved it): the same data as for posts, plus the product type, the price with its currency and the product's attributes (for example "Color: Red, Blue"), and the names and descriptions of the product categories, tags or brands the model chooses from.
* When the "WooCommerce orders" source is on and a customer places an order through the checkout (classic or block checkout), right after the order is created: signals computed on your site, never the personal data they come from. They are the type of the e-mail domain ("disposable", "free webmail" or "other", never the address or the domain), the billing and shipping country codes and whether they match, the country of the customer's IP address only when WooCommerce can find it without an outside service (never the IP address), the order total and currency and how many times the store's average order it is, the number of items with the product names, quantities and first category, guest or account, the number of earlier paid orders and the age of the account in days, whether the shipping address is the billing one, the payment and shipping method names, whether a coupon was used and the discount in percent, how many orders came from the same IP address and how many orders of the same customer failed over the last 24 hours, whether the customer wrote a note, the hour of the order and the checkout used. If you define order labels (none by default), the customer's note is sent too, at most 500 characters, after e-mail addresses, phone numbers and the order's own names, company and address found in it are replaced by "[provided]", with the sentences of your labels. Names, postal addresses, e-mail addresses, phone numbers and company names are never sent, and product or method names that contain an e-mail address or a phone number are sent with "[provided]" instead. Orders placed by the shop's staff, in wp-admin or through the REST API are not sent.
* When the "Contact Form 7", "WPForms", "Fluent Forms", "Forminator", "Ninja Forms" or "Formidable Forms" source is on and someone sends one of the chosen forms: the form title, the site name and language, and the submitted fields (labels or names and values, without markup, at most 4,000 characters in all by default, a setting of the source), with every personal field replaced by "[provided]": e-mail addresses, phone numbers, names, postal addresses, websites, birth dates, uploaded files and identifiers, recognised by their type, name or label. Hidden fields, anti-spam tokens and consent boxes are not sent. If the provider cannot be reached, the message is delivered as usual; Fluent Forms, Forminator and Ninja Forms entries and Contact Form 7 messages kept by Flamingo can be classified again later from SortCapy > Review.
* When the "Forums (bbPress)" source is on and a member who is not a moderator posts a new topic or reply with bbPress' forms (including the forums of BuddyPress groups): whether it is a topic or a reply, the site language, the forum's title, the topic's title, the topic's tags, the number of links and the text (without markup, at most 4,000 characters by default, a setting of the source). Never the author's name, e-mail address, website or IP address, even for anonymous posting.
* When the "Activity (BuddyPress)" source is on and a member who does not moderate the community posts an activity update or a reply to one: whether it is an update or a reply, the site language, the component (activity or groups), the number of links and the text (without markup, at most 4,000 characters by default), with every @-mention replaced by "@member". The name of the group is sent only for a public group: the text of an update posted in a private or hidden group is sent like any other, but never the group's name. Never the author.
* When the "Registrations (BuddyPress)" source is on and someone signs up on BuddyPress' registration page: the same fields as the "Registrations" source (the site name and language, the username typed with its length and its numbers of digits, symbols and consecutive consonants, the domain of the e-mail address), never the e-mail address, the password, the IP address or the profile fields.

* When you estimate or run a bulk job in SortCapy > Bulk (or with `wp sortcapy bulk`): for each selected comment, post, product, order, account, topic, reply, activity or sign-up, exactly the fields listed above for its source. A bulk job only adds a note to existing orders, it never changes their status. Estimating sends at most 25 of the selected items, whose answers are not kept. With "Items per request" above 1, several items go in the same request, each still with only those fields.

SortCapy never sends the author's or the visitor's full e-mail address, IP address or user agent, nor a comment author's name or website. Texts are cut at the source's "Maximum text length", and never longer than the selected model reads (30,000 characters for Jev, 22,000 for Clef Flash, 58,000 for Clef and Clef Omni, 200,000 for Gemini Decision 1). Text only by default, whatever inputs the model accepts; images only as described in the next paragraph. It stores the answer, a SHA-256 fingerprint of what was sent (not the text), the model, the cost and the time taken in its own database tables.

Images are sent only if you turn on "Send images to the model" for a source in SortCapy > Sources (off for every source by default), and only to a model that reads them: Clef, Clef Flash and Clef Omni on Cloudflare, and Gemini Decision 1 on OpenRouter or Google AI Studio. With any other model the option is greyed and the text goes alone: Jev reads images only as a TypeSafe beta "not ready for production", and Vercel AI Gateway documents no way to send them on the API SortCapy uses. The images are the photos stored with a WooCommerce product review by the Customer Reviews for WooCommerce plugin (or added by another plugin with the `sortcapy_item_images` filter), the featured image of a post, and the image files sent with a Contact Form 7 or Forminator form. They are read from your server's files, never from a URL, checked (JPEG, PNG, WebP or the first frame of a GIF, at most 10 MB and 40 megapixels), turned upright, resized to the size you choose (768 pixels by default, at most 1,024), re-encoded without their metadata (camera details, GPS location, comments), at most 1 to 4 per item, and sent as base64 data inside the request, never as a link: a file a form plugin keeps private stays private. Comments, reviews, posts and Forminator entries are first classified on their text, while the visitor waits, then again in the background with their images; Contact Form 7 deletes its uploads after the mail, so its images go with the first request. SortCapy keeps no image, no thumbnail and no URL: only how many images were sent, and why an image was not (too small, a type the model does not read…), which the personal data export lists. Each image adds input tokens at the model's price, shown next to the option. The provider's privacy terms below apply to images as to text.

If you turn on a shadow model in SortCapy > Settings (off by default), a share of the items you choose (10 % by default) is also sent, in the background, to a second model, possibly at another provider, with exactly the same fields, to compare the two before you switch. That second model decides nothing; what it costs is capped each month ($1 by default). Bulk jobs, and forms that do not store their entries, are never sent to it. Its answers are kept like the decisions, purged with them and included in the personal data export and erasure.

The API key travels only in the Authorization header over HTTPS (in the x-goog-api-key header for Google AI Studio, as Google asks). If the provider refuses the key or the account (no credit left, revoked key), SortCapy stops calling it for five minutes instead of sending every item to a refused request; saving a key or the settings resumes the calls. Cloudflare's account ID, which is not a secret, is part of the endpoint's address. The request's user agent is "SortCapy/<version>", without your site's address.

* TypeSafe AI (https://typesafe.ai), endpoint https://api.typesafe.ai — Privacy policy: https://typesafe.ai/legal/privacy-policy — Data processing agreement: https://typesafe.ai/legal/data-processing — Terms: https://typesafe.ai/legal/mca
* OpenRouter (https://openrouter.ai), endpoint https://openrouter.ai/api — Privacy policy: https://openrouter.ai/privacy — Terms: https://openrouter.ai/terms — Data collection: https://openrouter.ai/docs/guides/privacy/data-collection . By default SortCapy asks OpenRouter for zero data retention endpoints and denies data collection. OpenRouter serves Gemini Decision 1 only from Google AI Studio, outside its zero data retention routing: choosing that model turns the zero data retention option off (you confirm it in Settings), data collection stays denied, and Google applies its paid-tier terms (no use for product improvement, requests kept for a limited time to detect abuse).
* Vercel AI Gateway (https://vercel.com/ai-gateway), endpoint https://ai-gateway.vercel.sh — Privacy policy: https://vercel.com/legal/privacy-policy — Terms: https://vercel.com/legal/terms — Zero data retention: https://vercel.com/docs/ai-gateway/security-and-compliance/zdr . By default SortCapy disallows prompt training. Vercel serves Gemini Decision 1 outside its zero data retention routing too, so that option cannot be on with it.
* Google AI Studio, Gemini API (https://aistudio.google.com), endpoint https://generativelanguage.googleapis.com/v1beta/decisions, only if you choose Google AI Studio as provider — Terms: https://aistudio.google.com/docs/terms — Privacy policy: https://policies.google.com/privacy . Use a key of a Google Cloud project with billing turned on (paid tier): Google then does not use the texts to improve its products and keeps them for a limited time to detect abuse. On the free tier, Google uses the texts it receives to improve its products and people may read them; Google's terms allow only the paid tier for sites used in the European Economic Area, Switzerland or the United Kingdom. SortCapy cannot tell which tier a key belongs to: the settings show this warning.
* Cloudflare (https://www.cloudflare.com), endpoint https://api.cloudflare.com/client/v4/accounts/<your account ID>/ai/run (Workers AI and AI Gateway) — Privacy policy: https://www.cloudflare.com/privacypolicy/ — Terms: https://www.cloudflare.com/terms/ — Data processing addendum: https://www.cloudflare.com/cloudflare-customer-dpa/ . Clef runs on Cloudflare with zero data retention (https://developers.cloudflare.com/workers-ai/models/clef/); Jev through Cloudflare is billed to your Cloudflare credit (Unified Billing). By default SortCapy asks AI Gateway to log only the metadata of each request, not the text or the answers (https://developers.cloudflare.com/ai-gateway/observability/logging/).

* Your WordPress AI connector, only if you turn it on (WordPress 7.0 or later). Instead of a SortCapy key, you can click "Use the WordPress AI connector" in SortCapy > Settings: SortCapy then sends each item through the AI provider you set up in Settings > Connectors (for example OpenAI, Anthropic or Google, with their provider plugin), using that provider's key, which SortCapy never reads nor stores. The data is the same as for Jev (the fields listed above for each source, plus the source's categories and their descriptions, as instructions and a JSON schema), sent at the same moments, to that provider under its own terms and privacy policy, which the connector's plugin links to. SortCapy stores the model that answered and the number of tokens; it cannot know the price, which the provider bills on your account. The connector is never used without your click, and never while a SortCapy key exists.

If you send text to a custom source (from your code, the REST API or the sortcapy/submit ability), SortCapy masks the e-mail addresses and phone numbers it finds in the text and in the values sent with it, and the values whose name looks personal, and the e-mail addresses in your reference, then sends the result to your provider like any item. Names in the text are not recognised: leave them out, or mask them with the sortcapy/custom/masked_text filter. The masked text is kept on your site for 15 days (the raw answers' retention period, longer while it waits for a review) and the item is deleted with its decisions. A custom source's webhook receives the item number, your reference, the category, the confidence, the action and the labels, never the text, signed the same way.

If you give an order label a webhook address, SortCapy calls it once per label and order with the order's identifier and number, the label and its probability, never the customer or the note, signed the same way.

If you give a form category a webhook address, SortCapy calls that address (your own service, never a third party chosen by SortCapy) after the message is delivered, with the source, the form, the entry number, the category, the confidence and the status, never the submitted fields. The request is signed with a secret kept on your site (`wp sortcapy webhook secret`).

In demo mode (only available while no API key is set), nothing is sent at all: the screens show sample data computed in your browser.

SortCapy sends no usage or tracking data to its author.

== Installation ==

1. Upload the plugin folder to `/wp-content/plugins/`, or install the zip from Plugins > Add New > Upload Plugin.
2. Activate SortCapy from the Plugins screen.
3. Open SortCapy > Settings, choose a provider and enter its API key, or define it in wp-config.php (recommended), for example: `define( 'SORTCAPY_OPENROUTER_API_KEY', 'your-key' );`. For Cloudflare, also enter your account ID (or define `SORTCAPY_CLOUDFLARE_ACCOUNT_ID`); the API token, with the Account › Workers AI › Read permission, can be defined as `SORTCAPY_CLOUDFLARE_API_TOKEN`. For Google AI Studio, the key can be defined as `SORTCAPY_GOOGLE_API_KEY`.
4. Click "Test connection".

== Frequently Asked Questions ==

= Does SortCapy send my content anywhere? =

Only to the provider you chose, and only for the sources you turn on: see External services for the exact fields. Nothing about the author (name, e-mail, IP address, user agent) is sent.

= Can SortCapy suggest categories while I write? =

Yes. With the "Posts and custom post types" source on, a SortCapy panel in the block editor, next to Categories and Tags, suggests terms for the draft on screen when you click "Suggest terms", with their probability and an "Add" button. Nothing is applied or saved for you. Each click is one request to your provider (the panel shows the cost); there are at most 10 per person every 10 minutes and 200 a day per site. Turn it off with "Suggest in the editor" in the source's settings.

= Can SortCapy read the photos of a review or the files sent with a form? =

Yes, if you turn on "Send images to the model" for that source and choose a model that reads images (Clef on Cloudflare, or Gemini Decision 1 on OpenRouter or Google AI Studio). The option is off by default and greyed, with the reason, for the other models. Images are resized and stripped of their metadata before they leave your site, and SortCapy keeps none of them. See External services.

= Can I try SortCapy without an API key? =

Yes: choose "Explore the demo first" in the setup assistant, or turn on Settings > Demo mode. The dashboard, the review queue and bulk jobs show sample data with pre-computed results; nothing is sent to a provider and nothing on your site changes. Saving a key turns the demo off.

= How long does SortCapy keep its data, and how do I handle a GDPR request? =

The detailed answer of the model is kept 15 days, decisions and finished bulk jobs 90 days, reviews (no text, no personal data) without limit; change it in Settings > Data and privacy. A daily task purges older rows. Tools > Export Personal Data and Tools > Erase Personal Data include what SortCapy stored about an e-mail address, and Settings > Privacy > Policy Guide has a suggested text for your privacy policy. Deleting the plugin erases everything it stored, unless you turn that option off.

= What happens when the provider is down? =

Comments are held for moderation, never approved, and classified again automatically once the provider answers. A moderator's own comments are never held. Registrations are accepted and marked for review, never refused, and classified again in the background. Posts are published as usual (or saved as "Pending" if you turned on "Hold for review") and get their term once the provider answers. Form messages are delivered to the form's usual address, unchanged, and the outage is logged: no message is lost. Forum topics and replies wait as pending, like comments, and are classified again automatically. BuddyPress activity is published as without SortCapy (BuddyPress has no moderation queue) and classified again in the background. BuddyPress sign-ups go on as usual (the activation e-mail is sent) and are marked for review; they are not classified again automatically. If the provider refuses the key (revoked, no credit left), SortCapy pauses its calls for five minutes so visitors do not wait for a refused request, and says so in Site Health and on its screens; saving the fixed key resumes them at once.

= Can a genuine form message be blocked as spam? =

Only when the model is at least 85 % sure (the automatic threshold of the source). Below that, the message is delivered with "[Spam?]" or "[To review]" at the start of the subject. Contact Form 7 messages blocked as spam stay in Flamingo's spam folder if Flamingo is active, and Fluent Forms keeps them in its Spam tab, so a reviewer can restore them; WPForms Lite keeps no entries, and the visitor reads a neutral message asking to try again or write another way. For Forminator, Ninja Forms and Formidable Forms you choose, in the source's settings, whether a spam is kept without notification (the default: Forminator's spam status, a labelled Ninja Forms submission, Formidable's Spam tab) or refused with that neutral message. Every message blocked as spam is listed on SortCapy > Review under "Blocked as spam".

= Can SortCapy cancel or block a WooCommerce order? =

No. SortCapy never cancels, refunds or blocks an order, and the customer's checkout never waits for it. It adds a private note with a risk score to new orders. When the model is at least 85 % sure an order paid online is risky, and the order is still Processing, it is put On hold, without any e-mail to the customer, until someone checks it on SortCapy > Review; confirming that the order is legitimate puts its status back. Unpaid orders (cash on delivery, bank transfer, cheque) and orders whose status someone already changed only get the note. You can turn the hold off and keep only the notes.

= Can SortCapy classify the content I already have? =

Yes, in SortCapy > Bulk: choose a source, a status and a period, and SortCapy counts the items and measures the cost on a sample of them before you start. The job runs in the background, even once you close the page, and can be paused, resumed or cancelled. Only comments waiting for moderation change status; posts and products get their term in "Add" mode; existing orders get a note and risky ones are listed for review, without any status change; existing accounts only get a label.

= Which model should I choose? =

Jev on OpenRouter is the default: one key, no waitlist, zero data retention, the lowest price ($0.042 per million input tokens) and the thresholds were calibrated with it. Cloudflare offers the same Jev and its own Clef models, which read longer texts (Clef and Clef Omni) or cost a little less (Clef Flash). Gemini Decision 1, by Google, reads much longer texts (262,144 tokens) at $0.10 per million input tokens, through OpenRouter, Vercel or Google AI Studio. SortCapy > Settings compares the models of each provider side by side (input and output price, context, accepted inputs), and the selected model's price is used for estimates and costs. If you switch to Clef or Gemini Decision, watch the review queue for a few days: their confidence is not the same as Jev's.

= Can I compare two models before switching? =

Yes. In SortCapy > Settings, turn on a shadow model: a second model (Gemini Decision 1 at Google AI Studio, for instance) classifies a share of your real traffic again, in the background, without deciding anything, within a monthly cap. SortCapy > Quality then shows both side by side on the same items (agreement, accuracy on the items you checked, calibration, latency and cost) and switches in one click, after a confirmation; the previous model becomes the shadow model, so you can switch back.

= Where is my API key stored? =

If you define it in wp-config.php, nowhere else. Otherwise it is encrypted (libsodium) with a key derived from your site's security keys before being saved, and it is never displayed again: SortCapy only shows a short fingerprint.

= Does SortCapy work on multisite? =

Yes. Activate it on one site or on the whole network. Each site keeps its own settings, sources, decisions and data. A super admin can enter one network key in Network Admin > SortCapy, encrypted, which every site without a key of its own uses (a site's own key always wins); a `SORTCAPY_*_API_KEY` constant in wp-config.php also serves every site. From the same screen, super admins see each site's provider, decisions and cost, and clean up existing content on several sites at once: each site estimates and runs its own job, the total cost is shown before anything starts, and the run can be paused or stopped everywhere. New sites are set up automatically, a deleted site loses its SortCapy tables, and deleting the plugin removes SortCapy from every site (each one keeps its data if it asked to). Privacy requests are handled per site, like in WordPress itself.

= Can I use the AI provider I set up in WordPress? =

Yes, on WordPress 7.0 or later, if you have no SortCapy key: SortCapy > Settings offers "Use the WordPress AI connector", the provider you set up in Settings > Connectors. It is billed by that provider on your account (SortCapy shows the tokens, not a price) and uses its default model. A general model only says how sure it is, so its decisions stay suggestions in the review queue until you check "Let the connector act on its own". Jev, through a SortCapy key, remains the recommended choice: it returns measured probabilities.

= Can I sort text that no supported plugin sends? =

Yes, with a custom source (SortCapy > Sources > New custom source). Give it a name, say what to decide in one sentence, then set its categories, e-mails, webhook and labels like any source. Send it text with `sortcapy_classify( 'custom_your_source', $text )` from your theme or plugin, with `POST /wp-json/sortcapy/v1/sources/custom_your_source/items` and an application password, or with the sortcapy/submit ability from Zapier, Make or n8n. The answer says what to do with the text (accept, reject or ask a human); "How to send items" on the source's card shows ready-to-copy examples. A limit of items per hour protects your AI credit. For Zapier, Make or n8n, create a dedicated user with the "SortCapy integration" role (it may only send items) and give the tool an application password of that user.

= Does the catalog contact WordPress.org? =

Not by itself. The list of source plugins ships with SortCapy and is updated with each release, so the Catalog page sends no request when you open it. Only when you click Install does WordPress download that plugin from WordPress.org, exactly as in Plugins > Add New, with the same checks: you need the right to install plugins, plugin installation must be allowed on the site (DISALLOW_FILE_MODS), and on a multisite network only a network administrator installs plugins.

= Can an AI agent use SortCapy? =

Yes. SortCapy registers five WordPress abilities: classify a text, send an item to a custom source, read the statistics, read the rules of a source and change them. With the MCP Adapter plugin, an agent such as Claude or Cursor connected to your site can answer "How much spam did my contact forms stop this week?". The agent acts as the WordPress user it connects with: statistics need the review capability, the rest the SortCapy management capability. Classifying a text through an agent applies nothing and is billed by your AI provider like any classification; an agent can change thresholds and categories, but never turn a source on or off. Setup: docs/abilities.md in the plugin's GitHub repository.

== Changelog ==

= Unreleased =

* Multisite: a network key entered once by a super admin, encrypted, used by every site without a key of its own; and bulk clean-up on several sites from Network Admin > SortCapy, with the total cost before it starts, pause and stop on every site. The sites list shows which key each site uses and what it spent.
* Weekly summary: an e-mail every week, in the SortCapy colours, with the spam stopped, the items waiting for review, the accuracy, the cost and anything that needs your attention (refused key, provider down, late background work). Off by default; choose the day and the people in SortCapy > Settings, preview it and send yourself a test. It holds counts only, never the content of an item or anyone's personal data; each person gets it in their language with a one-click unsubscribe link.
* Editor panel: a "SortCapy suggestions" panel in the block editor suggests categories and tags for the draft on screen, with their probability, and adds one in a click. Nothing automatic, nothing stored; cost shown before and after, limited per person and per day. A "Suggest in the editor" setting on the posts source (on by default).
* Images: a "Send images to the model" option per source, off by default, for the photos of WooCommerce reviews (Customer Reviews for WooCommerce, or any plugin through the `sortcapy_item_images` filter), the featured image of posts and image files sent with Contact Form 7 and Forminator. Images go only to a model that reads them (Clef, Clef Flash, Clef Omni, Gemini Decision 1 on OpenRouter or Google AI Studio), resized and without metadata; the option is greyed with the reason otherwise. Real time stays text only: reviews, posts and entries are classified again with their images in the background. The shadow model follows the same rule.
* New: the shadow model. A second model classifies a sample of your real traffic in the background, decides nothing and stays within a monthly cap; SortCapy > Quality compares both models on the same items (agreement, accuracy on your corrections, calibration, latency, cost) and switches in one click.
* New: SortCapy > Catalog, a list of source plugins by other developers from WordPress.org (none is published yet), with a search. You install one, then activate it, in two clicks; WordPress does the installing. It also shows the source plugins you already have and what they miss.
* New: custom sources. Create a source in SortCapy > Sources (name, what to decide, categories and their actions, e-mails, a signed webhook, labels) and feed it from PHP (sortcapy_classify()), the REST API or the sortcapy/submit ability, in real time or in the background. Personal data is masked first, doubts wait in the review queue, and a limit of items per hour protects your credit.
* New: the WordPress AI connector (WordPress 7.0+) as a fallback when no SortCapy key exists, turned on by a click, billed by your provider, with decisions kept as suggestions unless you let it act on its own.
* New: WordPress Multisite support (network activation, new and deleted sites, uninstall on every site) and a read-only Network Admin > SortCapy screen.
* New positioning: smart anti-spam for contact forms and comments that also sorts each message and routes it to the right person. New title, description and admin wording.
* Contact forms: a Complaint category by default (sites that already saved their categories keep them), and labels such as Urgent, added in one click: the label goes in the e-mail subject, can send the message to more people (each one once) and can call a webhook.
* Dashboard: a "Spam stopped" card and the messages per category come first.
* SortCapy > Sources: contact forms first, then comments and reviews, registrations and communities, and the rest under "More sources". The setup assistant ends on contact forms and comments.
* AI agents: four WordPress abilities (sortcapy/classify, sortcapy/stats, sortcapy/get-rules, sortcapy/update-rules), reachable over the REST API and, with the MCP Adapter plugin, from Claude, Cursor or any MCP client. Same permissions and checks as the SortCapy screens; turning a source on or off stays in SortCapy > Sources.
* Quality screen: accuracy per confidence band for each source, thresholds suggested from human feedback (per source and per category) with what they rest on, and a preview of what they change, with a warning when an automatic threshold drops sharply, before you apply them.
* Sources: a category may have an automatic threshold of its own.
* Daily statistics: the Dashboard stays fast with many decisions and keeps its history after old decisions are purged; days follow the site's time zone.
* Model versions: compare the versions that answered, and the two weeks before and after a change of model; Site Health warns when the provider changes the version behind the selected model.
* Export of the labelled data (CSV or JSON): what the model said, what the human said, the source, model, question version, confidence, cost and latency, never the text.
* WP-CLI: wp sortcapy stats (per source, category, day or model), wp sortcapy stats rebuild, wp sortcapy export, wp sortcapy purge --dry-run.
* bbPress: new topics and replies are sorted as they are posted, with bbPress' own spam folder and moderation; a SortCapy column and filters on the Topics and Replies screens.
* BuddyPress: activity updates and replies are sorted as they are posted; aggressive ones are hidden until you review them, spam is marked spam, without mention or reply e-mails. Sign-ups on BuddyPress' registration page: bots are refused, doubtful sign-ups get no activation e-mail until you approve them on Users > Pending accounts.
* WooCommerce orders: labels you define (gift, urgent, business customer…), read from the customer's note, each with a note, an e-mail, a webhook or a hold.
* WooCommerce orders: a fraud risk score for each new order, from signals that contain no personal data, in a private note; risky orders paid online are put on hold for review, never cancelled or refunded.
* WooCommerce products: new products are filed in product categories, tags or brands from their description, attributes and price.
* Forms: Formidable Forms messages are sorted and routed too; a confident spam goes to Formidable's Spam tab without notification, or is refused.
* Posts and custom post types: choose, per content type, the custom fields (post meta, Advanced Custom Fields) sent with the title and the text; never by default, personal fields are not offered.
* Posts and custom post types: a "Parent term, then its child" choice, two questions in one request; only the most precise term SortCapy is sure of is used.
* WP-CLI: wp sortcapy classify <source> <id> --state prints what would be sent, without sending it.
* Setup assistant with a key guide, a key test and the monthly cost for your site; a demo mode without a key.
* Privacy: personal data export and erasure, suggested privacy policy text, Site Health checks, configurable retention with a daily purge, and an uninstall that erases everything by default.
* French translation.
* Forms: Forminator and Ninja Forms messages are sorted and routed too, with a setting to keep a confident spam without notification or refuse it with a neutral message.
* Review: a "Blocked as spam" view of what was blocked with confidence, for every source.
* Forms: Contact Form 7 (with Flamingo), WPForms and Fluent Forms messages are sorted as they arrive (quote, support, job application, spam, other): confident spam is blocked, each category can go to its own addresses and call a signed webhook, unsure messages are delivered with "[To review]".
* Personal form fields are sent as "[provided]".
* WP-CLI: wp sortcapy webhook secret.
* Providers: Cloudflare, with Jev 1.14 and Cloudflare's Clef Flash, Clef and Clef Omni decision models; account ID in the settings or SORTCAPY_CLOUDFLARE_ACCOUNT_ID, token in the encrypted store or SORTCAPY_CLOUDFLARE_API_TOKEN.
* Settings: each model shows its context window, the text it reads and its list price; the price used for estimates and costs is set per model.
* Sources: the "Maximum text length" goes up to 58,000 characters, and never past what the selected model reads.
* WP-CLI: wp sortcapy provider list|use.
* Bulk: classify existing comments, reviews, posts and accounts, with the cost estimated on a sample before you start, progress, pause, resume and cancel; rate limits are respected and an interrupted job carries on without classifying anything twice.
* WP-CLI: wp sortcapy bulk start|status|pause|resume|cancel|run, with --estimate-only and --per-request.
* Bulk: several items per request (5 by default) for about 40 % fewer tokens.
* Sources: a "Maximum text length" setting for comments, reviews and posts.
* Settings: the unit price used for estimates.
* Posts and custom post types: new content is filed in the terms of the taxonomies you choose (suggested, or added automatically), with an optional "Pending" review for authors and contributors.
* Registrations: bots are refused on the WordPress registration form and the WooCommerce "My account" page, suspicious accounts wait for your approval and cannot log in until then.
* SortCapy column, filters and bulk actions on the list of posts and on the Users screen, with an "Approve" link for accounts waiting for approval.
* Review: a SortCapy column, filters and bulk actions on the Comments screen, and a Review page for every item waiting for a human.
* Every confirmation or correction is recorded as feedback and applies the chosen category's action.
* Dashboard: volume, accuracy per source and prompt version, calibration, cost and latency.
* Moderation e-mails wait while a comment is classified again after an outage.
* WP-CLI: wp sortcapy classify and wp sortcapy decisions list.
* Real-time classification of comments and WooCommerce product reviews, with per-source thresholds and categories.
* Outages hold comments and classify them again in the background (Action Scheduler).
* Decisions and feedback tables; moderators' approvals and spam marks are recorded as feedback.
* Sources screen and REST routes.
* Jev client for TypeSafe, OpenRouter and Vercel AI Gateway, with retries and a circuit breaker.
* Settings screen: provider, encrypted API key or wp-config.php constant, pinned model, privacy options, connection test.
* WP-CLI: wp sortcapy key test|set|delete.

= 0.1.0 =
* Plugin foundations: bootstrap, Action Scheduler, capabilities, health REST endpoint and the React admin screen.
