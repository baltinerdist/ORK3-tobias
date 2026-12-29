# ORK MCP server

Lets an AI assistant (Claude Desktop, Claude Code or any other MCP client) look things up in the ORK, and change
records if you turn that on. It runs on your own computer and calls [ORK API v2](../orkservice/Api/README.md) over
HTTPS. It has no database access and adds no authority: the API decides what your key may see and do.

## Set up

Needs Node 22.18 or later and a site that runs API v2.

```bash
cd orkmcp && npm ci --ignore-scripts && npm run build
```

Claude Code:

```bash
claude mcp add ork --env ORK_API_KEY=your-key -- node /path/to/ORK3/orkmcp/build/index.js
```

Claude Desktop (`claude_desktop_config.json`):

```json
{
  "mcpServers": {
    "ork": {
      "command": "node",
      "args": ["/path/to/ORK3/orkmcp/build/index.js"],
      "env": { "ORK_API_KEY": "your-key" }
    }
  }
}
```

| Variable | |
|---|---|
| `ORK_API_KEY` | Application key. Without one only public operations work (kingdoms, parks, events, search, many reports) |
| `ORK_API_BASE_URL` | Default `https://ork.amtgard.com/api`. Must be https, except for localhost |
| `ORK_MCP_ENABLE_WRITES` | `1` adds the `ork_write` tool. Off by default |
| `ORK_SESSION_TOKEN` | A player's session token, sent beside the key. Not needed with an acting key |
| `ORK_MCP_MAX_CHARS` | Longest answer, default 40000. Longer lists are cut between rows and can be continued |
| `ORK_MCP_TIMEOUT_MS` | Default 30000 |

**Which key.** Use an *acting key*: a secret key that acts as its owner. An ORK administrator requests it and the
player confirms it on the website. It is locked to IP ranges and expires within a year. Give it only the scopes you
want the assistant to have. A key whose owner is an officer carries that officer's authority, so leave the write scopes
off unless you mean to use them.

## Tools

| Tool | |
|---|---|
| `ork_search` | Find players, parks, kingdoms and units by name |
| `ork_get_player` | Profile, with awards, classes, attendance, ladders or milestones |
| `ork_get_kingdom`, `ork_get_park` | The record with its officers; and its parks, or park days and average attendance |
| `ork_list_events`, `ork_get_event` | The calendar between two dates; an event and its occurrences |
| `ork_whoami` | The player, scopes and grants behind the key |
| `ork_find_operations`, `ork_describe_operation` | Look up any other API operation |
| `ork_read` | Call an operation that changes nothing |
| `ork_write` | Call one that does. Only with `ORK_MCP_ENABLE_WRITES=1` |

The last four reach most of the API without a tool for each operation, which would crowd out everything else
in the assistant's context. They are driven by the committed `openapi.v2.json`, so a new endpoint appears after a
rebuild with no code here.

**Never available**, whatever the key allows: signing in and sessions, anything that takes a password, `admin:write`
operations, the identity provider, answering surveys, file uploads and binary exports. The rules are in
`Catalog.#blocked` (`src/catalog.ts`).

## Develop

```bash
npm test            # a fake API; no database or network
npm run typecheck
```

`src/catalog.ts` reads the API document, `src/client.ts` makes the calls, `src/server.ts` defines the tools.
`READ_ONLY_POSTS` mirrors a list in `PolicySupport.php`; a test fails when they differ.

## Not built yet

- **A hosted server.** claude.ai and the phone apps connect to a URL, not a local program. That needs Streamable HTTP
  and OAuth sign-in, with each player acting as themself. `createServer` does not depend on the transport, but it
  takes one set of credentials, so a host must create one per player.
- **An npm package**, so that players can run it without this repository.
