# Scout

A WordPress chatbot that reads the pages you choose in real time through a free web-scraping MCP server, then answers visitor questions from them. Version 1.2.5.

## What it does

Scout adds a chat widget to the site. When a visitor asks a question, the plugin calls a web-scraping MCP server (Firecrawl or Geonode, both free without a key) for every enabled URL, reads the live page text, and answers from that text with links to the source pages.

## Features

- Floating chat button on all public pages, or place the chat in a page with the shortcode `[scraper_chat]`.
- Settings page (Settings > Scout): page list with on/off switches and labels, scraping service choice, optional API key, max pages per question, chat title, welcome message.
- Test box on the settings page.
- "Was this helpful?" thumbs up / thumbs down on every answer, with a report page (Settings > Chat Feedback).
- Updates from this repository after the first install.

## Install

1. Copy this folder to `wp-content/plugins/live-scraper-chatbot/`, or zip it with the folder name `live-scraper-chatbot` and upload it under Plugins > Add New > Upload Plugin.
2. Activate the plugin.
3. Go to Settings > Scout and add your page URLs.

## Updates

The plugin checks `readme.txt` on the `main` branch for a higher `Stable tag`. When there is one, WordPress shows the update on the Plugins and Updates pages. The Update Now button downloads the repository ZIP and replaces the `live-scraper-chatbot` folder in place.

To release an update: change `Version` in `live-scraper-chatbot.php`, `LSC_VERSION` and `Stable tag` in `readme.txt`, then commit to `main`. The update is offered on the next WordPress update check, or right away when you click "Check again" on Dashboard > Updates.

## REST endpoints

- `POST /wp-json/live-scraper-chat/v1/ask` with body `{"question": "..."}`
- `POST /wp-json/live-scraper-chat/v1/feedback` with body `{"token": "...", "helpful": 1 or 0}`

## Layout

- `live-scraper-chatbot.php`: plugin bootstrap.
- `includes/`: settings, MCP client, scraper, answer builder, feedback, REST routes, front-end loader, GitHub updates.
- `assets/`: widget JS/CSS and admin JS/CSS.
- `uninstall.php`: removes options, the feedback table and cached pages on delete.
- `readme.txt`: WordPress plugin readme.

## License

GPL-2.0-or-later
