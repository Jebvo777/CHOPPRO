import React, { createContext, useContext, useEffect, useRef, useState } from 'react';
import { AppState, Platform } from 'react-native';
import * as Crypto from 'expo-crypto';
import * as Network from 'expo-network';
import { Api, browserEndpoint, normalizeEndpoint, sessionForEndpoint } from './core/api';
import { EventQueue } from './core/queue';
import type { EventType, KeyValue, QueuedEvent, Row, Session, Snapshot } from './core/types';
import { openStorage, secret } from './platform/storage';
import { appendFile, removeFile, downloadFile } from './platform/files';
interface State {
  ready: boolean; endpoint: string; api: Api | null; snapshot: Snapshot | null; events: QueuedEvent[];
  online: boolean; syncing: boolean; message: string; device: string;
  configure(value: string): Promise<void>; changePortal(): Promise<void>; login(session: Session, client: Api): Promise<void>; logout(): Promise<void>;
  refresh(): Promise<void>; sync(): Promise<void>; retry(id: string): Promise<void>;
  enqueue(type: EventType,payload: Row): Promise<string>;
  incident(payload:Row,files:Row[]):Promise<string>;
  draft(key:string,value?:Row|null):Promise<Row|null>;
  stash(file:Row):Promise<Row>; discard(file:Row):Promise<void>;
  openFile(file:Row):Promise<void>;
}
const Context = createContext<State | null>(null);
const selectedPortalKey = 'portal.selected.v1';
export function useApp(): State { const value = useContext(Context); if (!value) throw new Error('Приложение не готово'); return value; }
export function Provider({children}: {children: React.ReactNode}) {
  const [ready,setReady] = useState(false), [endpoint,setEndpoint] = useState(''), [api,setApi] = useState<Api | null>(null), [snapshot,setSnapshot] = useState<Snapshot | null>(null), [events,setEvents] = useState<QueuedEvent[]>([]), [online,setOnline] = useState(true), [syncing,setSyncing] = useState(false), [message,setMessage] = useState(''), [device,setDevice] = useState('');
  const current = useRef<Api | null>(null), storage = useRef<KeyValue | null>(null), queue = useRef<EventQueue | null>(null), flight = useRef<Promise<void> | null>(null), syncAgain = useRef(false), onlineRef = useRef(true);
  async function connect(session: Session,a: Api) {
    if (a !== current.current) throw new Error('Выбран другой портал. Войдите заново.');
    await a.use(session);
    if (a !== current.current) return;
    if (session.user.role !== 'guard') {
      queue.current=null; storage.current=null; setSnapshot(null); setEvents([]);
      setMessage(''); setSyncing(false); setReady(true); return;
    }
    const owner = a.endpoint + '|' + session.user.id;
    const ownerStore = await openStorage(owner); if (current.current !== a) return; storage.current = ownerStore;
    const cached = await ownerStore.get('snapshot');
    if (current.current !== a) return;
    setSnapshot(cached ? JSON.parse(cached) as Snapshot : null);
    const ownerQueue = new EventQueue(ownerStore, async event => {
      if (current.current !== a || !a.session) throw new Error('Войдите в тот же аккаунт для отправки событий');
      if (event.type === 'UPLOAD') {
        const raw=event.payload.file.fileKey?await ownerStore.get(event.payload.file.fileKey):null;
        const file=raw?JSON.parse(raw) as Row:event.payload.file;
        if(!file.bytes)throw Object.assign(new Error('Вложение не найдено на устройстве'),{status:422});
        const form = new FormData(); if (event.tenant_id) form.append('tenant_id', event.tenant_id); form.append('event_key',event.id); form.append('incident_event_key',event.payload.incident_event_key);
        const cleanup = await appendFile(form,file);
        try { const result = await a.request('/v1/mobile/upload','POST',form); await removeFile(file.uri ?? '');if(event.payload.file.fileKey)await ownerStore.remove(event.payload.file.fileKey);return result; }
        finally { if (typeof cleanup === 'function') await cleanup(); }
      }
      const payload = { ...event.payload }; delete payload.depends_on;
      return a.request('/v1/mobile/events','POST',{id:event.id,type:event.type,client_time:event.client_time,device_id:event.device_id,tenant_id:event.tenant_id,payload});
    },() => {if(queue.current===ownerQueue)setEvents(ownerQueue.list());});
    queue.current=ownerQueue;await ownerQueue.load(); setEvents(ownerQueue.list());
    if(cached)setReady(true);void sync();
  }
  async function refresh() {
    const a = current.current; if (!a?.session) return;
    const data = await a.request('/v1/mobile/snapshot') as Snapshot;
    if (current.current !== a || !a.session) return;
    setSnapshot(data); await storage.current?.set('snapshot',JSON.stringify(data)); setMessage(''); setOnline(true); onlineRef.current = true;
  }
  async function sync() {
    if (flight.current) { syncAgain.current=true;return flight.current; }
    flight.current = (async () => {
      const a=current.current,q=queue.current;if (!a?.session || !q) return;
      setSyncing(true);
      try { do { syncAgain.current=false;await q.flush();if(current.current===a)await refresh(); } while(syncAgain.current&&current.current===a&&queue.current===q&&onlineRef.current); }
      catch (error) { if(current.current===a){setMessage((error as Error).message); if (!((error as Row).status)) { setOnline(false); onlineRef.current = false; }} }
      finally { if(current.current===a)setSyncing(false); }
    })().finally(() => { flight.current = null; });
    return flight.current;
  }
  async function activatePortal(result:string, acceptLegacy:boolean) {
    if (current.current?.endpoint === result) return;
    const native=Platform.OS!=='web';
    const a=new Api(result,native,async session=>{
      if(current.current!==a) return;
      if(session) await secret.set('session',JSON.stringify({...session,portal_endpoint:result}));
      else await secret.remove('session');
    });
    current.current=a;
    setMessage('');setApi(a);setEndpoint(result);
    const oldEndpoint=acceptLegacy ? await secret.get('endpoint') : null;
    const saved=sessionForEndpoint(await secret.get('session'),result,oldEndpoint);
    if (current.current!==a) return;
    const revoke=await secret.get('revocation');
    if(revoke) {
      try {
        const pending=JSON.parse(revoke) as {endpoint:string;refresh_token:string};
        if (pending.endpoint===result && current.current===a) {
          const previous=new Api(result,native,async()=>{});
          const session=await previous.request('/v1/auth/refresh','POST',{refresh_token:pending.refresh_token}) as Session;
          previous.session=session;await previous.request('/v1/auth/logout','POST',{});
          if (await secret.get('revocation')===revoke) await secret.remove('revocation');
        }
      } catch { /* Retry revocation when this portal is next opened. */ }
    }
    if (saved && current.current===a) await connect(saved,a);
  }
  async function configure(value:string) {
    const result=Platform.OS==='web' ? browserEndpoint(window.location.href,document.baseURI) : normalizeEndpoint(value);
    if (Platform.OS!=='web') await secret.set(selectedPortalKey,result);
    await activatePortal(result,true);
  }
  async function changePortal() {
    if (Platform.OS==='web') return;
    if (current.current?.session) await logout();
    current.current=null;queue.current=null;storage.current=null;
    await secret.remove(selectedPortalKey);
    setApi(null);setEndpoint('');setSnapshot(null);setEvents([]);setMessage('');
  }
  async function login(session:Session,client:Api) {
    await connect(session,client);
  }
  async function logout() {
    const a = current.current;
    if (a?.session) {
      try { await a.request('/v1/auth/logout','POST',{}); }
      catch { await secret.set('revocation',JSON.stringify({endpoint:a.endpoint,refresh_token:a.session.refresh_token})); }
      a.session = null;
    }
    await secret.remove('session'); queue.current = null; storage.current = null; setSnapshot(null); setEvents([]); setMessage('');
  }
  async function enqueue(type: EventType,payload: Row): Promise<string> {
    if (!queue.current || !current.current?.session) throw new Error('Сначала войдите в приложение');
    const id = Crypto.randomUUID();
    const {tenant_id, ...eventPayload} = payload;
    await queue.current.add({id,type,tenant_id,client_time:new Date().toISOString(),device_id:device,payload:{...eventPayload,offline:!onlineRef.current},state:'PENDING',attempts:0,nextAttempt:0});
    void sync(); return id;
  }
  async function incident(payload:Row,files:Row[]):Promise<string> {
    if(!queue.current || !current.current?.session)throw new Error('Сначала войдите в приложение');
    const id=Crypto.randomUUID(),time=new Date().toISOString();
    const {tenant_id,...details}=payload;
    const items:QueuedEvent[]=[{id,tenant_id,type:'INCIDENT_CREATE',client_time:time,device_id:device,payload:{...details,offline:!onlineRef.current},state:'PENDING',attempts:0,nextAttempt:0},...files.map(file=>({id:Crypto.randomUUID(),tenant_id,type:'UPLOAD' as EventType,client_time:time,device_id:device,payload:{incident_event_key:id,depends_on:id,file},state:'PENDING' as const,attempts:0,nextAttempt:0}))];
    await queue.current.addBatch(items);void sync();return id;
  }
  async function stash(file:Row):Promise<Row> {if(!storage.current)throw new Error('Приложение не подключено');const fileKey='file:'+Crypto.randomUUID();await storage.current.set(fileKey,JSON.stringify(file));return {fileKey,name:file.name,mime:file.mime,size:file.size};}
  async function discard(file:Row):Promise<void> {if(file.fileKey)await storage.current?.remove(file.fileKey);}
  async function openFile(file:Row):Promise<void> {
    const a=current.current;if(!a?.session)throw new Error('Сначала войдите в приложение');
    const context = file.tenant_id ? {work_tenant:String(file.tenant_id)} : undefined;
    const link=await a.request('/v1/files/'+file.id+'/link' + (context ? '?'+new URLSearchParams(context) : ''));const params=new URLSearchParams({space:'mobile',path:link.path,...link.query,...context});
    await downloadFile(a.endpoint+'?'+params.toString(),a.session.access_token,file.name,file.mime);
  }
  async function draft(key:string,value?:Row|null):Promise<Row|null> {
    if(!storage.current)return null;
    if(value!==undefined){await storage.current.set('draft:'+key,JSON.stringify(value));return value;}
    const saved=await storage.current.get('draft:'+key);return saved?JSON.parse(saved) as Row:null;
  }
  async function retry(id: string) { await queue.current?.retry(id); await sync(); }
  useEffect(() => {
    let alive = true;
    void (async () => {
      try {const network=await Network.getNetworkStateAsync();onlineRef.current=network.isConnected!==false;setOnline(onlineRef.current);}catch {}
      let savedDevice = await secret.get('device'); if (!savedDevice) { savedDevice = Crypto.randomUUID(); await secret.set('device',savedDevice); } setDevice(savedDevice);
      if (Platform.OS==='web') {
        const portal=browserEndpoint(window.location.href,document.baseURI);
        if (alive) await activatePortal(portal,false);
      } else {
        const selected=await secret.get(selectedPortalKey);
        if (alive && selected) await activatePortal(normalizeEndpoint(selected),false);
      }
      if (alive) setReady(true);
    })().catch(error => { setMessage(error.message); setReady(true); });
    const timer = setInterval(() => { void Network.getNetworkStateAsync().then(state => { onlineRef.current = state.isConnected !== false; setOnline(onlineRef.current); if (onlineRef.current) void sync(); }); },15000);
    const subscription = AppState.addEventListener('change',state => { if (state === 'active') void sync(); });
    return () => { alive = false; clearInterval(timer); subscription.remove(); };
  },[]);
  return <Context.Provider value={{ready,endpoint,api,snapshot,events,online,syncing,message,device,configure,changePortal,login,logout,refresh,sync,retry,enqueue,incident,draft,stash,discard,openFile}}>{children}</Context.Provider>;
}
