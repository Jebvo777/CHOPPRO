import React, {useRef,useState} from 'react';
import {View} from 'react-native';
import * as Crypto from 'expo-crypto';
import {useApp} from '../state';
import type {Row} from '../core/types';
import {Badge, Button, Card, Empty, Field, Heading, Label, s, Text} from '../ui/components';
import {ActionError, Choice, m, type MarketNav, PageControls, ReadState, timeLabel, useMarketQuery} from './common';

const tickets='/v1/support/tickets';
const categoryName = (category:string) => category==='legal' ? 'Юридическая помощь' : 'Техническая поддержка';
const statusName:Record<string,string>={open:'Новое',in_progress:'В работе',closed:'Закрыто'};

function useRequestKey() {
  const last=useRef({body:'',key:''});
  return (body:string)=>{
    if (!last.current.key || body!==last.current.body) last.current={body,key:Crypto.randomUUID()};
    return last.current.key;
  };
}

export function Tickets({go}: {go:MarketNav}) {
  const [offset,setOffset]=useState(0);
  const query=useMarketQuery(tickets+'?limit=25&offset='+offset);
  return <><Heading>Помощь и поддержка</Heading><Button onPress={() => go('new-ticket')}>Создать обращение</Button><ReadState query={query}/>
    {query.data?.items.map((t:Row) => <Card key={t.id} onPress={() => go('ticket',{id:t.id})}><Badge>{statusName[t.status] ?? t.status}{t.is_demo?' · демо':''}</Badge>
      <Heading small>{t.subject}</Heading><Label>{categoryName(t.category)}</Label><Text style={s.caption}>{timeLabel(t.updated_at)}</Text></Card>)}
    {query.data?.items.length === 0 && <Empty title="Обращений пока нет" text="Напишите о проблеме с приложением или попросите помощи по рабочему вопросу." icon="chat"/>}
    <PageControls offset={offset} next={query.data?.next_offset} setOffset={setOffset} size={25}/></>;
}

export function TicketEditor({go,record}: {go:MarketNav;record:Row}) {
  const {api,online}=useApp(),[category,setCategory]=useState('technical'),[title,setTitle]=useState(''),[body,setBody]=useState(''),[busy,setBusy]=useState(false),[error,setError]=useState('');
  const keyFor=useRequestKey();
  async function create() {
    if (!api || busy) return;setError('');setBusy(true);
    try {
      const input={category,subject:title.trim(),text:body.trim(),...(record.assignment_id?{assignment_id:record.assignment_id}:{})};
      const result=await api.request(tickets,'POST',{...input,request_key:keyFor(JSON.stringify(input))});
      go('ticket',{id:result.id});
    }
    catch(err){setError((err as Error).message);}finally{setBusy(false);}
  }
  return <><Heading>Новое обращение</Heading><Card>{record.assignment_id && <Label>О смене · {record.facility_name}</Label>}
    <Choice value={category} onChange={setCategory} items={[[ 'technical','Технический вопрос' ],[ 'legal','Юридический вопрос' ]]}/>
    <Field label="Тема обращения" value={title} onChange={setTitle}/><Field label="Опишите ситуацию" value={body} onChange={setBody} multiline/>
    <ActionError message={error}/><Button loading={busy} disabled={!title.trim() || !body.trim() || !online} onPress={() => void create()}>Отправить в поддержку</Button></Card></>;
}

export function Ticket({id}: {id:string}) {
  const [offset,setOffset]=useState(0);
  const base=tickets+'/'+id, query=useMarketQuery(base+'?limit=40&offset='+offset,offset===0),{api,online}=useApp();
  const [body,setBody]=useState(''),[busy,setBusy]=useState(false),[error,setError]=useState('');
  const keyFor=useRequestKey(), submitted=useRef(0);
  async function reply() {
    if (!api || busy) return;setError('');setBusy(true);
    try {
      await api.request(base+'/messages','POST',{text:body.trim(),request_key:keyFor(JSON.stringify([submitted.current,body.trim()]))});
      submitted.current++;setBody('');setOffset(0);query.reload();
    }
    catch(err){setError((err as Error).message);}finally{setBusy(false);}
  }
  const ticket=query.data?.ticket;
  return <><ReadState query={query}/>{ticket && <><Heading>{ticket.subject}</Heading><Card><Badge>{statusName[ticket.status] ?? ticket.status}</Badge><Label>{categoryName(ticket.category)}</Label></Card>
    {query.data?.messages.map((msg:Row) => <View key={msg.id} style={[m.bubble,!msg.is_staff && m.myBubble]}><Text style={s.caption}>{msg.is_staff ? 'Поддержка' : msg.author_name} · {timeLabel(msg.created_at)}</Text><Label>{msg.text}</Label></View>)}
    <PageControls offset={offset} next={query.data?.next_offset} setOffset={setOffset} size={40} older/>
    {ticket.status !== 'closed' && <Card><Field label="Дополнить обращение" value={body} onChange={setBody} multiline/><ActionError message={error}/>
      <Button disabled={!body.trim() || !online} loading={busy} onPress={() => void reply()}>Отправить</Button></Card>}</>}</>;
}
