"""Проверка демо-страницы для GitHub Pages: python3 tests/site/test_demo.py

Собирает страницу так же, как публикация (site/ + src/tikho.js + обложка), и проверяет в Chromium:
счётчик работает, отправки показываются и никуда не уходят, страница ничего не грузит со сторонних сайтов.
"""

import functools
import shutil
import socket
import subprocess
import tempfile
import threading
import unittest
from http.server import SimpleHTTPRequestHandler, ThreadingHTTPServer
from pathlib import Path

from playwright.sync_api import sync_playwright

ROOT = Path(__file__).resolve().parents[2]
UA = ('Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 '
      '(KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36')


class Quiet(SimpleHTTPRequestHandler):
    def log_message(self, *args):
        pass


class Demo(unittest.TestCase):

    @classmethod
    def setUpClass(cls):
        cls.tmp = tempfile.TemporaryDirectory()
        site = Path(cls.tmp.name) / 'tikho'  # на Pages страница живёт по адресу /tikho/
        shutil.copytree(ROOT / 'site', site)
        if shutil.which('terser'):  # как при публикации на Pages — сжатый скрипт
            subprocess.run(['terser', str(ROOT / 'src' / 'tikho.js'), '--compress', '--mangle', '--comments', '/^!/',
                            '--output', str(site / 'tikho.js')], check=True)
        else:
            shutil.copy(ROOT / 'src' / 'tikho.js', site / 'tikho.js')
        shutil.copy(ROOT / 'docs' / 'images' / 'tikho-cover.png', site / 'tikho-cover.png')
        with socket.socket() as s:
            s.bind(('127.0.0.1', 0))
            port = s.getsockname()[1]
        cls.server = ThreadingHTTPServer(('127.0.0.1', port), functools.partial(Quiet, directory=cls.tmp.name))
        threading.Thread(target=cls.server.serve_forever, daemon=True).start()
        cls.base = f'http://127.0.0.1:{port}/tikho/'
        cls.pw = sync_playwright().start()
        cls.browser = cls.pw.chromium.launch(args=['--disable-blink-features=AutomationControlled', f'--user-agent={UA}'])

    @classmethod
    def tearDownClass(cls):
        cls.browser.close()
        cls.pw.stop()
        cls.server.shutdown()
        cls.server.server_close()
        cls.tmp.cleanup()

    def open(self, query=''):
        context = self.browser.new_context(user_agent=UA, viewport={'width': 1200, 'height': 900})
        self.addCleanup(context.close)
        page = context.new_page()
        page.requests, page.errors = [], []
        page.on('request', lambda r: page.requests.append(r.url))
        page.on('pageerror', lambda e: page.errors.append(str(e)))
        page.on('console', lambda m: page.errors.append(m.text) if m.type == 'error' else None)
        page.goto(self.base + query)
        page.wait_for_selector('#log .chip')
        return page

    def chips(self, page):
        return page.eval_on_selector_all('#log .chip', 'els => els.map(e => e.textContent)')

    def test_counter_events_are_shown(self):
        page = self.open()
        self.assertIn('просмотр · вход', self.chips(page))
        self.assertIn('прямой заход', page.inner_text('#log li .meta'))
        for selector, text in [
            ('a[href^="tel:"]', 'звонок · …1234'),
            ('a[href*="t.me/example_chat"]', 'мессенджер · telegram'),
            ('a[href$="price.pdf"]', 'скачивание · price.pdf'),
            ('[data-tikho-event]', 'своё событие · callback · шапка'),
            ('#request button', 'заявка · request'),
        ]:
            page.click(selector)
            page.wait_for_function('t => [...document.querySelectorAll("#log .chip")].some(e => e.textContent === t)', arg=text)
        count = page.inner_text('#count')
        page.click('.credits a')
        page.wait_for_timeout(300)
        self.assertEqual(page.inner_text('#count'), count, 'ссылка студии в исключениях')
        self.assertEqual(page.url, self.base, 'ссылки демо-сайта никуда не ведут')
        self.assertEqual(page.inner_text('#cookie'), 'нет')
        self.assertIn('прямой заход', page.inner_text('#session'))
        self.assertEqual(page.errors, [], 'ошибок в консоли нет')

    def test_nothing_is_loaded_from_other_sites(self):
        page = self.open()
        page.wait_for_load_state('networkidle')
        foreign = [u for u in page.requests if not u.startswith(self.base) and not u.startswith('data:')]
        self.assertEqual(foreign, [], 'страница ничего не грузит со сторонних сайтов')

    def test_visit_from_ads(self):
        page = self.open('?utm_source=yandex&utm_medium=cpc&utm_campaign=demo')
        self.assertIn('метки yandex / cpc / demo', page.inner_text('#log li .meta'))
        self.assertIn('метки yandex / cpc / demo', page.inner_text('#session'))

    def test_report_example_is_marked(self):
        page = self.open()
        self.assertIn('пример · вымышленные данные', page.inner_text('#report'))

    def test_mobile_has_no_horizontal_scroll(self):
        context = self.browser.new_context(user_agent=UA, viewport={'width': 390, 'height': 844})
        self.addCleanup(context.close)
        page = context.new_page()
        page.goto(self.base)
        self.assertLessEqual(page.evaluate('document.documentElement.scrollWidth'), 390)


if __name__ == '__main__':
    unittest.main(verbosity=2)
