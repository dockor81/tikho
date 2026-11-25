<?php
declare(strict_types=1);

use Tikho\Channel;

use function Tikho\Tests\same;

function utm(string $source = '', string $medium = ''): array
{
    return [$source, $medium, '', '', ''];
}

return [
    'UTM-метки важнее домена' => function (): void {
        same('ad', Channel::detect(utm('yandex', 'cpc'), 'yandex.ru', false, false));
        same('ad', Channel::detect(utm('vk', 'cpm'), '', false, false));
        same('ad', Channel::detect(utm('google', 'cpc_search'), '', false, false), 'начинается с cpc');
        same('email', Channel::detect(utm('rassylka', 'email'), 'e.mail.ru', false, false));
        same('social', Channel::detect(utm('telegram', 'social'), '', false, false));
        same('search', Channel::detect(utm('yandex', 'organic'), '', false, false));
        same('ref', Channel::detect(utm('partner_site', 'referral'), '', false, false));
    },

    'рекламный клик без UTM' => function (): void {
        same('ad', Channel::detect(utm(), 'yandex.ru', false, true));
    },

    'незнакомая метка: решает домен, иначе other' => function (): void {
        same('search', Channel::detect(utm('qr', 'offline'), 'ya.ru', false, false));
        same('other', Channel::detect(utm('qr', 'offline'), '', false, false));
        same('other', Channel::detect(utm('qr', 'offline'), '', true, false), 'метка на внутренней ссылке');
    },

    'без меток и без referrer: прямой или внутренний' => function (): void {
        same('direct', Channel::detect(utm(), '', false, false));
        same('internal', Channel::detect(utm(), '', true, false));
    },

    'каналы по доменам' => function (): void {
        $cases = [
            'yandex.ru' => 'search', 'ya.ru' => 'search', 'google.com' => 'search', 'google.co.uk' => 'search',
            'google.com.tr' => 'search', 'www.bing.com' => 'search', 'duckduckgo.com' => 'search', 'go.mail.ru' => 'search',
            'mail.yandex.ru' => 'email', 'e.mail.ru' => 'email', 'mail.google.com' => 'email',
            'chatgpt.com' => 'ai', 'perplexity.ai' => 'ai', 'gemini.google.com' => 'ai', 'alice.yandex.ru' => 'ai', 'giga.chat' => 'ai',
            'vk.com' => 'social', 'away.vk.com' => 'social', 'm.vk.com' => 'social', 't.me' => 'social', 'dzen.ru' => 'social',
            'l.facebook.com' => 'social', 'ok.ru' => 'social', 'youtube.com' => 'social',
            'yabs.yandex.ru' => 'ad', 'googleadservices.com' => 'ad',
            'habr.com' => 'ref', 'example.org' => 'ref', 'notyandex.ru' => 'ref', 'market.yandex.ru' => 'ref',
        ];
        foreach ($cases as $host => $channel) {
            same($channel, Channel::byHost($host), $host);
        }
    },
];
