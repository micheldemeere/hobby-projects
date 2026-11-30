# hobby-projects
Little projects in Claude code

## Projects

The site lives at https://ai.micheldemeere.nl. `index.html` in the repo root is the home page listing the projects; the hosting pulls `main` with Plesk Git.


- [`visualizer/`](visualizer/) — **mDm@ Visualizer**, a feedback-loop music visualizer in one HTML file (WebGL2), that listens through your microphone.
- [`stream/`](stream/) — **Stream 1**, a home screen for the streaming services you subscribe to: search a title (with suggestions while you type, a filter per service and a kids filter) or browse what is popular and new on your services, with a page per title showing where to watch it (via TMDB, through `stream/api/`; the API key lives on the server, see the comment at the top of `stream/api/_tmdb.php`), big tiles to open each one, a single watchlist, and a login checklist that links to each service's own sign-in page. Tiles use each service's colours and, where available, its logo. Installable on a phone (web app manifest); choices are stored in the browser.
