# mDm@ Visualizer

A feedback-loop music visualizer in one HTML file (WebGL2), live at https://ai.micheldemeere.nl/visualizer/.

It listens through the microphone: the page asks for access as soon as it opens. Browsers keep audio paused until the first click or key press, so the page says "Click anywhere to start" until then.

## Controls

- **Click** anywhere on the picture: next visualization
- `Space` / `→` next, `B` / `←` previous, `A` auto-cycle, `C` calm mode, `F` fullscreen, `H` hide controls
- **Microphone menu** (first item in the bar): starts on *System default* and follows it when you plug in a headset. Pick another microphone, or a loopback device such as BlackHole or VB-Cable to visualize your computer's own sound. The choice is remembered in this browser.

## Run locally

```sh
python3 -m http.server 8000   # from the repo root
# open http://127.0.0.1:8000/visualizer/
```
