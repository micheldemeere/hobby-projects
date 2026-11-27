# Phosphor Drift

A feedback-loop music visualizer in one HTML file (WebGL2).

## Run it

Serve the folder so the browser treats it as a secure page (needed for mic and tab capture in some browsers):

```sh
cd visualizer && python3 -m http.server 8000
# open http://localhost:8000
```

## Audio sources

- **Demo beat**: a generated techno loop, no input needed.
- **Spotify / any tab** (Chrome, Edge): open the Spotify web player in another tab, press *Capture Spotify tab*, pick that tab and switch on *Share tab audio*.
- **Spotify desktop app**: route system audio into a virtual input (BlackHole on macOS, VB-Cable or "Stereo Mix" on Windows), press *Mic*, then choose that device in the input picker.
- **Microphone**: press *Mic* and allow access.
- **File**: *Load track* or drag an audio file onto the page.

Spotify's Web API can't provide the audio itself (playback is DRM-protected and the audio-analysis endpoints are closed to new apps), so capturing the tab's sound is the way in.
