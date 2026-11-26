"""Описание релиза из CHANGELOG.md: python3 tools/release-notes.py 1.0.0

Печатает раздел нужной версии и короткую инструкцию, какой архив брать.
"""

import pathlib
import re
import sys

version = sys.argv[1].lstrip('v')
changelog = (pathlib.Path(__file__).resolve().parents[1] / 'CHANGELOG.md').read_text(encoding='utf-8')
match = re.search(rf'^## \[{re.escape(version)}\][^\n]*\n(.*?)(?=^## \[|\Z)', changelog, re.M | re.S)
if not match:
    sys.exit(f'В CHANGELOG.md нет раздела [{version}]')

print(match.group(1).strip())
print(f"""
### Какой архив скачать

- **WordPress** — `tikho-{version}.zip`: «Плагины → Добавить плагин → Загрузить плагин» (в старых версиях WordPress — «Добавить новый»).
- **Tilda, 1С-Битрикс и другие сайты** — `tikho-receiver-{version}.zip`: папка для хостинга с PHP, инструкция внутри (`README.md`).
- `SHA256SUMS.txt` — контрольные суммы архивов.

Архивы собраны GitHub из кода этой версии. Инструкция для разработчика — [docs/install.md](https://github.com/dockor81/tikho/blob/v{version}/docs/install.md).""")
