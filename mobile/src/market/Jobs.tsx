import React, {useState} from 'react';
import { Linking, Pressable, View } from 'react-native';
import { useApp } from '../state';
import type { Row } from '../core/types';
import { Badge, Button, Card, colors, Empty, Field, Heading, Label, s, Text } from '../ui/components';
import { ActionError, applicationStatus, Choice, m, type MarketNav, payLabel, ReadState, timeLabel, useMarketQuery, vacancyType } from './common';
import { ShiftFields, shiftInput, useShiftSelection } from './Publish';

const jobTypes = [['', 'Все'], ['PERMANENT', 'Постоянные'], ['URGENT', 'Срочные']] as const;
const market = '/v1/market/';

export function Vacancies({go, employer=false}: {go: MarketNav; employer?: boolean}) {
  const [text, setText] = useState(''), [search, setSearch] = useState(''), [type, setType] = useState(''), [page, setPage] = useState(1);
  const params = new URLSearchParams({page: String(page)});
  if (search) params.set('q', search);
  if (type) params.set('employment_type', type);
  if (employer) params.set('mine', '1');
  const query = useMarketQuery(market + 'vacancies?' + params.toString());
  return <><Heading>{employer ? 'Мои вакансии' : 'Вакансии'}</Heading>
    {employer && <Button onPress={() => go('publish')}>Разместить вакансию</Button>}
    <Button secondary onPress={() => go('applications')}>{employer ? 'Отклики охранников' : 'Мои отклики и чаты'}</Button>
    <Card><Field label="Поиск вакансии" value={text} onChange={setText} placeholder="Объект, город, название" testID="vacancy-search"/>
      <Button secondary icon="search" onPress={() => {setSearch(text.trim()); setPage(1);}}>Найти</Button></Card>
    <Choice value={type} items={jobTypes} onChange={value => {setType(value); setPage(1);}}/>
    <ReadState query={query}/>
    {query.data?.items.map((v: Row) => <Card key={v.id} onPress={() => go('vacancy', {id: v.id})}>
      <Badge tone={v.employment_type === 'URGENT' ? 'amber' : 'teal'}>{vacancyType(v.employment_type)}</Badge>
      <Heading small>{v.name}</Heading><Text style={m.amount}>{payLabel(v)}</Text><Label>{v.organization_name}</Label>
      <Label muted>{[v.city, v.facility_name].filter(Boolean).join(' · ')}</Label>
      {!!(v.starts_at || v.schedule) && <Label>{v.starts_at ? timeLabel(v.starts_at, v.timezone) : v.schedule}</Label>}
      {v.application_id && <Badge>{applicationStatus[v.application_status] ?? 'Вы откликнулись'}</Badge>}
    </Card>)}
    {query.data?.items.length === 0 && <Empty title="Вакансий пока нет" text={employer ? 'Опубликуйте первую вакансию для своего объекта.' : 'Попробуйте другой город или тип работы.'} icon="search"/>}
    {page > 1 && <Button secondary onPress={() => setPage(page - 1)}>Предыдущая страница</Button>}
    {page < Number(query.data?.pages ?? 0) && <Button secondary onPress={() => setPage(page + 1)}>Следующая страница</Button>}
  </>;
}

export function Vacancy({id, go, employer}: {id:string; go: MarketNav; employer: boolean}) {
  const query = useMarketQuery(market + 'vacancies/' + id), { api, online } = useApp();
  const [message, setMessage] = useState(''), [share, setShare] = useState(false), [busy, setBusy] = useState(false), [error, setError] = useState('');
  const v = query.data;
  const street=String(v?.address ?? '').trim(), city=String(v?.city ?? '').trim();
  const address=street.toLocaleLowerCase('ru-RU').includes(city.toLocaleLowerCase('ru-RU')) ? street : [city,street].filter(Boolean).join(', ');
  async function apply() {
    if (!api || !v || busy) return;
    setBusy(true); setError('');
    try {
      const result = await api.request(market + 'vacancies/' + id + '/apply', 'POST', {message: message.trim(), share_phone: share});
      go('chat', {id: result.id, vacancy_name: v.name, organization_name: v.organization_name, status: result.status});
    } catch (err) {setError((err as Error).message);} finally {setBusy(false);}
  }
  return <><ReadState query={query}/>{v && <>
    <Badge tone={v.employment_type === 'URGENT' ? 'amber' : 'teal'}>{vacancyType(v.employment_type)}</Badge>
    <Heading>{v.name}</Heading>{v.availability_reason && <Card><Label>{v.availability_reason}</Label></Card>}<Card><Text style={m.amount}>{payLabel(v)}</Text><Label>{v.organization_name}</Label>
      <Button secondary icon="user" onPress={() => go('reputation', {kind: 'org', id: v.tenant_id})}>Отзывы об организации</Button></Card>
    <Card><Heading small>Место и график</Heading><Label>{[v.facility_name, v.post_name].filter(Boolean).join(' · ')}</Label>
      <Label muted>{address}</Label>
      {v.starts_at && <Label>Начало · {timeLabel(v.starts_at,v.timezone)}</Label>}{v.ends_at && <Label>Окончание · {timeLabel(v.ends_at,v.timezone)}</Label>}
      {v.timezone && <Text style={s.caption}>Время объекта · {v.timezone}</Text>}{v.schedule && <Label>{v.schedule}</Label>}
      {!!v.qualification && <Label>Разряд от {v.qualification}</Label>}{v.description && <Label>{v.description}</Label>}</Card>
    {employer ? <Button onPress={() => go('applications', {vacancy_id: id})}>Посмотреть отклики</Button> : v.application_id ?
      <Button onPress={() => go('chat', {id: v.application_id, vacancy_name: v.name, organization_name: v.organization_name, status: v.application_status})}>Открыть чат по отклику</Button> :
      !v.availability_reason && <Card><Heading small>Ваш отклик</Heading><Field label="Сообщение работодателю" value={message} onChange={setMessage} multiline placeholder="Можно оставить пустым"/>
        <Pressable accessibilityRole="checkbox" accessibilityState={{checked:share}} onPress={() => setShare(!share)} style={[s.row,{minHeight:52}]}>
          <Text style={{fontSize:24,color:colors.accent}}>{share ? '☑' : '☐'}</Text><View style={{flex:1}}><Label>Разрешаю работодателю позвонить мне</Label></View></Pressable>
        <ActionError message={error}/><Button loading={busy} disabled={!online} onPress={() => void apply()}>Откликнуться бесплатно</Button></Card>}
  </>}</>;
}

export function Applications({go, employer, vacancy}: {go:MarketNav; employer:boolean; vacancy?:string}) {
  const [page,setPage]=useState(1);
  const params=new URLSearchParams({page:String(page),limit:'25'});
  if (vacancy) params.set('vacancy_id',vacancy);
  const query = useMarketQuery(market + 'applications?'+params.toString());
  const rows:Row[] = query.data?.items ?? [];
  return <><Heading>{employer ? 'Отклики охранников' : 'Мои отклики'}</Heading><ReadState query={query}/>
    {rows.map(r => <Card key={r.id} onPress={() => go('chat', r)}><Badge tone={r.status === 'HIRED' ? 'green' : 'teal'}>{applicationStatus[r.status] ?? r.status}</Badge>
      <Heading small>{r.vacancy_name}</Heading><Label>{employer ? r.guard_name : r.organization_name}</Label>
      {r.facility_name && <Label muted>{r.facility_name}</Label>}<Label>Открыть отклик и чат →</Label></Card>)}
    {query.data && !rows.length && <Empty title="Откликов пока нет" text={employer ? 'Здесь появятся охранники, откликнувшиеся на вакансию.' : 'Выберите вакансию и отправьте бесплатный отклик.'} icon="chat"/>}
    {page>1 && <Button secondary onPress={()=>setPage(page-1)}>Предыдущая страница</Button>}
    {page<Number(query.data?.pages??0) && <Button secondary onPress={()=>setPage(page+1)}>Следующая страница</Button>}</>;
}

export function Chat({row, go, employer}: {row:Row; go: MarketNav; employer:boolean}) {
  const {api,online} = useApp(), base = market + 'applications/' + row.id;
  const [page,setPage]=useState(1);
  const apps = useMarketQuery(base, true);
  const entry = apps.data ?? row;
  const hasAccount=!!entry.guard_user_id;
  const query=useMarketQuery(hasAccount ? base+'/messages?page='+page : '',page===1);
  const [message,setMessage] = useState(''), [error,setError] = useState(''), [busy,setBusy] = useState(false);
  const [hiring,setHiring] = useState(false), [grade,setGrade] = useState('');
  const options = useMarketQuery(employer && hiring && !entry.shift_id ? market+'options' : '');
  const selection = useShiftSelection();
  async function act(action:'messages'|'hire'|'reject') {
    if (!api || busy) return;
    setBusy(true); setError('');
    try {
      const body: Row = action === 'messages' ? {body: message.trim()} : {};
      if (action === 'hire') {
        if (!entry.shift_id) Object.assign(body, shiftInput(selection, options.data));
        if (entry.qualification == null) {
          if (!grade) throw new Error('Укажите подтверждённый разряд охранника.');
          body.qualification=Number(grade);
        }
      }
      await api.request(base + '/' + action, 'POST', body);
      if (action === 'messages') {setMessage('');setPage(1);} else {setHiring(false); apps.reload();}
      query.reload();
    } catch (err) {setError((err as Error).message);} finally {setBusy(false);}
  }
  return <><ReadState query={apps}/><Heading>{entry.vacancy_name || 'Чат по отклику'}</Heading><Card><Badge>{applicationStatus[entry.status] ?? 'Отклик'}</Badge>
    <Label>{employer ? entry.guard_name : entry.organization_name}</Label>
    {entry.availability_reason && entry.status!=='HIRED' && <Label muted>{entry.availability_reason}</Label>}
    {entry.message && <Label>Текст отклика · {entry.message}</Label>}
    {(employer ? entry.guard_user_id : entry.tenant_id) && <Button secondary onPress={() => go('reputation', {kind: employer ? 'guard' : 'org', id: employer ? entry.guard_user_id : entry.tenant_id})}>Открыть профиль и отзывы</Button>}
    {employer && entry.phone && <Button secondary onPress={() => {void Linking.openURL('tel:' + String(entry.phone).replace(/[^+\d]/g, '')).catch(() => setError('Не удалось открыть приложение для звонков.'));}}>Позвонить охраннику</Button>}
    {employer && entry.can_hire && entry.status !== 'HIRED' && entry.status !== 'REJECTED' && <>
      {hiring && <>{!entry.shift_id && <><ReadState query={options}/>{options.data && <ShiftFields model={selection} options={options.data} facilityId={entry.facility_id}/>}</>}
        {entry.qualification == null && <Choice label="Подтверждённый разряд охранника" value={grade} items={[1,2,3,4,5,6].map(g => [String(g),String(g)] as const)} onChange={setGrade}/>}</>}
      <Button disabled={!online} loading={busy} onPress={() => hiring ? void act('hire') : setHiring(true)}>{hiring ? 'Подтвердить назначение на смену' : 'Выбрать охранника'}</Button>
      {hiring && <Button secondary onPress={() => setHiring(false)}>Отмена</Button>}
      {!hiring && <Button secondary disabled={busy || !online} onPress={() => void act('reject')}>Отклонить отклик</Button>}
    </>}</Card>
    {!hasAccount && apps.data && <Label muted>Кандидат оставил контактный отклик без профиля. Свяжитесь по указанному номеру.</Label>}
    {hasAccount && <><Heading small>Переписка</Heading><ReadState query={query}/>
    {page<Number(query.data?.pages??0) && <Button secondary onPress={()=>setPage(page+1)}>Предыдущие сообщения</Button>}
    {query.data?.items.length === 0 && <Label muted>Начните разговор об условиях работы.</Label>}
    {query.data?.items.map((msg:Row) => <View key={msg.id} style={[m.bubble,msg.author_id === api?.session?.user.id && m.myBubble]}>
      <Text style={s.caption}>{msg.author_name} · {timeLabel(msg.created_at)}</Text><Label>{msg.body}</Label></View>)}
    {page>1 && <Button secondary onPress={()=>setPage(page-1)}>Более новые сообщения</Button>}
    {entry.status==='REJECTED' ? <Label muted>Отклик отклонён. История переписки сохранена.</Label> :
      <Card><Field label="Сообщение" value={message} onChange={setMessage} multiline/>
        <Button disabled={!message.trim() || !online} loading={busy} onPress={() => void act('messages')}>Отправить сообщение</Button></Card>}</>}
    <ActionError message={error}/>
  </>;
}
