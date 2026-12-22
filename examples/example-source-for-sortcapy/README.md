# Example Source for SortCapy

A small guestbook whose entries [SortCapy](../../README.md) sorts: the reference to copy when you write a Source plugin. Friendly entries are published at once, the others wait for a moderator. Without SortCapy, every entry waits.

- `example-source-for-sortcapy.php`: the header (`Requires Plugins: sortcapy`) and the registration on `sortcapy/register_sources`.
- `includes/class-guestbook.php`: the guestbook (`[example_guestbook]` shortcode, private post type) and its two hooks.
- `includes/class-guestbook-source.php`: the Source.
- `phpcs.xml.dist`: its own coding standards (text domain `example-source-for-sortcapy`).

The guide is [docs/sources.md](../../docs/sources.md); to be listed in SortCapy > Catalog, see [docs/catalog.md](../../docs/catalog.md).

## Try it

`npm run env:start` installs this plugin, inactive, on the dev site (http://localhost:8888). Activate it in Plugins or in SortCapy > Catalog, turn on "Guestbook (example)" in SortCapy > Integrations, then put `[example_guestbook]` in a page.

It is not part of SortCapy's zip (`.distignore`).
