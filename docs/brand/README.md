# DonorOS brand guide

The DonorOS logo is a wordmark: **Donor** set large in Bricolage Grotesque Bold, with a small green **OS** chip raised to cap height. "Donor" is the hero; the chip marks the platform.

All SVGs have the lettering converted to outlines, so they need no font installed.

## Files

The application serves the two color logos from `public/brand` and the favicons from `public`, and sends AI apps the icon in `resources/images`. Everything else is in this folder.

| File | Use |
| --- | --- |
| `public/brand/donoros-logo.svg` | Primary logo on white or light backgrounds |
| `public/brand/donoros-logo-dark-bg.svg` | Logo on dark backgrounds (#0F1412 or similar) |
| `logo/donoros-logo-mono-black.svg` | One-color black: print, receipts, fax-quality output |
| `logo/donoros-logo-mono-white.svg` | One-color white on photos or brand green |
| `logo/png/` | PNG versions of the two color logos, 800 and 1600 px wide, transparent |
| `icon/donoros-icon.svg` | App icon: rounded dark tile, "D" + OS chip |
| `icon/donoros-icon-light.svg` | App icon on a light tile |
| `icon/donoros-avatar.svg` | Full-bleed square for GitHub, social profiles and other circle crops |
| `icon/png/` | Icon PNGs (512, 1024) and avatar PNGs (400, 1024) |
| `social/donoros-social-card.png` | The image a shared link shows: the logo on Mist, 1280 by 640 px. Its SVG is beside it |
| `public/favicon.svg` | Modern browsers (chip without lettering, for clarity at 16-32 px) |
| `public/favicon.ico` | Legacy browsers (16, 32, 48 px) |
| `public/apple-touch-icon.png` | iOS home screen (180 px) |
| `resources/images/donoros-icon-128.png` | The icon an AI app shows beside DonorOS (128 px, under 10 KB). The MCP server sends it inline |

## Colors

| Name | Hex | Use |
| --- | --- | --- |
| Ink | `#111111` | "Donor" on light backgrounds |
| Emerald | `#0E9A67` | OS chip on light backgrounds |
| Bright emerald | `#2BC48A` | OS chip on dark backgrounds |
| Obsidian | `#0F1412` | Dark backgrounds, app icon tile, chip lettering on dark |
| Mist | `#F6F7F5` | Light backgrounds, light icon tile |
| White | `#FFFFFF` | Chip lettering on light; "Donor" on dark |

These are the colors of the logo. The interface, the public pages, and the website share a palette of their own, on which the logo stands:

| Name | Hex | Use |
| --- | --- | --- |
| Paper | `#FAF9F7` | The page |
| Panel | `#FFFFFF` | Cards, tables, and fields |
| Rail | `#F4F2ED` | The navigation rail and quiet bands |
| Hairline | `#E4E1DA` | 1px borders and rules |
| Field edge | `#8A8478` | The border of a field, 3.7 to 1 on white |
| Ink | `#1C1B18` | Headings, figures, and body text |
| Soft ink | `#423F39` | Longer text |
| Muted ink | `#67625A` | Labels and secondary text, 5.7 to 1 on Paper |
| Deep Forest | `#1B4D3E` | Primary buttons, links, focus, and the active destination, 9.6 to 1 on white |
| Brick | `#9C3226` | Failed, voided, and what cannot be undone |

Emerald is 3.6 to 1 on white, which is too light for text. Keep it to the chip.

## Typography

- Logo face: **Bricolage Grotesque**, Bold (700), optical size 96, width 100. Open Font License, free on Google Fonts.
- Construction: tracking -0.03 em on "Donor". The chip is 0.38x the word size, padded 0.12 / 0.32 / 0.16 em (top / sides / bottom, in chip ems), corner radius 0.3 em, with a 0.4 chip-em gap after "Donor". Its top edge sits flush with the cap height of the "D", so "Donor" and the chip share one top line and the logo's bounding box is exactly the word's height.
- The logo face is for the logo. Do not set headings or text in it.
- Interface and body text: **IBM Plex Sans**. Codes, versions, and identifiers: **IBM Plex Mono**.
- Display headings, on the website and on the public pages: **Source Serif 4**, weight 500 to 600, tracking -0.02 em.
- All three are under the Open Font License and are served by the application, never from a font host.

## Usage

- **Clear space:** keep at least the height of the OS chip free on every side.
- **Minimum size:** 120 px wide on screen, 30 mm in print. Smaller than that, use the icon.
- **Don't:** recolor "Donor" green, change the font, move or resize the chip, add effects or outlines, or place the color logo on busy photos (use mono white instead).

## Icons

The icon is the "D" of the wordmark with the OS chip beside it. As in the wordmark, the top of the chip is level with the cap height of the "D". The avatar draws the same mark smaller, so that it survives a circle crop.

The favicon is drawn separately, on a 16-unit grid: a plain "D" whose straight edges land on whole pixels at 16, 32, and 48 px, and a chip without lettering.

## Social card

The social card is the primary logo at the center of a Mist field, twice as wide as it is tall. Some previews show only the square at its center, so the logo and its clear space stay inside that square. Use it wherever a link to DonorOS is given a picture.

## Drawing them again

`build-icons.py` draws every icon and favicon, and the social card, from `public/brand/donoros-logo-dark-bg.svg`. Its colors and layout are the constants at the top of the script. After a change to the wordmark or to those constants, run it from anywhere in the repository:

```sh
python3 docs/brand/build-icons.py
```

It writes the icons into `icon/`, the social card into `social/`, the favicons into `public`, and the AI connection icon into `resources/images`. Do not edit those files by hand. To confirm that they are what the script draws, without writing anything:

```sh
python3 docs/brand/build-icons.py --check
```

The script needs Python 3.9 or newer, `rsvg-convert` (librsvg), and `magick` (ImageMagick 7). The SVG files come out the same everywhere. The PNG and ICO files can differ under another version of either renderer.

## Using it in a web app

```html
<link rel="icon" href="/favicon.svg" type="image/svg+xml">
<link rel="icon" href="/favicon.ico" sizes="any">
<link rel="apple-touch-icon" href="/apple-touch-icon.png">
```

Copy the three favicon files to the site's public root. Use `donoros-logo.svg` in light-theme headers and `donoros-logo-dark-bg.svg` in dark-theme headers.

DonorOS does this itself: the panel links the favicons and takes both logos from `public/brand`.
