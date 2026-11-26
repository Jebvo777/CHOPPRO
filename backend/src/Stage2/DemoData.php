<?php
declare(strict_types=1);
namespace Choppro\Stage2;

final class DemoData
{
    public function __construct(public Db $db,public array $config) {}

    public static function location(int $tenant,int $index):array
    {
        static $catalog;
        $catalog??=Support::decode(file_get_contents(dirname(__DIR__,2).'/database/stage2/demo-locations.json'));
        $city=$catalog['cities'][$tenant];
        return [...$city['locations'][$index%count($city['locations'])],'city'=>$city['city'],'timezone'=>$city['timezone']];
    }

    public static function template(string $tenant):string
    {
        return Pdf::render(['Личное дело сотрудника',$tenant,'Удостоверение, медицинское заключение и сведения о квалификации','Демонстрационный образец — не действителен.','При открытии документа реквизиты заполняются из карточки сотрудника.']);
    }

    public static function employeeDocument(array $row,array $employee,string $type,string $tenant):string
    {
        return Pdf::render([$type,$tenant,'Демонстрационный образец — не действителен.',
            'Номер документа: '.($row['number']??'Не указан'),
            'Сотрудник: '.$employee['name'],
            'Табельный номер: '.($employee['badge']??'Не указан'),
            'Квалификационный разряд: '.($employee['qualification']??'Не указан'),
            'Дата выдачи: '.($row['issued_at']??'Не указана'),
            'Действителен до: '.($row['expires_at']??'Без ограничения'),
            match(true){str_contains($type,'Медицин')=>'Заключение о допуске к работе. Данные предназначены для проверки кадрового процесса.',str_contains($type,'квалификац')=>'Сведения о прохождении обучения и присвоении квалификации. Программа: организация охраны, пропускной режим, действия при происшествиях.',default=>'Сведения об удостоверении частного охранника и допуске к охранной деятельности.'},
            'Документ используется в демонстрационном пространстве ЧОППРО. Все персональные сведения вымышлены.']);
    }

    private static function licenseDocument(array $license,string $tenant):string
    {
        return Pdf::render([$license['name'],'Демонстрационный образец — не действителен.',
            'Организация: '.$tenant,'Номер: '.$license['number'],'Дата выдачи: '.$license['issued_at'],
            'Действительна до: '.$license['expires_at'],'Виды услуг: физическая охрана, пропускной режим, видеонаблюдение.']);
    }

    public function restoreDemoFiles():array
    {
        $counts=['restored'=>0,'unmatched'=>0];
        $documents=$this->db->all("SELECT d.number,d.issued_at,d.expires_at,d.tenant_id,d.file_path,d.sha256,
            e.name,e.badge,e.qualification,t.name AS tenant_name,dt.name AS type_name
            FROM cp_documents d
            JOIN cp_employees e ON e.id=d.employee_id AND e.tenant_id=d.tenant_id
            JOIN cp_document_types dt ON dt.id=d.type_id AND dt.tenant_id=d.tenant_id
            JOIN cp_tenants t ON t.id=d.tenant_id
            WHERE d.deleted_at IS NULL AND d.mime='application/pdf' AND d.file_path=CONCAT('demo-',d.id,'.pdf')");
        foreach($documents as$row){
            $this->restoreFile($row,$counts,static fn()=>self::employeeDocument($row,$row,$row['type_name'],$row['tenant_name']));
        }
        $licenses=$this->db->all("SELECT f.tenant_id,f.file_path,f.sha256,l.name,l.number,l.issued_at,l.expires_at,t.name AS tenant_name
            FROM cp_files f JOIN cp_licenses l ON l.id=f.entity_id AND l.tenant_id=f.tenant_id
            JOIN cp_tenants t ON t.id=f.tenant_id
            WHERE f.deleted_at IS NULL AND f.entity_type='licenses' AND f.mime='application/pdf' AND f.file_path='demo-license.pdf'");
        foreach($licenses as$row){
            $this->restoreFile($row,$counts,static fn()=>self::licenseDocument($row,$row['tenant_name']));
        }
        return $counts;
    }

    private function restoreFile(array $row,array &$counts,\Closure $render):void
    {
        if(!preg_match('/^[0-9a-f-]{36}$/D',$row['tenant_id'])||!preg_match('/^demo-(?:[0-9a-f-]{36}|license)\.pdf$/D',$row['file_path']))return;
        $path=$this->config['storage'].'/uploads/'.$row['tenant_id'].'/'.$row['file_path'];
        if(is_file($path))return;
        $bytes=$render();
        if(!hash_equals((string)$row['sha256'],hash('sha256',$bytes))){$counts['unmatched']++;return;}
        $directory=dirname($path);
        if(!is_dir($directory)&&!mkdir($directory,0700,true)&&!is_dir($directory))throw new \RuntimeException('Не удалось создать хранилище демо-файлов');
        Support::atomic($path,$bytes);
        chmod($path,0600);
        $counts['restored']++;
    }

    private function urgentVacancy(): void
    {
        $marker='market-urgent-example';
        if ($this->db->scalar('SELECT name FROM cp_data_migrations WHERE name=?',[$marker])) return;
        $tenant=Seeder::id('tenant-0');
        if (!$this->db->scalar('SELECT id FROM cp_users WHERE id=? AND tenant_id=? AND is_demo=1',[Seeder::id('user-0-tenant_admin'),$tenant])) return;
        $this->db->transaction(function() use ($tenant,$marker) {
            $id=Seeder::id('vacancy-0-4');
            $site=Seeder::id('facility-0-4');
            $vacancy=$this->db->one("SELECT id FROM cp_vacancies WHERE id=? AND tenant_id=? AND facility_id=?
                AND name='Охранник в бизнес-центр' AND status='PUBLISHED' AND schedule='2/2' AND qualification=5
                AND salary_from=53000 AND salary_to=70000 AND version=1 AND market_shift_id IS NULL AND deleted_at IS NULL FOR UPDATE",[$id,$tenant,$site]);
            $demoApplicants=array_map(static fn($i)=>Seeder::id('candidate-0-4-'.$i),range(0,3));
            $changed=$this->db->scalar('SELECT id FROM cp_applications WHERE vacancy_id=? AND (id NOT IN (?,?,?,?) OR version<>1 OR deleted_at IS NOT NULL) LIMIT 1',[$id,...$demoApplicants]);
            if ($vacancy && !$changed) {
                // Use only a genuinely vacant seeded shift. Never move dates or manufacture a slot on upgrade.
                $ids=[];
                for ($post=12;$post<=14;++$post) for ($day=0;$day<=3;++$day) for ($slot=0;$slot<2;++$slot) {
                    $ids[]=Seeder::id("shift-0-$post-$day-$slot");
                }
                $in=implode(',',array_fill(0,count($ids),'?'));
                $shift=$this->db->scalar("SELECT s.id FROM cp_shifts s JOIN cp_posts p ON p.id=s.post_id AND p.tenant_id=s.tenant_id
                    JOIN cp_facilities f ON f.id=p.facility_id AND f.tenant_id=p.tenant_id
                    WHERE s.id IN ($in) AND s.tenant_id=? AND f.id=? AND f.status='ACTIVE' AND f.deleted_at IS NULL
                    AND p.status='ACTIVE' AND p.deleted_at IS NULL AND s.deleted_at IS NULL AND s.status='UNFILLED'
                    AND s.published=1 AND s.starts_at>DATE_ADD(UTC_TIMESTAMP(),INTERVAL 6 HOUR)
                    AND NOT EXISTS (SELECT 1 FROM cp_assignments a WHERE a.shift_id=s.id AND a.deleted_at IS NULL AND a.status IN ('ASSIGNED','CONFIRMED'))
                    ORDER BY s.starts_at DESC,s.id LIMIT 1",[...$ids,$tenant,$site]);
                if ($shift) $this->db->run("UPDATE cp_vacancies SET employment_type='URGENT',market_shift_id=?,
                    name='Охранник на срочную смену',schedule='Одна смена',salary_from=4200,salary_to=4200,
                    description='Контроль доступа на объект и обход территории по маршрутному листу. Оплата за одну смену.',
                    updated_at=UTC_TIMESTAMP(),version=version+1 WHERE id=? AND version=1",[$shift,$id]);
            }
            $this->db->run('INSERT IGNORE INTO cp_data_migrations(name,applied_at) VALUES(?,UTC_TIMESTAMP())',[$marker]);
        });
    }

    public function upgrade():void
    {
        if ($this->config['demo']) $this->urgentVacancy();
        if(!$this->config['demo']||$this->db->scalar("SELECT COUNT(*) FROM cp_data_migrations WHERE name='workspace-6'"))return;
        $this->db->transaction(function(){
            $platform=new Platform($this->db,$this->config);$seeder=new Seeder($this->db,$this->config);
            $centers=[[53.1959,45.0183],[55.7558,37.6173],[53.1955,50.1018],[59.9343,30.3351],[56.2965,43.9361]];
            foreach($centers as$ti=>[$lat,$lng]){
                $tenant=Seeder::id('tenant-'.$ti);$company=$this->db->one('SELECT name,slug FROM cp_tenants WHERE id=?',[$tenant]);
                if(!$company||!$this->db->scalar('SELECT COUNT(*) FROM cp_users WHERE tenant_id=? AND is_demo=1',[$tenant]))continue;
                $dir=$this->config['storage'].'/uploads/'.$tenant;if(!is_dir($dir))mkdir($dir,0700,true);
                $pdf=self::template($company['name']);Support::atomic($dir.'/demo-document.pdf',$pdf);$sha=hash('sha256',$pdf);
                for($fi=0;$fi<24;$fi++){
                    $id=Seeder::id('facility-'.$ti.'-'.$fi);$row=$this->db->one('SELECT * FROM cp_facilities WHERE id=? AND tenant_id=? AND deleted_at IS NULL',[$id,$tenant]);
                    $location=self::location($ti,$fi);
                    $oldAddress=$location['city'].', '.['ул. Центральная','просп. Победы','ул. Заводская','ул. Мира','Логистический проезд'][$fi%5].', '.($fi*3+10);
                    if($row&&$row['address']===$oldAddress&&abs((float)$row['lat']-($lat+($fi%6-3)*0.014))<0.000001&&abs((float)$row['lng']-($lng+((int)floor($fi/6)-2)*0.019))<0.000001&&!Support::decode($row['polygon']??'[]'))
                        $this->db->run('UPDATE cp_facilities SET address=?,lat=?,lng=?,timezone=?,updated_at=UTC_TIMESTAMP(),version=version+1 WHERE id=?',[$location['address'],$location['lat'],$location['lng'],$location['timezone'],$id]);
                }
                $documents=array_column($this->db->all('SELECT * FROM cp_documents WHERE tenant_id=?',[$tenant]),null,'id');
                $employees=array_column($this->db->all('SELECT * FROM cp_employees WHERE tenant_id=?',[$tenant]),null,'id');
                $types=array_column($this->db->all('SELECT * FROM cp_document_types WHERE tenant_id=?',[$tenant]),null,'id');
                for($ei=0;$ei<200;$ei++)for($di=0;$di<3;$di++){
                    $id=Seeder::id('doc-'.$ti.'-'.$ei.'-'.$di);$row=$documents[$id]??null;
                    if(!$row||!in_array($row['file_path'],['demo-document.png','demo-document.pdf'],true)||!in_array($row['mime'],['image/png','application/pdf'],true))continue;
                    $employee=$employees[$row['employee_id']]??null;$type=$types[$row['type_id']]??null;if(!$employee||!$type)continue;
                    $bytes=self::employeeDocument($row,$employee,$type['name'],$company['name']);$filename='demo-'.$id.'.pdf';Support::atomic($dir.'/'.$filename,$bytes);chmod($dir.'/'.$filename,0600);
                    $changed=$this->db->run('UPDATE cp_documents SET file_path=?,mime=?,sha256=?,updated_at=UTC_TIMESTAMP(),version=version+1 WHERE id=? AND version=?',[$filename,'application/pdf',hash('sha256',$bytes),$id,$row['version']])->rowCount();
                    if(!$changed)throw new Problem(409,'VERSION_CONFLICT','Документ изменился во время актуализации. Повторите обновление.');
                    $platform->file($id,$tenant,'documents',strlen($bytes));
                }
                $license=Seeder::id('license-'.$ti);$row=$this->db->one('SELECT * FROM cp_licenses WHERE id=? AND tenant_id=?',[$license,$tenant]);
                if($row){$pdf=self::licenseDocument($row,$company['name']);Support::atomic($dir.'/demo-license.pdf',$pdf);$id=Seeder::id('file-license-'.$ti);
                    $this->db->run("UPDATE cp_files SET name='Лицензия.pdf',file_path='demo-license.pdf',mime='application/pdf',sha256=? WHERE id=? AND tenant_id=? AND file_path IN ('demo-document.png','demo-document.pdf','demo-license.pdf')",[hash('sha256',$pdf),$id,$tenant]);
                    if($this->db->scalar("SELECT COUNT(*) FROM cp_files WHERE id=? AND file_path='demo-license.pdf'",[$id]))$platform->file($id,$tenant,'files',strlen($pdf));
                }
                for($vi=0;$vi<16;$vi++)for($ci=0;$ci<4;$ci++){
                    $vacancy=Seeder::id('vacancy-'.$ti.'-'.$vi);$key='candidate-'.$ti.'-'.$vi.'-'.$ci;$id=Seeder::id($key);
                    if(!$this->db->scalar('SELECT COUNT(*) FROM cp_vacancies WHERE id=? AND tenant_id=?',[$vacancy,$tenant])||$this->db->scalar('SELECT COUNT(*) FROM cp_applications WHERE id=?',[$id]))continue;
                    $n=$vi*4+$ci;$person=['Алексей Никитин','Марина Белова','Виктор Соловьёв','Денис Фомин','Андрей Громов','Ольга Коваль'][$n%6];
                    $seeder->add('applications',$key,['tenant_id'=>$tenant,'name'=>$person,'vacancy_id'=>$vacancy,'phone'=>'+7990'.str_pad((string)($ti*1000+$n),7,'0',STR_PAD_LEFT),'email'=>'candidate'.$n.'@'.$company['slug'].'.example','message'=>['Опыт охраны объектов — 5 лет. Разряд 6. Готов обсудить график.','Есть действующее удостоверение, интересует дневная смена.','Опыт работы на КПП и в складских комплексах.','Готов приступить после собеседования.'][$ci],'status'=>['NEW','IN_REVIEW','INTERVIEW','HIRED','REJECTED'][$n%5],'created_at'=>gmdate('Y-m-d H:i:s',time()-$n*7200)]);
                }
                foreach(['demo-document.png','demo-document.pdf']as$oldFile)if(!$this->db->scalar('SELECT (SELECT COUNT(*) FROM cp_documents WHERE tenant_id=? AND file_path=?)+(SELECT COUNT(*) FROM cp_files WHERE tenant_id=? AND file_path=?)',[$tenant,$oldFile,$tenant,$oldFile]))@unlink($dir.'/'.$oldFile);
            }
            $this->db->run("INSERT INTO cp_data_migrations(name,applied_at) VALUES('workspace-6',UTC_TIMESTAMP())");
        });
    }
}
