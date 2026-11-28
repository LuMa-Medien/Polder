#!/usr/bin/env python3
"""Erzeugt alle Symbole der Desktop-App aus web/favicon.svg (App-Icon „Zeitring“).

    python3 client/desktop/build/make-icons.py

Ergebnis (wird eingecheckt, damit der Build kein Python braucht):
  build/appicon.png            1024x1024 (macOS/Wails, mit Rand wie bei macOS-Symbolen)
  build/windows/icon.ico       16/24/32/48/64/128/256 (PNG-komprimiert)
  assets/tray/<zustand>.ico    16/32 mit Statuspunkt (ok, busy, warn, error, offline)
  assets/logo.png              256x256 (Fenstersymbol)
  frontend/img/logo.svg        Kopie des Logos für die Oberfläche

Benötigt rsvg-convert (librsvg2-bin) oder cairosvg.
"""
import io
import shutil
import struct
import subprocess
import sys
from pathlib import Path

HERE = Path(__file__).resolve().parent
DESKTOP = HERE.parent
REPO = DESKTOP.parent.parent
SVG = REPO / "web" / "favicon.svg"

# Statusfarben wie in der Oberfläche (web/css/app.css: --ok, --warn, --danger, --control)
DOTS = {
    "ok": "#2e9d4f",
    "busy": "#0381fe",
    "warn": "#f29900",
    "error": "#e5353b",
    "offline": "#8a8a8a",
}


def render(svg_text: str, size: int) -> bytes:
    """SVG → PNG (RGBA) in der gewünschten Größe."""
    if shutil.which("rsvg-convert"):
        return subprocess.run(
            ["rsvg-convert", "-w", str(size), "-h", str(size), "-f", "png"],
            input=svg_text.encode(), check=True, capture_output=True,
        ).stdout
    try:
        import cairosvg  # type: ignore
    except ImportError:
        sys.exit("rsvg-convert oder cairosvg wird benötigt")
    return cairosvg.svg2png(bytestring=svg_text.encode(), output_width=size, output_height=size)


def padded(svg_text: str, pad: float) -> str:
    """Logo mit transparentem Rand (Anteil `pad` je Seite) – viewBox vergrößern."""
    # viewBox="18 18 72 72" → um pad*72 je Seite erweitern
    extra = 72 * pad
    return svg_text.replace('viewBox="18 18 72 72"', f'viewBox="{18 - extra} {18 - extra} {72 + 2 * extra} {72 + 2 * extra}"')


def with_dot(svg_text: str, color: str) -> str:
    """Statuspunkt unten rechts mit weißem Ring (bleibt auch bei 16 px erkennbar)."""
    dot = (
        f'<circle cx="77" cy="77" r="15" fill="#ffffff"/>'
        f'<circle cx="77" cy="77" r="11.5" fill="{color}"/>'
    )
    return svg_text.replace("</svg>", dot + "</svg>")


def ico(images: dict[int, bytes]) -> bytes:
    """ICO-Datei mit PNG-Bildern (ab Windows Vista überall lesbar)."""
    sizes = sorted(images)
    head = struct.pack("<HHH", 0, 1, len(sizes))
    offset = 6 + 16 * len(sizes)
    entries, data = b"", b""
    for s in sizes:
        png = images[s]
        entries += struct.pack("<BBBBHHII", s % 256, s % 256, 0, 0, 1, 32, len(png), offset)
        data += png
        offset += len(png)
    return head + entries + data


def main() -> None:
    svg = SVG.read_text(encoding="utf-8")

    (DESKTOP / "frontend" / "img").mkdir(parents=True, exist_ok=True)
    shutil.copyfile(SVG, DESKTOP / "frontend" / "img" / "logo.svg")

    (DESKTOP / "build" / "windows").mkdir(parents=True, exist_ok=True)
    (DESKTOP / "assets" / "tray").mkdir(parents=True, exist_ok=True)

    # macOS/Wails-Symbol mit Rand (Apple-Raster: Symbol füllt ~80 %)
    (DESKTOP / "build" / "appicon.png").write_bytes(render(padded(svg, 0.1), 1024))
    (DESKTOP / "assets" / "logo.png").write_bytes(render(svg, 256))

    # Windows-Programmsymbol
    win = {s: render(svg, s) for s in (16, 24, 32, 48, 64, 128, 256)}
    (DESKTOP / "build" / "windows" / "icon.ico").write_bytes(ico(win))

    # Infobereich: je Zustand ein Symbol
    for name, color in DOTS.items():
        s = with_dot(svg, color)
        (DESKTOP / "assets" / "tray" / f"{name}.ico").write_bytes(ico({sz: render(s, sz) for sz in (16, 20, 24, 32, 48)}))

    print("Symbole erzeugt in", DESKTOP)


if __name__ == "__main__":
    main()
