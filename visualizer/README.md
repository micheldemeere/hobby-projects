# mDm@ Visualizer

A feedback-loop music visualizer in one HTML file (WebGL2), live at https://ai.micheldemeere.nl/visualizer/.

It listens through the microphone. If you allowed it before, it starts right away; otherwise a **Turn on microphone** button asks first, so the browser's question comes when you expect it (asking on page load gets the question dismissed, and after a few dismissals browsers block it). If the microphone is blocked, the page shows the steps to allow it for your browser (Chrome, Edge, Safari or Firefox, plus the macOS privacy setting) and a **Try again** button.

## How it picks the visuals

- **Smooth morphing**: every few beats the picture starts melting into the next visualization, taking about four beats to do it, so it never stands still. Warp, line style, symmetry and colour all crossfade.
- **Mood**: over the last ~8 seconds the page measures beats per second, loudness and bass/treble balance, and reads the music as *chill*, *groove* or *intense* (shown in the control bar). Each mood has its own set: chill gets slow liquid shapes, groove gets spirals and mandalas, intense gets the 3D worlds (Tube, Hyperspace, Cube Field, Grid World).
- **Vocals** (Psychedelic style only; in Op Art and Milkdrop all the sound drives the picture together) take the foreground on their own layer over the music: a *voice wave* across the middle, five glowing, layered waves that swell with the loudness of the voice, ripple tighter and change colour with its pitch, with the real band-passed voice waveform as a sharp white line through them. A faint melody trace follows the sung pitch. While someone sings, the music steps back, most of all in a band behind the voice. Detection uses harmonic peakiness in 250–3500 Hz plus a harmonic-product pitch estimate above the kick drum; the *vocals* tag shows when it's sure.
- **Screen-filling music**: a slow plasma colour field feeds the feedback loop so the music always fills the screen, pulsing with the bass.

## Three styles

When the music turns quiet (compared with how loud it has been lately) every style slows right down, and when it stops the picture glides to a standstill (and wakes up as soon as sound returns).

Pick one with the three style buttons at the top (Psychedelic, Op Art, Milkdrop) or cycle with the `O` key; the choice is remembered. A link can also pick it: `visualizer/#psychedelic`, `visualizer/#op` or `visualizer/#milkdrop`.

- **Psychedelic**: the feedback-loop visuals below.
- **Op Art**: chromatic kaleidoscope stars in the spirit of “chromatic infinity” op art: nested star outlines of bold grey-white lines on black, flowing endlessly into the centre, each line edged with rainbow fringes that grow toward the edges, and a second star layer whose interference sweeps moiré across the picture. Variants: Chromatic Star, Bloom, Hex Star, Moire Star, Diamond, Twist, Exhale (flows outward) and Petal Flow; black-and-white Spike Rings, Spike Burst, Twin Rings and Spike Diamond (rings torn into jagged teeth that grow with the bass); Zigzag Spiral; chromatic Kaleido Tiles (white flowers on a honeycomb), Lace and Ray Burst; black-and-white Geo Kaleido and Geo Stencil (paper-cut stars, diamonds, rings and petals linked into one kaleidoscopic stencil); and Glow Tunnel (oval jagged rings glowing white, orange and green). Plus 30 black-and-white **emitter tunnels** that pour figures out of the centre: hexagons, stars, flowers, gears, spikes, lobes, crosses, waves, zigzag stars and polygons, as filled bands, thin or double lines or a checkerboard, some spiralling, some flowing inward, some morphing into a different figure with every ring, some folded into fractals (Hex Tunnel, Star Gate, Flower Well, Gear Drive, Spike Bloom, Lobe Vortex, Tri Cross, Wave Rings, Zigzag Star, Penta Dive, Tri Tunnel, Octa Gate, Fractal Star/Flower/Hex, Alternating, Morph Gate, Outward Bloom, Pulse Star, Spiral Hex/Star, Inverse Lobe, Checker Star, Gear Fractal, Spike Tunnel, Double Hex, Heptagram, Petal Storm, Mixed Gate, Deep Fractal). Every beat switches their mirror symmetry (for example 6 → 12 → 3), so the kaleidoscope keeps changing shape. The stars slowly breathe between sharp and round. The speed follows the music: its tempo sets the pace, every beat pushes the patterns forward, and a heavy bass adds more; the beat also widens the colour fringes. An Op Art scene plays for about a minute and a half, or moves on earlier when the music changes (it comes back after a pause, a drop hits, it breaks down, or the mood flips). The next one blends in over about 30 seconds (also on a click or key): mostly it comes in through soft rings flowing out of the centre, like the two-speed splits (circles, or the figures of both scenes), each ring swelling until they meet; only now and then the two interleave through a pattern of shapes, so both are visible together for most of the blend (the motion keeps its speed, only the change is slow). The new scene is born deep in the centre of the tunnel and grows outward, then for most of that minute both share the screen (the new one inside, the old one around it, or interleaved), and finally the new one takes over. The transition shape varies: a star, diamond, flower, circle or rings from the centre; the new scene's own white figures reaching out into the old one; the old scene's figures dissolving last; circles or diamonds opening everywhere on a grid that flows out of the centre; or spiral arms. Within a scene the optics keep changing: every 8 beats (or every few seconds without a beat) the tunnel may twist into a spiral, pack its rings tighter or looser, fold in extra fractal layers, flip black and white, run a music-driven distortion (bass ripples running out of the tunnel, the middle swirling with the mids, treble shimmer, the tunnel wobbling into a flower, rings jolting round on the beat), and now and then the picture splits in two: a small core keeps racing (and swells on every beat) while everything around it suddenly runs much slower (or even backwards), the two flowing softly into each other; sometimes there are several fast and slow rings in a row, and sometimes their borders take the scene's own figure instead of circles, until the core widens past the edges and it's one picture again; the middle is a tiny black hole in the scene's own figure (a hexagon, star, flower…) that is always pure black (even when the picture flips), rests at about 1 pixel and pops to about 8 pixels across on every beat and every sudden hit, never more than 16, while the inner ~16 pixels punch in; the fast core of a split is only 6–20 pixels. Every beat also gives the tunnel a spin that dies away, strongest in the middle; the direction flips every 16 beats. Now and then the middle sets off on a slow ~40-second trip and always comes back to the centre. Everything flows from the centre: the fractal folds keep the centre in place, and the flat Kaleido Tiles tiling is left out of the deck. All scenes are dealt like a shuffled deck (each once before any repeats), and about half of them are folded into a fractal: the angle is mirrored, pushed off-axis and turned one to three times, scaled with the distance from the centre so the tunnel stays centred. 
- **Milkdrop**: real Milkdrop presets, played by [Butterchurn](https://github.com/jberg/butterchurn) (an MIT-licensed WebGL port of Milkdrop) with its preset pack, loaded from jsDelivr the first time you pick this style. Presets blend into each other on the beat in a shuffled order; a click jumps to the next one. 

## Effects

- Warps: Tunnel, Spiral, Ripple, Petals, Vortex, Exhale, Fractal, Wormhole, Liquid, Mandala, Shatter, Hypno, Dive
- Line styles: Scope, Halo, Lissajous, Spectrum, Starburst, Helix, Comet, Rings, Spirograph, Bloom, Fireflies, Mesh, and 3D: Tube, Grid World, Cube Field, Hyperspace, Knot
- Symmetry: Mirror, Quad, Hex, Octo, Dodeca, Swing
- Colour: Rainbow, Thermal, Acid, Neon
- Pixel effects over the whole picture: Mosaic (blocks that grow on the beat), LED (a wall of dots), 8-bit (few colours, dithered), Glitch (rows of blocks jumping sideways on the beat)
- Pixel line styles: Pixel Rain, Sprites (random mirrored pixel creatures hopping on the beat), Pixel Burst, Blocks EQ

## Controls

- **← Home** (top left) goes back to the home page
- **Top bar**: Home, the three styles and Fullscreen. **More ▾** holds the microphone choice, next preset, auto-cycle, calm mode, the mood/vocals status and the keyboard shortcuts.
- `O` cycles Psychedelic → Op Art → Milkdrop

- **Click** anywhere on the picture: next visualization
- `Space` / `→` next, `B` / `←` previous, `A` auto-cycle, `C` calm mode, `F` fullscreen, `H` hide controls
- **Microphone menu** (first item in the bar): starts on *Automatic*, which follows the system default (for example when you plug in a headset) but skips an iPhone that macOS Continuity made the default when the Mac has its own microphone. Pick another microphone, or a loopback device such as BlackHole or VB-Cable to visualize your computer's own sound. The choice is remembered in this browser.

## Run locally

```sh
python3 -m http.server 8000   # from the repo root
# open http://127.0.0.1:8000/visualizer/
```
