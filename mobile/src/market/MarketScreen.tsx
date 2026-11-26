import React from 'react';
import { Applications, Chat, Vacancies, Vacancy } from './Jobs';
import { Publish } from './Publish';
import { ComposeReview, Rankings, Reputation, ReviewList } from './Reputation';
import { Ticket, TicketEditor, Tickets } from './Tickets';
import type { MarketNav, MarketPage } from './common';
import type { Row } from '../core/types';

export function MarketScreen({page,record,go,employer=false}: {page:MarketPage;record:Row;go:MarketNav;employer?:boolean}) {
  switch (page) {
    case 'vacancies': return <Vacancies go={go} employer={employer}/>;
    case 'vacancy': return <Vacancy id={record.id} go={go} employer={employer}/>;
    case 'applications': return <Applications go={go} employer={employer} vacancy={record.vacancy_id}/>;
    case 'chat': return <Chat row={record} go={go} employer={employer}/>;
    case 'publish': return <Publish go={go}/>;
    case 'reviews': return <ReviewList go={go}/>;
    case 'review': return <ComposeReview row={record} go={go}/>;
    case 'rankings': return <Rankings go={go}/>;
    case 'reputation': return <Reputation row={record}/>;
    case 'tickets': return <Tickets go={go}/>;
    case 'ticket': return <Ticket id={record.id}/>;
    case 'new-ticket': return <TicketEditor go={go} record={record}/>;
  }
}
