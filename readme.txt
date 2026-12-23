=== Scout ===
Contributors: swedishinstitute
Tags: chatbot, mcp, scraper, chat
Requires at least: 6.0
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.2.18
License: GPL-2.0-or-later

A chatbot that reads the pages you choose in real time through a free web-scraping MCP server and answers visitor questions from them.

== Description ==

Scout adds a chat widget to the site. When a visitor asks a question, the plugin calls a free web-scraping MCP server (a cloud tool that runs a real browser) for every enabled URL, reads the live page text, and answers from that text with links to the source pages. The plugin also reads links on the same site that it finds on each enabled page. It picks the links whose link text matches the question best: up to 3 linked pages from each enabled page, and up to 6 linked pages in total for one question. Links that do not match the question are not read.

Each page can also have keywords (words or short phrases, separated by commas). If the question contains a keyword from one or more pages, the plugin reads only those pages. If the question contains no keyword, it reads all enabled pages. A page without keywords is not read when another page has a matching keyword.

Five free services work without a key: Firecrawl, Geonode, You.com, Jina AI Reader and Exa. By default the plugin rotates through them: each page read goes to the next service, and the starting service moves on with every question. This adds up the free limits of all five services. If a service fails or is at its limit, the page is tried on the next service. You can also pick one service only.

Settings (Settings > Scout):

* Pages the chatbot can search: add, remove, edit or turn off URLs, and give each page optional keywords.
* Web-scraping MCP server: rotate all free services (default), or pick one: Firecrawl, Geonode, You.com, Jina AI Reader or Exa. All of them work without a key. An optional free API key works with a single service and gives a higher limit. Rotation mode does not use the key.
* Chat widget: title and button label, welcome message, and on/off for the floating button.
* Test the chatbot: ask a test question from the settings page.

Feedback (Settings > Chat Feedback): every chat answer has a "Was this helpful?" thumbs up / thumbs down. Votes show which questions failed and which source pages need better content.

Shortcode: [scraper_chat] places the chat inside a page.

REST endpoints:
* POST /wp-json/live-scraper-chat/v1/ask with body {"question": "..."}
* POST /wp-json/live-scraper-chat/v1/feedback with body {"token": "...", "helpful": 1 or 0}

== Installation ==

1. Upload the ZIP under Plugins > Add New > Upload Plugin (or copy the plugin folder to /wp-content/plugins/).
   Ready-made release ZIP (folder live-scraper-chatbot): https://github.com/robsiefken/scout/releases/latest/download/scout.zip
   The release tag and title match the plugin version. For example, Scout 1.2.13 is the release with tag v1.2.13 and title "Scout 1.2.13".
   A ZIP downloaded from GitHub (Code > Download ZIP) works too. On a new site it installs with the folder name scout-main.
2. Activate the plugin.
3. Go to Settings > Scout and add your URLs.

== Free Firecrawl API key ==

Firecrawl works without a key. A free Firecrawl API key gives a higher limit. The key is used only when you pick Firecrawl as the scraping service. Rotation mode (the default) does not use the key.

1. Go to https://www.firecrawl.dev/ and make a free account (or log in).
2. Open https://www.firecrawl.dev/app/api-keys and create a new API key.
3. Copy the key. It starts with fc-.
4. In WordPress go to Settings > Scout.
5. Set Scraping service to "Firecrawl (no key needed)".
6. Paste the key in the "API key (optional)" field.
7. Click "Save Settings".
8. Optional: use the test box at the bottom of the page to check the key.

== Updates ==

After the first install, WordPress checks the GitHub repository (https://github.com/robsiefken/scout) for a higher Stable tag in this readme.txt on the main branch. When there is one, the update shows on the Plugins and Updates pages, and the normal Update Now button installs it. The plugin files are at the top of the repository. A ZIP downloaded from GitHub (Code > Download ZIP) also installs as an update of the existing plugin. Updates and ZIP uploads keep the folder the plugin is installed in, so no second copy is added.

Each push to main also builds scout.zip and puts it on the release for the version in this readme.txt: tag v<version> and title "Scout <version>".

== Changelog ==

= 1.2.18 =
* New: keywords for each URL. Each page in the list can have keywords (words or short phrases, separated by commas). If the question contains a keyword from one or more pages, the chatbot reads only those pages. If the question contains no keyword, it reads all enabled pages. A page without keywords is not read when another page has a matching keyword. Keywords match whole words, and also a plural with "s" or "es" ("team" matches "teams").

= 1.2.17 =
* Chat widget: the liquid glass colours now keep text readable in browsers that do not paint background blur (for example Firefox with software rendering). Panels and bubbles are more opaque, the blue launcher, header, send button and user bubbles are darker, and the close button has a dark glass circle.

= 1.2.16 =
* Chat widget: new liquid glass look. The panel, message bubbles, input bar, send button and launcher are now frosted glass with blur, rounded corners and soft highlights, to match the site.

= 1.2.15 =
* Linked pages: the chatbot now picks which links to read by matching the link text to the question. The best matches come first, up to 3 linked pages from each enabled page and 6 in total for one question. Links that do not match the question are not read. It no longer reads the first three links on each page.

= 1.2.14 =
* The Test the chatbot box now tells the admin when Firecrawl has no API key, or when Firecrawl does not accept the API key. This shows why a saved copy was used.

= 1.2.13 =
* New: five free scraping services without a key: Firecrawl, Geonode, You.com, Jina AI Reader and Exa.
* New: rotation mode (now the default). Each page read goes to the next service, and the starting service moves on with every question, so the free limits of all services add up. A failed read is tried on the next service.
* New single-service choices: You.com, Jina AI Reader and Exa.

= 1.2.12 =
* The plugin files are at the top of the repository again, so a ZIP downloaded from GitHub (Code > Download ZIP) also works on a new site where Scout is not installed yet. Updates and ZIP uploads keep the folder the plugin is installed in.

= 1.2.11 =
* The chatbot also reads links on the same site that it finds on each enabled page. It reads up to 3 linked pages from each enabled page and 6 linked pages in total for one question.

= 1.2.10 =
* The plugin files live in the live-scraper-chatbot folder of the repository. A ZIP downloaded from GitHub now installs as an update of the existing plugin.

= 1.2.9 =
* Fix: the update check skips the GitHub content cache, so a new version shows on the first check after a push.

= 1.2.7 =
* Fix: the update entry is now an object, so WordPress shows the new version and installs the update.

= 1.2.6 =
* Test release: confirms the automatic update from GitHub.

= 1.2.5 =
* Updates now come from the GitHub repository.
