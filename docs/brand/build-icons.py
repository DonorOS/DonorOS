#!/usr/bin/env python3
"""Draws the DonorOS icons, favicons, social card, and AI connection icon from the wordmark.

    python3 docs/brand/build-icons.py            write the files
    python3 docs/brand/build-icons.py --check    compare them with the repository, and write nothing

The "D", the chip, and the OS lettering are the wordmark's own outlines, read
from public/brand/donoros-logo-dark-bg.svg and placed with a transform. The
favicon is the exception. It is drawn on a 16-unit grid, so that every straight
edge lands on a whole pixel at 16, 32, and 48 pixels, and its chip carries no
lettering. The social card is the whole wordmark on a Mist field.

Needs Python 3.9 or newer, rsvg-convert (librsvg), and magick (ImageMagick 7).
The SVG files come out the same everywhere. The PNG and ICO files can differ
under another version of either renderer.
"""

from __future__ import annotations

import argparse
import filecmp
import os
import re
import shutil
import subprocess
import sys
import tempfile
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
WORDMARK = 'public/brand/donoros-logo-dark-bg.svg'

# The brand colors, as README.md lists them.
OBSIDIAN = '#0F1412'
MIST = '#F6F7F5'
INK = '#111111'
EMERALD = '#0E9A67'
BRIGHT_EMERALD = '#2BC48A'
WHITE = '#FFFFFF'

# The icon is laid out in a 100-unit square: the height of the "D", the margin
# left of it and right of the chip, and the gap between the two.
D_HEIGHT = 48.0
MARGIN = 13.0
GAP = 4.0
TILE_RADIUS = 22

# The avatar is cropped to a circle, so its mark is drawn smaller.
AVATAR_SCALE = 0.8

# The "D" in the wordmark's own units: its cap height and its two edges.
CAP_HEIGHT = 66.0
D_LEFT = 4.3
D_RIGHT = 59.1

# The social card is what a shared link shows. It is twice as wide as it is
# tall. Some previews show only the square at its center, so the wordmark and
# its clear space, the height of the chip on every side, are kept inside it.
CARD_WIDTH = 1280
CARD_HEIGHT = 640
CARD_WORDMARK_WIDTH = 480.0

ICON_PNG_SIZES = (512, 1024)
AVATAR_PNG_SIZES = (400, 1024)
FAVICON_SIZES = (16, 32, 48)
TOUCH_ICON_SIZE = 180

# AI clients show this beside the MCP server's name. The server sends it
# inline, and Claude takes a PNG of 64 to 128 pixels under 10 KB.
MCP_ICON_SIZE = 128
MCP_ICON = 'resources/images/donoros-icon-128.png'


def number(value: float) -> str:
    """A coordinate to four places, without trailing zeros."""
    return ('%.4f' % value).rstrip('0').rstrip('.')


def read_wordmark() -> tuple[str, str, tuple[float, ...], tuple[float, ...]]:
    """The outline of "Donor", the outline of the OS lettering, the chip, and the box the wordmark is drawn in."""
    svg = (ROOT / WORDMARK).read_text()
    paths = re.findall(r'<path d="([^"]+)"', svg)
    chip = re.search(r'<rect x="([\d.]+)" y="(-?[\d.]+)" width="([\d.]+)" height="([\d.]+)" rx="([\d.]+)"', svg)
    box = re.search(r'viewBox="(-?[\d.]+) (-?[\d.]+) ([\d.]+) ([\d.]+)"', svg)

    if len(paths) != 2 or chip is None or box is None:
        sys.exit(f'{WORDMARK} is not drawn as this script expects: one path of letters, one of chip lettering, and the chip.')

    letters, lettering = paths
    d = first_letter(letters)

    if not d.startswith('M11.0 0.0') or not d.endswith('Z'):
        sys.exit(f'The first letter in {WORDMARK} is not the "D" this script expects. Check D_LEFT, D_RIGHT, and CAP_HEIGHT against it.')

    return letters, lettering, tuple(float(value) for value in chip.groups()), tuple(float(value) for value in box.groups())


def first_letter(letters: str) -> str:
    """The "D". The path draws "Donor" one letter after another, a space between them."""
    return letters.split(' M')[0]


def mark(d_fill: str, chip_fill: str, lettering_fill: str) -> str:
    """The "D" with the chip to its right, the chip's top level with the cap height."""
    letters, lettering, (chip_x, chip_y, chip_width, chip_height, chip_radius), _ = read_wordmark()
    d = first_letter(letters)

    scale = D_HEIGHT / CAP_HEIGHT
    top = (100 - D_HEIGHT) / 2
    d_x = MARGIN - D_LEFT * scale
    d_right = MARGIN + (D_RIGHT - D_LEFT) * scale
    chip_scale = (100 - MARGIN - GAP - d_right) / chip_width

    return (
        f'<path transform="translate({number(d_x)} {number(top + D_HEIGHT)}) scale({number(scale)})" d="{d}" fill="{d_fill}"/>'
        f'<g transform="translate({number(d_right + GAP - chip_x * chip_scale)} {number(top - chip_y * chip_scale)}) scale({number(chip_scale)})">'
        f'<rect x="{number(chip_x)}" y="{number(chip_y)}" width="{number(chip_width)}" height="{number(chip_height)}" rx="{number(chip_radius)}" fill="{chip_fill}"/>'
        f'<path d="{lettering}" fill="{lettering_fill}"/></g>'
    )


def icon(tile: str, radius: int, inner: str, scale: float = 1.0) -> str:
    """A square tile with the mark on it."""
    offset = number(50 - 50 * scale)
    body = inner if scale == 1.0 else f'<g transform="translate({offset} {offset}) scale({number(scale)})">{inner}</g>'
    corner = f' rx="{radius}"' if radius else ''

    return (
        '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 100 100" width="512" height="512" role="img" aria-label="DonorOS">'
        f'<rect width="100" height="100"{corner} fill="{tile}"/>{body}</svg>\n'
    )


def favicon() -> str:
    """The favicon: a plain "D" with strokes two units wide, and a chip without lettering."""
    return (
        '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 16 16" width="512" height="512" role="img" aria-label="DonorOS">'
        f'<rect width="16" height="16" rx="3.5" fill="{OBSIDIAN}"/>'
        f'<path fill-rule="evenodd" d="M2 3H5A4 5 0 0 1 5 13H2ZM4 5V11H5A2 3 0 0 0 5 5Z" fill="{WHITE}"/>'
        f'<rect x="10" y="3" width="4" height="3" rx="1" fill="{BRIGHT_EMERALD}"/></svg>\n'
    )


def card() -> str:
    """The social card: the whole wordmark, in its colors for light surfaces, at the center of a Mist field."""
    letters, lettering, (chip_x, chip_y, chip_width, chip_height, chip_radius), (left, top, width, height) = read_wordmark()

    scale = CARD_WORDMARK_WIDTH / width
    x = (CARD_WIDTH - CARD_WORDMARK_WIDTH) / 2 - left * scale
    y = (CARD_HEIGHT - height * scale) / 2 - top * scale

    return (
        f'<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 {CARD_WIDTH} {CARD_HEIGHT}" width="{CARD_WIDTH}" height="{CARD_HEIGHT}" role="img" aria-label="DonorOS">'
        f'<rect width="{CARD_WIDTH}" height="{CARD_HEIGHT}" fill="{MIST}"/>'
        f'<g transform="translate({number(x)} {number(y)}) scale({number(scale)})">'
        f'<path d="{letters}" fill="{INK}"/>'
        f'<rect x="{number(chip_x)}" y="{number(chip_y)}" width="{number(chip_width)}" height="{number(chip_height)}" rx="{number(chip_radius)}" fill="{EMERALD}"/>'
        f'<path d="{lettering}" fill="{WHITE}"/></g></svg>\n'
    )


def render(svg: Path, width: int, png: Path, height: int | None = None) -> None:
    """Renders an SVG as a PNG, square unless a height is given."""
    png.parent.mkdir(parents=True, exist_ok=True)
    subprocess.run(['rsvg-convert', '-w', str(width), '-h', str(height or width), str(svg), '-o', str(png)], check=True)


def build(out: Path) -> list[str]:
    """Draws every file under `out`, at its path in the repository, and returns those paths."""
    on_dark = mark(d_fill=WHITE, chip_fill=BRIGHT_EMERALD, lettering_fill=OBSIDIAN)
    on_light = mark(d_fill=INK, chip_fill=EMERALD, lettering_fill=WHITE)

    drawings = {
        'docs/brand/icon/donoros-icon.svg': icon(OBSIDIAN, TILE_RADIUS, on_dark),
        'docs/brand/icon/donoros-icon-light.svg': icon(MIST, TILE_RADIUS, on_light),
        'docs/brand/icon/donoros-avatar.svg': icon(OBSIDIAN, 0, on_dark, AVATAR_SCALE),
        'docs/brand/social/donoros-social-card.svg': card(),
        'public/favicon.svg': favicon(),
    }

    for path, drawing in drawings.items():
        (out / path).parent.mkdir(parents=True, exist_ok=True)
        (out / path).write_text(drawing)

    files = list(drawings)

    for name, sizes in (('icon', ICON_PNG_SIZES), ('avatar', AVATAR_PNG_SIZES)):
        for size in sizes:
            files.append(f'docs/brand/icon/png/donoros-{name}-{size}.png')
            render(out / f'docs/brand/icon/donoros-{name}.svg', size, out / files[-1])

    files.append('docs/brand/social/donoros-social-card.png')
    render(out / 'docs/brand/social/donoros-social-card.svg', CARD_WIDTH, out / files[-1], CARD_HEIGHT)

    files.append(MCP_ICON)
    render(out / 'docs/brand/icon/donoros-icon.svg', MCP_ICON_SIZE, out / files[-1])

    # A home screen rounds the corners itself, so its icon fills the square.
    scratch = out / 'scratch'
    scratch.mkdir()
    (scratch / 'touch.svg').write_text(icon(OBSIDIAN, 0, on_dark))
    render(scratch / 'touch.svg', TOUCH_ICON_SIZE, out / 'public/apple-touch-icon.png')
    files.append('public/apple-touch-icon.png')

    frames = [scratch / f'favicon-{size}.png' for size in FAVICON_SIZES]
    for size, frame in zip(FAVICON_SIZES, frames):
        render(out / 'public/favicon.svg', size, frame)
    subprocess.run(['magick', *map(str, frames), str(out / 'public/favicon.ico')], check=True)
    files.append('public/favicon.ico')

    return files


def main() -> int:
    parser = argparse.ArgumentParser(description='Draws the DonorOS icons, favicons, and social card from the wordmark.')
    parser.add_argument('--check', action='store_true', help='compare the files in the repository with what this script draws, and write nothing')
    arguments = parser.parse_args()

    for tool in ('rsvg-convert', 'magick'):
        if shutil.which(tool) is None:
            sys.exit(f'{tool} is not installed. This script needs rsvg-convert (librsvg) and magick (ImageMagick 7).')

    with tempfile.TemporaryDirectory() as directory:
        out = Path(directory)
        files = build(out)

        if arguments.check:
            changed = [path for path in files if not (ROOT / path).is_file() or not filecmp.cmp(out / path, ROOT / path, shallow=False)]
            for path in changed:
                print(f'differs: {path}')
            print(f'{len(files) - len(changed)} of {len(files)} files match.')

            return 1 if changed else 0

        for path in files:
            target = ROOT / path
            target.parent.mkdir(parents=True, exist_ok=True)
            staged = target.with_name(target.name + '.new')
            shutil.copyfile(out / path, staged)
            os.replace(staged, target)
            print(f'wrote {path}')

    return 0


if __name__ == '__main__':
    sys.exit(main())
