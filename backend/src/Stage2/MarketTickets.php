<?php
declare(strict_types=1);
namespace Choppro\Stage2;

final class MarketTickets
{
    public function __construct(private Db $db) {}

    public function dispatch(Access $access, string $method, string $path, array $input, array $query): array
    {
        if ($path === '/v1/support/tickets') {
            if ($method === 'GET') return $this->listing($access,$query);
            if ($method === 'POST') return $this->create($access,$input);
        }
        if (preg_match('~^/v1/support/tickets/([a-f0-9-]{36})(?:/(messages|status))?$~D',$path,$parts)) {
            $id = $parts[1];
            $action = $parts[2] ?? '';
            if ($action === '' && $method === 'GET') return $this->detail($access,$id,$query);
            if ($action === 'messages' && $method === 'POST') return $this->reply($access,$id,$input);
            if ($action === 'status' && $method === 'POST') return $this->changeStatus($access,$id,$input);
        }
        throw new Problem(404, 'NOT_FOUND', 'Раздел поддержки не найден');
    }

    private const TICKET_FIELDS = "SELECT h.id,h.requester_id,h.assignment_id,h.tenant_id,h.category,h.subject,
        h.status,h.created_at,h.updated_at,h.is_demo,COALESCE(u.name,'Удалённый профиль') requester_name,
        u.role requester_role,t.name tenant_name
        FROM cp_market_tickets h LEFT JOIN cp_users u ON u.id=h.requester_id
        LEFT JOIN cp_tenants t ON t.id=h.tenant_id ";

    private function audit(Access $access, string $action, string $id, array $metadata = []): void
    {
        // Ticket activity belongs to the private platform queue, including when the requester has a home employer.
        $actor = array_replace($access->user, ['tenant_id'=>null]);
        (new Access($this->db,$actor))->audit($action,'market_tickets',$id,$metadata);
    }

    private function listing(Access $access, array $query): array
    {
        $where = '1=1';
        $args = [];
        if ($access->user['role'] !== 'platform_admin') {
            $where = 'h.requester_id=?';
            $args[] = $access->user['id'];
        }
        if (!empty($query['category'])) {
            $where .= ' AND h.category=?';
            $args[] = MarketFields::choice($query['category'], ['technical','legal']);
        }
        if (!empty($query['status'])) {
            $where .= ' AND h.status=?';
            $args[] = MarketFields::choice($query['status'], ['open','in_progress','closed']);
        }
        if (isset($query['q']) && $query['q'] !== '') {
            $term = '%'.MarketFields::text($query['q'],1,100,'Поиск').'%';
            $where .= ' AND (h.subject LIKE ? OR u.name LIKE ? OR t.name LIKE ? OR h.id=?)';
            array_push($args,$term,$term,$term,trim($query['q']));
        }
        [$limit,$offset] = MarketFields::page($query);
        $items = $this->db->all(self::TICKET_FIELDS.' WHERE '.$where.
            ' ORDER BY h.updated_at DESC,h.id LIMIT '.($limit+1).' OFFSET '.$offset, $args);
        return MarketFields::result($items,$limit,$offset);
    }

    private function accessTicket(Access $access, string $id, bool $lock = false): array
    {
        $where = 'h.id=?';
        $args = [$id];
        if ($access->user['role'] !== 'platform_admin') {
            $where .= ' AND h.requester_id=?';
            $args[] = $access->user['id'];
        }
        $row = $this->db->one(self::TICKET_FIELDS.' WHERE '.$where.($lock ? ' FOR UPDATE' : ''), $args);
        if (!$row) throw new Problem(404, 'NOT_FOUND', 'Обращение не найдено');
        return $row;
    }

    private function create(Access $access, array $input): array
    {
        $category = MarketFields::choice($input['category'] ?? null, ['technical','legal']);
        $subject = MarketFields::text($input['subject'] ?? null, 3, 160, 'Тема обращения');
        $text = MarketFields::text($input['text'] ?? null, 1, 5000, 'Сообщение');
        $assignmentId = empty($input['assignment_id']) ? null : MarketFields::text($input['assignment_id'],36,36,'Назначение');
        $key = MarketFields::key($input);
        return $this->db->transaction(function () use ($access,$category,$subject,$text,$assignmentId,$key) {
            $requester = $access->user['id'];
            $tenant = $access->user['role'] === 'guard' ? null : $access->user['tenant_id'];
            if ($assignmentId !== null) {
                $work = (new MarketWorkContext($this->db))->ticketAssignment($access,$assignmentId);
                $tenant = $work['tenant_id'];
            }
            $id = Support::uuid();
            $this->db->run('INSERT INTO cp_market_tickets(id,requester_id,tenant_id,assignment_id,category,subject,request_key,created_at,updated_at)
                VALUES(?,?,?,?,?,?,?,UTC_TIMESTAMP(),UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE id=id',
                [$id,$requester,$tenant,$assignmentId,$category,$subject,$key]);
            if ($key !== null) {
                $stored = $this->db->one('SELECT id,category,subject,assignment_id FROM cp_market_tickets WHERE requester_id=? AND request_key=? FOR UPDATE', [$requester,$key]);
                if ($stored['id'] !== $id) {
                    $originalText = $this->db->scalar('SELECT body FROM cp_market_ticket_messages WHERE ticket_id=? ORDER BY sequence_no LIMIT 1', [$stored['id']]);
                    if ($stored['category'] !== $category || $stored['subject'] !== $subject || $stored['assignment_id'] !== $assignmentId || $originalText !== $text) {
                        throw new Problem(409,'REQUEST_KEY_CONFLICT','Ключ уже использован для другого обращения');
                    }
                    return ['id'=>$stored['id']];
                }
            }
            $this->storeMessage($access,$id,$text,null);
            $this->audit($access,'market.ticket.opened',$id);
            return ['id'=>$id];
        });
    }

    private function storeMessage(Access $access, string $ticketId, string $text, ?string $key): string
    {
        $id = Support::uuid();
        $this->db->run('INSERT INTO cp_market_ticket_messages(id,ticket_id,author_id,is_staff,body,request_key,created_at)
            VALUES(?,?,?,?,?,?,UTC_TIMESTAMP())',
            [$id,$ticketId,$access->user['id'],(int)($access->user['role'] === 'platform_admin'),$text,$key]);
        return $id;
    }

    private function reply(Access $access, string $id, array $input): array
    {
        $text = MarketFields::text($input['text'] ?? null, 1, 5000, 'Сообщение');
        $key = MarketFields::key($input);
        return $this->db->transaction(function () use ($access,$id,$text,$key) {
            $ticket = $this->accessTicket($access,$id,true);
            if ($key !== null) {
                $existing = $this->db->one('SELECT id,body FROM cp_market_ticket_messages WHERE ticket_id=? AND author_id=? AND request_key=?', [$id,$access->user['id'],$key]);
                if ($existing) {
                    if ($existing['body'] !== $text) throw new Problem(409,'REQUEST_KEY_CONFLICT','Ключ уже использован для другого сообщения');
                    return ['id'=>$existing['id']];
                }
            }
            if ($ticket['status'] === 'closed') throw new Problem(409,'TICKET_CLOSED','Обращение закрыто');
            $messageId = $this->storeMessage($access,$id,$text,$key);
            $staff = $access->user['role'] === 'platform_admin';
            $status = $staff && $ticket['status'] === 'open' ? 'in_progress' : $ticket['status'];
            $this->db->run('UPDATE cp_market_tickets SET status=?,updated_at=UTC_TIMESTAMP() WHERE id=?', [$status,$id]);
            $this->audit($access,'market.ticket.replied',$id,['staff'=>$staff]);
            return ['id'=>$messageId,'status'=>$status];
        });
    }

    private function changeStatus(Access $access, string $id, array $input): array
    {
        MarketFields::owner($access);
        $status = MarketFields::choice($input['status'] ?? null, ['open','in_progress','closed']);
        return $this->db->transaction(function () use ($access,$id,$status) {
            $ticket = $this->accessTicket($access,$id,true);
            if ($ticket['status'] !== $status) {
                $this->db->run('UPDATE cp_market_tickets SET status=?,updated_at=UTC_TIMESTAMP() WHERE id=?', [$status,$id]);
                $this->audit($access,'market.ticket.status',$id,['before'=>$ticket['status'],'after'=>$status]);
            }
            return ['id'=>$id,'status'=>$status];
        });
    }

    private function detail(Access $access, string $id, array $query): array
    {
        $ticket = $this->accessTicket($access,$id);
        [$limit,$offset] = MarketFields::page($query,100);
        $rows = $this->db->all("SELECT m.id,m.is_staff,m.body text,m.created_at,
            COALESCE(u.name,IF(m.is_staff,'Служба поддержки','Удалённый профиль')) author_name
            FROM cp_market_ticket_messages m LEFT JOIN cp_users u ON u.id=m.author_id
            WHERE m.ticket_id=? ORDER BY m.sequence_no DESC LIMIT ".($limit+1).' OFFSET '.$offset, [$id]);
        foreach ($rows as &$row) $row['is_staff'] = (bool)$row['is_staff'];
        $page = MarketFields::result($rows,$limit,$offset);
        $context = ['assignment'=>null];
        $staff = $access->user['role'] === 'platform_admin';
        if ($ticket['assignment_id']) {
            try {
                $context['assignment'] = (new MarketWorkContext($this->db))->ticketAssignment($access,$ticket['assignment_id'],$staff);
            } catch (Problem $e) {
                // An older ticket remains available if the original assignment or facility access disappears.
                if (!in_array($e->status,[403,404],true)) throw $e;
            }
        }
        if ($staff) {
            $context += $this->requesterContext($ticket);
            $this->audit($access,'market.ticket.viewed',$id);
        }
        return ['ticket'=>$ticket,'messages'=>array_reverse($page['items']),'next_offset'=>$page['next_offset'],'context'=>$context];
    }

    private function requesterContext(array $ticket): array
    {
        $id = $ticket['requester_id'];
        $requester = $this->db->one('SELECT u.id,u.name,u.role,u.status,u.tenant_id,t.name tenant_name
            FROM cp_users u LEFT JOIN cp_tenants t ON t.id=u.tenant_id WHERE u.id=?', [$id]);
        $stats = $this->db->one("SELECT COUNT(*) tickets,COALESCE(SUM(status<>'closed'),0) open_tickets
            FROM cp_market_tickets WHERE requester_id=?", [$id]);
        $profile = null;
        if ($requester && $requester['role'] === 'guard') {
            $profile = ['kind'=>'guard','id'=>$id,'name'=>$requester['name']];
            $stats['applications'] = $this->db->scalar('SELECT COUNT(*) FROM cp_market_candidates WHERE guard_user_id=?', [$id]);
            $stats['assignments'] = $this->db->scalar('SELECT COUNT(*) FROM cp_assignments a JOIN cp_users u ON u.id=?
                WHERE a.deleted_at IS NULL AND ((a.tenant_id=u.tenant_id AND a.employee_id=u.employee_id)
                  OR EXISTS(SELECT 1 FROM cp_market_workers w WHERE w.guard_user_id=u.id AND w.tenant_id=a.tenant_id AND w.employee_id=a.employee_id))', [$id]);
        } elseif (!empty($requester['tenant_id'])) {
            $tenant = $requester['tenant_id'];
            $profile = ['kind'=>'org','id'=>$tenant,'name'=>$requester['tenant_name']];
            $stats['applications'] = $this->db->scalar('SELECT COUNT(*) FROM cp_applications WHERE tenant_id=? AND deleted_at IS NULL',[$tenant]);
            $stats['assignments'] = $this->db->scalar('SELECT COUNT(*) FROM cp_assignments WHERE tenant_id=? AND deleted_at IS NULL',[$tenant]);
            $stats['vacancies'] = $this->db->scalar('SELECT COUNT(*) FROM cp_vacancies WHERE tenant_id=? AND deleted_at IS NULL',[$tenant]);
            $stats['facilities'] = $this->db->scalar('SELECT COUNT(*) FROM cp_facilities WHERE tenant_id=? AND deleted_at IS NULL',[$tenant]);
        }
        $recent = $this->db->all('SELECT id,subject,status,updated_at FROM cp_market_tickets
            WHERE requester_id=? AND id<>? ORDER BY updated_at DESC,id LIMIT 5', [$id,$ticket['id']]);
        return ['requester'=>$requester,'profile'=>$profile,'stats'=>array_map('intval',$stats),'recent_tickets'=>$recent];
    }
}
