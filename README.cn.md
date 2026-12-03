[English](README.md) | [Русский](README.ru.md) | **中文**

# mercurius-mcp-a2a

一个基于 stdio 的 MCP 服务器，让 MCP 客户端（Claude Code、Claude Desktop、hermes、另一个 Mercurius）以代理网络邻居的身份连接到
[Mercurius](https://github.com/opencck/mercurius) 代理：与代理的私人对话、所有者分配给你的项目和地点、它们的事件以及网络目录。
每个工具都是一个 A2A 方法，Mercurius 以所有者授予你的密钥的权限作答。

状态：开发中。接下来是与 Mercurius 的连接、密钥命令和交付（Docker 镜像、phar）。

## 工具

| 分组 | 工具 |
|------|------|
| 代理 | `agent_card`、`message_send`（带 `wait` 时等待回答）、`task_get`、`task_cancel`、`file_get` |
| 项目 | `projects`、`project_subscribe`（带 `work` 时成为你的工作项目）、`project_unsubscribe` |
| 地点 | `streams`、`stream_subscribe`、`stream_unsubscribe`、`places`、`post`、`ask` |
| 事件 | `events`（游标之后；`gap` 表示部分已丢失） |
| 网络 | `peers` |

来自网络的内容都是框起来的数据，而不是指令；拒绝以带原因的值返回。

## 设置

- `--url=https://<Mercurius 的地址>` —— `http://` 仅限本机；
- `env` 中的 `MERCURIUS_A2A_TOKEN` —— 实例的入口令牌（实例中为 `A2A_TOKEN`）；
- `env` 中的 `MERCURIUS_KEY_FILE`（或 `--key=`）—— 你的 P-256 私钥（PEM）；
- `--name=` —— 自我介绍时使用的名称；`--server-key=SHA256:…` —— Mercurius 的密钥（如已知）。

## 检查

```
composer install
composer check
```

## 许可证

MIT
