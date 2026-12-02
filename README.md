# hobby-projects
Little projects in Claude code

## Projects

The site lives at https://ai.micheldemeere.nl. `index.html` in the repo root is the home page listing the projects; the hosting pulls `main` with Plesk Git.


- [`visualizer/`](visualizer/) — **mDm@ Visualizer**, a feedback-loop music visualizer in one HTML file (WebGL2), that listens through your microphone.
- [`stream/`](stream/) — **Stream 1**, search and discover films and series on the streaming services you subscribe to: search with suggestions while you type, a filter per service and a kids filter, Ontdekken (popular or new, films or series, all or kids), and a page per title showing where to watch it. Service buttons open the title directly on the service where its id is known. Data comes from TMDB through `stream/api/`; the API key lives on the server, see the comment at the top of `stream/api/_tmdb.php`. Installable on a phone (web app manifest); choices are stored in the browser.
- [`prijsalerts/`](prijsalerts/) — **Prijsalerts**, Tweakers Pricewatch alerts on one page, with its own accounts: anyone can sign up and keep their own list (the first account is the owner and sets up the Telegram bot): per product the three cheapest shops, the distance to my own target price, and a price history that builds up from the first time the page looks. Add products mainly by searching the Pricewatch from the page (`prijsalerts/api/search.php`), or by pasting Pricewatch links, or take a whole alerts page over at once with the bookmarklet. The server fetches the public product pages through `prijsalerts/api/` (Tweakers has no API); the list and history are stored outside the website root, see the comment at the top of `prijsalerts/api/_tw.php`. Cards can be dragged into your own order; prices are refreshed every hour while the page is open, and the price history also takes in Tweakers' own history so it starts at the beginning. A Telegram bot of your own (set up from the page) sends a message when a lowest price drops. Schedule `prijsalerts/api/refresh.php` hourly in Plesk so prices, history and messages also keep going while the page is closed.
