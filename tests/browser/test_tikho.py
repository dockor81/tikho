"""Проверка скрипта tikho в настоящем браузере (Chromium через Playwright).

Запуск: python3 tests/browser/test_tikho.py
Нужны PHP 7.4+ с pdo_sqlite и Python-пакет playwright с установленным Chromium.
"""

import json
import os
import socket
import sqlite3
import subprocess
import tempfile
import time
import unittest
from pathlib import Path

from playwright.sync_api import sync_playwright

ROOT = Path(__file__).resolve().parents[2]
UA = ('Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 '
      '(KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36')


def free_port():
    with socket.socket() as s:
        s.bind(('127.0.0.1', 0))
        return s.getsockname()[1]


class TikhoInBrowser(unittest.TestCase):

    @classmethod
    def setUpClass(cls):
        cls.tmp = tempfile.TemporaryDirectory()
        cls.db = Path(cls.tmp.name) / 'tikho.sqlite'
        cls.config_file = Path(cls.tmp.name) / 'config.json'
        cls.set_config()
        port = free_port()
        cls.base = f'http://127.0.0.1:{port}'
        env = dict(os.environ, TIKHO_DB=str(cls.db), TIKHO_CONFIG=str(cls.config_file),
                   PHP_CLI_SERVER_WORKERS='4')
        cls.server = subprocess.Popen(
            ['php', '-S', f'127.0.0.1:{port}', str(ROOT / 'tests/browser/router.php')],
            env=env, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
        for _ in range(50):
            try:
                socket.create_connection(('127.0.0.1', port), timeout=0.2).close()
                break
            except OSError:
                time.sleep(0.1)
        cls.pw = sync_playwright().start()
        # Строка браузера задаётся для всего браузера: отправки при уходе со страницы Playwright
        # иначе подписывает служебной строкой HeadlessChrome, и фильтр роботов их отсеивает.
        user_agent = f'--user-agent={UA}'
        # Обычный посетитель: без признака navigator.webdriver.
        cls.browser = cls.pw.chromium.launch(args=['--disable-blink-features=AutomationControlled', user_agent])
        # Автоматический браузер: navigator.webdriver = true.
        cls.robot = cls.pw.chromium.launch(args=[user_agent])

    @classmethod
    def tearDownClass(cls):
        cls.browser.close()
        cls.robot.close()
        cls.pw.stop()
        cls.server.terminate()
        cls.server.wait()
        cls.tmp.cleanup()

    @classmethod
    def set_config(cls, **values):
        settings = {'mode': 'on', 'test_key': 'proverka'}
        settings.update(values)
        cls.config_file.write_text(json.dumps(settings), encoding='utf-8')

    def setUp(self):
        self.set_config()
        if self.db.exists():
            with sqlite3.connect(self.db) as con:
                con.execute('DELETE FROM tikho_hits')
                con.execute('DELETE FROM tikho_intake')

    # --- помощники -----------------------------------------------------------

    def query(self, sql):
        if not self.db.exists():
            return []
        with sqlite3.connect(self.db) as con:
            try:
                return con.execute(sql).fetchall()
            except sqlite3.OperationalError:
                return []

    def events(self, test=0):
        rows = self.query(f'SELECT ev, val, SUM(n) FROM tikho_hits WHERE test = {test} GROUP BY ev, val')
        return {(ev, val): n for ev, val, n in rows}

    def views(self):
        rows = self.query("SELECT page, val, ch, src, us, um, uc, test, SUM(n) FROM tikho_hits "
                          "WHERE ev = 'view' GROUP BY page, val, ch, src, us, um, uc, test ORDER BY page, val")
        return [dict(zip(('page', 'val', 'ch', 'src', 'us', 'um', 'uc', 'test', 'n'), r)) for r in rows]

    def channels_of(self, event):
        rows = self.query(f"SELECT ch, src, SUM(n) FROM tikho_hits WHERE ev = '{event}' GROUP BY ch, src")
        return {(ch, src): n for ch, src, n in rows}

    def intake(self):
        return {k: n for k, n in self.query('SELECT k, SUM(n) FROM tikho_intake GROUP BY k')}

    def wait_until(self, check, what, timeout=6):
        deadline = time.time() + timeout
        while time.time() < deadline:
            if check():
                return
            time.sleep(0.1)
        self.fail(f'не дождались: {what}. События: {self.events()} {self.events(1)}, приём: {self.intake()}')

    def page(self, browser=None, user_agent=UA):
        context = (browser or self.browser).new_context(user_agent=user_agent)
        self.addCleanup(context.close)
        return context.new_page()

    def leave(self, page):
        page.goto('about:blank')

    # --- проверки ------------------------------------------------------------

    def test_view_channel_scroll_and_time(self):
        page = self.page()
        page.clock.install()
        page.goto(self.base + '/?utm_source=yandex&utm_medium=cpc&utm_campaign=zima&yclid=1',
                  referer='https://ya.ru/')
        self.wait_until(lambda: ('view', 'entry') in self.events(), 'просмотр')
        self.assertEqual(self.views(), [{'page': '/', 'val': 'entry', 'ch': 'ad', 'src': 'ya.ru', 'us': 'yandex',
                                         'um': 'cpc', 'uc': 'zima', 'test': 0, 'n': 1}])
        self.assertEqual(self.events().get(('early_call', 'до загрузки')), 1, 'вызов tikho() до загрузки скрипта')
        self.wait_until(lambda: self.intake().get('ok') == 1, 'учёт приёма')
        self.assertEqual(self.intake().get('ok'), 1, 'просмотр и ранний вызов — одной отправкой')

        page.evaluate('window.scrollTo(0, document.documentElement.scrollHeight)')
        page.clock.fast_forward(35_000)
        self.leave(page)
        self.wait_until(lambda: ('time', '30') in self.events(), 'время на странице: интервал 30–60 с')
        for step in ('s25', 's50', 's75', 's100'):
            self.assertEqual(self.events().get((step, '')), 1, step)
        self.wait_until(lambda: self.intake().get('via_b') == 2, 'две отправки: при открытии и при уходе')
        self.assertNotIn('via_f', self.intake())

    def test_visit_source_follows_visitor(self):
        # Вход из соцсети, затем страницы сайта: у всех источник визита, вход отмечен один раз.
        tab = self.page()
        tab.goto(self.base + '/news', referer='https://vk.com/')
        tab.goto(self.base + '/about', referer=self.base + '/news')
        tab.goto(self.base + '/news', referer='https://vk.com/')  # обновление страницы входа — не новый визит
        tab.goto(self.base + '/price')                              # набрал адрес в той же вкладке
        # Новый источник в той же вкладке — новый визит.
        tab.goto(self.base + '/?utm_source=rassylka&utm_medium=email')
        tab.goto(self.base + '/contacts', referer=self.base + '/')
        # Новая вкладка без источника — прямой заход; страница сайта без памяти о визите — внутренний переход.
        direct = self.page()
        direct.goto(self.base + '/direct')
        lost = self.page()
        lost.goto(self.base + '/inner', referer=self.base + '/somewhere')
        self.wait_until(lambda: sum(v['n'] for v in self.views()) == 8, 'восемь просмотров')
        got = {(v['page'], v['val'], v['ch'], v['src']): v['n'] for v in self.views()}
        self.assertEqual(got, {
            ('/news', 'entry', 'social', 'vk.com'): 1,
            ('/news', '', 'social', 'vk.com'): 1,
            ('/about', '', 'social', 'vk.com'): 1,
            ('/price', '', 'social', 'vk.com'): 1,
            ('/', 'entry', 'email', ''): 1,
            ('/contacts', '', 'email', ''): 1,
            ('/direct', 'entry', 'direct', ''): 1,
            ('/inner', '', 'internal', ''): 1,
        })

    def test_conversion_on_inner_page_keeps_visit_source(self):
        page = self.page()
        page.goto(self.base + '/?utm_source=yandex&utm_medium=cpc')
        page.goto(self.base + '/about', referer=self.base + '/')
        page.click('#phone')
        self.wait_until(lambda: self.channels_of('phone'), 'звонок')
        self.assertEqual(self.channels_of('phone'), {('ad', ''): 1}, 'звонок со второй страницы — реклама')

    def test_conversions_and_exclusions(self):
        page = self.page()
        page.goto(self.base + '/')
        self.wait_until(lambda: ('view', 'entry') in self.events(), 'просмотр')
        for selector in ('#phone', '#mail', '#tg', '#wa', '#file', '#file-rest', '#custom-inner',
                         '#send', '#find', '#send-ignored', '#tg-footer'):
            page.click(selector)
        expected = {
            ('phone', '1234'): 1, ('email', ''): 1, ('messenger', 'telegram'): 1,
            ('messenger', 'whatsapp'): 1, ('download', 'прайс.pdf'): 1, ('download', 'katalog-2026.pdf'): 1,
            ('callback', 'шапка'): 1,
            ('form', 'request'): 1,
        }
        self.wait_until(lambda: all(self.events().get(k) == n for k, n in expected.items()), 'все обращения')
        time.sleep(0.5)
        got = {k: n for k, n in self.events().items() if k[0] not in ('view', 'early_call')}
        self.assertEqual(got, expected, 'лишнего не посчитано: поиск, подвал, исключённая форма')

    def test_form_builder_counts_only_success(self):
        page = self.page()
        page.goto(self.base + '/')
        page.click('#send-cf7')  # нажатие «Отправить» у Contact Form 7 — ещё не заявка
        time.sleep(0.5)
        self.assertEqual([k for k in self.events() if k[0] == 'form'], [])
        page.evaluate("""document.querySelector('.wpcf7-form').dispatchEvent(
            new CustomEvent('wpcf7mailsent', {bubbles: true, detail: {contactFormId: 7}}))""")
        self.wait_until(lambda: self.events().get(('form', 'cf7:7')) == 1, 'заявка Contact Form 7 после успешной отправки')

    def test_link_click_sends_before_leaving(self):
        page = self.page()
        page.goto(self.base + '/')
        page.evaluate('window.scrollTo(0, document.documentElement.scrollHeight / 2)')
        page.click('#plain')  # тестовая страница не уходит по ссылке — значит, отправил сам клик
        self.wait_until(lambda: ('time', '0') in self.events(), 'время отправлено при клике, до ухода')
        self.assertEqual(self.events().get(('s50', '')), 1)
        page.click('#tg', modifiers=['Control'])
        page.click('#plain', modifiers=['Control'])  # открытие в новой вкладке — со страницы не уходит
        time.sleep(0.3)
        self.assertEqual(self.events().get(('time', '0')), 1, 'время отправляется один раз')

    def test_thank_you_page(self):
        page = self.page()
        page.goto(self.base + '/spasibo/')
        self.wait_until(lambda: ('form', 'thanks') in self.events(), 'обращение со страницы «Спасибо»')

    def test_single_page_app(self):
        page = self.page()
        page.goto(self.base + '/app')
        self.wait_until(lambda: len(self.views()) == 1, 'первый просмотр')
        page.click('#go-catalog')
        self.wait_until(lambda: len(self.views()) == 2, 'просмотр после pushState')
        page.go_back()
        self.wait_until(lambda: sum(v['n'] for v in self.views()) == 3, 'просмотр после «Назад»')
        page.click('#send')
        time.sleep(0.5)
        views = {(v['page'], v['val'], v['ch']): v['n'] for v in self.views()}
        self.assertEqual(views, {('/app', 'entry', 'direct'): 1, ('/app/catalog', '', 'direct'): 1,
                                 ('/app', '', 'direct'): 1}, 'источник визита сохраняется, вход — один')
        self.assertEqual(self.events().get(('time', '0')), 2, 'время за два ушедших просмотра')
        self.assertNotIn(('form', 'request'), self.events(), 'data-forms="none" отключает формы')

    def test_test_mode(self):
        self.set_config(mode='test')
        page = self.page()
        page.goto(self.base + '/')
        self.wait_until(lambda: self.intake().get('notest') == 1, 'отказ без ключа: одна отправка')
        page.goto(self.base + '/?tikho_test=proverka')
        page.wait_for_function('!location.search.includes("tikho_test")')  # ключ убран из адресной строки
        page.goto(self.base + '/about')
        self.wait_until(lambda: len(self.views()) == 2, 'два проверочных просмотра')
        self.assertTrue(all(v['test'] == 1 for v in self.views()), 'помечены как проверочные')
        self.assertEqual({v['page'] for v in self.views()}, {'/', '/about'}, 'ключ помнится до конца вкладки')
        page.goto(self.base + '/?tikho_test=off')
        page.goto(self.base + '/contacts')
        self.wait_until(lambda: self.intake().get('notest', 0) >= 3, 'после off ключ забыт')
        self.assertEqual(len(self.views()), 2)

    def test_automated_browser_sends_only_signal(self):
        page = self.page(browser=self.robot)
        page.goto(self.base + '/kontakty')
        self.wait_until(lambda: self.intake().get('wdp:/kontakty') == 1, 'сигнал автоматического браузера')
        page.click('#phone')
        self.leave(page)
        time.sleep(0.5)
        self.assertEqual(self.events(), {})
        self.assertEqual(self.intake().get('wd'), 1)

    def test_automated_browser_with_test_link_is_counted_as_test(self):
        page = self.page(browser=self.robot)
        page.goto(self.base + '/?tikho_test=proverka')
        page.click('#phone')
        self.wait_until(lambda: self.events(test=1).get(('phone', '1234')) == 1, 'проверочный звонок')
        self.assertEqual(self.events(test=1).get(('view', 'entry')), 1)
        self.assertEqual(self.events(), {}, 'в обычную статистику не попало')
        self.assertNotIn('wd', self.intake())

    def test_automated_browser_with_wrong_key_is_not_counted(self):
        page = self.page(browser=self.robot)
        page.goto(self.base + '/?tikho_test=staryi-klyuch')
        page.click('#phone')
        self.wait_until(lambda: self.intake().get('wd', 0) >= 1, 'автоматический браузер с неверным ключом отсеян')
        self.leave(page)
        time.sleep(0.5)
        self.assertEqual(self.events(), {}, 'в обычную статистику не попало')
        self.assertEqual(self.events(test=1), {}, 'и в проверку тоже')

    def test_bot_user_agent(self):
        page = self.page(user_agent='Mozilla/5.0 (compatible; YandexRenderResourcesBot/1.0; +http://yandex.com/bots)')
        page.goto(self.base + '/')
        self.wait_until(lambda: self.intake().get('bot:yandexrenderresourcesbot') == 1, 'робот в учёте приёма')
        self.assertEqual(self.events(), {})

    def test_fetch_fallback(self):
        page = self.page()
        page.add_init_script('navigator.sendBeacon = function () { return false; };')
        page.goto(self.base + '/')
        self.wait_until(lambda: self.intake().get('via_f') == 1, 'запасная отправка через fetch')
        self.assertEqual(self.events().get(('view', 'entry')), 1)


if __name__ == '__main__':
    unittest.main(verbosity=2)
