# AI Server Control (MCP)

A [Pelican Panel](https://pelican.dev) plugin that lets AI assistants such as ChatGPT, Claude and Gemini manage a game server over the Model Context Protocol. An admin enables MCP per server (Admin → Servers → MCP tab), then users get an **MCP** page on that server.

## Connecting an app

The endpoint is `<APP_URL>/api/mcp` (Streamable HTTP).

- **Sign-in (OAuth)**: apps that support MCP sign-in (ChatGPT, Claude, Gemini CLI, ...) only need the endpoint URL. They open the panel, you log in as usual (2FA included), pick one server and the permissions, and allow. The connection shows on the server's MCP page as "App sign-in" and can be revoked there.
- **Static key**: create a key on the MCP page and send it as `Authorization: Bearer <key>`.

Either way, every call is checked against your live permissions, the server's MCP toggle and suspension.

Good to know:

- `APP_URL` is the OAuth issuer and must be the public HTTPS address of the panel. Behind a reverse proxy, set `TRUSTED_PROXIES` so rate limits see real client IPs.
- Access tokens last an hour; a connection ends after 30 days without use and after 90 days at most, or as soon as the user loses access, the `mcp.create` permission or changes their password. Reusing an old refresh token (after a 30 second grace period) revokes the connection.
- Clients register themselves (RFC 7591). Redirect URIs must be HTTPS, loopback HTTP or an app scheme (see `oauth.custom_schemes` in `config/mcp.php`). Set `MCP_OAUTH_ENABLED=false` to turn sign-in off.

## License

GPL-3.0
