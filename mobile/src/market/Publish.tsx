import React, {useState} from 'react';
import { View } from 'react-native';
import { useApp } from '../state';
import type { Row } from '../core/types';
import { Button, Card, Empty, Field, Heading, Label } from '../ui/components';
import { ActionError, Choice, type MarketNav, ReadState, timeLabel, useMarketQuery } from './common';

export function useShiftSelection() {
  const [mode, setMode] = useState('existing'), [post, setPost] = useState(''), [shift, setShift] = useState('');
  const [start, setStart] = useState(''), [end, setEnd] = useState('');
  return {mode,setMode,post,setPost,shift,setShift,start,setStart,end,setEnd};
}
type Selection = ReturnType<typeof useShiftSelection>;

function localIso(value:string, zone:string) {
  const match = /^(\d{2})\.(\d{2})\.(\d{4})\s+(\d{2}):(\d{2})$/.exec(value.trim());
  if (!match) throw new Error('Введите дату и время в формате ДД.ММ.ГГГГ ЧЧ:ММ.');
  const [,dd,mm,yyyy,hh,mi] = match;
  const target = Date.UTC(Number(yyyy),Number(mm)-1,Number(dd),Number(hh),Number(mi));
  const formatter = new Intl.DateTimeFormat('en-GB',{timeZone:zone,year:'numeric',month:'2-digit',day:'2-digit',hour:'2-digit',minute:'2-digit',hourCycle:'h23'});
  function atZone(ts:number) {
    const p = Object.fromEntries(formatter.formatToParts(new Date(ts)).map(part => [part.type,part.value]));
    return Date.UTC(Number(p.year),Number(p.month)-1,Number(p.day),Number(p.hour),Number(p.minute));
  }
  let utc = target;
  for (let i=0;i<3;i++) utc += target - atZone(utc);
  if (atZone(utc) !== target || Number(mm) < 1 || Number(mm) > 12 || Number(hh)>23 || Number(mi)>59 || new Date(target).getUTCDate() !== Number(dd)) {
    throw new Error('Проверьте дату и время по часовому поясу объекта.');
  }
  return new Date(utc).toISOString();
}

export function shiftInput(model:Selection, options:Row | null) {
  if (model.mode === 'existing') {
    if (!model.shift) throw new Error('Выберите смену.');
    return {shift_id:model.shift};
  }
  const post = options?.posts.find((p:Row) => p.id === model.post);
  if (!post) throw new Error('Выберите объект и пост.');
  const starts_at = localIso(model.start, post.timezone || 'Europe/Moscow');
  const ends_at = localIso(model.end, post.timezone || 'Europe/Moscow');
  if (ends_at <= starts_at) throw new Error('Смена должна закончиться после начала.');
  return {post_id:post.id, starts_at, ends_at};
}

function SelectRow({label, rows, id, pick, title}: {label:string;rows:Row[];id:string;pick:(id:string)=>void;title:(row:Row)=>string}) {
  const [open,setOpen] = useState(false), [filter,setFilter] = useState('');
  const selected=rows.find(r => r.id === id), shown=rows.filter(r => title(r).toLowerCase().includes(filter.trim().toLowerCase()));
  return <View><Label>{label}</Label><Button secondary onPress={() => setOpen(!open)}>{selected ? title(selected) : 'Выбрать'}</Button>
    {open && <><Field label={'Поиск · '+label} value={filter} onChange={setFilter}/>
      {shown.slice(0,12).map(r => <Button key={r.id} secondary onPress={() => {pick(r.id); setOpen(false); setFilter('');}}>{title(r)}</Button>)}
      {shown.length > 12 && <Label muted>Уточните поиск, чтобы увидеть нужную запись.</Label>}
      {!shown.length && <Label muted>Нет подходящих записей.</Label>}</>}</View>;
}

export function ShiftFields({model,options,facilityId}: {model:Selection;options:Row;facilityId?:string}) {
  const posts:Row[] = (options.posts ?? []).filter((r:Row) => !facilityId || r.facility_id === facilityId);
  const shifts:Row[] = (options.shifts ?? []).filter((r:Row) => !facilityId || r.facility_id === facilityId);
  const byId = new Map(posts.map(r => [r.id,r])); const selected = byId.get(model.post);
  return <><Choice label="Первая смена" items={[[ 'existing', 'Из графика' ],[ 'new', 'Новая смена' ]]} value={model.mode} onChange={model.setMode}/>
    {model.mode === 'existing' ? <SelectRow label="Опубликованная смена" rows={shifts} id={model.shift} pick={model.setShift}
      title={r => [byId.get(r.post_id)?.facility_name, r.name, timeLabel(r.starts_at,byId.get(r.post_id)?.timezone)].filter(Boolean).join(' · ')}/> :
      <><SelectRow label="Объект и пост" rows={posts} id={model.post} pick={model.setPost} title={r => r.facility_name+' · '+r.name}/>
      {selected && <Label muted>Местное время объекта · {selected.timezone || 'Europe/Moscow'}</Label>}
      <Field label="Начало · день.месяц.год часы:минуты" value={model.start} onChange={model.setStart} placeholder="28.11.2026 08:00"/>
      <Field label="Окончание · день.месяц.год часы:минуты" value={model.end} onChange={model.setEnd} placeholder="28.11.2026 20:00"/></>}</>;
}

export function Publish({go}:{go:MarketNav}) {
  const {api,online} = useApp(), options = useMarketQuery('/v1/market/options');
  const [name,setName]=useState(''),[kind,setKind]=useState('URGENT'),[salary,setSalary]=useState(''),[salaryTo,setSalaryTo]=useState('');
  const [schedule,setSchedule]=useState(''),[description,setDescription]=useState(''),[grade,setGrade]=useState(''),[error,setError]=useState(''),[busy,setBusy]=useState(false);
  const selection = useShiftSelection();
  async function save() {
    if (!api || busy) return;
    setBusy(true);setError('');
    try {
      const from=Number(salary), to=salaryTo ? Number(salaryTo) : from;
      if (from < 0 || to < from || !Number.isFinite(to) || !Number.isFinite(from)) throw new Error('Проверьте сумму оплаты.');
      const payload = { name:name.trim(), employment_type:kind, salary_from:from, salary_to:to, schedule:schedule.trim(), description:description.trim(), ...(grade.trim() ? {qualification:Number(grade)} : {}), ...shiftInput(selection,options.data) };
      const result = await api.request('/v1/market/vacancies','POST',payload);
      go('vacancy',{id:result.id});
    } catch(err) {setError((err as Error).message);} finally {setBusy(false);}
  }
  return <><Heading>Новая вакансия</Heading><ReadState query={options}/>
    {options.data && (options.data.posts?.length || options.data.shifts?.length ? <Card>
      <Field label="Название вакансии" value={name} onChange={setName} placeholder="Охранник на дневную смену"/>
      <Choice label="Тип работы" items={[[ 'URGENT','Срочная смена' ],['PERMANENT','Постоянная работа']]} value={kind} onChange={setKind}/>
      <ShiftFields model={selection} options={options.data}/>
      <Field label="График работы" value={schedule} onChange={setSchedule} placeholder="Например, сутки через трое"/>
      <Field label={kind==='URGENT'?'Оплата за смену от, ₽':'Оплата в месяц от, ₽'} value={salary} onChange={setSalary} keyboardType="number-pad"/>
      <Field label="Оплата до, ₽" value={salaryTo} onChange={setSalaryTo} keyboardType="number-pad" placeholder="Та же сумма"/>
      <Field label="Минимальный разряд" value={grade} onChange={setGrade} keyboardType="number-pad" placeholder="По требованиям поста"/>
      <Field label="Условия и обязанности" value={description} onChange={setDescription} multiline/>
      <ActionError message={error}/><Button loading={busy} disabled={!name.trim() || !online} onPress={() => void save()}>Опубликовать вакансию</Button>
    </Card>:<Empty title="Добавьте объект и пост" text="Откройте полный кабинет работодателя для настройки объектов." icon="point"/>)}</>;
}
