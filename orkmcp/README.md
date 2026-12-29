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
The tools for one task are in `attendance.ts`, `surveys.ts`, `courts.ts` and `reports.ts`.
`READ_ONLY_POSTS` mirrors a list in `PolicySupport.php`; a test fails when they differ.

## Not built yet

- **An npm package**, so that players can run it without this repository.

### The hosted server

claude.ai and the phone apps, voice mode included, connect to a URL, not a local program. The plan is a container beside
the ORK on AWS, at a host name of its own. Only the ORK's side of it exists so far: `POST /v2/idp/sessions`.

1. Claude opens the server's URL and is sent to sign in.
2. The server sends the player to idp.amtgard.com (authorization code with PKCE, the `openid` scope, a random `nonce`).
3. It posts the ID token it gets back to `POST /v2/idp/sessions` and receives an ORK session for that player.
4. Every tool call carries the server's key and that player's session, so the ORK applies the player's own authority.

The server still to build:

- Streamable HTTP in place of stdio. `createServer` does not depend on the transport, but holds one player's credentials,
  so make one per player.
- The OAuth sign-in that Claude expects of a remote server. idp.amtgard.com cannot give it directly: its discovery document
  offers no client registration, and its tokens are not meant for this server.
- A store for the players' ORK sessions, encrypted at rest, that never holds an identity provider token.

What someone with access has to set up:

| Where | What |
|---|---|
| idp.amtgard.com | A confidential client for the server, with its callback address and the `openid` scope |
| ORK configuration | `ORK_API_IDP_CLIENTS` set to that client's id. Until then the route answers 503 |
| ORK API keys | A secret key owned by an ORK admin, with `idp:sign_in`, `account` and the scopes of the tools, limited to the server's outbound address |
| Host nginx | A site for the server's host name in **both** colour files (see `ops/nginx/README.md`) |

Call the ORK at its public `https` address even from the same machine: the key's allowed address is then the machine's own
public address, and nothing depends on which colour is live. All players share the key's allowance (600 requests a minute
by default), so ask for more if the server is popular.
