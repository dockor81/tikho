"""Проверка отдельного приёмника в браузере: сайт и приёмник на разных адресах, как у сайта на Tilda.

Запуск: python3 tests/receiver/test_receiver.py
Нужны PHP 7.4+ с pdo_sqlite и zip, Python-пакет playwright с Chromium.
"""

import base64
import json
import os
import shutil
import socket
import sqlite3
import subprocess
import tempfile
import time
import unittest
import urllib.error
import urllib.request
from pathlib import Path

from playwright.sync_api import sync_playwright

ROOT = Path(__file__).resolve().parents[2]
UA = ('Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 '
      '(KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36')
TEST_KEY = 'a' * 32
EXPORT_KEY = 'b' * 32


def free_port():
    with socket.socket() as s:
        s.bind(('127.0.0.1', 0))
        return s.getsockname()[1]


def serve(folder, port):
    # opcache выключен: иначе встроенный сервер PHP до 2 секунд отдаёт старый config.php после правки.
    process = subprocess.Popen(['php', '-d', 'opcache.enable=0', '-S', f'127.0.0.1:{port}', '-t', str(folder)],
                               env=dict(os.environ, PHP_CLI_SERVER_WORKERS='4'),
                               stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
    for _ in range(50):
        try:
            socket.create_connection(('127.0.0.1', port), timeout=0.2).close()
            break
        except OSError:
            time.sleep(0.1)
    return process


class TikhoReceiver(unittest.TestCase):

    @classmethod
    def setUpClass(cls):
        subprocess.run(['php', str(ROOT / 'tools' / 'build-receiver.php')], check=True, stdout=subprocess.DEVNULL)
        cls.tmp = tempfile.TemporaryDirectory()
        tmp = Path(cls.tmp.name)
        cls.receiver = tmp / 'receiver'
        shutil.copytree(ROOT / 'build' / 'tikho-receiver', cls.receiver)
        cls.db = cls.receiver / 'data' / 'tikho.sqlite'

        receiver_port, site_port = free_port(), free_port()
        cls.receiver_url = f'http://127.0.0.1:{receiver_port}'
        # Сайт открывается как localhost, приёмник — как 127.0.0.1: разные адреса, как у Tilda и хостинга.
        cls.site_url = f'http://localhost:{site_port}'
        site = tmp / 'site'
        site.mkdir()
        (site / 'index.html').write_text(f"""<!doctype html><html lang="ru"><head><meta charset="utf-8">
<script src="//127.0.0.1:{receiver_port}/load.php" defer></script></head>
<body><a id="phone" href="tel:+79000001234">Позвонить</a>
<form id="request" onsubmit="return false"><button id="send">Отправить</button></form>
<script>document.addEventListener('click', function (e) {{ if (e.target.closest('a')) e.preventDefault(); }});</script>
</body></html>""", encoding='utf-8')
        (site / 'spasibo').mkdir()
        shutil.copy(site / 'index.html', site / 'spasibo' / 'index.html')

        cls.servers = [serve(cls.receiver, receiver_port), serve(site, site_port)]
        cls.pw = sync_playwright().start()
        cls.browser = cls.pw.chromium.launch(
            args=['--disable-blink-features=AutomationControlled', f'--user-agent={UA}'])

    @classmethod
    def tearDownClass(cls):
        cls.browser.close()
        cls.pw.stop()
        for server in cls.servers:
            server.terminate()
            server.wait()
        cls.tmp.cleanup()

    def configure(self, **values):
        settings = {'mode': 'on', 'test_key': TEST_KEY, 'export_key': EXPORT_KEY, 'allowed_hosts': ['localhost'],
                    'database': {'type': 'sqlite', 'file': str(self.db)}, 'thanks': '/spasibo'}
        settings.update(values)
        encoded = base64.b64encode(json.dumps(settings).encode('utf-8')).decode('ascii')
        (self.receiver / 'config.php').write_text(
            f"<?php\nreturn json_decode(base64_decode('{encoded}'), true);\n", encoding='utf-8')

    def setUp(self):
        self.configure()
        if self.db.exists():
            self.sql('DELETE FROM tikho_hits')
            self.sql('DELETE FROM tikho_intake')

    # --- помощники -----------------------------------------------------------

    def sql(self, query, params=()):
        con = sqlite3.connect(self.db)
        try:
            with con:
                return con.execute(query, params).fetchall()
        except sqlite3.OperationalError:
            return []
        finally:
            con.close()

    def events(self, test=0):
        rows = self.sql('SELECT ev, val, SUM(n) FROM tikho_hits WHERE test = ? GROUP BY ev, val', (test,))
        return {(ev, val): n for ev, val, n in rows}

    def intake(self):
        return {k: n for k, n in self.sql('SELECT k, SUM(n) FROM tikho_intake GROUP BY k')}

    def wait_until(self, check, what, timeout=6):
        deadline = time.time() + timeout
        while time.time() < deadline:
            if check():
                return
            time.sleep(0.1)
        self.fail(f'не дождались: {what}. События: {self.events()} {self.events(1)}, приём: {self.intake()}')

    def page(self):
        context = self.browser.new_context(user_agent=UA)
        self.addCleanup(context.close)
        page = context.new_page()
        page.requests = []
        page.on('request', lambda r: page.requests.append(r.url))
        return page

    def fetch(self, path, headers=None, data=None):
        request = urllib.request.Request(self.receiver_url + path, headers=headers or {}, data=data)
        try:
            with urllib.request.urlopen(request, timeout=10) as r:
                return r.status, r.headers, r.read().decode('utf-8')
        except urllib.error.HTTPError as e:
            with e:
                return e.code, e.headers, e.read().decode('utf-8')

    # --- проверки ------------------------------------------------------------

    def test_setup_page_until_keys_are_set(self):
        self.configure(test_key='ЗАМЕНИТЕ-КЛЮЧ-ПРОВЕРКИ', export_key='ЗАМЕНИТЕ-КЛЮЧ-ВЫГРУЗКИ')
        status, _, html = self.fetch('/report.php')
        self.assertEqual(status, 200)
        self.assertIn('Задайте в config.php два разных ключа', html)
        self.assertRegex(html, r'[0-9a-f]{32} и [0-9a-f]{32}', 'страница предлагает случайные ключи')
        status, _, _ = self.fetch('/export.php?key=' + urllib.request.quote('ЗАМЕНИТЕ-КЛЮЧ-ВЫГРУЗКИ'))
        self.assertEqual(status, 403, 'ключ-заглушка из образца не открывает выгрузку')

    def test_missing_config(self):
        (self.receiver / 'config.php').unlink()
        status, _, html = self.fetch('/report.php')
        self.assertIn('скопируйте config.sample.php в config.php', html)
        status, headers, js = self.fetch('/load.php')
        self.assertIn('не настроен', js)
        self.assertEqual(self.fetch('/receive.php', data=b'{}')[0], 500)

    def test_counts_from_another_site(self):
        page = self.page()
        page.goto(self.site_url + '/?utm_source=vk&utm_medium=cpc')
        self.wait_until(lambda: ('view', 'entry') in self.events(), 'просмотр с другого адреса')
        page.click('#phone')
        page.click('#send')
        self.wait_until(lambda: self.events().get(('phone', '1234')) == 1, 'звонок')
        self.wait_until(lambda: self.events().get(('form', 'request')) == 1, 'заявка')
        self.assertTrue(any('127.0.0.1' in u and 'receive.php' in u for u in page.requests))
        channel = self.sql("SELECT DISTINCT ch FROM tikho_hits WHERE ev = 'phone'")
        self.assertEqual(channel, [('ad',)])
        page.goto(self.site_url + '/spasibo/')
        self.wait_until(lambda: self.events().get(('form', 'thanks')) == 1, 'страница «Спасибо»')

    def test_test_mode_is_silent_for_visitors(self):
        self.configure(mode='test')
        page = self.page()
        page.goto(self.site_url + '/')
        page.wait_for_load_state('networkidle')
        time.sleep(0.3)
        self.assertFalse(any('receive.php' in u for u in page.requests), 'обычный посетитель ничего не отправляет')
        page.goto(self.site_url + '/?tikho_test=' + TEST_KEY)
        page.goto(self.site_url + '/spasibo/')
        self.wait_until(lambda: self.events(1).get(('view', '')) == 1, 'проверочный просмотр второй страницы')
        self.assertEqual(self.events(), {})
        self.assertNotIn('notest', self.intake())

    def test_off_mode(self):
        self.configure(mode='off')
        status, headers, js = self.fetch('/load.php')
        self.assertEqual(status, 200)
        self.assertIn('выключен', js)
        self.assertLess(len(js), 100)

    def test_script_headers(self):
        status, headers, js = self.fetch('/load.php')
        self.assertEqual(headers['Content-Type'], 'application/javascript; charset=utf-8')
        self.assertEqual(headers['Cache-Control'], 'public, max-age=300')
        self.assertIn('"endpoint":"receive.php"', js, 'адрес приёма — рядом со скриптом, не из заголовка Host')
        self.assertIn('"thanks":"/spasibo"', js)

    def test_foreign_site_is_rejected(self):
        self.configure(allowed_hosts=['example.org'])
        page = self.page()
        page.goto(self.site_url + '/')
        self.wait_until(lambda: self.intake().get('origin') == 1, 'отказ чужому сайту')
        self.assertEqual(self.events(), {})

    def test_report_page(self):
        page = self.page()
        page.goto(self.site_url + '/?utm_source=yandex&utm_medium=cpc')
        self.wait_until(lambda: ('view', 'entry') in self.events(), 'визит для отчёта')
        report = self.page()
        report.goto(self.receiver_url + '/report.php')
        report.fill('input[name="key"]', 'неверный')
        report.click('button[type="submit"]')
        self.assertIn('Ключ не подошёл', report.inner_text('body'))
        report.fill('input[name="key"]', EXPORT_KEY)
        report.click('button[type="submit"]')
        text = report.inner_text('body')
        for part in ('Код для сайта', 'Последние 14 дней', 'Каналы за 14 дней', 'Реклама', 'Приём отправок', 'Проверка установки'):
            self.assertIn(part, text)
        self.assertIn('load.php" defer></script>', text)
        self.assertIn('window.tikho=window.tikho||function(){(tikho.q=tikho.q||[]).push(arguments)}', text, 'в коде для сайта есть заглушка для ранних вызовов')
        self.assertIn('?tikho_test=' + TEST_KEY, text)

        self.configure(mode='test')
        tester = self.page()
        tester.goto(self.site_url + '/?tikho_test=' + TEST_KEY)
        self.wait_until(lambda: self.events(1), 'проверочные данные')
        self.wait_until(lambda: self.intake().get('test:ok'), 'проверочный учёт приёма')
        report.reload()
        text = report.inner_text('body')
        self.assertIn('Что набрала проверка', text)
        self.assertIn('Отправки', text)
        report.once('dialog', lambda dialog: dialog.accept())  # удаление — с подтверждением
        report.click('text=Удалить проверочные данные')
        self.assertIn('Проверочные данные удалены', report.inner_text('body'))
        self.assertEqual(self.events(1), {})
        self.assertEqual([k for k in self.intake() if k.startswith('test:')], [], 'проверочный учёт приёма тоже удалён')
        self.assertNotIn('Что набрала проверка', report.inner_text('body'))

    def test_export(self):
        page = self.page()
        page.goto(self.site_url + '/')
        self.wait_until(lambda: ('view', 'entry') in self.events(), 'визит для выгрузки')
        self.assertEqual(self.fetch('/export.php')[0], 403)
        self.assertEqual(self.fetch('/export.php?key=wrong')[0], 403)
        status, headers, body = self.fetch('/export.php', headers={'X-Tikho-Key': EXPORT_KEY})
        self.assertEqual(status, 200)
        self.assertEqual(headers['Cache-Control'], 'no-store')
        data = json.loads(body)
        self.assertEqual(data['mode'], 'on')
        self.assertEqual(data['site'], 'localhost', 'поле site — первый из своих доменов')
        self.assertFalse(any(row['key'].startswith('test:') for row in data['intake']), 'без test=1 проверки в выгрузке нет')
        self.assertEqual(self.fetch('/export.php?from=26.11.2026&key=' + EXPORT_KEY)[0], 400, 'неверная дата — ошибка')
        self.assertTrue(any(h['ev'] == 'view' and h['val'] == 'entry' for h in data['hits']))
        status, _, body = self.fetch('/export.php?format=summary&key=' + EXPORT_KEY)
        self.assertEqual(json.loads(body)['visits_by_channel'], {'direct': 1})

    def test_daily_cleanup_without_cron(self):
        page = self.page()
        page.goto(self.site_url + '/')
        self.wait_until(lambda: ('view', 'entry') in self.events(), 'первый визит')
        old = (int(time.time()) - 500 * 86400) // 3600 * 3600
        self.sql("INSERT INTO tikho_hits (k, hr, ev, page, ch, n) VALUES ('old', ?, 'view', '/', 'direct', 1)", (old,))
        self.sql("DELETE FROM tikho_intake WHERE k = 'cleanup'")
        page.goto(self.site_url + '/spasibo/')
        self.wait_until(lambda: self.intake().get('cleanup') == 1, 'отметка суточной очистки')
        self.wait_until(lambda: not self.sql("SELECT 1 FROM tikho_hits WHERE k = 'old'"), 'старые данные удалены')
        page.goto(self.site_url + '/')
        time.sleep(0.5)
        self.assertEqual(self.intake().get('cleanup'), 1, 'очистка — один раз в сутки')

    def test_database_folder_is_created(self):
        folder = Path(self.tmp.name) / 'outside' / 'tikho-data'
        self.configure(database={'type': 'sqlite', 'file': str(folder / 'tikho.sqlite')})
        status, _, html = self.fetch('/report.php?key=' + EXPORT_KEY)
        self.assertEqual(status, 200)
        self.assertNotIn('Не удалось открыть базу', html)
        self.assertTrue((folder / 'tikho.sqlite').exists(), 'папка для базы создана сама')

    def test_build_contents(self):
        for name in ('.htaccess', 'data/.htaccess', 'core/.htaccess', 'config.sample.php', 'README.md', 'LICENSE', 'tikho.js'):
            self.assertTrue((ROOT / 'build' / 'tikho-receiver' / name).exists(), name)
        self.assertFalse((ROOT / 'build' / 'tikho-receiver' / 'config.php').exists(), 'свои настройки в сборку не попадают')


if __name__ == '__main__':
    unittest.main(verbosity=2)
