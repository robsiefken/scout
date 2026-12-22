# Scout

A WordPress chatbot that reads the pages you choose in real time through a free web-scraping MCP server, then answers visitor questions from them. Version 1.2.11.

## What it does

Scout adds a chat widget to the site. When a visitor asks a question, the plugin calls a web-scraping MCP server (Firecrawl or Geonode, both free without a key) for every enabled URL, reads the live page text, and answers from that text with links to the source pages.

## Features

- Floating chat button on all public pages, or place the chat in a page with the shortcode `[scraper_chat]`.
- Linked pages: for each enabled page, the chatbot also reads up to 3 links on the same site that it finds on that page. It reads up to 6 linked pages in total for one question. Links on a linked page are not followed.
- Settings page (Settings > Scout): page list with on/off switches and labels, scraping service choice, optional API key, max pages per question, chat title, welcome message.
- Test box on the settings page.
- "Was this helpful?" thumbs up / thumbs down on every answer, with a report page (Settings > Chat Feedback).
- Updates from this repository after the first install.

## Install

1. Make a ZIP of the `live-scraper-chatbot` folder (the ZIP must contain the folder `live-scraper-chatbot` at its top level), or copy the folder to `wp-content/plugins/live-scraper-chatbot/`.
2. Upload the ZIP under Plugins > Add New > Upload Plugin, or activate the plugin if you copied the folder.
3. Go to Settings > Scout and add your page URLs.

A ZIP downloaded from GitHub ("Code" > "Download ZIP") has an extra top folder (`scout-main`). WordPress cannot install it on a site where Scout is not installed yet: it stops with "No valid plugins were found". Use a ZIP of the `live-scraper-chatbot` folder for a first install instead.

## Updates

The plugin checks `readme.txt` on the `main` branch for a higher `Stable tag`. When there is one, WordPress shows the update on the Plugins and Updates pages. The Update Now button downloads the repository ZIP and replaces the `live-scraper-chatbot` folder in place.

A ZIP downloaded from GitHub ("Code" > "Download ZIP") also installs as an update: upload it under Plugins > Add New > Upload Plugin and click "Replace current with uploaded". The plugin picks its `live-scraper-chatbot` folder out of the `scout-main` top folder, so the plugin is replaced in place and no second copy is added.

To release an update: change `Version` in `live-scraper-chatbot/live-scraper-chatbot.php`, `LSC_VERSION` and `Stable tag` in `live-scraper-chatbot/readme.txt`, then commit to `main`. The update is offered on the next WordPress update check, or right away when you click "Check again" on Dashboard > Updates.

## REST endpoints

- `POST /wp-json/live-scraper-chat/v1/ask` with body `{"question": "..."}`
- `POST /wp-json/live-scraper-chat/v1/feedback` with body `{"token": "...", "helpful": 1 or 0}`

## Layout

All plugin files are in the `live-scraper-chatbot` folder:

- `live-scraper-chatbot/live-scraper-chatbot.php`: plugin bootstrap.
- `live-scraper-chatbot/includes/`: settings, MCP client, scraper, answer builder, feedback, REST routes, front-end loader, GitHub updates.
- `live-scraper-chatbot/assets/`: widget JS/CSS and admin JS/CSS.
- `live-scraper-chatbot/uninstall.php`: removes options, the feedback table and cached pages on delete.
- `live-scraper-chatbot/readme.txt`: WordPress plugin readme.

## License

GPL-2.0-or-later
