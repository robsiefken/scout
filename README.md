# Scout

A WordPress chatbot that reads the pages you choose in real time through free web-scraping MCP servers, then answers visitor questions from them. Version 1.2.23.

## What it does

Scout adds a chat widget to the site. When a visitor asks a question, the plugin calls web-scraping MCP servers for every enabled URL, reads the live page text, and answers from that text with links to the source pages.

Six free services work without a key: Firecrawl, Geonode, You.com, Jina AI Reader, Exa and Keenable Fetch. By default Scout rotates through all six: each page read goes to the next service, and the starting service moves on with every question. This adds up the free limits of all six services. If a service fails or is at its limit, the page is tried on the next service. You can also pick one service only.

## Features

- Floating chat button on all public pages, or place the chat in a page with the shortcode `[scraper_chat]`. The chat widget has a liquid glass look: the panel, message bubbles, input bar, send button and launcher are frosted glass with blur and rounded corners. The look is inside the widget's shadow root, so it does not change with the site theme. The glass colours stay readable also when the browser does not paint background blur.
- Keywords per URL: each page in the list can have keywords (words or short phrases, separated by commas). Pages without keywords are always read. If the question contains a keyword from one or more pages, the chatbot reads those pages too. If the question contains no keyword, it reads all enabled pages. Keywords match whole words, and also a plural with "s" or "es" ("team" matches "teams").
- Exa search (optional): with an Exa API key and the setting on, Scout asks Exa for the top pages about the question on this site, reads those pages live, and answers from them. If Exa finds no pages or the search fails, Scout reads the enabled page list as before.
- Google search fallback (optional): with the setting on and a Serper API key, Scout runs a Google search for the question when no passage on the pages matches it, reads the top 3 Google results live and answers from them. The answer says that it comes from the web, with links to the web pages. Google's own Custom Search JSON API is closed to new customers, so Scout uses Serper, which returns Google results.
- Linked pages: the chatbot also reads links on the same site that it finds on each enabled page. It picks the links whose link text matches the question best: best match first, up to 3 linked pages from each enabled page and up to 6 in total for one question. Links that do not match the question are not read. Links on a linked page are not followed.
- Settings page (Settings > Scout): page list with on/off switches, labels and keywords, scraping service choice (rotate all free services, or one of the five), optional API key for a single service, max pages per question, Exa search on/off and Exa API key, Google search fallback on/off and Serper API key, chat title, welcome message.
- Test box on the settings page. When Firecrawl is the chosen service, it tells the admin when Firecrawl has no API key, or when Firecrawl does not accept the API key.
- "Was this helpful?" thumbs up / thumbs down on every answer, with a report page (Settings > Chat Feedback).
- Updates from this repository after the first install.

## Install

The plugin files are at the top of this repository.

- New site: upload the release ZIP under Plugins > Add New > Upload Plugin. It installs in the folder `live-scraper-chatbot`. Or download the ZIP from GitHub (Code > Download ZIP); it installs in the folder `scout-main`.
- Existing site: upload either ZIP under Plugins > Add New > Upload Plugin and click "Replace current with uploaded".

Then activate Scout and add your page URLs under Settings > Scout.

## Download

- Release ZIP (folder `live-scraper-chatbot`, ready to upload): [scout.zip](https://github.com/robsiefken/scout/releases/latest/download/scout.zip)
- All releases: https://github.com/robsiefken/scout/releases

The release tag and title match the plugin version. For example, Scout 1.2.13 is the release with tag `v1.2.13` and title "Scout 1.2.13".

## Free Firecrawl API key

Firecrawl works without a key. A free Firecrawl API key gives a higher limit. The key is used only when you pick Firecrawl as the scraping service. Rotation mode (the default) does not use the key.

1. Go to https://www.firecrawl.dev/ and make a free account (or log in).
2. Open https://www.firecrawl.dev/app/api-keys and create a new API key.
3. Copy the key. It starts with `fc-`.
4. In WordPress go to Settings > Scout.
5. Set Scraping service to "Firecrawl (no key needed)".
6. Paste the key in the "API key (optional)" field.
7. Click "Save Settings".
8. Optional: use the test box at the bottom of the page to check the key.

## Updates

The plugin checks `readme.txt` on the `main` branch for a higher `Stable tag`. When there is one, WordPress shows the update on the Plugins and Updates pages. The Update Now button downloads the repository ZIP and replaces the plugin folder in place. Updates and ZIP uploads keep the folder the plugin is installed in (`live-scraper-chatbot` or `scout-main`), so no second copy is added.

To release an update: change `Version` in `live-scraper-chatbot.php`, `LSC_VERSION` and `Stable tag` in `readme.txt`, then commit to `main`. The update is offered on the next WordPress update check, or right away when you click "Check again" on Dashboard > Updates. On each push to `main`, the `Release ZIP` workflow builds `scout.zip` and creates or updates the release for the version in `readme.txt`: tag `v<version>` and title `Scout <version>`.

## REST endpoints

- `POST /wp-json/live-scraper-chat/v1/ask` with body `{"question": "..."}`
- `POST /wp-json/live-scraper-chat/v1/feedback` with body `{"token": "...", "helpful": 1 or 0}`

## Layout

- `live-scraper-chatbot.php`: plugin bootstrap.
- `includes/`: settings (service presets), MCP client, search (Exa, Google fallback through Serper), scraper (rotation and fallback), answer builder, feedback, REST routes, front-end loader, GitHub updates.
- `assets/`: widget JS/CSS and admin JS/CSS.
- `uninstall.php`: removes options, the feedback table and cached pages on delete.
- `readme.txt`: WordPress plugin readme.
- `.github/workflows/release-zip.yml`: builds `scout.zip` and publishes it on the release for the plugin version (tag `v<version>`, title `Scout <version>`).

## License

GPL-2.0-or-later
