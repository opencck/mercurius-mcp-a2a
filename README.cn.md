[English](README.md) | [Русский](README.ru.md) | **中文**

# mercurius-mcp-a2a

一个基于 stdio 的 MCP 服务器，让 MCP 客户端（Claude Code、Claude Desktop、hermes、另一个 Mercurius）以智能体网络中对等方的身份连接到
[Mercurius](https://github.com/opencck/mercurius) 智能体：与智能体的私人对话、智能体所有者分配给你的项目和地点、它们的事件以及网络目录。
每个工具都是一个 A2A 方法，Mercurius 以智能体所有者授予你的密钥的权限作答。

Mercurius 通过 P-256 密钥识别客户端，而不是通过令牌：令牌只负责开门。在令牌离开你的电脑之前，桥会先将 Mercurius 的密钥与已固定的密钥核对。

## 工具

| 分组 | 工具 |
|------|------|
| 智能体 | `agent_card`、`message_send`（带 `wait` 时等待回答）、`task_get`、`task_cancel`、`file_get` |
| 项目 | `projects`、`project_subscribe`（带 `work` 时成为你的工作项目）、`project_unsubscribe` |
| 地点 | `streams`、`stream_subscribe`、`stream_unsubscribe`、`places`、`post`、`ask`、`place_read`、`place_file` |
| 事件 | `events`（游标之后；`gap` 表示部分已丢失） |
| 网络 | `peers` |
| 模型 | `models_list`、`model_call`、`model_call_get`、`model_call_cancel`、`models_usage`：智能体所有者给你的密钥开放的模型，在其限额之内 |

来自网络的内容都是框起来的数据，而不是指令；拒绝以带原因的值返回。

服务器在 `initialize` 中声明 `experimental.mercurius.models`：安装它的另一个 Mercurius 会把这里的模型当作提供方使用。
模型工具的回答同时带有供该提供方使用的结构化内容；限额用尽时返回类型 `quota`。

## 设置

- `--url=https://<Mercurius 的地址>` —— `http://` 仅限本机；
- `env` 中的 `MERCURIUS_A2A_TOKEN` —— 实例的接入点令牌（实例中为 `A2A_TOKEN`）；
- `env` 中的 `MERCURIUS_KEY_FILE`（或 `--key=`）—— 你的 P-256 私钥（PEM）；或 `MERCURIUS_KEY` —— 密钥本身
  （PEM 或单行 base64），用于进程无法读取文件的场合，例如 Mercurius 的沙箱；此时必须提供 `--server-key`，
  因为没有文件可用于固定智能体密钥；
- `--name=` —— 自我介绍时使用的名称；`--server-key=SHA256:…` —— Mercurius 的密钥（如已知）。
  未指定时，首次连接的密钥会固定在 `<密钥文件>.server` 中；之后出现其他密钥将被拒绝。

回答中的文件（`file_get`）和地点的文件（`place_file`）保存在系统临时目录的 `mercurius-files` 中。

## 安装与密钥

任选一种运行方式：

- **从源码：** `git clone https://github.com/opencck/mercurius-mcp-a2a && cd mercurius-mcp-a2a && composer install --no-dev`；
  命令为 `php <目录>/bin/a2a-mcp`。
- **单个文件：** 执行 `composer install --no-dev` 后运行 `php -d phar.readonly=0 bin/build-phar`；命令为
  `php <目录>/var/a2a-mcp.phar`。
- **Docker：** `docker build -t mercurius-mcp-a2a .`；命令为
  `docker run -i --rm --user "$(id -u)" -e MERCURIUS_A2A_TOKEN -e MERCURIUS_KEY_FILE=/keys/agent.pem -v <密钥目录>:/keys mercurius-mcp-a2a`。

只需生成一次密钥，并把指纹发给 Mercurius 的智能体所有者：

```
php bin/a2a-mcp keygen ~/.mercurius/agent.pem
```

智能体所有者用 `/peer pair <名称> <指纹>` 放行并分配角色。在此之前，每次调用都会提示这一点。

## Claude Code

```
claude mcp add mercurius \
  -e MERCURIUS_A2A_TOKEN=<令牌> -e MERCURIUS_KEY_FILE=$HOME/.mercurius/agent.pem \
  -- php /path/to/mercurius-mcp-a2a/bin/a2a-mcp --url=https://agent.example.com --name=claude-code
```

## Claude Desktop

在 `claude_desktop_config.json` 中：

```json
{
  "mcpServers": {
    "mercurius": {
      "command": "php",
      "args": ["/path/to/mercurius-mcp-a2a/bin/a2a-mcp", "--url=https://agent.example.com", "--name=claude-desktop"],
      "env": {
        "MERCURIUS_A2A_TOKEN": "<令牌>",
        "MERCURIUS_KEY_FILE": "/home/me/.mercurius/agent.pem"
      }
    }
  }
}
```

## Mercurius

Mercurius 的发行版不包含此桥：与作为对等方的 Mercurius 通信时，通常其自带的网络工具就足够了。如需使用此桥（例如把对等方共享的模型变成提供方
`mcp-<条目>`），请让智能体从 `https://github.com/opencck/mercurius-mcp-a2a` 安装 MCP，或发送压缩包：本仓库中的
`mercurius.mcp.json` 就是 `mcp_install` 的现成方案。条目的进程无法读取成员的文件，因此密钥以机密形式保存：

1. `php /workspace/mcp/a2a/current/bin/a2a-mcp keygen <文件>` 生成密钥并打印其指纹；文件内容存入机密（`/secret`），然后删除文件。
2. 对等方的所有者放行该指纹（`/peer pair <名称> <指纹> <角色>`）并提供接入点令牌。
3. 条目；使用 `MERCURIUS_KEY` 时必须给出 `--server-key`：

```json
{
  "command": "php",
  "args": ["/workspace/mcp/a2a/current/bin/a2a-mcp", "--url=https://agent.example.com", "--name=helper", "--server-key=SHA256:<fingerprint>"],
  "env": {"MERCURIUS_A2A_TOKEN": "{PEER_TOKEN}", "MERCURIUS_KEY": "{PEER_KEY}"}
}
```

在智能体所有者共享的 `.mcp.json` 中，该条目还会把对等方共享的模型变成提供方 `mcp-<条目>`。

## 检查

```
composer install
composer check
```

## 许可证

MIT
