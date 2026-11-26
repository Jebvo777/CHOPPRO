import React, {useState} from 'react';
import { Badge, Button, Card, Empty, Field, Heading, Label, s, Text } from '../ui/components';
import { useApp } from '../state';
import type {Row} from '../core/types';
import {Choice, timeLabel, useMarketQuery} from './common';

export function Calendar({open}: {open:(row:Row,operational:boolean)=>void}) {
  const {snapshot}=useApp(), schedule=useMarketQuery('/v1/market/calendar');
  const [filter,setFilter]=useState('upcoming'),[q,setQ]=useState('');
  const records=new Map<string,Row>();
  for(const row of schedule.data?.items ?? [])records.set(row.id,row);
  for(const row of snapshot!.assignments)records.set(row.id,{...records.get(row.id),...row,operational:true});
  const dateValue=(value:string)=>Date.parse(value.includes('T') ? value : value.replace(' ','T')+'Z');
  const now=Date.now(), rows=Array.from(records.values()).filter(r => {
    const past=dateValue(r.ends_at)<now;
    if (filter==='upcoming' && past || filter==='past' && !past) return false;
    return [r.organization_name,r.facility_name,r.post_name,r.address].join(' ').toLowerCase().includes(q.trim().toLowerCase());
  }).sort((a,b)=>(filter==='past' ? -1 : 1)*(dateValue(a.starts_at)-dateValue(b.starts_at)));
  return <><Heading>Ваши смены</Heading><Field label="Поиск по объекту, организации или адресу" value={q} onChange={setQ}/>
    <Choice items={[[ 'upcoming','Предстоящие' ],['past','Прошедшие'],['all','Все']]} value={filter} onChange={setFilter}/>
    {schedule.error && <Card><Label>{schedule.error}</Label><Label muted>Здесь виден сохранённый рабочий график.</Label><Button secondary onPress={schedule.reload}>Обновить график</Button></Card>}
    {rows.map(row=><Card key={row.id} accent onPress={()=>open(row,!!row.operational)}>
      <Badge>{timeLabel(row.starts_at,row.timezone)} — {timeLabel(row.ends_at,row.timezone)}</Badge>
      <Heading small>{row.facility_name}</Heading><Label>{row.organization_name ?? snapshot!.tenant?.name}</Label>
      <Label>{row.post_name}</Label><Text style={s.caption}>{row.address}</Text>
      {row.route_names?.length > 0 && <Label>Обход · {row.route_names.join(', ')}</Label>}</Card>)}
    {!rows.length && <Empty title="Смены не найдены" text="Выбранные работодателями смены появятся в вашем графике."/>}</>;
}

export function FutureShift({row}:{row:Row}) {
  return <><Heading>{row.facility_name}</Heading><Card><Heading small>{row.organization_name}</Heading><Label>{row.post_name}</Label>
    <Label>Начало · {timeLabel(row.starts_at,row.timezone)}</Label><Label>Окончание · {timeLabel(row.ends_at,row.timezone)}</Label>
    <Label>{row.address}</Label>{row.timezone && <Text style={s.caption}>Время объекта · {row.timezone}</Text>}</Card>
    <Card><Heading small>Маршрут обхода</Heading><Label>{row.route_names?.join(', ') || 'Маршрут пока не опубликован.'}</Label></Card></>;
}
