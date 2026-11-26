"""Отдельный приёмник на настоящем веб-сервере: защита служебных файлов и работа с SQLite или MySQL.

В автоматической проверке на GitHub запускается против Apache (.htaccess работают):
  python3 tests/apache/test_apache.py --base http://127.0.0.1/t --dir build/tikho-receiver --db sqlite
  python3 tests/apache/test_apache.py --base http://127.0.0.1/t --dir build/tikho-receiver --db mysql \
      --mysql-dsn 'mysql:host=127.0.0.1;port=3306;dbname=tikho;charset=utf8mb4' --mysql-user root --mysql-password root
С --no-htaccess (встроенный сервер PHP, где .htaccess не действует) проверка закрытых файлов пропускается.
Идёт по шагам инструкции: config.php → report.php (создаёт таблицы) → код на сайт → приём → выгрузка.
"""

import argparse
import base64
import json
import sys
import urllib.error
import urllib.request
from pathlib import Path

UA = ('Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 '
      '(KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36')
TEST_KEY = 'e' * 32
EXPORT_KEY = 'f' * 32
failures = []


def request(url, data=None, headers=None, method=None):
    req = urllib.request.Request(url, data=data, headers={'User-Agent': UA, **(headers or {})}, method=method)
    try:
        with urllib.request.urlopen(req, timeout=20) as response:
            return response.status, response.headers, response.read().decode('utf-8', 'replace')
    except urllib.error.HTTPError as error:
        with error:
            return error.code, error.headers, error.read().decode('utf-8', 'replace')


def check(condition, text):
    print(('✓ ' if condition else '✗ ') + text)
    if not condition:
        failures.append(text)


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument('--base', required=True)
    parser.add_argument('--dir', required=True, help='папка приёмника на диске (туда пишется config.php)')
    parser.add_argument('--db', choices=('sqlite', 'mysql'), default='sqlite')
    parser.add_argument('--mysql-dsn', default='')
    parser.add_argument('--mysql-user', default='')
    parser.add_argument('--mysql-password', default='')
    parser.add_argument('--no-htaccess', action='store_true')
    args = parser.parse_args()
    base = args.base.rstrip('/')
    folder = Path(args.dir)

    if args.db == 'mysql':
        database = {'type': 'mysql', 'dsn': args.mysql_dsn, 'user': args.mysql_user, 'password': args.mysql_password,
                    'prefix': 'tikho_apache_'}
    else:
        database = {'type': 'sqlite', 'file': '__DIR__/data/tikho.sqlite'}
    settings = {'mode': 'on', 'test_key': TEST_KEY, 'export_key': EXPORT_KEY, 'allowed_hosts': ['example.test'],
                'database': database}
    encoded = base64.b64encode(json.dumps(settings).encode('utf-8')).decode('ascii')
    (folder / 'config.php').write_text(
        "<?php\n$s = json_decode(base64_decode('" + encoded + "'), true);\n"
        "if (($s['database']['type'] ?? '') === 'sqlite') { $s['database']['file'] = __DIR__ . '/data/tikho.sqlite'; }\n"
        "return $s;\n", encoding='utf-8')
    print(f'# Приёмник: {base}, база {args.db}\n')

    # Шаг инструкции: report.php проверяет установку и создаёт таблицы
    status, _, html = request(f'{base}/report.php?key={EXPORT_KEY}')
    check(status == 200 and 'Последние 14 дней' in html, f'report.php по ключу открывается и создаёт таблицы ({status})')
    check('Не удалось открыть базу' not in html, 'база открывается')

    status, headers, js = request(f'{base}/load.php')
    check(status == 200 and 'javascript' in (headers.get('Content-Type') or ''), f'load.php отдаёт скрипт ({status})')
    check('"endpoint":"receive.php"' in js, 'в скрипте адрес приёма — рядом со скриптом')
    status, _, js_evil = request(f'{base}/load.php', headers={'Host': 'attacker.example'})
    check('attacker.example' not in js_evil, 'чужой заголовок Host не попадает в скрипт')

    view = json.dumps({'v': 1, 'p': '/ceny', 'm': 'b', 'u': ['yandex', 'cpc', 'test', '', ''], 'e': [['view', 'entry'], ['phone', '1234']]})
    status, _, _ = request(f'{base}/receive.php', data=view.encode('utf-8'), headers={'Origin': 'https://example.test', 'Content-Type': 'text/plain'})
    check(status == 204, f'приём отправки со своего сайта ({status})')
    status, _, _ = request(f'{base}/receive.php', data=view.encode('utf-8'), headers={'Origin': 'https://other.test', 'Content-Type': 'text/plain'})
    check(status == 403, f'отправка с чужого сайта отклонена ({status})')
    status, _, _ = request(f'{base}/receive.php')
    check(status == 405, f'GET к приёму не принимается ({status})')

    status, _, body = request(f'{base}/export.php', headers={'X-Tikho-Key': EXPORT_KEY})
    data = json.loads(body) if status == 200 else {}
    hits = {(h['ev'], h['val'], h['ch']): h['n'] for h in data.get('hits', [])}
    check(hits.get(('view', 'entry', 'ad')) == 1 and hits.get(('phone', '1234', 'ad')) == 1, f'выгрузка: визит из рекламы и звонок записаны ({status})')
    check(request(f'{base}/export.php?key=wrong')[0] == 403, 'выгрузка без верного ключа закрыта')

    if not args.no_htaccess:
        for copy in ('config.php.bak', 'config.php~', 'config.old.php'):
            (folder / copy).write_text('<?php return [];', encoding='utf-8')
        for path in ('config.php', 'config.sample.php', 'bootstrap.php', 'core/Config.php', 'core/autoload.php', 'data/', 'data/.htaccess',
                     'config.php.bak', 'config.php~', 'config.old.php'):
            status = request(f'{base}/{path}')[0]
            check(status == 403, f'{path} закрыт от скачивания ({status})')
        if args.db == 'sqlite':
            check((folder / 'data' / 'tikho.sqlite').exists(), 'файл базы создан в папке data')
            status = request(f'{base}/data/tikho.sqlite')[0]
            check(status == 403, f'файл базы SQLite не скачивается ({status})')

    print()
    if failures:
        print(f'Ошибок: {len(failures)}')
        return 1
    print('Всё в порядке')
    return 0


if __name__ == '__main__':
    sys.exit(main())
