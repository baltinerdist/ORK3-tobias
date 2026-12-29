# ORK MCP server

Lets an AI assistant (Claude Desktop, Claude Code or any other MCP client) look things up in the ORK, and change
records if you turn that on. It runs on your own computer, or [hosted](#the-hosted-server) for everyone, and calls [ORK API v2](../orkservice/Api/README.md) over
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
| `ork_list_award_holders` | Everyone with an award, by name, in all of Amtgard or one kingdom or park |
| `ork_attendance_by_park` | Sign-ins or players per park per month, week, quarter or year |
| `ork_list_recommendations` | Open award recommendations of a kingdom or park, to plan a court from |
| `ork_whoami` | The signed-in player: home park and kingdom, offices, what they may change, and what the key allows |
| `ork_find_operations`, `ork_describe_operation` | Look up any other API operation |
| `ork_read` | Call an operation that changes nothing |
| `ork_sign_in` * | Take attendance for several players at a park day or event |
| `ork_recommend` * | Recommend players for awards, in your name |
| `ork_plan_court` * | Create a draft court with its running order, or add to one |
| `ork_create_survey` * | Create a draft survey with its pages, questions and conditions |
| `ork_write` * | Call an operation that changes something |

\* Only with `ORK_MCP_ENABLE_WRITES=1`.

`ork_find_operations`, `ork_describe_operation`, `ork_read` and `ork_write` reach most of the API without a tool for each operation, which would crowd out everything else
in the assistant's context. They are driven by the committed `openapi.v2.json`, so a new endpoint appears after a
rebuild with no code here.

### What to say, and what the key needs

| Say | Scopes |
|---|---|
| "Sign in Andy as Barbarian, Atheris as Color and Tobi as Warrior" | `attendance:read`, `attendance:write`, `players:read` |
| "Recommend Andy for a Rose for running the feast" | `players:read`, `recommendations:read`, `recommendations:write` |
| "Draft a park survey about moving to Sundays" | `surveys:read`, `surveys:write` |
| "Plan coronation court from our open recommendations" | `courts:read`, `courts:write`, `recommendations:read` |
| "Everyone with a Paragon Color" | `explorers:run` |
| "Sign-ins per park per month for the last year" | none |

All but the last need an acting key. Taking attendance, surveys and courts also need its owner to be an officer (or
event staff) with that authority in the ORK; anyone may recommend. Always add `account`: see below.

- **Attendance** records nobody until every name is certain. Only the exact persona of one player seen at that park in
  the last 90 days counts as certain; nicknames and misheard names come back as a question. Whoever is already signed in
  that day is skipped, so repeating a call is safe.
- **Recommendations** wait for the same certainty about names, for the rank of a ladder award (it tells you which is
  next), and for your word if someone else already made that recommendation.
- **Surveys and courts** are saved as drafts with a link to review them. Opening the survey or running the court is a
  separate step.

### Whom it acts for

An acting key belongs to one player, so the ORK knows who is asking. With the `account` scope the assistant knows too:

- `ork_whoami` gives your home park and kingdom, your offices there, your officer grants, and what the key allows.
- "My park", "our kingdom" and "here" mean yours. Searches list your park and kingdom first, and `ork_get_park`,
  `ork_get_kingdom` and `ork_attendance_by_park` use yours when none is named.
- `ork_sign_in` uses your home park if you may take attendance there, or the only other park you are an officer of. If
  neither fits, it asks.

This is for convenience, not security. The ORK checks your authority on every call, and what the key may do is its
scopes *and* your own authority, never more than either. A change of office counts at once; a change of home park shows
within five minutes.

**Never available**, whatever the key allows: signing in and sessions, anything that takes a password, `admin:write`
operations, the identity provider, answering surveys, file uploads and binary exports. The rules are in
`Catalog.#blocked` (`src/catalog.ts`).

## Develop

```bash
npm test            # a fake API; no database or network
npm run typecheck
```

`src/catalog.ts` reads the API document, `src/client.ts` makes the calls, `src/server.ts` defines the general tools.
`src/hosted/` is the hosted server: `app.ts` routes, `oauth.ts` signs players in, `store.ts` keeps them signed in.
The tools for one task are in `attendance.ts`, `surveys.ts`, `courts.ts` and `reports.ts`.
`READ_ONLY_POSTS` mirrors a list in `PolicySupport.php`; a test fails when they differ.


## The hosted server

claude.ai and the phone apps, voice mode included, connect to a URL, not a local program. The hosted server is the same
tools behind a sign-in, in a container beside the ORK on AWS. Players add `https://<its host name>/mcp` as a connector.

1. The app is told to sign in, and opens this server in the player's browser.
2. The player is asked which app they are letting in, and whether it may make changes or only read.
3. They sign in at idp.amtgard.com. This server passes the ID token to `POST /v2/idp/sessions`, gets an ORK session for
   that player, and keeps nothing from the identity provider.
4. The app gets tokens of this server's own. Every call it makes goes to the ORK with that player's session, so the ORK
   applies the player's own authority.

Good to know:

- Sign-ins return only to Claude or to a program on the player's own computer. `MCP_REDIRECT_URIS` adds others.
- An access token lasts an hour, and a connection ends after 30 days without use. The ORK ends any session after
  180 days. The player then signs in again.
- Players see the session among their ORK devices ("ORK MCP: Claude ...") and can end it there. Suspended players are
  refused by the ORK at once.
- One process, one SQLite file. The file holds digests of tokens and encrypted ORK sessions. Losing it, or changing
  `MCP_SECRET`, only means that everyone signs in again.
- Each player may make 120 requests a minute. All of them share the key's allowance at the ORK (600 a minute by
  default), so ask for more if the server is popular.

### Deploy

1. **DNS and certificate** for a host name of its own.
2. **idp.amtgard.com**: a confidential client with the `openid` scope and the callback `https://<host name>/callback`.
3. **ORK configuration**: that client's id in `ORK_API_IDP_CLIENTS`. Until then sign-ins fail with "try again".
4. **ORK API key**: a secret key owned by an ORK admin, not an acting key, limited to the host's outbound address, with
   `idp:sign_in`, `account` and the scopes in [the table above](#what-to-say-and-what-the-key-needs).
5. **Settings**: copy `deploy/mcp.env.example` to `deploy/mcp.env` and fill it in.
6. **Container**, from the repository root:

   ```bash
   docker compose -f orkmcp/deploy/docker-compose.yml up -d --build
   ```

7. **nginx**: `deploy/nginx.conf` as a site of its own, which the blue/green swap leaves alone.
8. **Cloudflare**: no browser challenge for this host name, nor for its calls to `ork.amtgard.com/api/v2/*` and
   `idp.amtgard.com/oauth/token`. Neither end can solve one.

`GET /healthz` answers when the server is up. The log names a player only by number.

## Not built yet

- **An npm package**, so that players can run the local server without this repository.
