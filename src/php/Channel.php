<?php
declare(strict_types=1);

namespace Tikho;

defined('TIKHO_CORE') || exit;

/**
 * Канал визита: по UTM-меткам, признаку рекламного клика, иначе по домену, с которого пришли.
 */
final class Channel
{
    public const AD = 'ad';
    public const SEARCH = 'search';
    public const AI = 'ai';
    public const SOCIAL = 'social';
    public const EMAIL = 'email';
    public const REF = 'ref';
    public const DIRECT = 'direct';
    public const INTERNAL = 'internal';
    public const OTHER = 'other';

    /** Названия для отчётов. internal — переход по сайту, когда источник визита неизвестен. */
    public const LABELS = [
        self::AD => 'Реклама',
        self::SEARCH => 'Поиск',
        self::AI => 'ИИ-ассистенты',
        self::SOCIAL => 'Соцсети и мессенджеры',
        self::EMAIL => 'Рассылки и почта',
        self::REF => 'Переходы с сайтов',
        self::DIRECT => 'Прямые заходы',
        self::OTHER => 'Другие метки',
        self::INTERNAL => 'Источник неизвестен',
    ];

    private const AD_MEDIUMS = [
        'cpc', 'ppc', 'cpm', 'cpa', 'cpv', 'cpo', 'paid', 'ads', 'display', 'banner',
        'retargeting', 'remarketing', 'paid_social', 'paid-social', 'paidsocial',
    ];
    private const EMAIL_MEDIUMS = ['email', 'e-mail', 'mail', 'newsletter'];
    private const SOCIAL_MEDIUMS = ['social', 'smm', 'social-network', 'social_network', 'post'];
    private const SEARCH_MEDIUMS = ['organic', 'seo'];
    private const REF_MEDIUMS = ['referral', 'partner', 'affiliate'];

    // Домены проверяются вместе с поддоменами. Порядок групп важен: mail.yandex.ru — почта, а не поиск.
    private const AD_HOSTS = ['yabs.yandex.ru', 'an.yandex.ru', 'googleadservices.com', 'doubleclick.net', 'googlesyndication.com'];
    private const EMAIL_HOSTS = [
        'mail.yandex.ru', 'mail.yandex.com', 'mail.yandex.kz', 'mail.yandex.by', 'e.mail.ru', 'touch.mail.ru',
        'mail.google.com', 'outlook.live.com', 'outlook.office.com', 'outlook.office365.com', 'mail.rambler.ru',
    ];
    private const AI_HOSTS = [
        'chatgpt.com', 'chat.openai.com', 'perplexity.ai', 'gemini.google.com', 'copilot.microsoft.com',
        'claude.ai', 'alice.yandex.ru', 'giga.chat', 'chat.deepseek.com', 'grok.com', 'chat.mistral.ai',
    ];
    private const SOCIAL_HOSTS = [
        'vk.com', 'vk.ru', 'ok.ru', 't.me', 'telegram.org', 'facebook.com', 'instagram.com', 'youtube.com',
        'dzen.ru', 'zen.yandex.ru', 'x.com', 't.co', 'twitter.com', 'linkedin.com', 'lnkd.in', 'pinterest.com',
        'tiktok.com', 'rutube.ru', 'reddit.com', 'pikabu.ru', 'threads.net',
    ];
    private const SEARCH_RE = '/^(m\.)?(yandex\.[a-z]{2,3}(\.[a-z]{2})?|ya\.ru|google\.[a-z]{2,3}(\.[a-z]{2})?|bing\.com'
        . '|duckduckgo\.com|go\.mail\.ru|search\.yahoo\.com|yahoo\.com|ecosia\.org|baidu\.com|nova\.rambler\.ru'
        . '|search\.brave\.com|startpage\.com|qwant\.com|naver\.com|seznam\.cz)$/';

    /**
     * @param list<string> $utm source, medium, campaign, content, term
     * @param string $referrer домен, с которого пришли (без www), или пустая строка
     * @param bool $inner переход по своему сайту, а источник визита неизвестен
     * @param bool $adClick в адресе был yclid или gclid
     */
    public static function detect(array $utm, string $referrer, bool $inner, bool $adClick): string
    {
        $source = strtolower($utm[0] ?? '');
        $medium = strtolower($utm[1] ?? '');

        if ($adClick) {
            return self::AD;
        }
        if ($medium !== '') {
            if (in_array($medium, self::AD_MEDIUMS, true) || preg_match('/^(cpc|cpm|cpa|ppc|paid)/', $medium)) {
                return self::AD;
            }
            if (in_array($medium, self::EMAIL_MEDIUMS, true)) {
                return self::EMAIL;
            }
            if (in_array($medium, self::SOCIAL_MEDIUMS, true)) {
                return self::SOCIAL;
            }
            if (in_array($medium, self::SEARCH_MEDIUMS, true)) {
                return self::SEARCH;
            }
            if (in_array($medium, self::REF_MEDIUMS, true)) {
                return self::REF;
            }
        }
        if ($referrer !== '') {
            return self::byHost($referrer);
        }
        if ($source !== '' || $medium !== '') {
            return self::OTHER;
        }
        return $inner ? self::INTERNAL : self::DIRECT;
    }

    /** Канал по домену, с которого пришёл посетитель. */
    public static function byHost(string $host): string
    {
        $host = preg_replace('/^www\./', '', strtolower($host)) ?? '';
        $groups = [
            self::AD => self::AD_HOSTS,
            self::EMAIL => self::EMAIL_HOSTS,
            self::AI => self::AI_HOSTS,
            self::SOCIAL => self::SOCIAL_HOSTS,
        ];
        foreach ($groups as $channel => $hosts) {
            foreach ($hosts as $known) {
                if ($host === $known || substr($host, -strlen($known) - 1) === '.' . $known) {
                    return $channel;
                }
            }
        }
        if (preg_match(self::SEARCH_RE, $host)) {
            return self::SEARCH;
        }
        return self::REF;
    }
}
