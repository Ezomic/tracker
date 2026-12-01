# The tracker CLI and MCP server

**Ticket:** TRACK-252

`packages/tracker-cli` holds two ways for scripts and AI agents to work with this tracker's
API, sharing one client (`src/client.ts`):

- **`tracker`**, a command line tool for people, shell scripts and Claude sessions.
- **`tracker mcp`**, an MCP server over stdio that gives an agent a narrow set of issue tools.

The package is private: it is built from this repo, not published.

## Install and build

Node 22 or newer.

```sh
cd packages/tracker-cli
npm ci
npm run build
```

That writes `dist/`. Run it as `node packages/tracker-cli/dist/bin.js`, or put `tracker` on
your PATH with `npm link` from `packages/tracker-cli`. The examples below assume the latter.

Checks: `npm run typecheck`, `npm test` (mocked HTTP, never touches a server) and the repo's
`npm run lint:check` / `npm run format:check`, which cover this package too. CI runs them in
the `tracker-cli` job of `.github/workflows/lint.yml`.

## Authentication

The tool needs a token and the tracker's address. There is no default address.

| Setting | Where it is read from, first match wins |
| --- | --- |
| Token | `TRACKER_TOKEN`, then `~/.config/tracker/credentials` |
| Address | `TRACKER_URL`, then the `url=` line of that file |

The credentials file may be a bare token on one line (the original format), or:

```
token=12|abcdef...
url=https://tracker.example.com
```

`TRACKER_URL` is the app's address; a trailing `/api` is accepted and dropped. It must be
`https`, except for `localhost`, `127.0.0.1` and `*.test` / `*.localhost` hosts.

Create a token under Settings, API tokens. A service-account token works for what service
accounts may do (list projects, read and file issues); anything else is refused with the API's
reason, for example `Not allowed to edit TRACK-5: Service accounts may only read and file
issues.`

The token is only ever sent to the configured address. Redirects are not followed, because
following one would resend the `Authorization` header to wherever it pointed; a redirect is
reported as an error naming the target instead.

## CLI

Every command takes `--json` for the API's answer as JSON, and `--help`. Exit code 0 is
success, 1 an API, network or configuration error, 2 bad input caught before anything was sent.

Discovery:

```sh
tracker projects
tracker templates --project TRACK
tracker labels --project TRACK
tracker members --project TRACK     # valid --assignee emails
```

Create (project, title and template are required; the template fills the description and any
priority or labels you leave out):

```sh
tracker create --project TRACK --title "Add CSV export" --template "Feature request" \
  --priority high --labels "backend,api" --assignee dev@example.com \
  [--type fix] [--parent TRACK-100] [--description "..."] \
  [--source snag --external-ref abc-1] [--attach ./design.png]...
```

`--source` and `--external-ref` go together and make the call idempotent: filing the same pair
twice returns the first issue. Attachments are checked (exists, at most 20 MB each) before the
issue is filed, so a typo never leaves an issue without its files.

Find and read:

```sh
tracker issues --project TRACK --status in_progress --assignee none --search webhook
tracker issues --parent TRACK-100 --archived include --page 2 --per-page 100
tracker show TRACK-123
tracker comments TRACK-123
```

Filters: `--search`, `--status`, `--type`, `--priority`, `--label`, `--assignee` (an email, or
`none`), `--parent`, `--source`, `--archived` (`exclude`, the default, `include` or `only`),
`--page` and `--per-page` (1 to 200, default 50). When more matched than were shown, a note on
stderr says so.

Change:

```sh
tracker status TRACK-123 in_review           # backlog, in_progress, in_review, done
tracker edit TRACK-123 --title "..." --priority low --labels "frontend" --assignee ""
tracker edit TRACK-123 --parent ""           # detach from the epic
tracker edit TRACK-123 --append-description "Follow-up note."
tracker comment TRACK-123 "Blocked on the ID grant."
tracker attach TRACK-123 ./screenshot.png ./notes.pdf
tracker archive TRACK-123 --reason "duplicate of TRACK-99"
tracker unarchive TRACK-123
```

`--labels` replaces the whole set. `--assignee ""` unassigns. `--description` replaces the
description; `--append-description` reads it and adds the text after a blank line (the API has
no append, so this is two requests).

### What is sent

- Identifiers and project keys are trimmed and uppercased (`track-5` becomes `TRACK-5`), then
  must look like `KEY-123` / `KEY`. Anything else (`bulk`, `../projects/X`) is refused locally,
  so a value can never reach a different endpoint.
- Titles are trimmed; an empty or whitespace-only title is refused locally. Length limits are
  left to the API, whose message is shown.
- Labels are sent as names: trimmed, empties dropped, duplicates (ignoring case) collapsed.
- Status, type, priority and archived mode are matched case-insensitively against their lists.
- Descriptions and comments are sent as written. An empty comment is refused locally.

## MCP server

Register it with Claude Code (build first; use an absolute path):

```sh
claude mcp add tracker -e TRACKER_URL=https://tracker.example.com -- node /path/to/tracker/packages/tracker-cli/dist/bin.js mcp
```

Leave out `-e TRACKER_URL=...` if the credentials file has a `url=` line. Add `-e
TRACKER_TOKEN=...` to give the agent a different token from your own, for example a
service-account token limited to filing issues.

Tools:

| Tool | Does |
| --- | --- |
| `list_projects` | Projects the token can see |
| `list_templates` | Templates for a project (or the first organisation) |
| `list_labels` | Labels for a project (or the first organisation) |
| `list_members` | A project's members, the valid assignees |
| `search_issues` | The same filters as `tracker issues` |
| `get_issue` | One issue in full |
| `create_issue` | File an issue (project, title, template required) |
| `update_issue` | Title, type, priority, labels, assignee, parent, description or appended text |
| `set_issue_status` | Move an issue |
| `add_comment` | Comment on an issue |
| `archive_issue` | Soft-archive, with an optional reason |
| `unarchive_issue` | Restore an archived issue |

Errors come back as tool errors with the same sentences as the CLI, so an issue the token
cannot see reads `Could not show OTHER-1: it does not exist, or this token cannot see it.`
(or `Not allowed to ...` when the API answers 403).

### What it deliberately cannot do

Whatever the token itself may be allowed, the server has no tool for:

- archiving, deleting, restoring or editing projects;
- managing members of a project or organisation;
- creating, editing or deleting labels, templates or categories;
- bulk edits (`PATCH /api/issues/bulk`);
- attachments (use the CLI);
- comment editing, issue links or activity history.

A test (`tests/mcp.test.ts`) calls every tool and fails if any request goes to an endpoint
outside that set.

## Smoke test

`npm run test:smoke` creates an issue in the first project the token can see, using its first
template, reads it back and archives it. It runs only when `TRACKER_URL` and `TRACKER_TOKEN`
are both in the environment, and it is not part of `npm test`. Point it at a local app, not
production.
