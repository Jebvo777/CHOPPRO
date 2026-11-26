'use strict';

const marketPages = {
  market_vacancies: 'Мои вакансии',
  market_applications: 'Отклики',
  market_reviews: 'Отзывы',
  market_rankings: 'Рейтинг участников',
  market_tickets: 'Поддержка',
  market_moderation: 'Проверка отзывов'
};
Object.assign(pageNames, marketPages);
Object.assign(icons, {
  market_vacancies: icons.vacancies,
  market_applications: icons.applications,
  market_reviews: icons.shortcuts,
  market_rankings: icons.trend,
  market_tickets: 'M4 4h16v12H9l-5 4z M8 8h8 M8 12h5',
  market_moderation: icons.shield
});

function marketEnabled() {
  const tenant = APP === 'platform' ? S.tenants.find(row => row.id === S.tenant) : S.me?.tenant;
  const features = typeof tenant?.features === 'string' ? JSON.parse(tenant.features) : tenant?.features;
  return features?.jobs !== false;
}

function marketNavigation() {
  const owner = APP === 'platform', keys = [];
  if (marketEnabled() && (!owner || S.tenant) && can('vacancies.read')) keys.push('market_vacancies');
  if (marketEnabled() && (!owner || S.tenant) && can('applications.read')) keys.push('market_applications');
  if (!owner && ['tenant_admin', 'operations'].includes(S.me?.user.role) && can('applications.update')) keys.push('market_reviews');
  keys.push('market_rankings', 'market_tickets');
  if (owner) keys.push('market_moderation');
  return '<div class="nav-group">Рынок вакансий</div>' + keys.map(key => navLink(key, marketPages[key])).join('');
}

async function openMarketPage(page) {
  S.page = page;
  location.hash = page;
  shell();
  const area = root.querySelector('#content');
  area.classList.add('mk-page');
  area.innerHTML = '<p class="mk-loading" role="status">Загружаем…</p>';
  const sections = {
    market_vacancies: marketVacancies, market_applications: marketApplications,
    market_reviews: marketReviews, market_rankings: marketRanking,
    market_tickets: marketTickets, market_moderation: marketModeration
  };
  try {
    if (APP === 'platform' && ['market_vacancies', 'market_applications'].includes(page)) {
      if (!S.tenant) {
        area.innerHTML = heading(marketPages[page]) + mkEmpty('facilities', 'Выберите организацию', 'Список организаций находится в верхней части кабинета.');
        return;
      }
      if (!(await api('support/status')).active) { supportGate(area); return; }
    }
    await sections[page](area);
    area.classList.add('content-ready');
  } catch (err) {
    area.innerHTML = heading(marketPages[page]) + `<div class="alert error" role="alert">${esc(err.message)}</div><button type="button" class="btn" data-mk-retry>Повторить</button>`;
    area.querySelector('[data-mk-retry]').onclick = () => navigate(page);
  }
}

function mkEmpty(symbol, title, detail = '') {
  return `<div class="mk-empty"><span>${icon(symbol)}</span><h3>${esc(title)}</h3>${detail ? `<p>${esc(detail)}</p>` : ''}</div>`;
}

function mkHeading(title, description, action = '') {
  return `<header class="mk-heading"><div><h1>${esc(title)}</h1><p>${esc(description)}</p></div>${action}</header>`;
}

function mkSelectOptions(choices, selected = '') {
  return choices.map(([value, label]) => `<option value="${esc(value)}"${String(value) === String(selected) ? ' selected' : ''}>${esc(label)}</option>`).join('');
}

function mkTag(text, tone = '') {
  return `<span class="mk-tag ${tone}">${esc(text)}</span>`;
}

function mkDate(value, timeZone) {
  if (!value) return '';
  const raw = String(value);
  const iso = raw.replace(' ', 'T');
  const instant = new Date(/[zZ]$|[+-]\d\d:\d\d$/.test(iso) ? iso : iso + 'Z');
  if (Number.isNaN(instant.valueOf())) return '';
  const options = {year:'numeric', month:'short', day:'numeric', hour:'2-digit', minute:'2-digit'};
  return new Intl.DateTimeFormat('ru-RU', {...options, timeZone:timeZone || 'Europe/Moscow'}).format(instant);
}

function mkButton(label, attr, symbol, primary = false) {
  return `<button type="button" class="btn${primary ? ' primary' : ''}" ${attr}>${symbol ? icon(symbol) : ''}${esc(label)}</button>`;
}

function mkMessageList(rows, mine) {
  return rows.length ? `<ol class="mk-messages">${rows.map(row => `<li class="${mine(row) ? 'mk-own' : ''}"><div><strong>${esc(row.author_name)}</strong><time>${esc(mkDate(row.created_at))}</time></div><p>${esc(row.body ?? row.text)}</p></li>`).join('')}</ol>` :
    '<p class="mk-note">Здесь появится переписка участников.</p>';
}

function mkBindForm(form, handler) {
  form.onsubmit = async event => {
    event.preventDefault();
    if (form.getAttribute('aria-busy') === 'true') return;
    const submit = event.submitter || form.querySelector('[type=submit]');
    const feedback = form.querySelector('[data-form-error]');
    if (feedback) { feedback.hidden = true; feedback.textContent = ''; }
    form.setAttribute('aria-busy', 'true');
    if (submit) submit.disabled = true;
    try { await handler(Object.fromEntries(new FormData(form)), form); }
    catch (error) {
      if (feedback && feedback.isConnected) {
        feedback.hidden = false;
        feedback.textContent = error.message;
        feedback.focus();
      } else toast(error.message, true);
    } finally {
      form.removeAttribute('aria-busy');
      if (submit) submit.disabled = false;
    }
  };
}

const mkFormError = '<div class="alert error" role="alert" tabindex="-1" data-form-error hidden></div>';

function mkDialog(title, contents) {
  showDialog(title, `<div class="mk-dialog">${contents}</div>`, 'market');
}

function mkClick(container, selector, handler) {
  container.querySelectorAll(selector).forEach(button => {
    button.onclick = async () => {
      if (button.disabled) return;
      button.disabled = true;
      try { await handler(button); }
      catch (error) { toast(error.message, true); }
      finally { button.disabled = false; }
    };
  });
}

function mkOffsetPager(offset, next, limit, label = 'Далее') {
  if (!offset && next == null) return '';
  return `<div class="mk-pager"><button type="button" class="btn" data-offset="${Math.max(0,offset-limit)}" ${offset ? '' : 'disabled'}>Назад</button>
    <span>Страница ${num(Math.floor(offset/limit)+1)}</span><button type="button" class="btn" data-offset="${Number(next)}" ${next == null ? 'disabled' : ''}>${esc(label)}</button></div>`;
}

const mkPublicURL = () => BASE + '/demo.php?app=jobs#ranking';

async function publicMarket() {
  const path = location.hash.slice(1);
  root.innerHTML = `<header class="jobs-header"><a class="brand" href="${esc(BASE)}/demo.php?app=jobs">${brand()}<span>ЧОППРО<small>Работа в охране</small></span></a><div class="toolbar"><a class="btn" href="${esc(BASE)}/demo.php?app=jobs">Вакансии</a><a class="btn" href="${esc(BASE)}/demo.php?app=mobile">Кабинет охранника</a></div></header><main class="mk-page mk-public"><p role="status">Загружаем рейтинг…</p></main>`;
  const area = root.querySelector('main');
  try {
    await marketRanking(area);
    const match = /^profile\/(org|guard)\/([a-f0-9-]{36})$/.exec(path);
    if (match) await marketProfile(match[1], match[2]);
  } catch (error) {
    area.innerHTML = `<div class="alert error" role="alert">${esc(error.message)}</div>` + mkButton('Повторить', 'data-mk-retry', 'arrow');
    area.querySelector('button').onclick = publicMarket;
  }
}

window.addEventListener('hashchange', () => {
  if (APP === 'jobs') {
    if (dialog.open) dialog.close();
    jobs().catch(err => toast(err.message, true));
  } else if (S.me && root.querySelector('#content')) {
    const page = location.hash.slice(1) || 'dashboard';
    if (page !== S.page) navigate(page);
  }
});
