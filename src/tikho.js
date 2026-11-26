/*! tikho — обезличенный учёт посещаемости без cookie и идентификаторов | MIT | github.com/dockor81/tikho */
/*
 * Подключение:
 *   <script src="/путь/tikho.js" data-endpoint="/адрес-приёмника" defer></script>
 *
 * Необязательные настройки (атрибуты того же тега):
 *   data-ignore  — CSS-селектор: клики и формы внутри этих элементов не считаются.
 *                  Плюс всегда работает атрибут data-tikho-ignore на любом элементе.
 *   data-forms   — CSS-селектор форм, отправку которых считать обращением (по умолчанию все,
 *                  кроме форм поиска). "none" — не считать формы автоматически.
 *   data-thanks  — начала адресов страниц «Спасибо» через запятую: /spasibo,/thank-you
 *   data-spa     — "0", чтобы не отслеживать смену страниц без перезагрузки.
 * Те же настройки можно передать объектом до загрузки скрипта (так делает плагин WordPress):
 *   window.tikhoConfig = { endpoint: '/…', ignore: '…', forms: '…', thanks: '…', spa: '1' };
 *
 * Формы Contact Form 7, WPForms, Elementor и Fluent Forms считаются по успешной отправке,
 * остальные — по нажатию «Отправить». Точнее всего — страница «Спасибо» или tikho('form') в коде сайта.
 *
 * Свои события:
 *   tikho('callback')            — из кода сайта;
 *   <button data-tikho-event="callback">  — без кода, по клику.
 * Чтобы вызовы до загрузки скрипта не терялись, поставьте выше в коде страницы:
 *   <script>window.tikho=window.tikho||function(){(tikho.q=tikho.q||[]).push(arguments)}</script>
 *
 * Проверка до включения для всех: откройте сайт со ссылкой ?tikho_test=КЛЮЧ, отключить — ?tikho_test=off.
 *
 * Что хранится в браузере: только в памяти вкладки (sessionStorage), до её закрытия, —
 * источник визита (UTM-метки, сайт-источник, признак рекламного клика), чтобы обращения
 * на следующих страницах относились к нему же, и проверочный ключ. Cookie и идентификаторов нет.
 */
(function (w, d) {
  'use strict';

  var early = w.tikho;
  if (early && early.loaded) return;

  var nav = w.navigator;
  var loc = w.location;
  var script = d.currentScript || d.querySelector('script[data-endpoint]');
  // Настройки: из window.tikhoConfig (так их передаёт плагин WordPress — атрибуты тега теряются,
  // если плагин оптимизации склеивает скрипты), иначе из data-атрибутов тега.
  var conf = w.tikhoConfig || {};
  var data = (script && script.dataset) || {};
  function option(name) {
    return conf[name] == null ? data[name] : String(conf[name]);
  }
  var endpoint = option('endpoint');
  // Адрес приёма без «/» в начале (так его отдаёт load.php приёмника) — рядом с самим скриптом,
  // а не из заголовков запроса: так его нельзя подменить через кэширующий прокси.
  if (endpoint && !/^(https?:)?\/\//i.test(endpoint) && endpoint.charAt(0) !== '/' && script && script.src) {
    try {
      endpoint = new URL(endpoint, script.src).href;
    } catch (e) { /* оставляем как есть */ }
  }

  var VISIT_KEY = 'tikho_visit';
  var VISIT_TTL = 30 * 60 * 1000; // визит заканчивается после 30 минут без просмотров
  var STEPS = [25, 50, 75, 100];
  var TIME_STEPS = [0, 10, 30, 60, 120, 180, 300, 600, 1200, 1800];
  var FILE_RE = /\.(pdf|docx?|xlsx?|pptx?|odt|ods|rtf|csv|zip|rar|7z)$/i;
  var NAME_RE = /^[a-z][a-z0-9_]{0,31}$/;
  var RESERVED = { view: 1, time: 1, s25: 1, s50: 1, s75: 1, s100: 1 };
  var MESSENGER_HOSTS = {
    't.me': 'telegram', 'telegram.me': 'telegram', 'telegram.dog': 'telegram',
    'wa.me': 'whatsapp', 'api.whatsapp.com': 'whatsapp', 'web.whatsapp.com': 'whatsapp',
    'chat.whatsapp.com': 'whatsapp', 'vk.me': 'vk', 'max.ru': 'max'
  };
  var MESSENGER_SCHEMES = { 'tg:': 'telegram', 'whatsapp:': 'whatsapp', 'viber:': 'viber' };

  function warn(text) {
    if (w.console && console.warn) console.warn('tikho: ' + text);
  }

  if (!endpoint) {
    warn('не указан адрес приёмника: добавьте data-endpoint в тег скрипта');
    return;
  }

  function now() {
    return new Date().getTime();
  }

  function cut(value, max) {
    return String(value == null ? '' : value).replace(/[\u0000-\u001f\u007f]/g, '').trim().slice(0, max);
  }

  function bareHost(hostname) {
    return String(hostname || '').toLowerCase().replace(/^www\./, '');
  }

  function parse(url) {
    try {
      return new URL(url, loc.href);
    } catch (e) {
      return null;
    }
  }

  function selector(value, fallback) {
    if (!value) return fallback;
    try {
      d.querySelector(value);
      return value;
    } catch (e) {
      warn('неверный CSS-селектор «' + value + '», настройка не применена');
      return fallback;
    }
  }

  var userIgnore = selector(option('ignore'), '');
  var IGNORE = userIgnore ? userIgnore + ', [data-tikho-ignore]' : '[data-tikho-ignore]';
  var FORMS = option('forms') === 'none' ? '' : selector(option('forms'), 'form');
  var THANKS = cut(option('thanks'), 1000).split(',').map(function (s) { return s.trim(); }).filter(Boolean);
  var SPA = option('spa') !== '0';

  // Формы конструкторов считаются по успешной отправке, а не по нажатию кнопки:
  // так в заявки не попадают попытки с ошибками. dom — событие браузера, jq — событие jQuery.
  var BUILDERS = [
    { name: 'cf7', sel: '.wpcf7-form', dom: 'wpcf7mailsent' },
    { name: 'wpforms', sel: '.wpforms-form', jq: 'wpformsAjaxSubmitSuccess' },
    { name: 'elementor', sel: '.elementor-form', jq: 'submit_success' },
    { name: 'fluent', sel: '.frm-fluent-form', jq: 'fluentform_submission_success' }
  ];

  function pagePath() {
    var path = loc.pathname || '/';
    try {
      path = decodeURI(path);
    } catch (e) { /* оставляем как есть */ }
    return cut(path, 255) || '/';
  }

  // Отправка: sendBeacon с типом text/plain не требует предварительного CORS-запроса.
  // Если браузер отказал, пробуем fetch с keepalive. Способ отправки попадает в учёт приёма.
  function post(data) {
    var sent = false;
    data.m = 'b';
    try {
      sent = !!(nav.sendBeacon && nav.sendBeacon(endpoint, JSON.stringify(data)));
    } catch (e) {
      sent = false;
    }
    if (sent) return;
    data.m = 'f';
    try {
      w.fetch(endpoint, {
        method: 'POST',
        body: JSON.stringify(data),
        keepalive: true,
        mode: 'no-cors',
        credentials: 'omit'
      });
    } catch (e) { /* отправить больше нечем */ }
  }

  function readTestKey() {
    var key = '';
    var match = /[?&]tikho_test=([^&#]*)/.exec(loc.search);
    try {
      if (match) {
        key = decodeURIComponent(match[1]);
        if (!key || key === 'off') {
          w.sessionStorage.removeItem('tikho_test');
          key = '';
        } else {
          w.sessionStorage.setItem('tikho_test', key);
        }
      } else {
        key = w.sessionStorage.getItem('tikho_test') || '';
      }
    } catch (e) {
      if (key === 'off') key = '';
    }
    // Ключ из адресной строки убираем: иначе он осядет в Метрике, журналах сервера и истории браузера.
    if (match && w.history && w.history.replaceState) {
      try {
        var clean = new URL(loc.href);
        clean.searchParams.delete('tikho_test');
        w.history.replaceState(w.history.state, '', clean.pathname + clean.search + clean.hash);
      } catch (e) { /* не страшно */ }
    }
    key = cut(key, 64);
    if (key && w.console && console.info) {
      console.info('tikho: режим проверки включён. Отключить: ?tikho_test=off');
    }
    return key;
  }

  var testKey = readTestKey();

  // Автоматический браузер (проверки, парсеры): только сигнал, без учёта посещения.
  // С проверочной ссылкой считается как проверочный визит — так работают автопроверки счётчика.
  // Но только с обычной строкой браузера: «HeadlessChrome» приёмник отсеет как робота раньше,
  // чем проверит ключ. В Playwright строку задают при запуске браузера (--user-agent), а не только
  // для вкладки: отправки при уходе со страницы уходят уже без подмены.
  if (nav.webdriver && !testKey) {
    post({ v: 1, wd: 1, p: pagePath() });
    w.tikho = function () {};
    w.tikho.loaded = true;
    return;
  }

  var visit = null; // источник текущего визита: { u: метки, r: сайт-источник, a: рекламный клик }
  var view = null;  // текущий просмотр страницы
  var queue = [];

  function loadVisit() {
    try {
      var saved = JSON.parse(w.sessionStorage.getItem(VISIT_KEY) || 'null');
      if (saved && typeof saved === 'object' && now() - (saved.t || 0) < VISIT_TTL) return saved;
    } catch (e) { /* память вкладки недоступна */ }
    return null;
  }

  function saveVisit() {
    try {
      w.sessionStorage.setItem(VISIT_KEY, JSON.stringify({ u: visit.u, r: visit.r, a: visit.a, t: now() }));
    } catch (e) { /* память вкладки недоступна */ }
  }

  function sameSource(x, y) {
    return JSON.stringify([x.u || null, x.r || '', x.a ? 1 : 0]) === JSON.stringify([y.u || null, y.r || '', y.a ? 1 : 0]);
  }

  // Источник визита: определяется на странице входа и действует на следующих страницах вкладки,
  // пока посетитель не придёт с другим источником или не пропадёт на 30 минут.
  // Возвращает true, если это вход — начало нового визита.
  function resolveVisit(sameDocument) {
    if (sameDocument && visit) {
      if (!visit.i) saveVisit();
      return false;
    }
    var params = new URLSearchParams(loc.search);
    var own = bareHost(loc.hostname);
    var ref = '';
    if (d.referrer) {
      var refUrl = parse(d.referrer);
      ref = refUrl ? bareHost(refUrl.hostname) : '';
    }
    var utm = ['utm_source', 'utm_medium', 'utm_campaign', 'utm_content', 'utm_term'].map(function (name) {
      return cut(params.get(name), 100);
    });
    var found = {
      u: utm.join('') ? utm : null,
      r: ref && ref !== own ? cut(ref, 100) : '',
      a: params.has('yclid') || params.has('gclid') ? 1 : 0
    };
    var saved = loadVisit();
    var entry;
    if (found.u || found.r || found.a) {
      entry = !(saved && sameSource(saved, found)); // обновление страницы входа — не новый визит
      visit = found;
    } else if (saved) {
      entry = false;
      visit = saved;
    } else if (ref && ref === own) {
      // Переход по сайту, а источник неизвестен: вкладка открыта заново или память недоступна.
      visit = { u: null, r: '', a: 0, i: 1 };
      return false;
    } else {
      entry = true;
      visit = { u: null, r: '', a: 0 };
    }
    saveVisit();
    return entry;
  }

  function newView(sameDocument) {
    var entry = resolveVisit(sameDocument);
    view = {
      p: pagePath(),
      entry: entry,
      scroll: {},
      shownMs: 0,
      shownAt: d.visibilityState === 'hidden' ? 0 : now(),
      timeSent: false
    };
  }

  function flush() {
    if (!view || !visit || !queue.length) return;
    var data = { v: 1, p: view.p, e: queue };
    queue = [];
    if (visit.r) data.r = visit.r;
    if (visit.i) data.i = 1;
    if (visit.u) data.u = visit.u;
    if (visit.a) data.a = 1;
    if (testKey) data.k = testKey;
    // Автоматический браузер по проверочной ссылке: приёмник запишет его как проверку,
    // а с неверным или старым ключом — отсеет, как и без ключа.
    if (nav.webdriver) data.wd = 1;
    post(data);
  }

  function track(name, value, immediately) {
    value = cut(value, 100);
    queue.push(value ? [name, value] : [name]);
    if (immediately || queue.length >= 20) flush();
  }

  function measureScroll() {
    var root = d.documentElement;
    var body = d.body;
    if (!view || !root) return;
    var full = Math.max(root.scrollHeight, body ? body.scrollHeight : 0);
    var seen = (w.pageYOffset || root.scrollTop || 0) + (w.innerHeight || root.clientHeight || 0);
    var percent = full > 0 ? (seen / full) * 100 : 100;
    STEPS.forEach(function (step) {
      if (!view.scroll[step] && percent >= (step === 100 ? 98 : step)) {
        view.scroll[step] = 1;
        track('s' + step);
      }
    });
  }

  var scrollPending = false;
  function onScroll() {
    if (scrollPending) return;
    scrollPending = true;
    var run = function () {
      scrollPending = false;
      measureScroll();
    };
    if (w.requestAnimationFrame) w.requestAnimationFrame(run);
    else setTimeout(run, 100);
  }

  function timeStep(seconds) {
    var step = 0;
    for (var i = 0; i < TIME_STEPS.length; i++) {
      if (seconds >= TIME_STEPS[i]) step = TIME_STEPS[i];
    }
    return String(step);
  }

  // Уход со страницы: досчитываем прокрутку, отправляем время (один раз за просмотр) и всё накопленное.
  function leave(skipScroll) {
    if (!view) return;
    if (view.shownAt) {
      view.shownMs += now() - view.shownAt;
      view.shownAt = 0;
    }
    if (!skipScroll) measureScroll();
    if (!view.timeSent) {
      view.timeSent = true;
      track('time', timeStep(view.shownMs / 1000));
    }
    flush();
  }

  // Начало просмотра. calls — вызовы tikho() до загрузки скрипта: уходят одной отправкой с просмотром.
  function startView(sameDocument, calls) {
    newView(sameDocument);
    track('view', view.entry ? 'entry' : '');
    for (var i = 0; i < THANKS.length; i++) {
      if (view.p.indexOf(THANKS[i]) === 0) {
        track('form', 'thanks');
        break;
      }
    }
    for (var j = 0; calls && j < calls.length; j++) event(calls[j][0], calls[j][1], true);
    flush();
  }

  function onRoute() {
    if (!view || pagePath() === view.p) return;
    leave(true);
    startView(true);
  }

  function ignored(el) {
    try {
      return !!el.closest(IGNORE);
    } catch (e) {
      return false;
    }
  }

  function messenger(link) {
    var url = parse(link.href);
    if (!url) return '';
    if (MESSENGER_SCHEMES[url.protocol]) return MESSENGER_SCHEMES[url.protocol];
    var host = bareHost(url.hostname);
    if (MESSENGER_HOSTS[host]) return MESSENGER_HOSTS[host];
    if ((host === 'vk.com' || host === 'm.vk.com' || host === 'vk.ru') && /^\/(im|write)/.test(url.pathname)) return 'vk';
    return '';
  }

  function download(link) {
    var url = parse(link.href);
    if (!url || !/^https?:$/.test(url.protocol)) return '';
    // Имя из атрибута download точнее адреса: файл часто отдаётся по адресу без имени (/download/123).
    var given = cut(link.getAttribute('download'), 100);
    if (given) return given;
    var name = url.pathname.split('/').pop() || '';
    try {
      name = decodeURIComponent(name);
    } catch (e) { /* оставляем как есть */ }
    if (FILE_RE.test(name) || link.hasAttribute('download')) return cut(name, 100) || 'file';
    return '';
  }

  function onClick(e) {
    if (e.type === 'auxclick' && e.button !== 1) return;
    var target = e.target;
    if (target && target.nodeType !== 1) target = target.parentElement;
    if (!target || !target.closest || ignored(target)) return;

    var custom = target.closest('[data-tikho-event]');
    if (custom) {
      event(custom.getAttribute('data-tikho-event'), custom.getAttribute('data-tikho-value'));
      return;
    }

    var link = target.closest('a[href]');
    if (!link) return;
    var href = cut(link.getAttribute('href'), 500);
    var low = href.toLowerCase();
    if (low.indexOf('tel:') === 0) {
      track('phone', href.replace(/\D/g, '').slice(-4), true);
      return;
    }
    if (low.indexOf('mailto:') === 0) {
      track('email', '', true);
      return;
    }
    var app = messenger(link);
    if (app) {
      track('messenger', app, true);
      return;
    }
    var file = download(link);
    if (file) {
      track('download', file, true);
      return;
    }
    // Переход по ссылке в этой же вкладке: отправляем накопленное сразу, не дожидаясь ухода со страницы.
    if (leavesPage(link, e)) leave(false);
  }

  function leavesPage(link, e) {
    if (e.type !== 'click' || e.button !== 0 || e.ctrlKey || e.metaKey || e.shiftKey || e.altKey) return false;
    var target = (link.getAttribute('target') || '').toLowerCase();
    if (target && target !== '_self' && target !== '_top' && target !== '_parent') return false;
    if (link.hasAttribute('download')) return false;
    var url = parse(link.href);
    if (!url || !/^https?:$/.test(url.protocol)) return false;
    return url.host !== loc.host || url.pathname !== loc.pathname;
  }

  function builderOf(form) {
    for (var i = 0; i < BUILDERS.length; i++) {
      try {
        if (form.matches(BUILDERS[i].sel)) return BUILDERS[i];
      } catch (e) { /* неподдерживаемый селектор */ }
    }
    return null;
  }

  // Форма, которую стоит считать: подходит под настройку, не исключена и не форма поиска.
  function countable(form) {
    if (!FORMS || !form || form.tagName !== 'FORM' || ignored(form)) return false;
    try {
      if (!form.matches(FORMS)) return false;
    } catch (x) {
      return false;
    }
    return !(form.getAttribute('role') === 'search' || form.querySelector('input[type="search"], input[name="s"]'));
  }

  function formName(form) {
    return form.getAttribute('id') || form.getAttribute('name') || '';
  }

  function onSubmit(e) {
    var form = e.target;
    if (!countable(form) || builderOf(form)) return; // формы конструкторов — по успешной отправке
    track('form', cut(formName(form), 50), true);
  }

  function onBuilderSuccess(target, builder, id) {
    var form = null;
    if (target && target.nodeType === 1) {
      form = target.tagName === 'FORM' ? target : (target.querySelector('form') || target.closest('form'));
    }
    if (!countable(form)) return;
    track('form', cut(builder.name + ':' + (id || formName(form)), 50), true);
  }

  var jqueryHooked = false;
  function hookJQuery() {
    var $ = w.jQuery;
    if (jqueryHooked || !$ || !$.fn || !$.fn.on) return;
    jqueryHooked = true;
    BUILDERS.forEach(function (builder) {
      if (builder.jq) {
        $(d).on(builder.jq, function (e) {
          onBuilderSuccess(e.target, builder, '');
        });
      }
    });
  }

  function event(name, value, later) {
    name = cut(name, 32).toLowerCase();
    if (!NAME_RE.test(name) || RESERVED[name]) {
      warn('недопустимое имя события «' + name + '»: латиница, цифры и _, начинается с буквы');
      return;
    }
    track(name, value, !later);
  }

  var api = function (name, value) {
    event(name, value);
  };
  api.loaded = true;
  w.tikho = api;

  function begin() {
    startView(false, (early && early.q) || []);

    w.addEventListener('scroll', onScroll, { passive: true });
    d.addEventListener('click', onClick, true);
    d.addEventListener('auxclick', onClick, true);
    d.addEventListener('submit', onSubmit, true);
    BUILDERS.forEach(function (builder) {
      if (builder.dom) {
        d.addEventListener(builder.dom, function (e) {
          onBuilderSuccess(e.target, builder, e.detail && e.detail.contactFormId);
        }, true);
      }
    });
    hookJQuery();
    w.addEventListener('load', hookJQuery);
    d.addEventListener('visibilitychange', function () {
      if (!view) return;
      if (d.visibilityState === 'hidden') leave(false);
      else if (!view.shownAt) view.shownAt = now();
    });
    w.addEventListener('pagehide', function () {
      leave(false);
    });

    if (SPA && w.history && w.history.pushState) {
      var pushState = w.history.pushState;
      w.history.pushState = function () {
        var result = pushState.apply(this, arguments);
        onRoute();
        return result;
      };
      w.addEventListener('popstate', onRoute);
    }
  }

  // Страница, которую браузер подготовил заранее, но посетитель ещё не открыл, не считается.
  if (d.prerendering) d.addEventListener('prerenderingchange', begin, { once: true });
  else begin();
})(window, document);
