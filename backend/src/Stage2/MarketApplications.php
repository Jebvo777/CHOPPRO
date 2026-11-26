<?php
declare(strict_types=1);
namespace Choppro\Stage2;

final class MarketApplications
{
    private Resources $r;
    private Db $db;

    public function __construct(private Marketplace $market)
    {
        $this->r=$market->r;
        $this->db=$this->r->db();
    }

    public function apply(string $vacancy,array $input): array
    {
        $user=$this->r->access->user;
        if ($user['role']!=='guard') throw new Problem(403,'GUARD_ONLY','Отклик доступен охраннику');
        $message=$this->text($input['message']??'',false);
        $phone=($input['share_phone']??false)===true?$user['phone']:null;
        return $this->db->transaction(function() use ($user,$vacancy,$message,$phone) {
            $v=$this->db->one('SELECT tenant_id FROM cp_vacancies WHERE id=? FOR UPDATE',[$vacancy]);
            $old=$this->db->one('SELECT a.id,a.status,c.assignment_id FROM cp_market_candidates c JOIN cp_applications a ON a.id=c.application_id WHERE c.vacancy_id=? AND c.guard_user_id=? AND a.deleted_at IS NULL FOR UPDATE',[$vacancy,$user['id']]);
            if ($old) return $old;
            if (!$v || !$this->db->scalar('SELECT v.id FROM cp_vacancies v JOIN cp_tenants t ON t.id=v.tenant_id WHERE v.id=? AND '.Marketplace::OPEN,[$vacancy])) {
                $reason=$this->db->scalar('SELECT '.Marketplace::AVAILABILITY_REASON.' FROM cp_vacancies v
                    JOIN cp_tenants t ON t.id=v.tenant_id LEFT JOIN cp_shifts s ON s.id=v.market_shift_id AND s.tenant_id=v.tenant_id AND s.deleted_at IS NULL
                    LEFT JOIN cp_posts p ON p.id=s.post_id AND p.tenant_id=v.tenant_id AND p.deleted_at IS NULL WHERE v.id=? AND '.Marketplace::PUBLISHED,[$vacancy]);
                if ($reason) throw new Problem(409,'VACANCY_UNAVAILABLE',$reason);
                throw new Problem(404,'NOT_FOUND','Вакансия больше не принимает отклики');
            }
            $app=$this->r->insert('applications',['name'=>$user['name'],'vacancy_id'=>$vacancy,'phone'=>$phone,'message'=>$message,'status'=>'NEW'],$v['tenant_id']);
            $this->db->run('INSERT INTO cp_market_candidates(application_id,vacancy_id,guard_user_id) VALUES(?,?,?)',[$app['id'],$vacancy,$user['id']]);
            (new Access($this->db,$user,$v['tenant_id']))->audit('market.applied','applications',$app['id'],['vacancy_id'=>$vacancy]);
            return ['id'=>$app['id'],'status'=>'NEW','assignment_id'=>null];
        });
    }

    private function text(mixed $value,bool $required=true): string
    {
        if (!is_string($value) || mb_strlen($value)>3000 || ($required && trim($value)==='')) {
            throw new Problem(422,'MESSAGE_INVALID','Введите сообщение длиной до 3000 символов');
        }
        return trim($value);
    }

    private function query(?string $id,array $query=[]): array
    {
        $a=$this->r->access;
        $guard=$a->user['role']==='guard';
        if ($guard) { $where='c.guard_user_id=?'; $params=[$a->user['id']]; }
        else {
            $this->market->employer('applications.read');
            [$where,$params]=$this->market->ownedScope();
        }
        $where.=' AND app.deleted_at IS NULL AND v.deleted_at IS NULL';
        if ($id) { $where.=' AND app.id=?'; $params[]=$id; }
        if (!empty($query['vacancy_id'])) { $where.=' AND app.vacancy_id=?'; $params[]=$query['vacancy_id']; }
        $from=" FROM cp_applications app JOIN cp_vacancies v ON v.id=app.vacancy_id AND v.tenant_id=app.tenant_id
            JOIN cp_tenants t ON t.id=app.tenant_id LEFT JOIN cp_facilities f ON f.id=v.facility_id AND f.tenant_id=v.tenant_id
            LEFT JOIN cp_market_candidates c ON c.application_id=app.id
            LEFT JOIN cp_users u ON u.id=c.guard_user_id
            LEFT JOIN cp_market_workers w ON w.guard_user_id=u.id AND w.tenant_id=app.tenant_id
            LEFT JOIN cp_employees e ON e.id=w.employee_id AND e.tenant_id=app.tenant_id AND e.deleted_at IS NULL AND e.status='ACTIVE'
            LEFT JOIN cp_tenants home ON home.id=u.tenant_id AND home.status='ACTIVE' AND home.deleted_at IS NULL
            LEFT JOIN cp_employees he ON he.id=u.employee_id AND he.tenant_id=home.id AND he.deleted_at IS NULL AND he.status='ACTIVE'
            LEFT JOIN cp_shifts s ON s.id=v.market_shift_id AND s.tenant_id=v.tenant_id AND s.deleted_at IS NULL
            LEFT JOIN cp_posts p ON p.id=s.post_id AND p.tenant_id=v.tenant_id AND p.deleted_at IS NULL WHERE ".$where;
        $fields='SELECT app.id,app.vacancy_id,v.name vacancy_name,v.status vacancy_status,app.tenant_id,t.name organization_name,
            v.facility_id,f.name facility_name,f.timezone,app.name guard_name,c.guard_user_id,
            COALESCE(e.qualification,he.qualification) qualification,v.qualification vacancy_qualification,
            app.status,app.message,app.created_at,app.updated_at,s.id shift_id,s.starts_at,s.ends_at,c.assignment_id,'
            .($guard?'NULL':'app.phone').' phone,'.Marketplace::AVAILABILITY_REASON.' availability_reason';
        $limit=$id?1:max(1,min(200,(int)($query['limit']??100)));
        $page=$id?1:max(1,min(1000000,(int)($query['page']??1)));
        $items=$this->db->all($fields.$from.' ORDER BY app.created_at DESC,app.id LIMIT '.$limit.' OFFSET '.(($page-1)*$limit),$params);
        foreach ($items as &$item) {
            $item['can_hire']=!$guard && (bool)$item['guard_user_id'] && $item['vacancy_status']==='PUBLISHED' && !$item['availability_reason']
                && in_array($item['status'],['NEW','IN_REVIEW','INTERVIEW'],true) && $a->allows('applications.update') && $a->allows('assignments.create');
        }
        unset($item);
        if ($id) {
            if (!$items) throw new Problem(404,'NOT_FOUND','Отклик недоступен');
            return $items[0];
        }
        $total=(int)$this->db->scalar('SELECT COUNT(*)'.$from,$params);
        return ['items'=>$items,'total'=>$total,'page'=>$page,'pages'=>(int)ceil($total/$limit)];
    }

    public function detail(string $id): array { return $this->query($id); }

    public function listing(array $query): array { return $this->query(null,$query); }

    public function messages(string $id,?array $input,array $query): array
    {
        $app=$this->query($id);
        if (!$app['guard_user_id']) throw new Problem(409,'NO_GUARD_ACCOUNT','У отклика нет аккаунта охранника. Свяжитесь с кандидатом по указанному телефону.');
        if ($input!==null) {
            if ($this->r->access->user['role']!=='guard') $this->market->employer('applications.update');
            $body=$this->text($input['body']??null);
            return $this->db->transaction(function() use ($id,$body) {
                $application=$this->db->one('SELECT id,status FROM cp_applications WHERE id=? AND deleted_at IS NULL FOR UPDATE',[$id]);
                if (!$application || $application['status']==='REJECTED') throw new Problem(409,'CHAT_CLOSED','Переписка по этому отклику завершена');
                $message=Support::uuid(); $user=$this->r->access->user;
                $this->db->run('INSERT INTO cp_market_messages(id,application_id,author_id,body,created_at) VALUES(?,?,?,?,UTC_TIMESTAMP(6))',[$message,$id,$user['id'],$body]);
                $this->db->run('UPDATE cp_applications SET updated_at=UTC_TIMESTAMP() WHERE id=?',[$id]);
                return ['id'=>$message,'author_id'=>$user['id'],'author_name'=>$user['name'],'body'=>$body,'created_at'=>Support::now()];
            });
        }
        $page=max(1,min(1000000,(int)($query['page']??1)));
        $limit=max(1,min(200,(int)($query['limit']??100)));
        $rows=$this->db->all('SELECT m.id,m.author_id,u.name author_name,m.body,m.created_at FROM cp_market_messages m
            JOIN cp_users u ON u.id=m.author_id WHERE m.application_id=? ORDER BY m.created_at DESC,m.id DESC LIMIT '.$limit.' OFFSET '.(($page-1)*$limit),[$id]);
        $total=(int)$this->db->scalar('SELECT COUNT(*) FROM cp_market_messages WHERE application_id=?',[$id]);
        return ['items'=>array_reverse($rows),'total'=>$total,'page'=>$page,'pages'=>(int)ceil($total/$limit)];
    }

    public function decide(string $id,string $action,array $input): array
    {
        $this->market->employer('applications.update');
        $candidate=$this->query($id);
        if ($action==='hire') {
            $this->r->access->need('assignments.create');
            if (!$candidate['guard_user_id']) throw new Problem(422,'NO_GUARD_ACCOUNT','Предложите кандидату войти в приложение и откликнуться из своего профиля');
        }
        return $this->db->transaction(function() use ($candidate,$id,$action,$input) {
            $guard=null;
            if ($action==='hire') $guard=$this->db->one("SELECT * FROM cp_users WHERE id=? AND role='guard' AND status='ACTIVE' AND deleted_at IS NULL FOR UPDATE",[$candidate['guard_user_id']]);
            $vacancy=$this->db->one('SELECT * FROM cp_vacancies WHERE id=? AND tenant_id=? AND deleted_at IS NULL FOR UPDATE',[$candidate['vacancy_id'],$this->r->access->tenant()]);
            $app=$this->db->one('SELECT app.status,c.assignment_id FROM cp_applications app LEFT JOIN cp_market_candidates c ON c.application_id=app.id WHERE app.id=? AND app.tenant_id=? AND app.vacancy_id=? AND app.deleted_at IS NULL FOR UPDATE',[$id,$this->r->access->tenant(),$candidate['vacancy_id']]);
            if (!$app || !$vacancy) throw new Problem(404,'NOT_FOUND','Отклик или вакансия недоступны');
            $this->r->access->find('vacancies',$vacancy['id'],false);
            $target=$action==='hire'?'HIRED':'REJECTED';
            if ($app['status']===$target) return ['id'=>$id,'status'=>$target,'assignment_id'=>$app['assignment_id']];
            if (!in_array($app['status'],['NEW','IN_REVIEW','INTERVIEW'],true)) throw new Problem(409,'APPLICATION_DECIDED','Решение по отклику уже принято');
            $assignment=null;
            if ($action==='hire') {
                if (!$guard) throw new Problem(409,'GUARD_UNAVAILABLE','Аккаунт охранника недоступен');
                if ($vacancy['status']!=='PUBLISHED') throw new Problem(409,'VACANCY_CLOSED','Вакансия закрыта');
                $plan=$vacancy['market_shift_id']?['shift_id'=>$vacancy['market_shift_id']]:[...$input,'name'=>$vacancy['name']];
                $shift=$this->market->shift($plan,$vacancy['facility_id']);
                $post=$this->r->access->find('posts',$shift['post_id']);
                $employee=(new MarketWorkers($this->r))->localEmployee($guard,$post,$input['qualification']??null);
                if ((int)$employee['qualification']<max((int)$vacancy['qualification'],(int)$post['qualification'])) {
                    throw new Problem(409,'QUALIFICATION_MISMATCH','Разряд охранника ниже требований вакансии');
                }
                MarketWorkers::preventOverlap($this->db,$employee['id'],$vacancy['tenant_id'],$shift['starts_at'],$shift['ends_at'],true);
                $assignment=(new Operations($this->r))->assign(['name'=>$vacancy['name'],'employee_id'=>$employee['id'],'shift_id'=>$shift['id']])['id'];
                $this->db->run('UPDATE cp_market_candidates SET assignment_id=? WHERE application_id=?',[$assignment,$id]);
                $this->r->write('vacancies',$vacancy['id'],['status'=>'CLOSED','pinned_rank'=>null,'pinned_at'=>null,'market_shift_id'=>$shift['id'],'facility_id'=>$post['facility_id']]);
                $this->db->run("UPDATE cp_applications SET status='REJECTED',updated_at=UTC_TIMESTAMP(),version=version+1
                    WHERE vacancy_id=? AND tenant_id=? AND id<>? AND deleted_at IS NULL AND status IN ('NEW','IN_REVIEW','INTERVIEW')",
                    [$vacancy['id'],$vacancy['tenant_id'],$id]);
            }
            $this->r->write('applications',$id,['status'=>$target]);
            $this->r->access->audit('market.'.strtolower($target),'applications',$id,['vacancy_id'=>$vacancy['id'],'assignment_id'=>$assignment,'facility_id'=>$vacancy['facility_id']]);
            return ['id'=>$id,'status'=>$target,'assignment_id'=>$assignment];
        });
    }
}
