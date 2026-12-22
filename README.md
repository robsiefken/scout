# Scout

A WordPress chatbot that reads the pages you choose in real time through free web-scraping MCP servers, then answers visitor questions from them. Version 1.2.13.

## What it does

Scout adds a chat widget to the site. When a visitor asks a question, the plugin calls web-scraping MCP servers for every enabled URL, reads the live page text, and answers from that text with links to the source pages.

Five free services work without a key: Firecrawl, Geonode, You.com, Jina AI Reader and Exa. By default Scout rotates through them: each page read goes to the next service, and the starting service moves on with every question. This adds up the free limits of all five services. If a service fails or is at its limit, the page is tried on the next service. You can also pick one service only.

## Features

- Floating chat button on all public pages, or place the chat in a page with the shortcode `[scraper_chat]`.
- Linked pages: for each enabled page, the chatbot also reads up to 3 links on the same site that it finds on that page. It reads up to 6 linked pages in total for one question. Links on a linked page are not followed.
- Settings page (Settings > Scout): page list with on/off switches and labels, scraping service choice (rotate all free services, or one of the five), optional API key for a single service, max pages per question, chat title, welcome message.
- Test box on the settings page.
- "Was this helpful?" thumbs up / thumbs down on every answer, with a report page (Settings > Chat Feedback).
- Updates from this repository after the first install.

## Install

The plugin files are at the top of this repository.

- New site: download the ZIP from GitHub (Code > Download ZIP) and upload it under Plugins > Add New > Upload Plugin. WordPress installs it in the folder `scout-main`. Or use the ready-made `scout.zip` from the latest release, which installs in the folder `live-scraper-chatbot`.
- Existing site: upload either ZIP under Plugins > Add New > Upload Plugin and click "Replace current with uploaded".

Then activate Scout and add your page URLs under Settings > Scout.

## Updates

The plugin checks `readme.txt` on the `main` branch for a higher `Stable tag`. When there is one, WordPress shows the update on the Plugins and Updates pages. The Update Now button downloads the repository ZIP and replaces the plugin folder in place. Updates and ZIP uploads keep the folder the plugin is installed in (`live-scraper-chatbot` or `scout-main`), so no second copy is added.

To release an update: change `Version` in `live-scraper-chatbot.php`, `LSC_VERSION` and `Stable tag` in `readme.txt`, then commit to `main`. The update is offered on the next WordPress update check, or right away when you click "Check again" on Dashboard > Updates. The `Release ZIP` workflow attaches a fresh `scout.zip` to the latest release on each push to `main`.

## REST endpoints

- `POST /wp-json/live-scraper-chat/v1/ask` with body `{"question": "..."}`
- `POST /wp-json/live-scraper-chat/v1/feedback` with body `{"token": "...", "helpful": 1 or 0}`

## Layout

- `live-scraper-chatbot.php`: plugin bootstrap.
- `includes/`: settings (service presets), MCP client, scraper (rotation and fallback), answer builder, feedback, REST routes, front-end loader, GitHub updates.
- `assets/`: widget JS/CSS and admin JS/CSS.
- `uninstall.php`: removes options, the feedback table and cached pages on delete.
- `readme.txt`: WordPress plugin readme.
- `.github/workflows/release-zip.yml`: builds `scout.zip` and attaches it to the latest release.

## License

GPL-2.0-or-later
