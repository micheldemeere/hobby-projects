# hobby-projects
Little projects in Claude code

## Projects

The site lives at https://ai.micheldemeere.nl. `index.html` in the repo root is the home page listing the projects; the hosting pulls `main` with Plesk Git.


- [`visualizer/`](visualizer/) — **mDm@ Visualizer**, a feedback-loop music visualizer in one HTML file (WebGL2), that listens through your microphone.
- [`stream/`](stream/) — **Stream 1**, search and discover films and series on the streaming services you subscribe to: search with suggestions while you type, a filter per service and a kids filter, Ontdekken (popular or new, films or series, all or kids), and a page per title showing where to watch it. Service buttons open the title directly on the service where its id is known. Data comes from TMDB through `stream/api/`; the API key lives on the server, see the comment at the top of `stream/api/_tmdb.php`. Installable on a phone (web app manifest); choices are stored in the browser.
- [`prijsalerts/`](prijsalerts/) — **Prijsalerts**, all my Tweakers Pricewatch alerts on one page: per product the three cheapest shops, the distance to my own target price, and a price history that builds up from the first time the page looks. Add products by pasting Pricewatch links, or take the whole alerts page over at once with the bookmarklet on the page. The server fetches the public product pages through `prijsalerts/api/` (Tweakers has no API); the list and history are stored outside the website root, see the comment at the top of `prijsalerts/api/_tw.php`. Optionally schedule `prijsalerts/api/refresh.php` in Plesk so the history also grows on days the page isn't opened.
