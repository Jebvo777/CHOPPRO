'use strict';

const mkProfileKinds = [['org','Организации'],['guard','Охранники']];
const mkPeriods = [['month','Последний месяц'],['quarter','Последний квартал (3 месяца)'],['year','Последний год']];
const mkTicketStates = {open:'Открыто', in_progress:'В работе', closed:'Закрыто'};
const mkCategories = {technical:'Технический вопрос',legal:'Юридический вопрос'};
const mkRankingFilter = {kind:'org',period:'month'};
let mkTicketFilter = {q:'',status:'',category:''};
let mkReviewFilter = {q:'',status:'published'};

function mkScore(score) {
  return score == null ? '—' : Number(score).toLocaleString('ru-RU',{minimumFractionDigits:1,maximumFractionDigits:2});
}

function mkReviewCount(count) {
  const n=Number(count)||0;
  const word=new Intl.PluralRules('ru').select(n);
  return `${num(n)} ${word==='one'?'отзыв':word==='few'?'отзыва':'отзывов'}`;
}

function mkTicketState(status) {
  return mkTag(mkTicketStates[status] || status,status==='open'?'blue':status==='closed'?'green':'amber');
}

async function marketRanking(area,offset=0) {
  const data=await api('public/market/rankings','GET',null,{...mkRankingFilter,limit:30,offset});
  area.innerHTML=mkHeading('Рейтинг участников','Средняя оценка по отзывам о завершённых сменах.',APP==='jobs'?'':`<a class="btn" href="${esc(mkPublicURL())}" target="_blank" rel="noopener">${icon('eye')} Публичная версия</a>`)+
    `<form class="mk-filters" data-ranking-filter><label>Участники<select name="kind">${mkSelectOptions(mkProfileKinds,mkRankingFilter.kind)}</select></label>
    <label>Период<select name="period">${mkSelectOptions(mkPeriods,mkRankingFilter.period)}</select></label><button type="submit" class="btn">Показать</button></form>
    <div class="mk-section-head"><h2>${mkRankingFilter.kind==='org'?'Организации':'Охранники'}</h2></div>`+
    (data.items.length?`<div class="mk-list">${data.items.map(row=>`<button class="mk-row" type="button" data-ranking-id="${esc(row.id)}">
      <span class="mk-rank">${num(row.rank)}</span><span class="mk-row-text"><strong>${esc(row.name)}</strong><small>${esc(mkReviewCount(row.count))}${Number(row.has_demo)?' · в том числе демо':''}</small></span>
      <span class="mk-rating" aria-label="Оценка ${esc(mkScore(row.score))} из пяти">★ ${esc(mkScore(row.score))}</span>${icon('arrow')}</button>`).join('')}</div>`:
      mkEmpty('market_reviews','Пока нет оценок за этот период','Участник появится в рейтинге после первого опубликованного отзыва.'))+mkOffsetPager(offset,data.next_offset,30);
  mkClick(area,'[data-offset]',button=>marketRanking(area,Number(button.dataset.offset)));
  mkClick(area,'[data-ranking-id]',button=>marketProfile(mkRankingFilter.kind,button.dataset.rankingId));
  mkBindForm(area.querySelector('[data-ranking-filter]'),data=>{
    Object.assign(mkRankingFilter,{kind:data.kind,period:data.period});
    return marketRanking(area);
  });
}

async function marketProfile(kind,id,months=3,offset=0) {
  if(!['org','guard'].includes(kind)||!id)return;
  const profile=await api(`public/market/profiles/${kind}/${encodeURIComponent(id)}`,'GET',null,{months,limit:25,offset});
  const series=profile.series||[];
  const monthlyLabel=value=>{
    const match=/^(\d{4})-(\d{2})$/.exec(value);
    if(!match)return '';
    return new Intl.DateTimeFormat('ru-RU',{month:'long',year:'numeric',timeZone:'UTC'}).format(new Date(Date.UTC(Number(match[1]),Number(match[2])-1)));
  };
  mkDialog(profile.name,`<div class="mk-profile-summary"><span class="mk-profile-icon">${icon(kind==='org'?'facilities':'personal_cards')}</span><div><span>${kind==='org'?'Организация':'Охранник'}</span>
    <p><b>${profile.count ? '★ '+esc(mkScore(profile.score)) : 'Пока без оценок'}</b> · ${esc(mkReviewCount(profile.count))}</p></div></div>
    <div class="mk-section-head"><h3>Оценки по месяцам</h3><label class="mk-inline-field">Период<select name="months">${mkSelectOptions([[2,'2 месяца'],[3,'3 месяца']],months)}</select></label></div>
    <table class="mk-series"><caption class="mk-sr">Средняя оценка и количество отзывов по месяцам</caption><thead><tr><th scope="col">Месяц</th><th scope="col">Оценка</th><th scope="col">Отзывы</th><th scope="col">4–5 ★</th><th scope="col">1–2 ★</th></tr></thead><tbody>${series.map(row=>`<tr><th scope="row">${esc(monthlyLabel(row.month))}</th><td>${esc(mkScore(row.score))}</td><td>${num(row.count)}</td><td>${num(row.positive)}</td><td>${num(row.negative)}</td></tr>`).join('')}</tbody></table>
    <div class="mk-section-head"><h3>Отзывы участников</h3></div>${profile.reviews.length ? `<ol class="mk-review-list">${profile.reviews.map(row=>`<li><div class="mk-review-meta"><strong>${esc(row.author_name)}</strong><span class="mk-rating">★ ${esc(mkScore(row.score))}</span></div>
    <p>${esc(row.text)}</p><small>${esc(mkDate(row.created_at))}${Number(row.is_demo)?' · Демонстрационный отзыв':''}</small></li>`).join('')}</ol>` : '<p class="mk-note">Опубликованных отзывов пока нет.</p>'}${mkOffsetPager(offset,profile.next_offset,25)}`);
  mkClick(dialog,'[data-offset]',button=>marketProfile(kind,id,months,Number(button.dataset.offset)));
  const period=dialog.querySelector('[name=months]');
  period.onchange=async()=>{period.disabled=true;try{await marketProfile(kind,id,Number(period.value));}catch(error){toast(error.message,true);}finally{period.disabled=false;}};
}

async function marketReviews(area,offset=0) {
  const result=await api('market/reviews/eligible','GET',null,{limit:30,offset});
  const rows=result.items;
  const employer=S.me.tenant||{};
  const showProfile=employer.id ? mkButton('Отзывы о моей организации','data-my-profile','facilities') : '';
  area.innerHTML=mkHeading('Отзывы','Оцените работу охранника после совместной смены.',showProfile)+
    (rows.length?`<div class="mk-list">${rows.map(row=>`<article class="mk-row"><span class="mk-avatar">${initials(row.name)}</span><div class="mk-row-text"><strong>${esc(row.name)}</strong>
      <span>${esc(row.facility_name)}</span><small>${esc(mkDate(row.finished_at))}</small></div><div class="mk-row-actions">
      ${row.review_id?mkTag('Отзыв оставлен','green'):mkButton('Оставить отзыв',`data-review-shift="${esc(row.assignment_id)}"`,'market_reviews',true)}
      ${mkButton('Профиль',`data-review-profile="${esc(row.assignment_id)}"`,'personal_cards')}</div></article>`).join('')}</div>` :
      mkEmpty('market_reviews','Пока нет завершённых совместных смен','Когда работа по вакансии завершится, вы сможете оставить отзыв.'))+mkOffsetPager(offset,result.next_offset,30);
  mkClick(area,'[data-offset]',button=>marketReviews(area,Number(button.dataset.offset)));
  mkClick(area,'[data-my-profile]',()=>marketProfile('org',employer.id));
  mkClick(area,'[data-review-shift]',button=>writeReview(rows.find(row=>row.assignment_id===button.dataset.reviewShift)));
  mkClick(area,'[data-review-profile]',button=>{const row=rows.find(item=>item.assignment_id===button.dataset.reviewProfile);return marketProfile(row.kind,row.profile_id);});
}

function writeReview(row) {
  mkDialog('Отзыв об охраннике',`<form class="mk-form"><div class="mk-callout">${icon('shifts')}<div><strong>${esc(row.name)}</strong><p>${esc(row.facility_name)} · ${esc(mkDate(row.finished_at))}</p></div></div>
    <label>Оценка<select name="score" required>${mkSelectOptions([['','Выберите оценку'],[5,'5 — отлично'],[4,'4 — хорошо'],[3,'3 — удовлетворительно'],[2,'2 — плохо'],[1,'1 — очень плохо']])}</select></label>
    <label>Ваш отзыв<textarea name="text" rows="4" minlength="1" maxlength="2000" required placeholder="Как прошла смена, что удалось и что можно улучшить"></textarea></label>
    <p class="mk-note">Отзыв от имени организации появится в публичном профиле охранника.</p>${mkFormError}<div class="mk-form-footer"><button type="submit" class="btn primary">Опубликовать отзыв</button></div></form>`);
  mkBindForm(dialog.querySelector('form'),async data=>{await api('market/reviews','POST',{assignment_id:row.assignment_id,score:Number(data.score),text:data.text});dialog.close();await navigate('market_reviews');toast('Отзыв опубликован');});
}

async function marketTickets(area,offset=0) {
  const owner=APP==='platform';
  const data=await api('support/tickets','GET',null,{...mkTicketFilter,limit:30,offset});
  area.innerHTML=mkHeading(owner?'Обращения в поддержку':'Мои обращения',owner?'Технические и юридические вопросы организаций и охранников.':'Задайте технический или юридический вопрос и следите за ответом.',owner?'':mkButton('Новое обращение','data-new-ticket','plus',true))+
    `<form class="mk-filters" data-ticket-search><label>Найти обращение<input name="q" type="search" value="${esc(mkTicketFilter.q)}" placeholder="Тема обращения"></label><label>Категория<select name="category">${mkSelectOptions([['','Все категории'],...Object.entries(mkCategories)],mkTicketFilter.category)}</select></label>
    <label>Статус<select name="status">${mkSelectOptions([['','Все статусы'],...Object.entries(mkTicketStates)],mkTicketFilter.status)}</select></label><button type="submit" class="btn">Показать</button></form>`+
    (data.items.length?`<div class="mk-list">${data.items.map(row=>`<button class="mk-row" type="button" data-ticket-id="${esc(row.id)}"><span class="mk-row-icon">${icon(row.category==='legal'?'contracts':'market_tickets')}</span>
    <span class="mk-row-text"><strong>${esc(row.subject)}</strong><span>${esc(mkCategories[row.category] || row.category)}${owner?' · '+esc(row.requester_name):''}</span><small>${owner&&row.tenant_name?esc(row.tenant_name)+' · ':''}${esc(mkDate(row.updated_at))}${Number(row.is_demo)?' · Демо':''}</small></span>${mkTicketState(row.status)}${icon('arrow')}</button>`).join('')}</div>` :
    mkEmpty('market_tickets','Обращений по этим условиям нет',owner?'Новые вопросы участников появятся здесь.':'Создайте обращение, чтобы связаться с поддержкой.'))+mkOffsetPager(offset,data.next_offset,30);
  mkClick(area,'[data-offset]',button=>marketTickets(area,Number(button.dataset.offset)));
  mkClick(area,'[data-new-ticket]',()=>newMarketTicket());
  mkClick(area,'[data-ticket-id]',button=>marketTicketDetails(button.dataset.ticketId));
  mkBindForm(area.querySelector('[data-ticket-search]'),fields=>{mkTicketFilter=fields;return navigate('market_tickets');});
}

function newMarketTicket(assignmentId) {
  mkDialog('Новое обращение',`<form class="mk-form" data-ticket-form><label>Категория<select name="category">${mkSelectOptions(Object.entries(mkCategories))}</select></label>
    <label>Тема<input name="subject" minlength="3" maxlength="160" required placeholder="Кратко опишите вопрос"></label>
    <label>Подробности<textarea name="text" rows="5" maxlength="5000" required placeholder="Что произошло и какой помощи вы ожидаете"></textarea></label>
    ${mkFormError}<div class="mk-form-footer"><button type="submit" class="btn primary">Отправить обращение</button></div></form>`);
  const key=globalThis.crypto?.randomUUID?.();
  mkBindForm(dialog.querySelector('[data-ticket-form]'),async fields=>{
    const data=await api('support/tickets','POST',{...fields,request_key:key,...(assignmentId?{assignment_id:assignmentId}:{})});
    dialog.close();mkTicketFilter={q:'',category:'',status:''};await navigate('market_tickets');await marketTicketDetails(data.id);toast('Обращение отправлено');
  });
}

function ticketContext(context) {
  if(!context?.requester)return '';
  const {requester,assignment,stats,profile,recent_tickets}=context;
  const entries=[['Имя',requester.name],['Роль',roles[requester.role]||requester.role],['Организация',requester.tenant_name],['Состояние аккаунта',statuses[requester.status]||requester.status]];
  if(assignment)entries.push(['Работодатель по смене',assignment.tenant_name],['Объект',assignment.facility_name],['Пост',assignment.post_name],['Охранник',assignment.guard_name],['Начало смены',mkDate(assignment.starts_at)]);
  return `<aside class="mk-context"><h3>Карточка заявителя</h3>
    <dl class="mk-dl">${entries.filter(([,value])=>value).map(([k,v])=>`<div><dt>${esc(k)}</dt><dd>${esc(v)}</dd></div>`).join('')}</dl>
    ${stats?`<div class="mk-stats">${[['Обращения',stats.tickets],['Открытые',stats.open_tickets],['Отклики',stats.applications],['Назначения',stats.assignments]].map(([k,v])=>`<div><strong>${num(v)}</strong><small>${esc(k)}</small></div>`).join('')}</div>`:''}
    ${profile?mkButton('Отзывы и оценки','data-requester-profile','market_reviews'):''}
    ${assignment?.tenant_id?mkButton('Кабинет работодателя по смене',`data-workspace="${esc(assignment.tenant_id)}"`,'facilities'):''}
    ${requester.tenant_id && requester.tenant_id!==assignment?.tenant_id?mkButton('Кабинет организации заявителя',`data-workspace="${esc(requester.tenant_id)}"`,'facilities'):''}
    ${recent_tickets?.length?`<h4>Последние обращения</h4><div class="mk-recent">${recent_tickets.map(ticket=>`<button type="button" class="link" data-related-ticket="${esc(ticket.id)}">${esc(ticket.subject)}</button>`).join('')}</div>`:''}</aside>`;
}

async function marketTicketDetails(id,offset=0) {
  const path='support/tickets/'+encodeURIComponent(id), data=await api(path,'GET',null,{limit:50,offset});
  const {ticket,messages,context}=data, owner=APP==='platform';
  mkDialog(ticket.subject,`<div class="mk-card-labels">${mkTicketState(ticket.status)}${mkTag(mkCategories[ticket.category]||ticket.category)}</div>
    <p class="mk-note">${esc(ticket.requester_name)} · ${esc(mkDate(ticket.created_at))}${Number(ticket.is_demo)?' · Демонстрационное обращение':''}</p>${owner?ticketContext(context):''}
    <div class="mk-section-head"><h3>Переписка</h3>${mkButton('Обновить','data-reload-ticket','clock')}</div>
    ${mkMessageList(messages,row=>owner?Boolean(Number(row.is_staff)):!Number(row.is_staff))}${offset || data.next_offset!=null?'<div class="mk-actions">'+(offset?mkButton('Более новые сообщения','data-newer-ticket'):'')+(data.next_offset!=null?mkButton('Более ранние сообщения','data-older-ticket'):'')+'</div>':''}
    ${ticket.status!=='closed'?`<form class="mk-form" data-ticket-reply><label>Ваш ответ<textarea name="text" rows="3" maxlength="5000" required></textarea></label>${mkFormError}
    <div class="mk-form-footer"><button class="btn primary" type="submit">Отправить ответ</button></div></form>`:'<p class="mk-note">Обращение закрыто.</p>'}
    ${owner?`<form class="mk-form mk-decision" data-ticket-status><label>Статус обращения<select name="status">${mkSelectOptions(Object.entries(mkTicketStates),ticket.status)}</select></label>${mkFormError}<div class="mk-form-footer"><button class="btn" type="submit">Сохранить статус</button></div></form>`:''}`);
  mkClick(dialog,'[data-reload-ticket]',()=>marketTicketDetails(id));
  mkClick(dialog,'[data-older-ticket]',()=>marketTicketDetails(id,data.next_offset));
  mkClick(dialog,'[data-newer-ticket]',()=>marketTicketDetails(id,Math.max(0,offset-50)));
  if (owner && context) {
    mkClick(dialog,'[data-requester-profile]',()=>marketProfile(context.profile.kind,context.profile.id));
    mkClick(dialog,'[data-workspace]',button=>{dialog.close();S.tenant=button.dataset.workspace;S.refs={};return navigate('dashboard');});
    mkClick(dialog,'[data-related-ticket]',button=>marketTicketDetails(button.dataset.relatedTicket));
  }
  if(ticket.status!=='closed') {
    const key=globalThis.crypto?.randomUUID?.();
    mkBindForm(dialog.querySelector('[data-ticket-reply]'),async fields=>{await api(path+'/messages','POST',{text:fields.text,request_key:key});await marketTicketDetails(id);});
  }
  if(owner)mkBindForm(dialog.querySelector('[data-ticket-status]'),async fields=>{await api(path+'/status','POST',{status:fields.status});await navigate('market_tickets');await marketTicketDetails(id);toast('Статус сохранён');});
}

async function marketModeration(area,offset=0) {
  const data=await api('market/reviews/moderation','GET',null,{...mkReviewFilter,limit:30,offset});
  area.innerHTML=mkHeading('Проверка отзывов','Просмотрите публикации и укажите причину изменения видимости.')+
    `<form class="mk-filters" data-review-search><label>Поиск<input type="search" name="q" value="${esc(mkReviewFilter.q)}" placeholder="Имя или текст отзыва"></label>
    <label>Видимость<select name="status">${mkSelectOptions([['published','Опубликованные'],['hidden','Скрытые']],mkReviewFilter.status)}</select></label><button type="submit" class="btn">Показать</button></form>`+
    (data.items.length?`<div class="mk-list">${data.items.map(row=>`<button type="button" class="mk-row" data-review-id="${esc(row.id)}"><span class="mk-row-icon">${icon('market_reviews')}</span><span class="mk-row-text"><strong>${esc(row.profile_name)}</strong><span>${esc(row.text)}</span><small>${esc(row.author_name)} · ${esc(mkDate(row.created_at))}</small></span><span class="mk-rating">★ ${esc(mkScore(row.score))}</span>${icon('arrow')}</button>`).join('')}</div>`:
    mkEmpty('market_reviews','Отзывов по этим условиям нет'))+mkOffsetPager(offset,data.next_offset,30);
  mkClick(area,'[data-offset]',button=>marketModeration(area,Number(button.dataset.offset)));
  mkBindForm(area.querySelector('[data-review-search]'),fields=>{mkReviewFilter=fields;return navigate('market_moderation');});
  mkClick(area,'[data-review-id]',button=>{
    const row=data.items.find(item=>item.id===button.dataset.reviewId), hiding=row.status==='published';
    mkDialog('Проверка отзыва',`<h3>${esc(row.profile_name)} · ★ ${esc(mkScore(row.score))}</h3><p class="mk-prose">${esc(row.text)}</p><small>${esc(row.author_name)} · ${esc(mkDate(row.created_at))}</small>
      ${row.reason?`<p>Предыдущее решение — ${esc(row.reason)}</p>`:''}<form class="mk-form mk-decision"><label>Причина решения<textarea name="reason" required minlength="3" maxlength="500" rows="3"></textarea></label>
      ${mkFormError}<div class="mk-form-footer"><button type="submit" class="btn primary">${hiding?'Скрыть из профиля и рейтинга':'Восстановить публикацию'}</button></div></form>`);
    mkBindForm(dialog.querySelector('form'),async fields=>{
      await api('market/reviews/'+encodeURIComponent(row.id)+'/moderate','POST',{status:hiding?'hidden':'published',reason:fields.reason});
      dialog.close();await navigate('market_moderation');toast('Видимость отзыва изменена');
    });
  });
}
