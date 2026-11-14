# SortCapy brand

Art direction of lot 2. Capy is a calm capybara who sorts the mail; the logo
shows him the way capybaras like it best: submerged up to the eyes. Every file
is a hand-written flat SVG (no gradient, no embedded image, no font).

![SortCapy](../assets/brand/export/readme-logo-light.png)

## Files

| What | File | Use |
| --- | --- | --- |
| Symbol | `assets/brand/logo/symbol.svg` | Favicon, avatar, wordpress.org icon, title of the admin screens |
| Symbol, one colour | `assets/brand/logo/symbol-black.svg`, `symbol-white.svg` | Print, embossing, places that cannot show colour |
| Horizontal logo | `assets/brand/logo/sortcapy-horizontal-{color,dark,black,white}.svg` | README, website header, documents |
| Stacked logo | `assets/brand/logo/sortcapy-stacked-{color,dark,black,white}.svg` | Square spaces, social posts |
| Admin menu icon | `assets/brand/menu-icon.svg` | Embedded in `SortCapy\Admin\Menu::ICON` |
| Illustrations | `assets/brand/illustrations/*.svg` (240 x 240, transparent) | Empty, success and error states |
| Character poses | `assets/brand/character/*.svg` | Reference for new illustrations |
| Exports | `.wordpress-org/`, `assets/brand/export/` | wordpress.org, GitHub, avatar, README |
| E-mail logo | `images/email-logo.png` (308 × 64, shipped with the plugin) | The weekly summary e-mail (lot 20.5), shown 32 px high |

`color` and `black` are for light backgrounds, `dark` and `white` for dark
ones. The explorations that led to these choices are kept in
`assets/brand/explorations/` and the boards in `docs/screenshots/lot-2/`.

### Commands

```bash
npm run brand:wordmark       # lettering and lockups (explorations)
npm run brand:illustrations  # Capy, his poses and the state illustrations (explorations)
npm run brand:export         # copies the chosen files to assets/brand/ and renders every PNG
npm run brand:board          # compares symbol explorations at 256, 32 and 16 px
npm run brand:menu           # previews the menu icon as WordPress paints it
npm run contrast             # WCAG check of the admin tokens
```

After `npm run brand:export`, if `menu-icon.svg` changed, paste its base64
data URI into `Menu::ICON`: `tests/Unit/Admin/MenuIconTest.php` fails until
the two match.

## Palette

### Interface (Matcha), `assets/src/styles/tokens.css`

| Token | Value | Role |
| --- | --- | --- |
| `--background` | `#f6f8f3` | Page background inside the SortCapy screens |
| `--foreground` | `#1f2a22` | Text |
| `--card` / `--popover` | `#fdfefb` | Cards, dialogs, menus |
| `--primary` | `#3d6b4f` | Buttons, links, active switches, focus ring |
| `--primary-foreground` | `#ffffff` | Text on primary |
| `--secondary` / `--secondary-foreground` | `#e3ecdc` / `#2f5340` | Secondary buttons, badges |
| `--muted` / `--muted-foreground` | `#edf1e8` / `#57655b` | Quiet surfaces, secondary text |
| `--accent` / `--accent-foreground` | `#e8f0d4` / `#4a5a12` | Hovered items |
| `--destructive` | `#b42318` | Errors, destructive actions |
| `--success` | `#2f7a3f` | Success badges |
| `--warning` / `--warning-foreground` | `#e3a008` / `#3a2a05` | Warnings |
| `--border` | `#dde5d6` | Card and table borders |
| `--input` | `#7f8f79` | Field borders (3:1 on cards) |
| `--radius` | `0.875rem` | Corner radius (cards `--radius`, buttons and fields smaller) |
| `--density` | `0.26rem` | Spacing unit |

The admin keeps wp-admin's grey page (`--canvas: transparent`): SortCapy
blends in, and its identity comes from the colours, the rounded shapes and
Capy.

### Capy and the illustrations

| Name | Value |
| --- | --- |
| Fur | `#9a6a45` |
| Far legs | `#7d5536` |
| Haunch | `#91623f` |
| Ear | `#6b4630` |
| Nose | `#3b2618` |
| Ink (eyes, outlines of props) | `#1f2a22` |
| Water | `#3d6b4f` |
| Light water | `#6b9b72` |
| Ripples | `#a9c79f` |
| Mist (sky, disc background) | `#e3ecdc` |
| Wood | `#c49a6c`, dark `#a87c50` |
| Cream (paper, cubbies) | `#f1e3c8` |
| Amber (spark, beak, top bar) | `#e3a008` |

### The weekly summary e-mail

Mail clients read neither CSS variables nor SVG: the e-mail copies the Matcha
values of the table above into `SortCapy\Digest\Palette` (page `--background`,
card `--card` with a `--border` edge and the `--radius` corners, figures on
`--muted`, the button in `--primary`, problems marked by a `--destructive`
edge and words, never colour alone) and uses the PNG logo above.
`tests/Unit/Digest/PaletteTest.php` fails when a token changes here and not
there. Screenshots: `docs/screenshots/lot-20-5/`.

## Typography

- **Admin:** wp-admin's system font stack, nothing embedded.
- **Logo:** the « SortCapy » letters are drawn as geometric monoline strokes
  in `tools/brand-wordmark.mjs` (bold weight, round caps, circular bowls).
  They are not a font: there is nothing to install or license. « Sort » is in
  ink, « Capy » in fur brown.
- **Other material** (website, slides): any rounded geometric sans close to
  the logo, for example Quicksand or Nunito (SIL Open Font License).

## Logo rules

- Use the files as they are: no stretching, no rotation, no outline, no
  shadow, no other colours than the four variants.
- Leave clear space around the logo equal to the height of the « S ».
- Minimum sizes: symbol 16 px (colour version only; the one-colour symbol from
  40 px), horizontal logo 24 px high, stacked logo 72 px high.
- On a photo or a busy background, use the stacked logo on a plain panel.
- Capy always faces right, in profile; his eye is half-closed (calm), closed
  at rest, curved when happy. No other mascot appears next to him except his
  bird.

## Illustrations

| Name | State | Used in |
| --- | --- | --- |
| `welcome` | Capy waves | Welcome card (dashboard), first step of the setup assistant |
| `api-error` | Capy puzzled, cable unplugged | Sources without a key, failed key test, screens that cannot load |
| `review-empty` | Capy rests in the pond, a bird on his head | Empty review queue (lot 5) |
| `success` | Capy next to full cubbies | Last step of the setup assistant |
| `bulk` | Capy sorts a basket into marked bins | Bulk processing (lot 5) |
| `demo` | Capy next to a small sign | Demo mode banner and the Demo mode card of Settings |
| `stats` | Capy with glasses and a bar chart | Statistics (lot 5) |

In the admin, use `Illustration` or `WithIllustration`
(`assets/src/components/brand/Illustration.tsx`); they are decorative
(`alt=""`, hidden from assistive technologies), so the text next to them must
say what is going on. `ScreenTitle` puts the symbol before every screen title.

## Contrast (WCAG 2.2)

All text pairs of the admin tokens pass AA (4.5:1), checked by
`npm run contrast`:

| Pair | Ratio |
| --- | --- |
| Text on the page / card | 13.05 / 14.69 |
| Secondary text on the page / card / muted | 5.40 / 6.07 / 5.37 |
| White on primary (buttons) | 6.15 |
| Primary on card (links) | 6.08 |
| White on destructive | 6.57 |
| Text on success / warning badges | 5.28 / 6.14 |
| Field border / focus ring on card (3:1) | 3.40 / 6.08 |

Logo colours (logotypes are exempt from WCAG, given for reference): ink on
white 14.87, fur brown on white 4.64; dark variant on GitHub's dark
background 17.70 and 8.80.
