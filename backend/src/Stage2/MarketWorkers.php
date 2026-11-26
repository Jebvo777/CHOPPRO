<?php
declare(strict_types=1);
namespace Choppro\Stage2;

final class MarketWorkers
{
    private const COLLECTIONS=['assignments','instructions','routes','patrols','incidents','attendance','demo_points'];

    public function __construct(private Resources $r) {}

    private function workplaces(): array
    {
        $user=$this->r->access->user;
        if ($user['role']!=='guard') throw new Problem(403,'GUARD_ONLY','Рабочий график доступен охраннику');
        $rows=$this->r->db()->all("SELECT e.id employee_id,t.id,t.name
            FROM cp_employees e JOIN cp_tenants t ON t.id=e.tenant_id
            LEFT JOIN cp_market_workers m ON m.employee_id=e.id AND m.tenant_id=e.tenant_id
            WHERE (m.guard_user_id=? OR (e.id=? AND e.tenant_id=?))
            AND e.deleted_at IS NULL AND e.status<>'DISMISSED' AND t.status='ACTIVE' AND t.deleted_at IS NULL
            AND COALESCE(JSON_UNQUOTE(JSON_EXTRACT(t.features,'$.core')),'true') NOT IN ('false','0')
            ORDER BY CASE WHEN t.id=? THEN 0 ELSE 1 END,t.name,t.id",
            [$user['id'],$user['employee_id']??null,$user['tenant_id']??null,$user['tenant_id']??null]);
        return array_column($rows,null,'id');
    }

    private function resourcesFor(array $workplace): Resources
    {
        $user=$this->r->access->user;
        $scopes=[];
        if ($user['tenant_id']===$workplace['id']) {
            $scopes=Support::decode($user['scopes']);
            if ($scopes) {
                // A new contract can explicitly assign a legacy guard to a further site of the home employer.
                $extra=$this->r->db()->all("SELECT DISTINCT p.facility_id FROM cp_market_candidates c
                    JOIN cp_assignments a ON a.id=c.assignment_id AND a.tenant_id=? AND a.employee_id=?
                    JOIN cp_shifts s ON s.id=a.shift_id AND s.tenant_id=a.tenant_id
                    JOIN cp_posts p ON p.id=s.post_id AND p.tenant_id=a.tenant_id
                    WHERE c.guard_user_id=? AND a.deleted_at IS NULL AND a.status IN ('ASSIGNED','CONFIRMED')
                    AND s.published=1 AND s.deleted_at IS NULL AND s.status<>'CANCELLED'",
                    [$workplace['id'],$workplace['employee_id'],$user['id']]);
                $scopes=array_values(array_unique([...$scopes,...array_column($extra,'facility_id')]));
            }
        }
        $user['tenant_id']=$workplace['id'];
        $user['employee_id']=$workplace['employee_id'];
        $user['scopes']=Support::json($scopes);
        return new Resources(new Access($this->r->db(),$user),$this->r->config);
    }

    public function context(string $tenant): Resources
    {
        $workplace=$this->workplaces()[$tenant]??null;
        if (!$workplace) throw new Problem(404,'WORKPLACE_UNAVAILABLE','Работа в этой организации недоступна');
        return $this->resourcesFor($workplace);
    }

    public function snapshot(?string $tenant=null): array
    {
        $workplaces=$this->workplaces();
        if ($tenant!==null && !isset($workplaces[$tenant])) throw new Problem(404,'WORKPLACE_UNAVAILABLE','Работа в этой организации недоступна');
        $snap=null;
        $organizations=[];
        foreach ($tenant!==null?[$workplaces[$tenant]]:$workplaces as $workplace) {
            $part=(new Mobile($this->resourcesFor($workplace)))->snapshot();
            $organizations[]=['id'=>$workplace['id'],'name'=>$workplace['name'],
                'policy'=>$part['policy'],'policy_acknowledged'=>$part['policy_acknowledged'],'settings'=>$part['settings']];
            foreach (self::COLLECTIONS as $key) {
                foreach ($part[$key] as &$item) {
                    $item['tenant_id']=$workplace['id'];
                    $item['organization_name']=$workplace['name'];
                    if ($key==='incidents') foreach ($item['files'] as &$file) $file['tenant_id']=$workplace['id'];
                    unset($file);
                }
                unset($item);
            }
            if ($snap===null) $snap=$part;
            else foreach (self::COLLECTIONS as $key) array_push($snap[$key],...$part[$key]);
        }
        if ($snap===null) {
            $access=$this->r->access;
            $snap=['user'=>$access->safe('users',$access->user),'tenant'=>['id'=>null,'name'=>''],
                'permissions'=>$access->permissions(),'server_time'=>gmdate('c'),'demo'=>$this->r->config['demo'] && (int)$access->user['is_demo'],
                'settings'=>(new OperationalSettings($this->r))->mobile(),'policy'=>null,'policy_acknowledged'=>true];
            foreach (self::COLLECTIONS as $key) $snap[$key]=[];
        }
        usort($snap['assignments'],static fn($l,$r)=>[$l['starts_at'],$l['id']]<=>[$r['starts_at'],$r['id']]);
        $snap['workplaces']=$organizations;
        return $snap;
    }

    public function calendar(array $query): array
    {
        $clauses=[]; $params=[];
        foreach ($this->workplaces() as $wp) {
            [$scope,$args]=$this->resourcesFor($wp)->access->where('assignments');
            $clauses[]='('.$scope.')'; array_push($params,...$args);
        }
        if (!$clauses) return ['items'=>[],'total'=>0,'page'=>1,'pages'=>0];
        $from=$query['from']??gmdate('Y-m-d',time()-86400*14);
        $to=$query['to']??gmdate('Y-m-d',time()+86400*365);
        foreach ([$from,$to] as $date) {
            if (!is_string($date) || !preg_match('/^\d{4}-\d{2}-\d{2}$/D',$date)
                || !checkdate((int)substr($date,5,2),(int)substr($date,8,2),(int)substr($date,0,4))) {
                throw new Problem(422,'DATE_INVALID','Укажите даты графика');
            }
        }
        if ($from>$to) throw new Problem(422,'DATE_RANGE','Дата окончания должна быть после начала');
        array_push($params,$from.' 00:00:00',$to.' 23:59:59');
        $join=" FROM cp_assignments t JOIN cp_tenants org ON org.id=t.tenant_id
            JOIN cp_shifts s ON s.id=t.shift_id AND s.tenant_id=t.tenant_id
            JOIN cp_posts p ON p.id=s.post_id AND p.tenant_id=t.tenant_id
            JOIN cp_facilities f ON f.id=p.facility_id AND f.tenant_id=t.tenant_id
            LEFT JOIN cp_presence pr ON pr.assignment_id=t.id WHERE (".implode(' OR ',$clauses).")
            AND t.status IN ('ASSIGNED','CONFIRMED') AND s.published=1 AND s.status<>'CANCELLED'
            AND s.deleted_at IS NULL AND p.deleted_at IS NULL AND f.deleted_at IS NULL AND s.ends_at>=? AND s.starts_at<=?";
        $page=max(1,min(1000000,(int)($query['page']??1)));
        $limit=max(1,min(500,(int)($query['limit']??500)));
        $total=(int)$this->r->db()->scalar('SELECT COUNT(*)'.$join,$params);
        $rows=$this->r->db()->all('SELECT t.id,t.name,t.tenant_id,t.status,t.shift_id,t.employee_id,s.starts_at,s.ends_at,s.status shift_status,
            org.name organization_name,p.name post_name,p.id post_id,f.id facility_id,f.name facility_name,f.address,
            f.city,f.timezone,pr.status presence_status'.$join.' ORDER BY s.starts_at,t.id LIMIT '.$limit.' OFFSET '.(($page-1)*$limit),$params);
        $ids=array_values(array_unique(array_column($rows,'facility_id')));
        $routes=[];
        if ($ids) {
            $in=implode(',',array_fill(0,count($ids),'?'));
            foreach ($this->r->db()->all("SELECT r.id,r.name,r.facility_id FROM cp_patrol_routes r JOIN cp_facilities f ON f.id=r.facility_id AND f.tenant_id=r.tenant_id
                WHERE r.status='ACTIVE' AND r.deleted_at IS NULL AND r.facility_id IN ($in) ORDER BY r.name,r.id",$ids) as $route) {
                $routes[$route['facility_id']][]=['id'=>$route['id'],'name'=>$route['name']];
            }
        }
        foreach ($rows as &$row) {
            $row['routes']=$routes[$row['facility_id']]??[];
            $row['route_names']=array_column($row['routes'],'name');
        }
        return ['items'=>$rows,'total'=>$total,'page'=>$page,'pages'=>(int)ceil($total/$limit)];
    }

    /** The user row is the shared scheduling lock, including for guards with several local employee records. */
    public static function preventOverlap(Db $db,string $employee,string $tenant,string $start,string $end,bool $includeLocal=false,?string $exceptShift=null): void
    {
        $guard=$db->scalar('SELECT guard_user_id FROM cp_market_workers WHERE employee_id=?',[$employee]);
        if (!$guard) $guard=$db->scalar("SELECT id FROM cp_users WHERE employee_id=? AND tenant_id=? AND role='guard' AND deleted_at IS NULL",[$employee,$tenant]);
        if (!$guard) return;
        $user=$db->one('SELECT id,employee_id FROM cp_users WHERE id=? FOR UPDATE',[$guard]);
        $employees=array_column($db->all('SELECT employee_id FROM cp_market_workers WHERE guard_user_id=? FOR UPDATE',[$guard]),'employee_id');
        if ($user['employee_id']) $employees[]=$user['employee_id'];
        $employees=array_values(array_unique($employees));
        $in=implode(',',array_fill(0,count($employees),'?'));
        $where="a.employee_id IN ($in) AND a.deleted_at IS NULL AND a.status IN ('ASSIGNED','CONFIRMED')
            AND s.status<>'CANCELLED' AND s.deleted_at IS NULL AND s.starts_at<? AND s.ends_at>?";
        $params=[...$employees,$end,$start];
        if (!$includeLocal) { $where.=' AND a.tenant_id<>?'; $params[]=$tenant; }
        if ($exceptShift!==null) { $where.=' AND s.id<>?'; $params[]=$exceptShift; }
        if ($db->scalar("SELECT a.id FROM cp_assignments a JOIN cp_shifts s ON s.id=a.shift_id AND s.tenant_id=a.tenant_id WHERE $where LIMIT 1 FOR UPDATE",$params)) {
            throw new Problem(409,'ASSIGNMENT_CONFLICT','У охранника уже есть смена в это время');
        }
    }

    /** Dismissing an employee closes this employer's access. Preserve an existing marketplace identity. */
    public function releaseHome(string $employee): void
    {
        $db=$this->r->db();
        $tenant=$this->r->access->tenant();
        $guards=$db->all("SELECT u.id FROM cp_users u WHERE u.tenant_id=? AND u.employee_id=?
            AND u.role='guard' AND u.status='ACTIVE' AND u.deleted_at IS NULL AND (
                EXISTS (SELECT 1 FROM cp_market_candidates c WHERE c.guard_user_id=u.id)
                OR EXISTS (SELECT 1 FROM cp_market_workers w WHERE w.guard_user_id=u.id AND w.tenant_id<>u.tenant_id)
            ) FOR UPDATE",[$tenant,$employee]);
        foreach ($guards as $guard) {
            // Retain attribution of work and reviews completed before leaving the original employer.
            $db->run('INSERT IGNORE INTO cp_market_workers(guard_user_id,tenant_id,employee_id,created_at) VALUES(?,?,?,UTC_TIMESTAMP())',[$guard['id'],$tenant,$employee]);
            $db->run("UPDATE cp_users SET tenant_id=NULL,employee_id=NULL,customer_id=NULL,scopes='[]',updated_at=UTC_TIMESTAMP(),version=version+1 WHERE id=?",[$guard['id']]);
        }
    }

    /** Called within the hiring transaction, after locking the canonical guard account. */
    public function localEmployee(array $guard,array $post,mixed $verifiedGrade): array
    {
        $db=$this->r->db(); $tenant=$this->r->access->tenant();
        $existing=$db->one("SELECT e.* FROM cp_employees e LEFT JOIN cp_market_workers m ON m.employee_id=e.id
            WHERE e.tenant_id=? AND (m.guard_user_id=? OR (e.id=? AND e.tenant_id=?)) LIMIT 1 FOR UPDATE",
            [$tenant,$guard['id'],$guard['employee_id'],$guard['tenant_id']]);
        if ($existing) {
            if ($existing['status']!=='ACTIVE' || $existing['deleted_at']) throw new Problem(409,'ASSIGNMENT_UNAVAILABLE','Карточка сотрудника у этого работодателя неактивна');
            if ($existing['qualification']===null && is_numeric($verifiedGrade) && (int)$verifiedGrade==$verifiedGrade
                && (int)$verifiedGrade>=1 && (int)$verifiedGrade<=6) {
                $existing['qualification']=(int)$verifiedGrade;
                $this->r->write('employees',$existing['id'],['qualification'=>$existing['qualification']]);
                $this->r->access->audit('market.qualification_verified','employees',$existing['id'],['qualification'=>$existing['qualification']]);
            }
            return $existing;
        }
        $source=$db->one("SELECT e.qualification FROM cp_employees e JOIN cp_tenants t ON t.id=e.tenant_id
            WHERE e.id=? AND e.tenant_id=? AND e.deleted_at IS NULL AND e.status='ACTIVE' AND t.status='ACTIVE' AND t.deleted_at IS NULL",
            [$guard['employee_id'],$guard['tenant_id']]);
        $grade=$source['qualification']??$verifiedGrade;
        if (!is_numeric($grade) || (int)$grade!=$grade || (int)$grade<1 || (int)$grade>6) {
            throw new Problem(422,'GUARD_QUALIFICATION_REQUIRED','Укажите проверенный разряд охранника от 1 до 6');
        }
        (new Platform($db,$this->r->config))->room('employees',$tenant);
        $employee=$this->r->insert('employees',['name'=>$guard['name'],'qualification'=>(int)$grade,'status'=>'ACTIVE',
            'facility_id'=>$post['facility_id'],'hired_at'=>gmdate('Y-m-d')]);
        $db->run('INSERT INTO cp_market_workers(guard_user_id,tenant_id,employee_id,created_at) VALUES(?,?,?,UTC_TIMESTAMP())',[$guard['id'],$tenant,$employee['id']]);
        $this->r->access->audit('market.employee_linked','employees',$employee['id'],['facility_id'=>$post['facility_id'],'qualification'=>(int)$grade]);
        return $employee;
    }
}
