import React, {useState} from 'react';
import { View } from 'react-native';
import {useApp} from '../state';
import type {Row} from '../core/types';
import {Badge, Button, Card, Empty, Field, Heading, Label, s, Text} from '../ui/components';
import {ActionError, Choice, m, type MarketNav, PageControls, ReadState, timeLabel, useMarketQuery} from './common';

const publicMarket = '/v1/public/market/';
const scoreText = (value:unknown) => value == null ? 'Пока без оценок' : Number(value).toLocaleString('ru-RU',{minimumFractionDigits:1, maximumFractionDigits:2}) + ' из 5';

export function Rankings({go}: {go:MarketNav}) {
  const [kind,setKind]=useState('org'), [period,setPeriod]=useState('month'), [offset,setOffset]=useState(0);
  const query=useMarketQuery(publicMarket+'rankings?kind='+kind+'&period='+period+'&limit=25&offset='+offset);
  return <><Heading>Рейтинг</Heading>
    <Choice value={kind} onChange={v=>{setKind(v);setOffset(0);}} items={[[ 'org','Организации' ],[ 'guard','Охранники' ]]}/>
    <Choice value={period} onChange={v=>{setPeriod(v);setOffset(0);}} items={[[ 'month','Месяц' ],[ 'quarter','Квартал' ],[ 'year','Год' ]]}/>
    <ReadState query={query}/>
    {query.data?.items.map((row:Row) => <Card key={row.id} onPress={() => go('reputation',{kind,id:row.id})}>
      <Badge>{row.rank} место{row.has_demo ? ' · демо' : ''}</Badge><Heading small>{row.name}</Heading><Label>{scoreText(row.score)} · Отзывов {row.count}</Label></Card>)}
    {query.data?.items.length === 0 && <Empty title="Оценок за период пока нет" text="В рейтинге появятся участники, получившие отзывы за работу." icon="user"/>}
    <PageControls offset={offset} next={query.data?.next_offset} setOffset={setOffset} size={25}/></>;
}

export function Reputation({row}: {row:Row}) {
  const [months,setMonths]=useState('3'),[offset,setOffset]=useState(0);
  const query=useMarketQuery(publicMarket+'profiles/'+row.kind+'/'+row.id+'?months='+months+'&limit=25&offset='+offset), profile=query.data;
  return <><ReadState query={query}/>{profile && <><Heading>{profile.name}</Heading>
    <Card><Label muted>{row.kind === 'org' ? 'Организация' : 'Охранник'}</Label>
      <Text style={m.amount}>{scoreText(profile.score)}</Text><Label>Отзывов · {profile.count}</Label></Card>
    <Heading small>Оценки по месяцам</Heading><Choice value={months} onChange={setMonths} items={[[ '2','За 2 месяца' ],[ '3','За 3 месяца' ]]}/>
    <Card>{profile.series.map((item:Row) => <View key={item.month}><Label>{new Date(item.month+'-15T12:00:00Z').toLocaleDateString('ru-RU',{month:'long',year:'numeric'})}</Label>
      <Text style={s.caption}>{scoreText(item.score)} · Отзывов {item.count}</Text></View>)}</Card>
    <Heading small>Отзывы</Heading>{profile.reviews.map((review:Row) => <Card key={review.id}><Badge>{scoreText(review.score)}{review.is_demo?' · демо':''}</Badge><Label>{review.text}</Label>
      <Label muted>{review.author_name} · {timeLabel(review.created_at).split(',')[0]}</Label></Card>)}
    {!profile.reviews.length && <Label muted>Опубликованных отзывов пока нет.</Label>}
    <PageControls offset={offset} next={profile.next_offset} setOffset={setOffset} size={25}/></>}</>;
}

export function ReviewList({go}: {go:MarketNav}) {
  const [offset,setOffset]=useState(0);
  const query=useMarketQuery('/v1/market/reviews/eligible?limit=25&offset='+offset);
  return <><Heading>Отзывы о работе</Heading><ReadState query={query}/>
    {query.data?.items.map((r:Row) => <Card key={r.assignment_id}><Heading small>{r.name}</Heading><Label>{r.facility_name}</Label>
      <Label muted>Смена завершена · {timeLabel(r.finished_at)}</Label>
      {r.review_id ? <Badge tone="green">Отзыв оставлен</Badge> : <Button onPress={() => go('review',r)}>Оценить работу</Button>}
      <Button secondary onPress={() => go('reputation',{id:r.profile_id,kind:r.kind})}>Посмотреть профиль</Button></Card>)}
    {query.data?.items.length === 0 && <Empty title="Пока нечего оценивать" text="После завершения смены здесь можно оставить отзыв о совместной работе." icon="calendar"/>}
    <PageControls offset={offset} next={query.data?.next_offset} setOffset={setOffset} size={25}/></>;
}

export function ComposeReview({row,go}: {row:Row;go:MarketNav}) {
  const {api,online}=useApp(), [score,setScore]=useState(''),[text,setText]=useState(''),[busy,setBusy]=useState(false),[error,setError]=useState('');
  async function submit() {
    if (!api || busy) return;
    setBusy(true);setError('');
    try {await api.request('/v1/market/reviews','POST',{assignment_id:row.assignment_id,score:Number(score),text:text.trim()});go('reviews');}
    catch(err){setError((err as Error).message);}finally{setBusy(false);}
  }
  return <><Heading>Новый отзыв</Heading><Card><Heading small>{row.name}</Heading><Label>{row.facility_name}</Label>
    <Choice label="Оценка от 1 до 5" items={[1,2,3,4,5].map(n => [String(n),String(n)] as const)} value={score} onChange={setScore}/>
    <Field label="Как прошла работа?" value={text} onChange={setText} multiline placeholder="Что будущим коллегам стоит знать"/>
    <Label muted>Отзыв будет виден в публичном профиле.</Label><ActionError message={error}/>
    <Button loading={busy} disabled={!online || !score || !text.trim()} onPress={() => void submit()}>Опубликовать отзыв</Button></Card></>;
}
