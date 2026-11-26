# Скилл для Claude Code

Скилл учит [Claude Code](https://code.claude.com/docs/en/skills) трём вещам:

- **«Поставь счётчик»** — плагин на WordPress или отдельный приёмник на других сайтах. Сначала в режиме проверки, с планом и откатом, изменения на сайте — только после вашего «да».
- **«Проверь счётчик»** — стоит ли скрипт, в каком режиме, доходят ли отправки, что отсеяно. По желанию открывает сайт по проверочной ссылке и убеждается, что отправка принята.
- **«Сверь с Метрикой»** — просмотры по дням или часам, страницы с наибольшей разницей и обращения против целей Метрики. С объяснением, откуда расхождения.

## Установка

Скопируйте папку [`skills/tikho`](../skills/tikho) из репозитория:

- в `~/.claude/skills/tikho` — чтобы скилл работал во всех ваших проектах;
- или в `.claude/skills/tikho` внутри проекта сайта — только для него.

```bash
git clone https://github.com/dockor81/tikho.git
mkdir -p ~/.claude/skills && cp -r tikho/skills/tikho ~/.claude/skills/
```

Скилл срабатывает сам, когда вы просите поставить, проверить или сверить счётчик. Можно вызвать и явно: `/tikho`.

## Что нужно

- **Python 3.8 или новее** — скрипты проверки и сверки работают без дополнительных пакетов.
- **Для живой проверки** — пакет `playwright` с браузером Chromium:
  ```bash
  pip install playwright && python -m playwright install chromium
  ```
- **Ключи — только в переменных окружения:**
  - `TIKHO_EXPORT_KEY` — ключ выгрузки;
  - `TIKHO_TEST_KEY` — проверочный ключ;
  - `YANDEX_METRIKA_TOKEN` — OAuth-токен Метрики с правом чтения статистики.

  Скрипты их не выводят.

## Скрипты без Claude

Скрипты можно запускать и вручную:

```bash
TIKHO_EXPORT_KEY=… python3 skills/tikho/scripts/tikho_check.py --site https://example.ru
TIKHO_EXPORT_KEY=… YANDEX_METRIKA_TOKEN=… python3 skills/tikho/scripts/metrika_compare.py \
  --export https://example.ru/wp-json/tikho/v1/export --counter НОМЕР --from 2026-11-01 --to 2026-11-07
```

Параметры — в справке скриптов (`--help`) и в [SKILL.md](../skills/tikho/SKILL.md).
