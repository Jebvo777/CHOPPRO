<?php
declare(strict_types=1);
namespace Choppro\Stage2;

final class Marketplace
{
    /** Shared by both public listings and signed-in applications. */
    public const PUBLISHED = "v.status='PUBLISHED' AND v.deleted_at IS NULL
        AND t.status='ACTIVE' AND t.deleted_at IS NULL
        AND COALESCE(JSON_UNQUOTE(JSON_EXTRACT(t.features,'$.jobs')),'true') NOT IN ('false','0')
        AND (v.facility_id IS NULL OR EXISTS (
            SELECT 1 FROM cp_facilities mf WHERE mf.id=v.facility_id AND mf.tenant_id=v.tenant_id
            AND mf.status='ACTIVE' AND mf.deleted_at IS NULL))";

    public const OPEN = self::PUBLISHED." AND (v.market_shift_id IS NULL OR EXISTS (
            SELECT 1 FROM cp_shifts ms JOIN cp_posts mp ON mp.id=ms.post_id AND mp.tenant_id=ms.tenant_id
            WHERE ms.id=v.market_shift_id AND ms.tenant_id=v.tenant_id AND mp.facility_id=v.facility_id
            AND ms.published=1 AND ms.status IN ('PUBLISHED','UNFILLED')
            AND ms.starts_at>UTC_TIMESTAMP() AND ms.deleted_at IS NULL AND mp.status='ACTIVE' AND mp.deleted_at IS NULL
            AND mp.headcount>(SELECT COUNT(*) FROM cp_assignments ma WHERE ma.shift_id=ms.id
                AND ma.status IN ('ASSIGNED','CONFIRMED') AND ma.deleted_at IS NULL)))";

    public const AVAILABILITY_REASON = "CASE
        WHEN v.status='CLOSED' THEN 'Вакансия закрыта'
        WHEN v.status<>'PUBLISHED' OR t.status<>'ACTIVE' THEN 'Вакансия больше не опубликована'
        WHEN v.facility_id IS NOT NULL AND NOT EXISTS(SELECT 1 FROM cp_facilities site WHERE site.id=v.facility_id AND site.tenant_id=v.tenant_id AND site.status='ACTIVE' AND site.deleted_at IS NULL) THEN 'Объект недоступен'
        WHEN v.market_shift_id IS NULL THEN NULL
        WHEN s.id IS NULL OR p.id IS NULL OR p.status<>'ACTIVE' OR s.status NOT IN ('PUBLISHED','UNFILLED','IN_PROGRESS','COMPLETED') OR s.published<>1 THEN 'Смена отменена или снята с публикации'
        WHEN s.starts_at<=UTC_TIMESTAMP() THEN 'Смена уже началась'
        WHEN p.headcount<=(SELECT COUNT(*) FROM cp_assignments ax WHERE ax.shift_id=s.id
            AND ax.status IN ('ASSIGNED','CONFIRMED') AND ax.deleted_at IS NULL) THEN 'Все места на этой смене заняты'
        ELSE NULL END";

    private const JOIN = ' FROM cp_vacancies v JOIN cp_tenants t ON t.id=v.tenant_id
        LEFT JOIN cp_facilities f ON f.id=v.facility_id AND f.tenant_id=v.tenant_id AND f.deleted_at IS NULL
        LEFT JOIN cp_shifts s ON s.id=v.market_shift_id AND s.tenant_id=v.tenant_id AND s.deleted_at IS NULL
        LEFT JOIN cp_posts p ON p.id=s.post_id AND p.tenant_id=v.tenant_id AND p.deleted_at IS NULL
        LEFT JOIN cp_market_candidates own ON own.vacancy_id=v.id AND own.guard_user_id=?
        LEFT JOIN cp_applications app ON app.id=own.application_id AND app.deleted_at IS NULL';

    public function __construct(public Resources $r) {}

    public function dispatch(string $method,string $path,array $input,array $query): ?array
    {
        if ($path==='/v1/market/vacancies') {
            if ($method==='GET') return $this->vacancies($query);
            if ($method==='POST') return $this->publish($input);
        }
        if ($path==='/v1/market/options' && $method==='GET') return $this->options($query);
        if ($path==='/v1/market/calendar' && $method==='GET') return (new MarketWorkers($this->r))->calendar($query);
        $applications=new MarketApplications($this);
        if ($path==='/v1/market/applications' && $method==='GET') return $applications->listing($query);
        if (preg_match('~^/v1/market/vacancies/([a-f0-9-]{36})(/apply)?$~D',$path,$m)) {
            if (!isset($m[2]) && $method==='GET') return $this->vacancies($query,$m[1]);
            if (isset($m[2]) && $method==='POST') return $applications->apply($m[1],$input);
        }
        if ($method==='GET' && preg_match('~^/v1/market/applications/([a-f0-9-]{36})$~D',$path,$m)) return $applications->detail($m[1]);
        if (preg_match('~^/v1/market/applications/([a-f0-9-]{36})/(messages|hire|reject)$~D',$path,$m)) {
            if ($m[2]==='messages' && in_array($method,['GET','POST'],true)) {
                return $applications->messages($m[1],$method==='POST'?$input:null,$query);
            }
            if ($method==='POST' && in_array($m[2],['hire','reject'],true)) return $applications->decide($m[1],$m[2],$input);
        }
        return null;
    }

    public function employer(string $permission): void
    {
        $a=$this->r->access;
        if (in_array($a->user['role'],['customer','guard'],true) || !$a->tenant()) {
            throw new Problem(403,'EMPLOYER_ONLY','Действие доступно работодателю');
        }
        $a->need($permission);
        $this->r->feature('vacancies');
    }

    /** Apply the same organization and object perimeter as operational vacancy management. */
    public function ownedScope(): array
    {
        [$where,$params]=$this->r->access->where('vacancies');
        return [str_replace('t.','v.',$where),$params];
    }

    private function vacancies(array $query,?string $id=null): array
    {
        $a=$this->r->access;
        $parameters=[$a->user['id']];
        $where=self::OPEN;
        if ((string)($query['mine']??'')==='1') {
            $this->employer('vacancies.read');
            [$where,$scope]=$this->ownedScope();
            array_push($parameters,...$scope);
        } elseif ($id && $a->user['role']==='guard') {
            $where="(($where) OR (app.id IS NOT NULL AND v.deleted_at IS NULL))";
        } elseif ($id && $a->user['role']!=='customer' && $a->tenant() && $a->allows('vacancies.read')) {
            [$scope,$args]=$this->ownedScope();
            $where="(($where) OR ($scope))";
            array_push($parameters,...$args);
        }
        if ($id) { $where.=' AND v.id=?'; $parameters[]=$id; }
        if (!empty($query['q'])) {
            $where.=' AND (v.name LIKE ? OR t.name LIKE ? OR v.city LIKE ? OR f.name LIKE ? OR v.description LIKE ?)';
            $term='%'.mb_substr((string)$query['q'],0,100).'%';
            array_push($parameters,$term,$term,$term,$term,$term);
        }
        if (!empty($query['employment_type'])) { $where.=' AND v.employment_type=?'; $parameters[]=$query['employment_type']; }
        $select='SELECT v.id,v.name,v.tenant_id,t.name organization_name,v.facility_id,f.name facility_name,
            v.city,f.address,f.timezone,v.salary_from,v.salary_to,v.schedule,v.qualification,v.description,
            v.employment_type,v.status,v.created_at,s.id shift_id,s.starts_at,s.ends_at,p.name post_name,
            app.id application_id,app.status application_status,'.self::AVAILABILITY_REASON.' availability_reason';
        $from=self::JOIN.' WHERE '.$where;
        if ($id) {
            $row=$this->r->db()->one($select.$from,$parameters);
            if (!$row) throw new Problem(404,'NOT_FOUND','Вакансия недоступна');
            return $row;
        }
        $page=max(1,min(1000000,(int)($query['page']??1)));
        $limit=max(1,min(200,(int)($query['limit']??50)));
        $total=(int)$this->r->db()->scalar('SELECT COUNT(*)'.$from,$parameters);
        $items=$this->r->db()->all($select.$from.' ORDER BY v.pinned_rank IS NULL,v.pinned_rank,v.created_at DESC,v.id LIMIT '.$limit.' OFFSET '.(($page-1)*$limit),$parameters);
        return ['items'=>$items,'total'=>$total,'page'=>$page,'pages'=>(int)ceil($total/$limit)];
    }

    private function options(array $query): array
    {
        $this->employer('vacancies.create');
        $a=$this->r->access;
        [$where,$args]=$a->where('posts');
        $where.=" AND t.status='ACTIVE' AND f.status='ACTIVE' AND f.deleted_at IS NULL";
        if (!empty($query['facility_id'])) { $where.=' AND f.id=?'; $args[]=$query['facility_id']; }
        $from=' FROM cp_posts t JOIN cp_facilities f ON f.id=t.facility_id AND f.tenant_id=t.tenant_id';
        $posts=$this->r->db()->all('SELECT t.id,t.name,f.id facility_id,f.name facility_name,f.timezone,t.qualification'.$from.' WHERE '.$where.' ORDER BY f.name,t.name,t.id',$args);
        $shifts=$this->r->db()->all("SELECT s.id,s.name,s.post_id,f.id facility_id,s.starts_at,s.ends_at,f.timezone".$from."
            JOIN cp_shifts s ON s.post_id=t.id AND s.tenant_id=t.tenant_id WHERE ".$where."
            AND s.published=1 AND s.deleted_at IS NULL AND s.status IN ('PUBLISHED','UNFILLED') AND s.starts_at>UTC_TIMESTAMP()
            AND t.headcount>(SELECT COUNT(*) FROM cp_assignments a WHERE a.shift_id=s.id AND a.deleted_at IS NULL AND a.status IN ('ASSIGNED','CONFIRMED'))
            ORDER BY s.starts_at,s.id LIMIT 1000",$args);
        return ['posts'=>$posts,'shifts'=>$shifts];
    }

    private function publish(array $input): array
    {
        $this->employer('vacancies.create');
        $type=$input['employment_type']??'';
        if (!in_array($type,['URGENT','PERMANENT'],true)) throw new Problem(422,'EMPLOYMENT_TYPE','Выберите постоянную вакансию или срочную смену');
        return $this->r->db()->transaction(function() use ($type,$input) {
            $shift=$this->shift($input);
            $post=$this->r->access->find('posts',$shift['post_id']);
            $facility=$this->r->access->find('facilities',$post['facility_id']);
            $qualification=$input['qualification']??$post['qualification'];
            if (!is_numeric($qualification) || (int)$qualification!=$qualification || (int)$qualification<(int)$post['qualification'] || (int)$qualification>6) {
                throw new Problem(422,'QUALIFICATION_INVALID','Разряд вакансии должен соответствовать требованиям поста');
            }
            $data=$this->r->normalize('vacancies',[
                'name'=>$input['name']??'','city'=>$facility['city']?:$facility['name'],'facility_id'=>$facility['id'],
                'description'=>$input['description']??'','salary_from'=>$input['salary_from']??null,'salary_to'=>$input['salary_to']??null,
                'schedule'=>$input['schedule']??'','qualification'=>$qualification,'status'=>'PUBLISHED',
            ]);
            $row=$this->r->insert('vacancies',[...$data,'employment_type'=>$type,'market_shift_id'=>$shift['id']]);
            $this->r->access->audit('market.vacancy_published','vacancies',$row['id'],['facility_id'=>$facility['id'],'shift_id'=>$shift['id']]);
            return $this->vacancies(['mine'=>1],$row['id']);
        });
    }

    /** Resolve a published future shift under the employer's existing perimeter, or create its first shift. */
    public function shift(array $input,?string $requiredFacility=null): array
    {
        $a=$this->r->access;
        $id=(string)($input['shift_id']??'');
        if ($id!=='') {
            $a->find('shifts',$id);
            $shift=$this->r->db()->one('SELECT * FROM cp_shifts WHERE id=? AND deleted_at IS NULL FOR UPDATE',[$id]);
            if (!$shift) throw new Problem(404,'NOT_FOUND','Смена недоступна');
            $post=$a->find('posts',$shift['post_id']);
        } else {
            if (empty($input['post_id']) || empty($input['starts_at']) || empty($input['ends_at'])) {
                throw new Problem(422,'SHIFT_REQUIRED','Укажите пост и время первой смены или выберите свободную смену');
            }
            $post=$a->find('posts',(string)$input['post_id']);
        }
        $facility=$a->find('facilities',$post['facility_id']);
        if ($facility['status']!=='ACTIVE' || $post['status']!=='ACTIVE' || ($requiredFacility && $facility['id']!==$requiredFacility)) {
            throw new Problem(422,'SHIFT_FACILITY_INVALID','Выберите действующий пост на объекте этой вакансии');
        }
        if ($id==='') {
            $a->need('shifts.create');
            $datePattern='/^\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}(?::\d{2}(?:\.\d{1,6})?)?(?:Z|[+-]\d{2}:\d{2})?$/D';
            foreach (['starts_at','ends_at'] as $field) {
                if (!is_string($input[$field]) || !preg_match($datePattern,$input[$field])) throw new Problem(422,'SHIFT_TIME_INVALID','Укажите дату и время смены');
            }
            $data=$this->r->normalize('shifts',[
                'post_id'=>$post['id'],'name'=>trim((string)($input['name']??''))?:'Смена по вакансии',
                'starts_at'=>$input['starts_at'],'ends_at'=>$input['ends_at'],
            ]);
            if ($data['starts_at']<=Support::now() || strtotime($data['ends_at'])-strtotime($data['starts_at'])<60) {
                throw new Problem(422,'SHIFT_TIME_INVALID','Выберите будущую смену длительностью от минуты до 48 часов');
            }
            $this->r->db()->run('SELECT id FROM cp_posts WHERE id=? FOR UPDATE',[$post['id']]);
            $shift=$this->r->db()->one("SELECT * FROM cp_shifts WHERE post_id=? AND starts_at=? AND deleted_at IS NULL AND status<>'CANCELLED' ORDER BY id LIMIT 1 FOR UPDATE",[$post['id'],$data['starts_at']]);
            if ($shift && $shift['ends_at']!==$data['ends_at']) throw new Problem(409,'SHIFT_DUPLICATE','Проверьте время уже существующей смены');
            if (!$shift) {
                $shift=$this->r->insert('shifts',[...$data,'published'=>0,'status'=>'DRAFT']);
                $shift=(new Operations($this->r))->publish($shift['id']);
            }
        }
        if (!(int)$shift['published'] || !in_array($shift['status'],['PUBLISHED','UNFILLED'],true) || $shift['starts_at']<=Support::now()) {
            throw new Problem(409,'SHIFT_UNAVAILABLE','Выберите будущую опубликованную смену');
        }
        $assigned=$this->r->db()->all("SELECT id FROM cp_assignments WHERE shift_id=? AND deleted_at IS NULL AND status IN ('ASSIGNED','CONFIRMED') FOR UPDATE",[$shift['id']]);
        if (count($assigned)>=(int)$post['headcount']) throw new Problem(409,'SHIFT_FILLED','Все места смены уже заняты');
        return $shift;
    }
}
