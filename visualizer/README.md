# mDm@ Visualizer

A feedback-loop music visualizer in one HTML file (WebGL2), live at https://ai.micheldemeere.nl/visualizer/.

## Audio sources

- **Spotify player**: press *Spotify player* (or `S`), log in with your Spotify account, and play music. The page becomes a Spotify Connect device called "mDm@ Visualizer", so you can also pick it from the Spotify app. Press *Visualize*, choose *This tab* and keep tab audio on. Needs Spotify Premium and Chrome or Edge.
- **Microphone**: press *Mic* and allow access. Pick another input (e.g. BlackHole or VB-Cable for system audio) from the dropdown.

## Spotify setup (one time)

1. Create an app at https://developer.spotify.com/dashboard and select **Web API** and **Web Playback SDK**.
2. Add the redirect URI `https://ai.micheldemeere.nl/visualizer/` (exactly, with the trailing slash). For local testing add `http://127.0.0.1:8000/visualizer/`.
3. Under **User Management**, add the Spotify accounts that may log in (apps in development mode only allow listed users).
4. Put the app's **Client ID** in `SPOTIFY_CLIENT_ID` in `index.html`. The Client ID is public; no client secret is used (OAuth with PKCE).

## Run locally

```sh
python3 -m http.server 8000   # from the repo root
# open http://127.0.0.1:8000/visualizer/
```
