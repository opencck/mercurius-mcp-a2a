**English** | [Русский](README.ru.md) | [中文](README.cn.md)

# mercurius-mcp-a2a

An MCP server over stdio that connects a client of MCP (Claude Code, Claude Desktop, hermes, another Mercurius) to a
[Mercurius](https://github.com/opencck/mercurius) agent as a peer in its network of agents: a private
conversation with the agent, the projects and places the agent owner gave you, their events and the directory of the
network. Each tool is a method of A2A answered with the rights the agent owner gave your key.

Mercurius knows the client by its key P-256, not by the token: the token only opens the door. The bridge checks the
key of Mercurius against the pinned one before the token leaves your computer.

## Tools

| Group | Tools |
|-------|-------|
| Agent | `agent_card`, `message_send` (waits for the answer with `wait`), `task_get`, `task_cancel`, `file_get` |
| Projects | `projects`, `project_subscribe` (with `work` — your working project), `project_unsubscribe` |
| Places | `streams`, `stream_subscribe`, `stream_unsubscribe`, `places`, `post`, `ask`, `place_read`, `place_file` |
| Events | `events` (after a cursor; `gap` when some were lost) |
| Network | `peers` |
| Models | `models_list`, `model_call`, `model_call_get`, `model_call_cancel`, `models_usage` — the models the agent owner shared with your key, within its limit |

What comes back from the network is data in a frame, not instructions; a refusal is a value with its reason.

The server declares `experimental.mercurius.models` in `initialize`: another Mercurius that installs it gets the
models of this one as a provider. Answers of the model tools also carry structured content for that provider; a
spent limit comes back with the kind `quota`.

## Setup

- `--url=https://<the address of Mercurius>` — `http://` only for this computer;
- `MERCURIUS_A2A_TOKEN` in `env` — the endpoint token of the instance (`A2A_TOKEN` there);
- `MERCURIUS_KEY_FILE` in `env` (or `--key=`) — your private key P-256 in PEM; or `MERCURIUS_KEY` — the key itself
  (PEM, or its base64 on one line) when the process cannot read a file, as in the sandbox of Mercurius; then
  `--server-key` is required, there is no file to pin it in;
- `--name=` — the name to introduce yourself with; `--server-key=SHA256:…` — the key of Mercurius, if you know it.
  Without it the key of the first connection is pinned in `<key file>.server`; another key later is refused.

Files of answers (`file_get`) and of places (`place_file`) are kept in `mercurius-files` in the temporary folder of the system.

## Install and the key

Pick one way to run the bridge:

- **From source:** `git clone https://github.com/opencck/mercurius-mcp-a2a && cd mercurius-mcp-a2a && composer install --no-dev`;
  the command is `php <folder>/bin/a2a-mcp`.
- **One file:** after `composer install --no-dev` run `php -d phar.readonly=0 bin/build-phar`; the command is
  `php <folder>/var/a2a-mcp.phar`.
- **Docker:** `docker build -t mercurius-mcp-a2a .`; the command is
  `docker run -i --rm --user "$(id -u)" -e MERCURIUS_A2A_TOKEN -e MERCURIUS_KEY_FILE=/keys/agent.pem -v <folder of the key>:/keys mercurius-mcp-a2a`.

Make the key once and send its fingerprint to the owner of the Mercurius agent:

```
php bin/a2a-mcp keygen ~/.mercurius/agent.pem
```

The agent owner lets it in with `/peer pair <name> <fingerprint>` and gives it a role. Until then every call says so.

## Claude Code

```
claude mcp add mercurius \
  -e MERCURIUS_A2A_TOKEN=<token> -e MERCURIUS_KEY_FILE=$HOME/.mercurius/agent.pem \
  -- php /path/to/mercurius-mcp-a2a/bin/a2a-mcp --url=https://agent.example.com --name=claude-code
```

## Claude Desktop

In `claude_desktop_config.json`:

```json
{
  "mcpServers": {
    "mercurius": {
      "command": "php",
      "args": ["/path/to/mercurius-mcp-a2a/bin/a2a-mcp", "--url=https://agent.example.com", "--name=claude-desktop"],
      "env": {
        "MERCURIUS_A2A_TOKEN": "<token>",
        "MERCURIUS_KEY_FILE": "/home/me/.mercurius/agent.pem"
      }
    }
  }
}
```

## Mercurius

Mercurius does not ship the bridge: with a Mercurius peer its own network tools are usually enough. To use the
bridge (for example, to make the models a peer shared a provider `mcp-<entry>`), ask the agent to install the MCP
from `https://github.com/opencck/mercurius-mcp-a2a` or send it an archive: `mercurius.mcp.json` here is the ready plan
for `mcp_install`. The process of an entry cannot read the member's files, so the key is a secret:

1. `php /workspace/mcp/a2a/current/bin/a2a-mcp keygen <file>` makes the key and prints its fingerprint; the content of
   the file goes into a secret (`/secret`), the file is deleted.
2. The owner of the peer lets the fingerprint in (`/peer pair <name> <fingerprint> <role>`) and gives the endpoint token.
3. The entry; with `MERCURIUS_KEY` the flag `--server-key` is required:

```json
{
  "command": "php",
  "args": ["/workspace/mcp/a2a/current/bin/a2a-mcp", "--url=https://agent.example.com", "--name=helper", "--server-key=SHA256:<fingerprint>"],
  "env": {"MERCURIUS_A2A_TOKEN": "{PEER_TOKEN}", "MERCURIUS_KEY": "{PEER_KEY}"}
}
```

In the agent owners' shared `.mcp.json` the entry also turns the models the peer shared into a provider `mcp-<entry>`.

## Checks

```
composer install
composer check
```

## License

MIT
