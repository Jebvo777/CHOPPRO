import React, { useCallback, useEffect, useState } from 'react';
import { ActivityIndicator, Pressable, StyleSheet, View } from 'react-native';
import { useApp } from '../state';
import { Button, colors, Label, s, Text } from '../ui/components';
import { fonts, textSize } from '../ui/theme';
import type { Row } from '../core/types';

export type MarketPage = 'vacancies' | 'vacancy' | 'applications' | 'chat' | 'publish' | 'reviews' | 'review' | 'rankings' | 'reputation' | 'tickets' | 'ticket' | 'new-ticket';
export type MarketNav = (page: MarketPage, record?: Row) => void;

export function useMarketQuery(path: string, poll = false) {
  const { api, online } = useApp();
  const [state, setState] = useState<{path: string; data: Row | null; error: string}>({ path, data: null, error: '' });
  const [revision, setRevision] = useState(0);
  const reload = useCallback(() => setRevision(value => value + 1), []);
  useEffect(() => {
    let active = true;
    if (!api || !path) return;
    if (!online) {
      setState(old => ({path, data: old.path === path ? old.data : null, error: 'Нет связи. Проверьте интернет.'}));
      return;
    }
    async function load() {
      try {
        const data = await api!.request(path);
        if (active) setState({ path, data, error: '' });
      } catch (err) {
        if (active) setState(old => ({path, data: old.path === path ? old.data : null, error: (err as Error).message}));
      }
    }
    void load();
    const timer = poll ? setInterval(() => { void load(); }, 12000) : null;
    return () => { active = false; if (timer) clearInterval(timer); };
  }, [api, path, revision, online, poll]);
  return {data: state.path === path ? state.data : null, error: state.path === path ? state.error : '', reload};
}

export function ReadState({query}: {query: ReturnType<typeof useMarketQuery>}) {
  if (query.error) return <View style={s.error}><Text accessibilityRole="alert" style={s.errorText}>{query.error}</Text><Button secondary onPress={query.reload}>Повторить загрузку</Button></View>;
  if (!query.data) return <View style={m.loading}><ActivityIndicator color={colors.accent} accessibilityLabel="Загрузка"/></View>;
  return null;
}

export function ActionError({message}: {message: string}) {
  return message ? <View style={s.error}><Text accessibilityRole="alert" style={s.errorText}>{message}</Text></View> : null;
}

export function Choice({items, value, onChange, label}: {items: readonly (readonly [string, string])[]; value: string; onChange: (value: string)=>void; label?: string}) {
  return <View>
    {label && <Label>{label}</Label>}
    <View style={m.choices}>{items.map(([id, title]) => <Pressable key={id} accessibilityRole="button" accessibilityState={{ selected: id === value }}
      style={[m.choice, id === value && m.chosen]} onPress={() => onChange(id)}>
      <Text style={[m.choiceText, id === value && m.chosenText]}>{title}</Text></Pressable>)}</View>
  </View>;
}

export function PageControls({offset,next,setOffset,size,older=false}: {offset:number;next?:number|null;setOffset:(start:number)=>void;size:number;older?:boolean}) {
  return <>{offset>0 && <Button secondary onPress={()=>setOffset(Math.max(0,offset-size))}>{older?'Более новые сообщения':'Предыдущая страница'}</Button>}
    {next!=null && <Button secondary onPress={()=>setOffset(next)}>{older?'Предыдущие сообщения':'Следующая страница'}</Button>}</>;
}

export function timeLabel(value?: string, timezone?: string): string {
  if (!value) return '';
  const iso = value.includes('T') ? value : value.replace(' ', 'T') + 'Z';
  const time = new Date(iso);
  if (Number.isNaN(time.getTime())) return value;
  const options: Intl.DateTimeFormatOptions = {day:'numeric', month:'short', hour:'2-digit', minute:'2-digit'};
  try { return time.toLocaleString('ru-RU', {...options, timeZone: timezone || undefined}); }
  catch { return time.toLocaleString('ru-RU', options); }
}

export function vacancyType(value: string) { return value === 'URGENT' ? 'Срочная смена' : 'Постоянная работа'; }
export function payLabel(row: Row) {
  const min = Number(row.salary_from), max = Number(row.salary_to);
  const fmt = (n: number) => n.toLocaleString('ru-RU');
  const unit = row.employment_type === 'URGENT' ? ' ₽ за смену' : ' ₽ в месяц';
  if (max > min && min > 0) return fmt(min) + '–' + fmt(max) + unit;
  if (min > 0) return (min === max ? '' : 'от ') + fmt(min) + unit;
  return max > 0 ? 'до ' + fmt(max) + unit : 'Оплата по договорённости';
}
export const applicationStatus: Record<string,string> = {
  NEW: 'Отклик отправлен', HIRED: 'Выбрали на смену', REJECTED: 'Отклонён',
  INVITED: 'Есть приглашение', INTERVIEW: 'Собеседование', IN_REVIEW: 'На рассмотрении', REVIEW: 'На рассмотрении',
};
export const m = StyleSheet.create({
  loading: { paddingVertical: 20 },
  choices: { flexDirection: 'row', flexWrap: 'wrap', gap: 8, marginVertical: 10 },
  choice: { minHeight: 46, justifyContent: 'center', paddingVertical: 9, paddingHorizontal: 14, borderColor: colors.line, backgroundColor: colors.white, borderRadius: 12, borderWidth: 1 },
  chosen: { borderColor: colors.accentDark, backgroundColor: colors.accentDark },
  choiceText: { color: colors.ink, fontSize: textSize.body, fontFamily: fonts.medium },
  chosenText: { color: colors.white },
  amount: { fontSize: 23, color: colors.accentDark, fontFamily: fonts.bold },
  bubble: { maxWidth: '92%', alignSelf: 'flex-start', padding: 14, borderRadius: 16, marginBottom: 10, backgroundColor: colors.white, gap: 6 },
  myBubble: { alignSelf: 'flex-end', backgroundColor: colors.pale },
});
