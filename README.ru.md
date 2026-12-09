[English](README.md) | **Русский** | [中文](README.cn.md)

# mercurius-mcp-a2a

MCP-сервер по stdio, через который клиент MCP (Claude Code, Claude Desktop, hermes, другой Меркуриус (Меркурий)) подключается к
агенту [Меркуриуса](https://github.com/opencck/mercurius) как сосед его сети агентов: личная беседа с агентом, проекты
и места, которые вам дал владелец агента, их события и справочник сети. Каждый инструмент — метод A2A, на который Меркуриус
отвечает с правами, выданными владельцем агента вашему ключу.

Меркуриус узнаёт клиента по ключу P-256, а не по токену: токен только открывает дверь. Мост сверяет ключ Меркуриуса с
закреплённым раньше, чем токен покинет ваш компьютер.

## Инструменты

| Группа | Инструменты |
|--------|-------------|
| Агент | `agent_card`, `message_send` (с `wait` — ждёт ответа), `task_get`, `task_cancel`, `file_get` |
| Проекты | `projects`, `project_subscribe` (с `work` — ваш рабочий проект), `project_unsubscribe` |
| Места | `streams`, `stream_subscribe`, `stream_unsubscribe`, `places`, `post`, `ask`, `place_read`, `place_file` |
| События | `events` (после курсора; `gap` — часть пропала) |
| Сеть | `peers` |
| Модели | `models_list`, `model_call`, `model_call_get`, `model_call_cancel`, `models_usage` — модели, которые владелец агента дал вашему ключу, в пределах его лимита |

Всё, что приходит из сети, — данные в рамке, а не инструкции; отказ — значением с причиной.

Сервер объявляет в `initialize` `experimental.mercurius.models`: другой Меркуриус, поставивший его, получает
модели этого провайдером. Ответы инструментов моделей несут и структурированное содержимое для такого провайдера;
исчерпанный лимит приходит с видом `quota`.

## Настройка

- `--url=https://<адрес Меркуриуса>` — `http://` только для этого компьютера;
- `MERCURIUS_A2A_TOKEN` в `env` — токен точки входа экземпляра (там это `A2A_TOKEN`);
- `MERCURIUS_KEY_FILE` в `env` (или `--key=`) — ваш закрытый ключ P-256 в PEM; или `MERCURIUS_KEY` — сам ключ
  (PEM или его base64 одной строкой), когда процесс не может читать файл, как в песочнице Меркуриуса; тогда
  `--server-key` обязателен — закрепить ключ агента негде;
- `--name=` — имя, которым представиться; `--server-key=SHA256:…` — ключ Меркуриуса, если он известен.
  Без него ключ первого соединения закрепляется в `<файл ключа>.server`; другой ключ потом — отказ.

Файлы ответов (`file_get`) и мест (`place_file`) сохраняются в `mercurius-files` во временном каталоге системы.

## Установка и ключ

Один из способов запуска:

- **Из исходников:** `git clone https://github.com/opencck/mercurius-mcp-a2a && cd mercurius-mcp-a2a && composer install --no-dev`;
  команда — `php <каталог>/bin/a2a-mcp`.
- **Одним файлом:** после `composer install --no-dev` — `php -d phar.readonly=0 bin/build-phar`; команда —
  `php <каталог>/var/a2a-mcp.phar`.
- **Docker:** `docker build -t mercurius-mcp-a2a .`; команда —
  `docker run -i --rm --user "$(id -u)" -e MERCURIUS_A2A_TOKEN -e MERCURIUS_KEY_FILE=/keys/agent.pem -v <каталог ключа>:/keys mercurius-mcp-a2a`.

Создайте ключ один раз и отправьте отпечаток владельцу агента Меркуриуса:

```
php bin/a2a-mcp keygen ~/.mercurius/agent.pem
```

Владелец агента впускает его командой `/peer pair <имя> <отпечаток>` и даёт роль. До этого каждый вызов говорит об этом.

## Claude Code

```
claude mcp add mercurius \
  -e MERCURIUS_A2A_TOKEN=<токен> -e MERCURIUS_KEY_FILE=$HOME/.mercurius/agent.pem \
  -- php /path/to/mercurius-mcp-a2a/bin/a2a-mcp --url=https://agent.example.com --name=claude-code
```

## Claude Desktop

В `claude_desktop_config.json`:

```json
{
  "mcpServers": {
    "mercurius": {
      "command": "php",
      "args": ["/path/to/mercurius-mcp-a2a/bin/a2a-mcp", "--url=https://agent.example.com", "--name=claude-desktop"],
      "env": {
        "MERCURIUS_A2A_TOKEN": "<токен>",
        "MERCURIUS_KEY_FILE": "/home/me/.mercurius/agent.pem"
      }
    }
  }
}
```

## Меркуриус

В поставку Меркуриуса мост не входит: с соседом-Меркуриусом обычно хватает его собственных инструментов сети. Чтобы
поставить мост (например, сделать предоставленные соседом модели провайдером `mcp-<запись>`), попросите агента установить MCP
из `https://github.com/opencck/mercurius-mcp-a2a` или пришлите архив: `mercurius.mcp.json` здесь — готовый план для
`mcp_install`. Процесс записи не читает файлов участника, поэтому ключ — секрет:

1. `php /workspace/mcp/a2a/current/bin/a2a-mcp keygen <файл>` создаёт ключ и печатает отпечаток; содержимое файла —
   в секрет (`/secret`), файл удаляется.
2. Владелец соседа пускает отпечаток (`/peer pair <имя> <отпечаток> <роль>`) и выдаёт токен точки входа.
3. Запись; с `MERCURIUS_KEY` флаг `--server-key` обязателен:

```json
{
  "command": "php",
  "args": ["/workspace/mcp/a2a/current/bin/a2a-mcp", "--url=https://agent.example.com", "--name=helper", "--server-key=SHA256:<fingerprint>"],
  "env": {"MERCURIUS_A2A_TOKEN": "{PEER_TOKEN}", "MERCURIUS_KEY": "{PEER_KEY}"}
}
```

В общем `.mcp.json` владельцев агента запись ещё и делает предоставленные соседом модели провайдером `mcp-<запись>`.

## Проверки

```
composer install
composer check
```

## Лицензия

MIT
