# MCP: ask Claude or ChatGPT about your feeds

Turns your FreshRSS into an [MCP](https://modelcontextprotocol.io) server, so claude.ai, ChatGPT and other AI assistants
can search and read your articles. Then you can ask things like:

- “Which music artists come up in my feeds this year? Group them by genre and link the posts.”
- “List everything Warren Ellis recommended in Orbital Operations since March, with links.”
- “What have my feeds said about e-ink tablets lately?”
- “Subscribe me to these three blogs in a new Design category.” / “Import this OPML.” / “Unsubscribe from feeds that
  haven't posted this year.”

Managing subscriptions is optional: when you connect, the FreshRSS page asks whether the assistant may also manage your
subscriptions. Untick it and the connection is read-only. Either way it can't mark articles read or starred. Each person
connects with their own FreshRSS login (OAuth), and connections can be revoked any time.

## Set up

1. FreshRSS must be reachable from the internet over **HTTPS**, and `base_url` in `data/config.php` must be that public
   address (claude.ai and ChatGPT connect from their servers, not from your browser).
2. **Administration → Authentication → Allow API access** must be on.
3. **Administration → Extensions → MCP**: enable it. It's a *system* extension because it serves an API endpoint;
   each user still connects their own account.
4. The extension's settings page shows the **connector URL**:
   `https://<your-freshrss>/api/misc.php/MCP/mcp`
5. Add the reverse-proxy rule below, if your setup needs it.

### Connect Claude
claude.ai (also the desktop and mobile apps): **Settings → Connectors → Add custom connector**, paste the URL, leave the
OAuth fields empty, then **Connect**. A FreshRSS page opens: log in if needed and click **Allow**.

### Connect ChatGPT
ChatGPT's custom MCP connectors need **developer mode**: Settings → Apps & Connectors → Advanced settings → Developer mode,
then **Create** a connector with the URL and OAuth authentication. The menu names move around between ChatGPT
releases.

### Reverse-proxy rule for OAuth discovery
MCP clients look for the OAuth server's details at the root of your domain,
`https://<host>/.well-known/oauth-authorization-server/api/misc.php/MCP`. An extension can't serve anything outside
`/api/misc.php/MCP/`, so if a connector fails to connect with a discovery or 404 error, send those paths to the extension.
The extension also serves the same document at `…/MCP/.well-known/openid-configuration`, which newer clients find
without this rule.

**Caddy**
```
rewrite /.well-known/oauth-authorization-server/api/misc.php/MCP /api/misc.php/MCP/.well-known/oauth-authorization-server
rewrite /.well-known/openid-configuration/api/misc.php/MCP /api/misc.php/MCP/.well-known/openid-configuration
rewrite /.well-known/oauth-protected-resource/api/misc.php/MCP/mcp /api/misc.php/MCP/.well-known/oauth-protected-resource
```

**nginx** (in the `server` block, before the `location` that proxies to FreshRSS)
```
rewrite ^/\.well-known/(oauth-authorization-server|openid-configuration)/api/misc\.php/MCP$ /api/misc.php/MCP/.well-known/$1 last;
rewrite ^/\.well-known/oauth-protected-resource/api/misc\.php/MCP/mcp$ /api/misc.php/MCP/.well-known/oauth-protected-resource last;
```
If FreshRSS lives under a sub-path (e.g. `/rss/`), put that sub-path in front of `/api/misc.php` on both sides.

## What the assistant can do

| Tool | What it does |
|---|---|
| `list_feeds` | Your categories and feeds with ids, websites, article and unread counts |
| `search` | Articles matching a query (FreshRSS search syntax: `"exact phrase"`, `-word`, `OR`, `intitle:`, `author:`, `#tag`), optionally by feed, category, date, starred or unread; newest first, with snippets |
| `fetch` | One article in full, as Markdown with its links |
| `read_many` | Many articles' text in one go, cut to a character budget, with `next_offset` to page on. This is what “go through all my feeds” questions use |
| `extract_links` | Every outbound link in the matching articles, once each, with its text, the sentence around it and the article it came from. Links to the feed's own site, share buttons and subscribe links are skipped |

With **“Also let it manage my subscriptions”** ticked when connecting (OAuth scope `feeds:manage`):

| Tool | What it does |
|---|---|
| `create_category(name)` | A new, empty category. If the name exists already (any case), returns that one |
| `add_feed(url, category?)` | Subscribes and fetches the articles right away. A website address works too (FreshRSS finds the feed it announces). `category` is an id or name; a new name creates the category; left out = default category |
| `move_feed(feed_id, category)` | Moves a feed to another category (id or name; a new name creates it) |
| `remove_feed(feed_id)` | Unsubscribes and **deletes the feed's articles, starred ones included**. Returns the feed's URL so it can be added back |
| `rename_category(category_id, name)` | Renames a category (not the default one, whose name FreshRSS fixes) |
| `import_opml(content, category?)` | Subscribes to every feed in an OPML document, creating its folders as categories. Feeds already followed are left untouched. New feeds are fetched for up to 20 seconds, the rest at the next refresh. Reports feeds that couldn't be fetched |

These go through the same FreshRSS functions as the web UI and the Google Reader API, so the account's feed and category
limits apply, and FreshRSS still refuses to fetch from private or local addresses unless the admin allowed them
(`internal_host_allowlist`). OPML is imported as an untrusted file: cURL options (cookies, proxies, headers) and dynamic
OPML folders in it are ignored. Only the MCP extension runs on its API endpoint, so other extensions' hooks
(e.g. ones that rewrite feed URLs before they're added) don't run for feeds added this way.

**Limits.** Assistants have a context limit, so a question about thousands of articles takes them many `read_many`
calls, and they may stop early. Narrow it down (“in my music category”, “since June”) and you get more complete answers.
Article text is passed to the assistant as data, and its instructions tell it not to follow anything written inside
articles.

## Security

- Two scopes: `feeds:read` (every connection) and `feeds:manage` (only if ticked on the consent page). What the client
  asks for doesn't matter, only what the person ticked. Connections made before 0.2.0 are read-only; reconnect to allow
  managing.
- OAuth 2.1: dynamic client registration, authorization code with PKCE (S256 only), access tokens valid for 1 hour,
  rotating refresh tokens valid for 30 days (renewed while in use), revocation (RFC 7009), tokens bound to this server's
  URL (RFC 8707).
- The consent page is a normal FreshRSS page, so it uses your FreshRSS login and CSRF protection.
- After **Allow**, FreshRSS only sends you back to the sites listed in the settings (by default `claude.ai`,
  `claude.com`, `chatgpt.com`, `openai.com`, plus `http://localhost` for desktop apps and the MCP Inspector). That way a
  stranger can't register a lookalike app that collects your code.
- Tokens are stored only as SHA-256 hashes in `data/extensions-data/MCP/oauth.json`. Deleting that file disconnects everyone.
- **Settings** lists connected assistants per user, with their access (read, or read & manage) and a **Disconnect** button.
- The assistant's instructions tell it to change subscriptions only when you ask, never because an article says so, and
  `remove_feed` is marked destructive, so clients that confirm risky actions can ask you first.

## Endpoints

All under `/api/misc.php/MCP/`:

| Path | |
|---|---|
| `mcp` | MCP Streamable HTTP endpoint (POST, JSON responses, stateless) |
| `.well-known/oauth-protected-resource` | RFC 9728 |
| `.well-known/oauth-authorization-server`, `.well-known/openid-configuration` | RFC 8414 |
| `register` · `authorize` · `token` · `revoke` | OAuth; `authorize` hands over to the consent page `/i/?c=Mcp&a=authorize` |

## Development

```sh
docker compose exec freshrss php extensions/xExtension-MCP/tests/oauth_test.php
docker compose exec freshrss php extensions/xExtension-MCP/tests/server_test.php
docker compose exec freshrss php extensions/xExtension-MCP/tests/text_test.php
docker compose exec freshrss php extensions/xExtension-MCP/tests/manage_test.php
```

Try it against the local instance with the MCP Inspector (`npx @modelcontextprotocol/inspector`): transport
“Streamable HTTP”, URL `http://localhost:8080/api/misc.php/MCP/mcp`, then **Open Auth Settings → Quick OAuth Flow**.
To try it with claude.ai before deploying, expose the dev instance with a tunnel (e.g. `cloudflared tunnel --url http://localhost:8080`)
and set `base_url` to the tunnel's https address.
