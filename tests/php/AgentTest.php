<?php
declare(strict_types=1);

use Tikho\Agent;
use Tikho\Config;

use function Tikho\Tests\same;

use const Tikho\Tests\CHROME_WINDOWS;
use const Tikho\Tests\SAFARI_IPHONE;
use const Tikho\Tests\YANDEX_ANDROID;

return [
    'роботы опознаются и получают короткое имя' => function (): void {
        $cases = [
            'Mozilla/5.0 (compatible; YandexRenderResourcesBot/1.0; +http://yandex.com/bots)' => 'yandexrenderresourcesbot',
            'Mozilla/5.0 (compatible; YandexBot/3.0; +http://yandex.com/bots)' => 'yandexbot',
            'Mozilla/5.0 (Linux; Android 6.0.1; Nexus 5X) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Mobile Safari/537.36 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)' => 'googlebot',
            'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) HeadlessChrome/131.0.0.0 Safari/537.36' => 'headlesschrome',
            'python-requests/2.32.3' => 'python-requests',
            'curl/8.5.0' => 'curl',
            'Go-http-client/1.1' => 'go-http-client',
            'Apache-HttpClient/4.5.14 (Java/17.0.2)' => 'apache-httpclient',
            'Java/1.8.0_401' => 'java',
            'TelegramBot (like TwitterBot)' => 'telegrambot',
            'facebookexternalhit/1.1 (+http://www.facebook.com/externalhit_uatext.php)' => 'facebookexternalhit',
            'Mozilla/5.0 (compatible; UptimeRobot/2.0; http://www.uptimerobot.com/)' => 'uptimerobot',
        ];
        foreach ($cases as $ua => $name) {
            same($name, Agent::bot($ua, Config::DEFAULT_BOTS), $ua);
        }
    },

    'обычные браузеры и телефон Cubot — не роботы' => function (): void {
        foreach ([CHROME_WINDOWS, SAFARI_IPHONE, YANDEX_ANDROID] as $ua) {
            same(null, Agent::bot($ua, Config::DEFAULT_BOTS), $ua);
        }
        $cubot = 'Mozilla/5.0 (Linux; Android 10; CUBOT X30) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Mobile Safari/537.36';
        same(null, Agent::bot($cubot, Config::DEFAULT_BOTS), 'Cubot');
    },

    'пустой список роботов отключает фильтр' => function (): void {
        same(null, Agent::bot('YandexBot/3.0', []));
    },

    'устройство, система и браузер' => function (): void {
        $cases = [
            [CHROME_WINDOWS, 'desktop', 'windows', 'chrome'],
            [SAFARI_IPHONE, 'mobile', 'ios', 'safari'],
            [YANDEX_ANDROID, 'mobile', 'android', 'yandex'],
            ['Mozilla/5.0 (iPad; CPU OS 17_7 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.6 Mobile/15E148 Safari/604.1', 'tablet', 'ios', 'safari'],
            ['Mozilla/5.0 (Linux; Android 13; SM-X200) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36', 'tablet', 'android', 'chrome'],
            ['Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.1 Safari/605.1.15', 'desktop', 'mac', 'safari'],
            ['Mozilla/5.0 (X11; Ubuntu; Linux x86_64; rv:133.0) Gecko/20100101 Firefox/133.0', 'desktop', 'linux', 'firefox'],
            ['Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36 Edg/131.0.0.0', 'desktop', 'windows', 'edge'],
            ['Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/130.0.0.0 Safari/537.36 OPR/115.0.0.0', 'desktop', 'windows', 'opera'],
            ['Mozilla/5.0 (Linux; Android 14; SM-S921B) AppleWebKit/537.36 (KHTML, like Gecko) SamsungBrowser/27.0 Chrome/125.0.0.0 Mobile Safari/537.36', 'mobile', 'android', 'samsung'],
            ['Mozilla/5.0 (iPhone; CPU iPhone OS 18_1 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) CriOS/131.0.6778.73 Mobile/15E148 Safari/604.1', 'mobile', 'ios', 'chrome'],
            ['Mozilla/5.0 (X11; CrOS x86_64 14541.0.0) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36', 'desktop', 'chromeos', 'chrome'],
            ['SomethingStrange/1.0', 'desktop', 'other', 'other'],
            ['Mozilla/5.0 (SMART-TV; LINUX; Tizen 6.0) AppleWebKit/537.36 (KHTML, like Gecko) 76.0.3809.146/6.0 TV Safari/537.36', 'tv', 'linux', 'safari'],
            ['Mozilla/5.0 (Web0S; Linux/SmartTV) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/79.0.3945.79 Safari/537.36 WebAppManager', 'tv', 'linux', 'chrome'],
            ['Mozilla/5.0 (Linux; Android 12; Android TV) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36', 'tv', 'android', 'chrome'],
        ];
        foreach ($cases as [$ua, $device, $os, $browser]) {
            same($device, Agent::device($ua), "устройство: $ua");
            same($os, Agent::os($ua), "система: $ua");
            same($browser, Agent::browser($ua), "браузер: $ua");
        }
    },
];
