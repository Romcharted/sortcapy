=== Example Source for SortCapy ===
Contributors: romcharted
Tags: sortcapy, guestbook, moderation, example
Requires at least: 6.9
Tested up to: 7.1
Requires PHP: 8.1
Stable tag: 1.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

A small guestbook whose entries SortCapy sorts: the reference to copy when you write a SortCapy Source.

== Description ==

This plugin is a template. It adds a guestbook (the `[example_guestbook]` shortcode) and a SortCapy Source for it: friendly entries are published at once, the others wait for a moderator.

Copy it to start your own Source plugin:

1. Rename the folder, the main file, the namespace, the text domain and the hook prefix. Follow the "X for SortCapy" format: a wordpress.org slug may not begin with another project's name.
2. Keep `Requires Plugins: sortcapy` in the header: WordPress then refuses to activate your plugin without SortCapy.
3. Replace the guestbook hooks with the ones of the plugin you integrate, and list that plugin in `requires()`.
4. Read the Source guide: https://github.com/Romcharted/sortcapy/blob/main/docs/sources.md
5. To be listed in SortCapy > Catalog: https://github.com/Romcharted/sortcapy/blob/main/docs/catalog.md

Without SortCapy's Source turned on, the guestbook works on its own and every entry waits for a moderator.

== External services ==

This plugin contacts no service itself. When the site owner turns its Source on in SortCapy > Integrations, SortCapy sends the text of each new entry (never the name) to the decision model the owner chose in SortCapy's settings. See the "External services" section of SortCapy's readme for what is sent, where and when.

== Frequently Asked Questions ==

= Where are the entries? =

In wp-admin, under Guestbook. They are posts of the private `example_guestbook` type.

= What happens on uninstall? =

The entries are deleted. SortCapy keeps or deletes its decisions about them according to its own uninstall choice.

== Changelog ==

= 1.0.0 =
* First version.
