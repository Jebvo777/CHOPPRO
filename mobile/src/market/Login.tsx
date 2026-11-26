import React,{useEffect,useState} from 'react';
import { KeyboardAvoidingView, Platform, ScrollView, StyleSheet, View } from 'react-native';
import { SafeAreaView } from 'react-native-safe-area-context';
import { StatusBar } from 'expo-status-bar';
import { useApp } from '../state';
import type {Row, Session} from '../core/types';
import { BrandMark, Button, Card, colors, Field, Heading, Label, s, Text } from '../ui/components';
import { fonts } from '../ui/theme';
import { ActionError } from './common';

type EmployerLogin = {email:string; password:string};
type DemoAccounts = {guard?:{phone:string}; employer?:EmployerLogin};

export function Login() {
  const app=useApp(), [employer,setEmployer]=useState(false),[register,setRegister]=useState(false);
  const [url,setUrl]=useState(''),[name,setName]=useState(''),[registrationPhone,setRegistrationPhone]=useState('');
  const [demo,setDemo]=useState<DemoAccounts>({});
  const [guardPhone,setGuardPhone]=useState<string|null>(null);
  const [employerDraft,setEmployerDraft]=useState<EmployerLogin|null>(null);
  const [challenge,setChallenge]=useState<Row|null>(null),[code,setCode]=useState(''),[busy,setBusy]=useState(false),[error,setError]=useState('');
  const native=Platform.OS!=='web';
  const portal=app.endpoint.replace(/demo-api\.php$/,'');
  const phone=register ? registrationPhone : guardPhone ?? demo.guard?.phone ?? '';
  const {email,password}=employerDraft ?? demo.employer ?? {email:'',password:''};
  const hasDemo=!!(employer ? demo.employer : demo.guard);
  const usesDemo=employer ? employerDraft===null : guardPhone===null;

  useEffect(()=>{
    if(!app.api) return;
    let active=true;
    app.api.request('/v1/auth/demo-accounts').then(({accounts})=>{
      if(!active || !accounts) return;
      const available:DemoAccounts={};
      if(typeof accounts.guard?.phone==='string' && accounts.guard.phone) available.guard={phone:accounts.guard.phone};
      if(typeof accounts.employer?.email==='string' && accounts.employer.email
        && typeof accounts.employer?.password==='string' && accounts.employer.password) {
        available.employer={email:accounts.employer.email,password:accounts.employer.password};
      }
      setDemo(available);
    }).catch(()=>{ /* Portals without demo accounts still accept manual sign-in. */ });
    return ()=>{active=false;};
  },[app.api]);

  async function choose(){
    if(busy) return;
    setBusy(true);setError('');
    try {await app.configure(url.trim());}
    catch(err){setError((err as Error).message);}finally{setBusy(false);}
  }
  async function change(){
    if(busy) return;
    setBusy(true);
    try {
      await app.changePortal();
    }catch(err){setError((err as Error).message);}finally{setBusy(false);}
  }
  function reset(){setChallenge(null);setCode('');setError('');}
  async function submit(){
    if (busy) return;
    setBusy(true);setError('');
    try{
      const client=app.api;
      if (!client) throw new Error('Сначала выберите портал');
      const result=challenge ? await client.request(employer?'/v1/auth/mfa/verify':'/v1/auth/otp/verify','POST',{challenge_id:challenge.challenge_id,code}) :
        employer ? await client.request('/v1/auth/login','POST',{login:email.trim(),password}) :
        await client.request('/v1/auth/otp/request','POST',{phone,...(register?{register:true,name:name.trim()}:{})});
      if(result.challenge_id) {
        const demoCode=String(result.demo_code ?? '');
        setCode(/^\d{6}$/.test(demoCode) ? demoCode : '');
        setChallenge(result);return;
      }
      if(employer && ['guard','customer','platform_admin'].includes(result.user?.role)){
        client.session=result as Session;
        try { await client.request('/v1/auth/logout','POST',{}); } finally { client.session=null; }
        throw new Error('Войдите с учётной записью работодателя.');
      }
      await app.login(result as Session,client);
    }catch(err){setError((err as Error).message);}finally{setBusy(false);}
  }
  const ready=challenge?code.length===6:!!app.api&&(employer?!!email.trim()&&!!password:phone.replace(/\D/g,'').length>=10&&(!register||name.trim().length>=2));
  return <SafeAreaView style={{flex:1,backgroundColor:colors.bg}}><StatusBar style="dark"/>
    <KeyboardAvoidingView behavior={Platform.OS==='ios'?'padding':undefined} style={{flex:1}}>
      <ScrollView contentContainerStyle={style.container} keyboardShouldPersistTaps="handled">
        <View style={style.brand}><BrandMark size={48}/><Text style={{color:colors.navy,fontFamily:fonts.bold,fontSize:25}}>ЧОППРО</Text></View>
        {!app.api ? <Card><Heading small>Подключить портал</Heading><ActionError message={error||app.message}/>
          {native && <><Label>Введите HTTPS-адрес портала вашей организации.</Label>
            <Field label="Адрес портала" value={url} onChange={setUrl} keyboardType="url" placeholder="https://" testID="server-url"/>
            <Button testID="portal-confirm" disabled={!url.trim()} loading={busy} onPress={()=>void choose()}>Использовать этот портал</Button></>}
        </Card>:<><Card><Label muted>Ваш портал</Label><View testID={native?undefined:'server-url'}><Text testID="current-portal" selectable style={s.label}>{portal}</Text></View>
          {native && <Button testID="change-portal" secondary disabled={busy} onPress={()=>void change()}>Сменить портал</Button>}</Card>
        <Card><Heading small>{challenge?'Подтвердите вход':employer?'Вход работодателя':register?'Регистрация охранника':'Вход сотрудника'}</Heading>
          <ActionError message={error||app.message}/>
          {!challenge && <>
            {employer ? <><Field label="Почта работодателя" value={email} onChange={value=>setEmployerDraft({email:value,password:employerDraft?.password ?? ''})} keyboardType="email-address"/>
              <Field label="Пароль" value={password} onChange={value=>setEmployerDraft({email,password:value})} placeholder="Введите пароль своего кабинета" secure/></> :
              <>{register && <Field label="Имя и фамилия" value={name} onChange={setName}/>}<Field label="Номер телефона" value={phone} onChange={register?setRegistrationPhone:setGuardPhone} keyboardType="phone-pad" placeholder="+7 900 000-00-00" testID="phone"/></>}
            {!register && hasDemo && usesDemo && <Label muted>{employer?'Демо-логин и пароль уже заполнены.':'Номер демо-охранника уже заполнен.'}</Label>}</>}
          {challenge&&<><Label muted>{challenge.demo_code ? 'Демо-код уже заполнен. Нажмите «Войти».' : employer ? 'Введите код из приложения-аутентификатора.' : 'Введите код для номера '+phone}</Label>
            {employer && challenge.setup_required && <><Label>Добавьте новый ключ в приложение-аутентификатор</Label><Text selectable style={s.label}>{challenge.secret}</Text></>}
            <Field label="Код подтверждения" value={code} onChange={setCode} keyboardType="number-pad" placeholder="6 цифр" testID="otp"/></>}
          <Button onPress={()=>void submit()} loading={busy} disabled={!ready} testID="login-submit">{challenge||employer?'Войти':'Получить код'}</Button>
          {challenge?<Button secondary onPress={reset}>Изменить данные</Button>:!register&&hasDemo&&!usesDemo&&
            <Button secondary onPress={()=>employer?setEmployerDraft(null):setGuardPhone(null)}>Восстановить демо-данные</Button>}
        </Card>
        {!challenge && !busy && <>{!employer && <Button secondary onPress={()=>{setRegister(!register);reset();}}>{register?'Уже есть аккаунт':'Зарегистрироваться охранником'}</Button>}
          <Button secondary onPress={()=>{setEmployer(!employer);setRegister(false);reset();}}>{employer?'Я охранник':'Я работодатель'}</Button></>}</>}
      </ScrollView></KeyboardAvoidingView></SafeAreaView>;
}
const style=StyleSheet.create({container:{padding:20,paddingTop:24,paddingBottom:32,width:'100%',maxWidth:520,alignSelf:'center'},brand:{flexDirection:'row',alignItems:'center',gap:12,marginBottom:22}});
