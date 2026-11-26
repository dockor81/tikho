"""Проверка плагина в настоящем WordPress (база SQLite вместо MySQL) и браузере Chromium.

Запуск: python3 tests/wordpress/test_plugin.py
Нужны PHP 7.4+ с pdo_sqlite и zip, Python-пакет playwright с Chromium.
При первом запуске скачиваются WordPress, модуль SQLite и Contact Form 7 с wordpress.org
в папку TIKHO_TEST_CACHE (по умолчанию ~/.cache/tikho-tests).
"""

import json
import os
import secrets
import shutil
import socket
import sqlite3
import subprocess
import sys
import tempfile
import time
import unittest
import urllib.error
import urllib.request
import zipfile
from pathlib import Path

from playwright.sync_api import sync_playwright

ROOT = Path(__file__).resolve().parents[2]
HERE = Path(__file__).resolve().parent
UA = ('Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 '
      '(KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36')
# Версии и база задаются переменными окружения — так тот же тест проверяет и старый WordPress:
#   TIKHO_WP_VERSION=5.8 TIKHO_CF7_VERSION=5.5.6 TIKHO_WP_DB=mysql TIKHO_MYSQL_HOST=127.0.0.1 …
# Модуль SQLite работает с WordPress 6.4+, для более старых версий нужна MySQL.
WP_VERSION = os.environ.get('TIKHO_WP_VERSION', 'latest')
CF7_VERSION = os.environ.get('TIKHO_CF7_VERSION', 'latest-stable')
DB_MODE = os.environ.get('TIKHO_WP_DB', 'sqlite')
MYSQL = {k: os.environ.get('TIKHO_MYSQL_' + k.upper(), d) for k, d in
         (('host', '127.0.0.1'), ('user', 'root'), ('password', ''), ('name', 'wordpress'))}
WP_ZIP = f'wordpress-{WP_VERSION}.zip'
CF7_ZIP = f'cf7-{CF7_VERSION}.zip'
DOWNLOADS = {
    WP_ZIP: 'https://wordpress.org/latest.zip' if WP_VERSION == 'latest' else f'https://wordpress.org/wordpress-{WP_VERSION}.zip',
    CF7_ZIP: f'https://downloads.wordpress.org/plugin/contact-form-7.{CF7_VERSION}.zip',
}
if DB_MODE == 'sqlite':
    DOWNLOADS['sqlite.zip'] = 'https://downloads.wordpress.org/plugin/sqlite-database-integration.latest-stable.zip'
ADMIN_PASSWORD = 'tikho-test-password'


def free_port():
    with socket.socket() as s:
        s.bind(('127.0.0.1', 0))
        return s.getsockname()[1]


def download(cache):
    folder = cache / 'downloads'
    folder.mkdir(parents=True, exist_ok=True)
    for name, url in DOWNLOADS.items():
        target = folder / name
        if not target.exists():
            partial = target.with_suffix('.part')
            urllib.request.urlretrieve(url, partial)
            partial.rename(target)
    return folder


class TikhoWordPressPlugin(unittest.TestCase):

    @classmethod
    def setUpClass(cls):
        cache = Path(os.environ.get('TIKHO_TEST_CACHE', Path.home() / '.cache' / 'tikho-tests'))
        downloads = download(cache)
        subprocess.run(['php', str(ROOT / 'tools' / 'build-plugin.php')], check=True, stdout=subprocess.DEVNULL)

        cls.tmp = tempfile.TemporaryDirectory()
        tmp = Path(cls.tmp.name)
        cls.wp = tmp / 'wordpress'
        with zipfile.ZipFile(downloads / WP_ZIP) as z:
            z.extractall(tmp)
        plugins = cls.wp / 'wp-content' / 'plugins'
        for name in ([CF7_ZIP, 'sqlite.zip'] if DB_MODE == 'sqlite' else [CF7_ZIP]):
            with zipfile.ZipFile(downloads / name) as z:
                z.extractall(plugins)
        shutil.copytree(ROOT / 'build' / 'tikho', plugins / 'tikho')
        (cls.wp / 'wp-content' / 'mu-plugins').mkdir()
        shutil.copy(HERE / 'mu-plugin.php', cls.wp / 'wp-content' / 'mu-plugins' / 'tikho-tests.php')

        if DB_MODE == 'sqlite':
            db_copy = (plugins / 'sqlite-database-integration' / 'db.copy').read_text(encoding='utf-8')
            db_copy = (db_copy.replace('{SQLITE_IMPLEMENTATION_FOLDER_PATH}', str(plugins / 'sqlite-database-integration'))
                       .replace('{SQLITE_PLUGIN}', 'sqlite-database-integration/load.php'))
            (cls.wp / 'wp-content' / 'db.php').write_text(db_copy, encoding='utf-8')
            database = "define('DB_NAME', 'wordpress');\ndefine('DB_USER', '');\ndefine('DB_PASSWORD', '');\ndefine('DB_HOST', '');"
        else:
            database = '\n'.join(f"define('{c}', {json.dumps(MYSQL[k])});" for c, k in
                                 (('DB_NAME', 'name'), ('DB_USER', 'user'), ('DB_PASSWORD', 'password'), ('DB_HOST', 'host')))

        cls.debug_log = tmp / 'debug.log'
        salts = '\n'.join(f"define('{k}', '{secrets.token_hex(16)}');" for k in (
            'AUTH_KEY', 'SECURE_AUTH_KEY', 'LOGGED_IN_KEY', 'NONCE_KEY',
            'AUTH_SALT', 'SECURE_AUTH_SALT', 'LOGGED_IN_SALT', 'NONCE_SALT'))
        (cls.wp / 'wp-config.php').write_text(f"""<?php
{database}
define('DB_CHARSET', 'utf8mb4');
define('DB_COLLATE', '');
{salts}
$table_prefix = 'wp_';
define('WP_DEBUG', true);
define('WP_DEBUG_LOG', '{cls.debug_log}');
define('WP_DEBUG_DISPLAY', false);
define('DISABLE_WP_CRON', true);
define('WP_HTTP_BLOCK_EXTERNAL', true);
define('AUTOMATIC_UPDATER_DISABLED', true);
if (!defined('ABSPATH')) {{ define('ABSPATH', __DIR__ . '/'); }}
require_once ABSPATH . 'wp-settings.php';
""", encoding='utf-8')

        port = free_port()
        cls.base = f'http://127.0.0.1:{port}'
        cls.setup_step('install')
        cls.pages = json.loads(cls.setup_step('activate'))
        cls.initial = cls.php("""
            return ['settings' => Tikho\\WordPress\\Settings::all(),
                    'cron' => (bool) wp_next_scheduled('tikho_cleanup'),
                    'db' => get_option('tikho_db_version')];""")
        if DB_MODE == 'sqlite':
            # Модуль SQLite 3.x кладёт базу в папку со случайным именем (путь — в database/db-path.php).
            cls.db = next((cls.wp / 'wp-content' / 'database').glob('**/.ht.sqlite'))

        cls.server = subprocess.Popen(
            ['php', '-S', f'127.0.0.1:{port}', '-t', str(cls.wp)],
            env=dict(os.environ, PHP_CLI_SERVER_WORKERS='4'),
            stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
        for _ in range(50):
            try:
                socket.create_connection(('127.0.0.1', port), timeout=0.2).close()
                break
            except OSError:
                time.sleep(0.1)
        cls.pw = sync_playwright().start()
        cls.browser = cls.pw.chromium.launch(
            args=['--disable-blink-features=AutomationControlled', f'--user-agent={UA}'])

    @classmethod
    def tearDownClass(cls):
        cls.browser.close()
        cls.pw.stop()
        cls.server.terminate()
        cls.server.wait()
        cls.tmp.cleanup()

    @classmethod
    def setup_step(cls, step, *extra):
        result = subprocess.run(['php', str(HERE / 'setup.php'), step, str(cls.wp), cls.base, *extra],
                                capture_output=True, text=True)
        if result.returncode != 0:
            raise RuntimeError(f'setup.php {step}: {result.stderr or result.stdout}')
        return result.stdout.strip().splitlines()[-1] if result.stdout.strip() else ''

    @classmethod
    def php(cls, code):
        """Выполняет PHP-код внутри тестового WordPress и возвращает результат return."""
        with tempfile.NamedTemporaryFile('w', suffix='.php', delete=False, encoding='utf-8') as f:
            f.write(code)
        try:
            return json.loads(cls.setup_step('eval', f.name))
        finally:
            os.unlink(f.name)

    @classmethod
    def save_settings(cls, **values):
        return cls.php(f"return Tikho\\WordPress\\Settings::save(json_decode({json.dumps(json.dumps(values))}, true));")

    def setUp(self):
        self.save_settings(mode='on', receiver='fast', exclude_staff=True, forms='', thanks='', ignore='')
        self.sql('DELETE FROM wp_tikho_hits')
        self.sql('DELETE FROM wp_tikho_intake')

    # --- помощники -----------------------------------------------------------

    def sql(self, query):
        if DB_MODE == 'mysql':
            result = subprocess.run(['mysql', '-h', MYSQL['host'], '-u', MYSQL['user'], '-N', '-B', MYSQL['name'], '-e', query],
                                    capture_output=True, text=True, env=dict(os.environ, MYSQL_PWD=MYSQL['password']), check=True)
            rows = []
            for line in result.stdout.splitlines():
                cells = line.split('\t')
                if cells[-1].isdigit():
                    cells[-1] = int(cells[-1])  # последний столбец в запросах теста — число (SUM)
                rows.append(tuple(cells))
            return rows
        con = sqlite3.connect(self.db)
        try:
            with con:
                return con.execute(query).fetchall()
        finally:
            con.close()

    def events(self, test=0):
        rows = self.sql(f'SELECT ev, val, SUM(n) FROM wp_tikho_hits WHERE test = {test} GROUP BY ev, val')
        return {(ev, val): n for ev, val, n in rows}

    def intake(self):
        return {k: n for k, n in self.sql('SELECT k, SUM(n) FROM wp_tikho_intake GROUP BY k')}

    def wait_until(self, check, what, timeout=8):
        deadline = time.time() + timeout
        while time.time() < deadline:
            if check():
                return
            time.sleep(0.15)
        self.fail(f'не дождались: {what}. События: {self.events()} {self.events(1)}, приём: {self.intake()}')

    def page(self, admin=False):
        context = self.browser.new_context(user_agent=UA)
        self.addCleanup(context.close)
        page = context.new_page()
        page.requests = []
        page.on('request', lambda r: page.requests.append(r.url))
        if admin:
            page.goto(self.base + '/wp-login.php')
            page.fill('#user_login', 'admin')
            page.fill('#user_pass', ADMIN_PASSWORD)
            page.click('#wp-submit')
            page.wait_for_url('**/wp-admin/**')
        return page

    def page_url(self, name, query=''):
        return f"{self.base}/?page_id={self.pages[name]}{query}"

    def get(self, path):
        try:
            with urllib.request.urlopen(self.base + path, timeout=10) as r:
                return r.status, json.loads(r.read().decode('utf-8'))
        except urllib.error.HTTPError as e:
            with e:
                return e.code, json.loads(e.read().decode('utf-8'))

    # --- проверки ------------------------------------------------------------

    def test_01_activation(self):
        s = self.initial['settings']
        self.assertEqual(s['mode'], 'test', 'после активации — режим проверки')
        self.assertEqual(len(s['test_key']), 32)
        self.assertEqual(len(s['export_key']), 32)
        self.assertEqual(s['timezone'], 'Europe/Moscow', 'часовой пояс взят из настроек сайта')
        self.assertEqual(s['allowed_hosts'], ['127.0.0.1'], 'свой домен взят из адреса сайта')
        self.assertEqual(s['receiver'], 'fast')
        self.assertTrue(self.initial['cron'], 'ежедневная очистка запланирована')
        self.assertEqual(self.initial['db'], '1')
        query = "SHOW TABLES" if DB_MODE == 'mysql' else "SELECT name FROM sqlite_master WHERE type = 'table'"
        tables = {r[0] for r in self.sql(query)}
        self.assertTrue({'wp_tikho_hits', 'wp_tikho_intake'} <= tables)

    def test_02_test_mode_is_silent_for_visitors(self):
        key = self.save_settings(mode='test')['test_key']
        page = self.page()
        page.goto(self.base + '/')
        page.wait_for_load_state('networkidle')
        self.assertFalse(any('tikho.js' in u for u in page.requests), 'обычный посетитель не загружает скрипт')
        page.goto(self.base + '/?tikho_test=' + key)
        page.goto(self.page_url('contacts'))
        self.wait_until(lambda: self.events(1).get(('view', '')) == 1, 'проверочный просмотр второй страницы')
        self.assertEqual(self.events(1).get(('view', 'entry')), 1)
        self.assertEqual(self.events(), {}, 'в обычной статистике пусто')
        self.assertNotIn('notest', self.intake(), 'лишних отправок нет')

    def test_02a_test_summary_in_admin(self):
        key = self.save_settings(mode='test')['test_key']
        visitor = self.page()
        visitor.goto(self.base + '/?tikho_test=' + key + '&utm_source=test&utm_medium=cpc')
        visitor.click('text=Пример страницы') if visitor.locator('text=Пример страницы').count() else None
        self.wait_until(lambda: self.events(1).get(('view', 'entry')) == 1, 'проверочный визит')
        self.wait_until(lambda: self.intake().get('test:ok'), 'проверочный учёт приёма')
        self.assertNotIn('in', self.intake(), 'рабочий учёт приёма не тронут')
        admin = self.page(admin=True)
        admin.goto(self.base + '/wp-admin/admin.php?page=tikho')
        text = admin.inner_text('.wrap')
        self.assertIn('Что набрала проверка за 14 дней', text)
        self.assertIn('Реклама — 1', text)
        admin.once('dialog', lambda dialog: dialog.accept())  # удаление — с подтверждением
        admin.click('text=Удалить проверочные данные')
        admin.wait_for_selector('.notice-success')
        self.assertEqual(self.events(1), {})
        self.assertEqual([k for k in self.intake() if k.startswith('test:')], [])
        self.assertIn('Проверочных данных за 14 дней нет', admin.inner_text('.wrap'))

    def test_03_fast_receiver(self):
        page = self.page()
        page.goto(self.base + '/')
        self.wait_until(lambda: ('view', 'entry') in self.events(), 'просмотр')
        self.assertTrue(any('/wp-content/plugins/tikho/receive.php' in u for u in page.requests))
        self.wait_until(lambda: self.intake().get('ok') == 1, 'учёт приёма: записано')  # пишется сразу после просмотра

    def test_04_rest_receiver(self):
        self.save_settings(receiver='rest')
        page = self.page()
        page.goto(self.base + '/')
        self.wait_until(lambda: ('view', 'entry') in self.events(), 'просмотр через REST API')
        self.assertTrue(any('tikho/v1/e' in u for u in page.requests))
        self.assertFalse(any('receive.php' in u for u in page.requests))

    def test_05_contact_form_7_counts_only_success(self):
        page = self.page()
        page.goto(self.page_url('contacts'))
        page.click('.wpcf7-submit')  # пустая форма — ошибка проверки, это не заявка
        page.wait_for_selector('.wpcf7-not-valid-tip')
        page.fill('input[name="your-name"]', 'Тест')
        page.fill('input[name="your-email"]', 'test@example.org')
        page.fill('input[name="your-subject"]', 'Проверка')
        page.fill('textarea[name="your-message"]', 'Проверка счётчика')
        page.click('.wpcf7-submit')
        page.wait_for_selector('form.sent')
        form_id = self.pages['cf7_form']
        self.wait_until(lambda: self.events().get(('form', f'cf7:{form_id}')) == 1, 'заявка Contact Form 7')
        time.sleep(0.5)
        forms = {k: n for k, n in self.events().items() if k[0] == 'form'}
        self.assertEqual(forms, {('form', f'cf7:{form_id}'): 1}, 'неудачная попытка не посчитана, удачная — один раз')

    def test_06_form_builders_via_jquery(self):
        page = self.page()
        page.goto(self.page_url('builders'))
        page.wait_for_function('window.jQuery && window.tikho && window.tikho.loaded')
        for button in ('#send-elementor', '#send-wpforms', '#send-plain'):
            page.click(button)
        page.evaluate("""() => {
            jQuery('.elementor-form').trigger('submit_success', {});
            jQuery('.wpforms-form').trigger('wpformsAjaxSubmitSuccess', {});
        }""")
        expected = {('form', 'elementor:Заявка с главной'): 1, ('form', 'wpforms:wpforms-form-12'): 1,
                    ('form', 'plain-form'): 1}
        self.wait_until(lambda: {k: n for k, n in self.events().items() if k[0] == 'form'} == expected,
                        'Elementor и WPForms — по успешной отправке, обычная форма — по нажатию')

    def test_07_staff_is_not_counted(self):
        key = self.initial['settings']['test_key']
        page = self.page(admin=True)
        page.goto(self.base + '/')
        page.wait_for_load_state('networkidle')
        self.assertFalse(any('tikho.js' in u for u in page.requests), 'администратор не считается')
        page.goto(self.base + '/?tikho_test=' + key)
        self.wait_until(lambda: self.events(1).get(('view', 'entry')) == 1, 'администратор по проверочной ссылке')
        self.assertEqual(self.events(), {})

    def test_08_admin_page(self):
        page = self.page()
        page.goto(self.base + '/?utm_source=yandex&utm_medium=cpc')
        page.click('text=Пример страницы') if page.locator('text=Пример страницы').count() else None
        self.wait_until(lambda: ('view', 'entry') in self.events(), 'визит для отчёта')

        admin = self.page(admin=True)
        admin.goto(self.base + '/wp-admin/admin.php?page=tikho')
        self.assertIn('tikho — обезличенный счётчик', admin.inner_text('h1'))
        text = admin.inner_text('.wrap')
        for heading in ('Режим', 'Проверка', 'Последние 14 дней', 'Каналы за 14 дней', 'Приём отправок', 'Настройки', 'Выгрузка'):
            self.assertIn(heading, text)
        self.assertIn('Реклама', text, 'визит из рекламы виден в каналах')

        admin.check('input[name="forms_mode"][value="selector"]')
        admin.fill('input[name="forms_selector"]', '.lead-form')
        admin.fill('input[name="thanks"]', '/spasibo, /thank-you')
        admin.fill('input[name="ignore"]', 'footer > a')
        admin.uncheck('input[name="spa"]')
        admin.fill('input[name="retention_days"]', '90')
        admin.click('text=Сохранить настройки')
        admin.wait_for_selector('.notice-success')
        s = self.php('return Tikho\\WordPress\\Settings::all();')
        self.assertEqual((s['forms'], s['thanks'], s['ignore'], s['spa'], s['retention_days']),
                         ('.lead-form', '/spasibo, /thank-you', 'footer > a', False, 90))
        self.assertTrue(s['exclude_staff'], 'остальные настройки не сбились')

        admin.check('input[name="mode"][value="off"]')
        admin.click('text=Сохранить режим')
        admin.wait_for_selector('.notice-success')
        self.assertEqual(self.php('return Tikho\\WordPress\\Settings::all()["mode"];'), 'off')
        visitor = self.page()
        visitor.goto(self.base + '/')
        self.assertEqual(visitor.locator('#tikho-config, #tikho-loader, #tikho-js').count(), 0, 'выключен — скрипта нет')

        admin.goto(self.base + '/wp-admin/options-privacy.php?tab=policyguide')
        guide = admin.content()  # тексты плагинов в руководстве свёрнуты, поэтому смотрим код страницы
        self.assertIn('обезличенный учёт без cookie и идентификаторов', guide)
        self.assertIn('Согласуйте текст со своим юристом', guide)

    def test_09_export(self):
        page = self.page()
        page.goto(self.base + '/')
        self.wait_until(lambda: ('view', 'entry') in self.events(), 'визит для выгрузки')
        key = self.initial['settings']['export_key']
        self.assertEqual(self.get('/?rest_route=/tikho/v1/export')[0], 403)
        with urllib.request.urlopen(urllib.request.Request(self.base + '/?rest_route=/tikho/v1/export&key=' + self.initial['settings']['export_key']
                                                           )) as response:
            self.assertIn('"timezone":"Europe/Moscow"', response.read().decode('utf-8'), 'выгрузка — читаемым JSON, без \\/')
        try:
            urllib.request.urlopen(self.base + '/?rest_route=/tikho/v1/export')
        except urllib.error.HTTPError as error:
            self.assertIn('Нужен ключ выгрузки', error.read().decode('utf-8'), 'ошибка по-русски, без \\u…')
        self.assertEqual(self.get('/?rest_route=/tikho/v1/export&key=wrong')[0], 403)
        status, data = self.get('/?rest_route=/tikho/v1/export&key=' + key)
        self.assertEqual(status, 200)
        self.assertEqual(data['site'], '127.0.0.1')
        self.assertEqual(data['timezone'], 'Europe/Moscow')
        self.assertTrue(any(h['ev'] == 'view' and h['val'] == 'entry' for h in data['hits']))
        status, summary = self.get('/?rest_route=/tikho/v1/export&format=summary&key=' + key)
        self.assertEqual(summary['visits_by_channel'], {'direct': 1})
        self.assertEqual(self.get('/?rest_route=/tikho/v1/export&from=2026-02-01&to=2026-01-01&key=' + key)[0], 400)

    def test_10_daily_cleanup(self):
        removed = self.php("""
            $store = Tikho\\WordPress\\Plugin::store();
            $old = time() - 500 * 86400;
            $row = ['hr' => intdiv($old, 3600) * 3600, 'ev' => 'view', 'val' => '', 'page' => '/', 'ch' => 'direct',
                    'src' => '', 'us' => '', 'um' => '', 'uc' => '', 'uco' => '', 'ut' => '', 'dev' => 'desktop',
                    'os' => 'windows', 'br' => 'chrome', 'test' => 0, 'n' => 1];
            $store->addHits([$row]);
            $before = count($store->hits(0, time() + 3600, true));
            do_action('tikho_cleanup');
            return [$before, count($store->hits(0, time() + 3600, true))];""")
        self.assertEqual(removed, [1, 0], 'строка старше 400 дней удалена')

    def test_11_no_php_warnings(self):
        log = self.debug_log.read_text(encoding='utf-8') if self.debug_log.exists() else ''
        ours = [line for line in log.splitlines() if 'tikho' in line.lower()]
        self.assertEqual(ours, [], 'в журнале WordPress нет предупреждений плагина')

    def test_12_skill_check_script(self):
        page = self.page()
        page.goto(self.base + '/')
        self.wait_until(lambda: ('view', 'entry') in self.events(), 'визит для проверки скриптом скилла')
        self.wait_until(lambda: self.intake().get('ok') == 1, 'учёт приёма: записано')  # пишется сразу после просмотра
        env = {k: v for k, v in os.environ.items() if k != 'TIKHO_EXPORT_KEY'}
        env['TIKHO_EXPORT_KEY'] = self.initial['settings']['export_key']
        result = subprocess.run([sys.executable, '-I', str(ROOT / 'skills' / 'tikho' / 'scripts' / 'tikho_check.py'),
                                 '--site', self.base, '--days', '1'], capture_output=True, text=True, env=env, timeout=120)
        self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
        self.assertIn('Скрипт на месте (wordpress): включён для всех. Приём: /wp-content/plugins/tikho/receive.php', result.stdout)
        self.assertIn('Записано 1 из 1 отправок', result.stdout)
        self.assertIn('?rest_route=/tikho/v1/export', result.stdout, 'без красивых ссылок выгрузка найдена через rest_route')

    def test_99_uninstall(self):
        result = self.php("""
            uninstall_plugin('tikho/tikho.php');
            global $wpdb;
            return ['tables' => $wpdb->get_col("SHOW TABLES LIKE '%tikho%'"),
                    'settings' => get_option('tikho_settings', null),
                    'cron' => wp_next_scheduled('tikho_cleanup')];""")
        self.assertEqual(result, {'tables': [], 'settings': None, 'cron': False})


if __name__ == '__main__':
    unittest.main(verbosity=2)
