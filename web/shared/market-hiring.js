'use strict';

const mkEmployment = {PERMANENT:'Постоянная работа', URGENT:'Срочная смена'};
const mkApplications = {NEW:'Новый отклик', IN_REVIEW:'На рассмотрении', INTERVIEW:'Собеседование', HIRED:'Выбран', REJECTED:'Отклонён', DECLINED:'Отклонён', WITHDRAWN:'Отозван'};
let mkVacancySearch = {q:'', employment_type:'', page:1};
let mkApplicationVacancy = '';
let mkApplicationPage = 1;

function mkSalary(row) {
  const low = Number(row.salary_from), high = Number(row.salary_to);
  if (!low && !high) return 'По договорённости';
  const range = low && high ? (low === high ? num(low) : `${num(low)}–${num(high)}`) : (low ? 'от '+num(low) : 'до '+num(high));
  return `${range} ₽ ${row.employment_type === 'URGENT' ? 'за смену' : 'в месяц'}`;
}

function mkApplicationStatus(row) {
  return mkTag(mkApplications[row.status] || statuses[row.status] || row.status, row.status === 'HIRED' ? 'green' : row.status === 'NEW' ? 'blue' : '');
}

function mkPager(page, pages) {
  if (Number(pages) < 2) return '';
  return `<div class="mk-pager"><button type="button" class="btn" data-mk-page="${Number(page)-1}" ${Number(page)<=1?'disabled':''}>Назад</button><span>Страница ${num(page)} из ${num(pages)}</span><button type="button" class="btn" data-mk-page="${Number(page)+1}" ${Number(page)>=Number(pages)?'disabled':''}>Далее</button></div>`;
}

function mkVacancyCard(row) {
  const status = row.availability_reason || (row.status === 'PUBLISHED' ? 'Открыта' : statuses[row.status] || row.status);
  return `<article class="mk-card"><div class="mk-card-labels">${mkTag(mkEmployment[row.employment_type] || mkEmployment.PERMANENT, row.employment_type === 'URGENT' ? 'amber' : 'blue')}${mkTag(status, row.status === 'PUBLISHED' && !row.availability_reason ? 'green' : '')}</div>
    <h2>${esc(row.name)}</h2><p class="mk-salary">${esc(mkSalary(row))}</p>
    <div class="mk-facts"><p>${icon('facilities')}<span>${esc(row.facility_name || row.city)}</span></p>${row.starts_at || row.schedule ? `<p>${icon('shifts')}<span>${esc(row.starts_at ? mkDate(row.starts_at, row.timezone) : row.schedule)}</span></p>` : ''}</div>
    <div class="mk-card-footer">${mkButton('Открыть вакансию',`data-vacancy-id="${esc(row.id)}"`,'arrow')}</div></article>`;
}

async function marketVacancies(area) {
  const data = await api('market/vacancies', 'GET', null, {mine:1, ...mkVacancySearch});
  area.innerHTML = mkHeading('Мои вакансии', 'Постоянная работа и разовые смены на ваших объектах.', can('vacancies.create') ? mkButton('Создать вакансию','data-new-vacancy','plus',true) : '') +
    `<form class="mk-filters" data-search-vacancies><label>Название или объект<input type="search" name="q" placeholder="Найти вакансию" value="${esc(mkVacancySearch.q)}"></label>
    <label>Тип работы<select name="employment_type">${mkSelectOptions([['','Любой'],...Object.entries(mkEmployment)],mkVacancySearch.employment_type)}</select></label><button class="btn" type="submit">${icon('search')} Найти</button></form>
    <div class="mk-section-head"><h2>Вакансии</h2><span>${num(data.total)}</span></div>` +
    (data.items.length ? `<div class="mk-grid">${data.items.map(mkVacancyCard).join('')}</div>` : mkEmpty('vacancies','Вакансий по этим условиям пока нет','Можно изменить поиск или создать вакансию.')) + mkPager(data.page,data.pages);
  mkClick(area,'[data-new-vacancy]',publishVacancyForm);
  mkClick(area,'[data-vacancy-id]',button => vacancyDetails(button.dataset.vacancyId));
  mkClick(area,'[data-mk-page]',button => {
    mkVacancySearch.page = Number(button.dataset.mkPage);
    return navigate('market_vacancies');
  });
  mkBindForm(area.querySelector('[data-search-vacancies]'), fields => {
    mkVacancySearch = {...fields,page:1};
    return navigate('market_vacancies');
  });
}

async function vacancyDetails(id) {
  const result = await api('market/vacancies/'+encodeURIComponent(id));
  const row = result.item || result;
  const entries = [
    ['Объект',row.facility_name], ['Адрес',row.address || row.city], ['Пост',row.post_name],
    ['График',row.schedule], ['Начало смены',mkDate(row.starts_at,row.timezone)], ['Окончание',mkDate(row.ends_at,row.timezone)],
    ['Разряд',row.qualification], ['Оплата',mkSalary(row)]
  ];
  mkDialog(row.name, `<div class="mk-card-labels">${mkTag(mkEmployment[row.employment_type] || mkEmployment.PERMANENT,'blue')}${mkTag(row.availability_reason || statuses[row.status] || row.status)}</div>
    <dl class="mk-dl">${entries.filter(([,value])=>value).map(([title,value])=>`<div><dt>${esc(title)}</dt><dd>${esc(value)}</dd></div>`).join('')}</dl>
    <p class="mk-prose">${esc(row.description || '')}</p><div class="mk-form-footer">${mkButton('Отклики на вакансию','data-see-applications','applications',true)}${mkButton('Профиль организации','data-see-employer','facilities')}</div>`);
  mkClick(dialog,'[data-see-employer]',()=>marketProfile('org',row.tenant_id));
  mkClick(dialog,'[data-see-applications]',()=>{mkApplicationVacancy = id;mkApplicationPage=1;dialog.close();return navigate('market_applications');});
}

// Convert the wall time entered at the post into an instant, also rejecting DST gaps.
function mkPostInstant(value, timezone) {
  if (!/^\d{4}-\d\d-\d\dT\d\d:\d\d$/.test(value)) throw Error('Укажите дату и время смены.');
  const wanted = Date.parse(value + ':00Z');
  let instant = wanted;
  const format = new Intl.DateTimeFormat('en-CA',{
    timeZone:timezone || 'Europe/Moscow',year:'numeric',month:'2-digit',day:'2-digit',hour:'2-digit',minute:'2-digit',hourCycle:'h23'
  });
  for (let attempt=0;attempt<4;attempt++) {
    const parts = Object.fromEntries(format.formatToParts(instant).map(part=>[part.type,part.value]));
    const local = `${parts.year}-${parts.month}-${parts.day}T${parts.hour}:${parts.minute}`;
    if (local === value) return new Date(instant).toISOString();
    instant += wanted - Date.parse(local + ':00Z');
  }
  throw Error('Такого местного времени нет в часовом поясе объекта. Выберите другое время.');
}

function mkShiftFields(options, facilityId = '') {
  const posts = options.posts.filter(post=>!facilityId || post.facility_id === facilityId);
  const shifts = options.shifts.filter(shift=>posts.some(post=>post.id === shift.post_id));
  if (!posts.length) return `<p class="mk-note">Сначала добавьте действующий пост на объекте.</p>`;
  const mode = shifts.length ? `<label>Смена<select name="shift_mode"><option value="new">Указать дату и время</option><option value="existing">Выбрать свободную смену из графика</option></select></label>` : '';
  return `<fieldset class="mk-fieldset" data-shift-fields><legend>Смена на объекте</legend>${mode}
    <label>Объект и пост<select name="post_id" required>${mkSelectOptions([['','Выберите пост'],...posts.map(post=>[post.id,`${post.facility_name} · ${post.name}`])])}</select></label>
    <div data-new-shift><p class="mk-note" data-zone>Время начала и окончания указывается по месту работы.</p>
    <div class="mk-field-grid"><label>Начало<input type="datetime-local" name="starts_at" required></label><label>Окончание<input type="datetime-local" name="ends_at" required></label></div></div>
    <label data-select-shift hidden>Свободная смена<select name="shift_id" disabled></select></label></fieldset>`;
}

function mkWireShift(form, options) {
  if (!form.elements.post_id) return;
  const post = form.elements.post_id, select = form.elements.shift_id;
  const draw = () => {
    const item = options.posts.find(row=>row.id === post.value);
    if (item && form.elements.employment_type && form.elements.qualification) {
      const grade = Number(item.qualification || 1);
      const grades = [1,2,3,4,5,6].filter(n=>n>=grade);
      form.elements.qualification.innerHTML=mkSelectOptions(grades.map(n=>[n,String(n)]),Math.max(grade,Number(form.elements.qualification.value)||grade));
    }
    const existing = form.elements.shift_mode?.value === 'existing';
    form.querySelector('[data-new-shift]').hidden = existing;
    form.querySelector('[data-select-shift]').hidden = !existing;
    select.disabled = !existing;
    select.required = existing;
    [form.elements.starts_at,form.elements.ends_at].forEach(input=>{input.required=!existing;input.disabled=existing;});
    form.querySelector('[data-zone]').textContent = item ? 'Часовой пояс объекта — '+(item.timezone || 'Europe/Moscow') : 'Выберите пост, чтобы увидеть часовой пояс.';
    const shifts = options.shifts.filter(row=>row.post_id === post.value);
    select.innerHTML = mkSelectOptions([['',shifts.length ? 'Выберите смену' : (item ? 'На этом посту нет свободных смен' : 'Сначала выберите пост')],...shifts.map(row=>[row.id, `${mkDate(row.starts_at,item?.timezone)} — ${mkDate(row.ends_at,item?.timezone)}`])]);
  };
  post.onchange = draw;
  form.elements.shift_mode?.addEventListener('change',draw);
  draw();
}

function mkShiftPayload(data, options) {
  if (data.shift_mode === 'existing') {
    if (!data.shift_id) throw Error('Выберите свободную смену из графика.');
    return {shift_id:data.shift_id};
  }
  const post = options.posts.find(row=>row.id === data.post_id);
  if (!post) throw Error('Выберите пост на объекте.');
  const start = mkPostInstant(data.starts_at,post.timezone), end = mkPostInstant(data.ends_at,post.timezone);
  if (end <= start) throw Error('Окончание смены должно быть позже начала.');
  return {post_id:post.id,starts_at:start,ends_at:end};
}

async function publishVacancyForm() {
  const options = await api('market/options');
  if (!options.posts.length) {
    mkDialog('Создать вакансию', mkEmpty('facilities','Нет доступных постов','Для публикации вакансии нужен действующий пост на объекте.') +
      (can('posts.create') ? mkButton('Открыть посты','data-open-posts','posts') : ''));
    mkClick(dialog,'[data-open-posts]',()=>{dialog.close();return navigate('posts');});
    return;
  }
  mkDialog('Новая вакансия', `<form class="mk-form" data-vacancy-form>
    <label>Название вакансии<input name="name" required minlength="2" maxlength="180" placeholder="Например, охранник дневной смены"></label>
    <label>Тип работы<select name="employment_type">${mkSelectOptions(Object.entries(mkEmployment))}</select></label>
    <p class="mk-note" data-first-shift>Для постоянной работы укажите график и первую смену.</p>
    <label>График работы<input name="schedule" maxlength="100" required placeholder="Например, 2/2 с 09:00 до 21:00"></label>
    ${mkShiftFields(options)}
    <fieldset class="mk-fieldset"><legend data-pay-label>Оплата в месяц, ₽</legend><div class="mk-field-grid">
    <label>От<input type="number" name="salary_from" min="0" max="99999999" step="1" required></label><label>До<input type="number" name="salary_to" min="0" max="99999999" step="1" required></label></div></fieldset>
    <label>Требуемый разряд<select name="qualification">${mkSelectOptions([1,2,3,4,5,6].map(v=>[v,String(v)]),4)}</select></label>
    <label>Условия и обязанности<textarea name="description" rows="4" maxlength="3000" required placeholder="Что предстоит делать на посту"></textarea></label>
    ${mkFormError}<div class="mk-form-footer"><button type="submit" class="btn primary">Опубликовать вакансию</button></div></form>`);
  const form = dialog.querySelector('[data-vacancy-form]');
  mkWireShift(form,options);
  form.elements.employment_type.onchange = () => {
    const urgent = form.elements.employment_type.value === 'URGENT';
    form.querySelector('[data-first-shift]').textContent = urgent ? 'Выберите смену, на которую нужен охранник.' : 'Для постоянной работы укажите график и первую смену.';
    form.querySelector('[data-pay-label]').textContent = urgent ? 'Оплата за смену, ₽' : 'Оплата в месяц, ₽';
  };
  mkBindForm(form,async data=>{
    if (Number(data.salary_to)<Number(data.salary_from)) throw Error('Верхняя граница оплаты должна быть не меньше нижней.');
    await api('market/vacancies','POST',{
      name:data.name, employment_type:data.employment_type, schedule:data.schedule, description:data.description,
      qualification:Number(data.qualification), salary_from:Number(data.salary_from), salary_to:Number(data.salary_to), ...mkShiftPayload(data,options)
    });
    dialog.close();mkVacancySearch={q:'',employment_type:'',page:1};await navigate('market_vacancies');toast('Вакансия опубликована');
  });
}

async function marketApplications(area) {
  const query = mkApplicationVacancy ? {vacancy_id:mkApplicationVacancy} : {};
  const data = await api('market/applications','GET',null,{...query,page:mkApplicationPage,limit:30});
  area.innerHTML = mkHeading('Отклики','Откройте отклик, чтобы обсудить работу и выбрать исполнителя.',
    mkApplicationVacancy ? mkButton('Показать все отклики','data-all-applications','applications') : '') +
    (data.items.length ? `<div class="mk-list">${data.items.map(row=>`<button type="button" class="mk-row" data-application-id="${esc(row.id)}">
      <span class="mk-avatar">${initials(row.guard_name || row.name || 'К')}</span><span class="mk-row-text"><strong>${esc(row.guard_name || row.name || 'Кандидат')}</strong><span>${esc(row.vacancy_name)}</span>${row.facility_name?`<small>${esc(row.facility_name)}</small>`:''}</span>
      ${mkApplicationStatus(row)}${icon('arrow')}</button>`).join('')}</div>` : mkEmpty('applications','Откликов пока нет','Когда охранник откликнется на вакансию, здесь появится его заявка.')) + mkPager(data.page,data.pages);
  mkClick(area,'[data-mk-page]',button=>{mkApplicationPage=Number(button.dataset.mkPage);return navigate('market_applications');});
  mkClick(area,'[data-all-applications]',()=>{mkApplicationVacancy='';mkApplicationPage=1;return navigate('market_applications');});
  mkClick(area,'[data-application-id]',button=>applicationDetails(data.items.find(row=>row.id===button.dataset.applicationId)));
}

// Keep the current thread up to date without resetting draft text or taking focus.
function watchMarketChat(path, host, rows) {
  let lastId = rows.at(-1)?.id;
  let timer;
  const stop = () => {
    clearTimeout(timer);
    dialog.removeEventListener('close', stop);
  };
  const poll = async () => {
    if (!host.isConnected || !dialog.open) { stop(); return; }
    if (!document.hidden) {
      try {
        const next = await api(path+'/messages','GET',null,{page:1,limit:50});
        const latest = next.items.at(-1)?.id;
        if (host.isConnected && dialog.open && latest !== lastId) {
          const old = host.querySelector('.mk-messages');
          const atBottom = !old || old.scrollHeight - old.clientHeight - old.scrollTop < 32;
          const previousScroll = old?.scrollTop || 0;
          host.innerHTML = mkMessageList(next.items,msg=>msg.author_id === S.me.user.id);
          const thread = host.querySelector('.mk-messages');
          if (thread) thread.scrollTop = atBottom ? thread.scrollHeight : previousScroll;
          lastId = latest;
        }
      } catch {
        // Leave the visible thread and the editable draft intact until connection resumes.
      }
    }
    if (host.isConnected && dialog.open) timer = setTimeout(poll, 10000);
    else stop();
  };
  const thread = host.querySelector('.mk-messages');
  if (thread) thread.scrollTop = thread.scrollHeight;
  timer = setTimeout(poll, 10000);
  dialog.addEventListener('close',stop,{once:true});
}

async function applicationDetails(row,messagePage=1) {
  const path='market/applications/'+encodeURIComponent(row.id);
  const hasGuard=Boolean(row.guard_user_id);
  const threadData=hasGuard ? await api(path+'/messages','GET',null,{page:messagePage,limit:50}) : {items:[]};
  const messages=threadData.items;
  const canChat=hasGuard && row.status!=='REJECTED' && can('applications.update');
  const phone = row.phone && /^\+?[\d\s()-]{6,24}$/.test(row.phone) ? row.phone.replace(/[^\d+]/g,'') : '';
  const finalStatus = ['HIRED','REJECTED','DECLINED','WITHDRAWN'].includes(row.status);
  mkDialog(row.guard_name || row.name || 'Отклик кандидата', `<div class="mk-card-labels">${mkApplicationStatus(row)}</div><h3>${esc(row.vacancy_name)}</h3>
    <p class="mk-note">${esc([row.facility_name,mkDate(row.starts_at,row.timezone)].filter(Boolean).join(' · '))}</p>${row.message ? `<blockquote class="mk-quote">${esc(row.message)}</blockquote>` : ''}
    <div class="mk-actions">${hasGuard ? mkButton('Профиль и отзывы','data-see-guard','personal_cards') : ''}${phone?`<a class="btn" href="tel:${esc(phone)}">${icon('phone')} ${esc(row.phone)}</a>`:''}</div>
    ${hasGuard ? `<div class="mk-section-head"><h3>Переписка</h3>${mkButton('Обновить','data-refresh-chat','clock')}</div><div aria-live="polite" data-chat-live>${mkMessageList(messages,msg=>msg.author_id===S.me.user.id)}</div>
    ${threadData.pages>1?'<div class="mk-actions">'+(messagePage>1?mkButton('Более новые сообщения','data-newer-chat'): '')+(messagePage<threadData.pages?mkButton('Более ранние сообщения','data-older-chat'): '')+'</div>':''}
    ${canChat?`<form class="mk-form" data-chat-form><label>Сообщение<textarea name="body" maxlength="3000" rows="2" required></textarea></label>${mkFormError}<div class="mk-form-footer"><button type="submit" class="btn">Отправить сообщение</button></div></form>`:''}` : '<p class="mk-note">Кандидат оставил контакты без входа в кабинет. Для назначения на смену нужен отклик из кабинета охранника.</p>'}
    ${row.assignment_id && APP!=='platform'?mkButton('Вопрос о назначении','data-assignment-help','market_tickets'):''}
    ${row.availability_reason && !finalStatus?`<p class="mk-note">${esc(row.availability_reason)}</p>`:''}
    ${!finalStatus && can('applications.update')?`<div class="mk-actions mk-decision">${row.can_hire?mkButton('Выбрать охранника','data-hire','check',true):''}${mkButton('Отклонить отклик','data-reject')}</div>`:''}`);
  if (hasGuard && messagePage===1 && row.status!=='REJECTED') watchMarketChat(path,dialog.querySelector('[data-chat-live]'),messages);
  mkClick(dialog,'[data-assignment-help]',()=>newMarketTicket(row.assignment_id));
  mkClick(dialog,'[data-see-guard]',()=>marketProfile('guard',row.guard_user_id));
  mkClick(dialog,'[data-refresh-chat]',async()=>applicationDetails(await api(path)));
  mkClick(dialog,'[data-older-chat]',()=>applicationDetails(row,messagePage+1));
  mkClick(dialog,'[data-newer-chat]',()=>applicationDetails(row,messagePage-1));
  if(canChat) mkBindForm(dialog.querySelector('[data-chat-form]'),async data=>{
    await api(path+'/messages','POST',{body:data.body});await applicationDetails(row);
    const thread=dialog.querySelector('.mk-messages');if(thread)thread.scrollTop=thread.scrollHeight;
  });
  mkClick(dialog,'[data-hire]',()=>hireForm(row));
  mkClick(dialog,'[data-reject]',()=>{
    mkDialog('Отклонить отклик',`<p>Отклонить отклик ${esc(row.guard_name)} на вакансию «${esc(row.vacancy_name)}»?</p><form class="mk-form">${mkFormError}<div class="mk-form-footer">${mkButton('Назад','data-back')}<button type="submit" class="btn">Отклонить</button></div></form>`);
    mkClick(dialog,'[data-back]',()=>applicationDetails(row));
    mkBindForm(dialog.querySelector('form'),async()=>{await api(path+'/reject','POST',{});dialog.close();await navigate('market_applications');toast('Отклик отклонён');});
  });
}

async function hireForm(row) {
  const needsShift=!row.shift_id, options=needsShift ? await api('market/options') : null;
  const available=!needsShift || options.posts.some(post=>!row.facility_id || post.facility_id===row.facility_id);
  mkDialog('Назначение на смену',`<form class="mk-form" data-hire-form><p><strong>${esc(row.guard_name)}</strong> · ${esc(row.vacancy_name)}</p>
    ${needsShift ? mkShiftFields(options,row.facility_id) : `<div class="mk-callout">${icon('shifts')}<div><strong>${esc(row.facility_name)}</strong><p>${esc(mkDate(row.starts_at,row.timezone))} — ${esc(mkDate(row.ends_at,row.timezone))}</p></div></div>`}
    ${row.qualification==null ? `<label>Проверенный разряд охранника<select name="qualification" required>${mkSelectOptions([['','Выберите разряд'],...[1,2,3,4,5,6].map(v=>[v,String(v)])])}</select></label>` : ''}
    <p class="mk-note">После подтверждения смена появится в графике охранника.</p>${mkFormError}<div class="mk-form-footer">${mkButton('Назад','data-back')}<button type="submit" class="btn primary" ${available?'':'disabled'}>Назначить на смену</button></div></form>`);
  const form=dialog.querySelector('[data-hire-form]');
  if(needsShift) mkWireShift(form,options);
  mkClick(dialog,'[data-back]',()=>applicationDetails(row));
  mkBindForm(form,async data=>{
    const payload=needsShift ? mkShiftPayload(data,options) : {};
    if (data.qualification) payload.qualification=Number(data.qualification);
    await api('market/applications/'+encodeURIComponent(row.id)+'/hire','POST',payload);
    dialog.close();await navigate('market_applications');toast('Охранник назначен. Смена добавлена в его график.');
  });
}
