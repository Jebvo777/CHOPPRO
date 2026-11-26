<?php
declare(strict_types=1);
require dirname(__DIR__,2).'/src/Core/Autoloader.php';

use Choppro\Stage2\{Auth,Config,Db,Kernel,Problem,Seeder,Support};

$config=Config::load();
$db=new Db($config);
$kernel=new Kernel($db,$config);
$checks=0;
function verifyMarket(bool $value,string $message): void
{
    global $checks;
    if (!$value) throw new RuntimeException($message);
    ++$checks;
}
function deniesMarket(callable $run,string $code): void
{
    global $db;
    $db->run('SAVEPOINT market_check');
    try { $run(); }
    catch (Problem $error) {
        $db->run('ROLLBACK TO SAVEPOINT market_check');
        verifyMarket($error->codeName===$code,"Expected $code; got ".$error->codeName);
        return;
    }
    throw new RuntimeException("Expected $code");
}

$db->pdo->beginTransaction();
try {
    $uid=Support::uuid();
    $db->run("INSERT INTO cp_users (id,name,phone,role,scopes,status,created_at,updated_at)
        VALUES(?,?,'+79990001901','guard','[]','ACTIVE',UTC_TIMESTAMP(),UTC_TIMESTAMP())",[$uid,'Охранник маркета']);
    $tokens=[];
    $auth=new Auth($db,$config);
    foreach (['guard'=>$uid,'first'=>Seeder::id('user-0-tenant_admin'),'second'=>Seeder::id('user-1-tenant_admin'),
        'legacy'=>Seeder::id('user-0-guard'),'customer'=>Seeder::id('user-0-customer')] as $key=>$id) {
        $user=$db->one('SELECT * FROM cp_users WHERE id=?',[$id]);
        if (!$user) throw new RuntimeException("Missing fixture $key");
        $tokens[$key]=$auth->issue($user)['access_token'];
    }
    $request=static function(string $who,string $method,string $path,array $input=[],array $query=[]) use (&$tokens,$kernel) {
        $_SERVER['HTTP_AUTHORIZATION']='Bearer '.$tokens[$who];
        return $kernel->dispatch($method,$path,$input,$query);
    };
    $snapshot=$request('guard','GET','/v1/mobile/snapshot');
    verifyMarket($snapshot['workplaces']===[] && $snapshot['assignments']===[] && $snapshot['user']['id']===$uid,'Independent account before first hire');
    $date=static fn(int $day,int $hour)=>(new DateTimeImmutable('today',new DateTimeZone('UTC')))->modify("+$day days")->setTime($hour,0)->format('c');
    $form=['name'=>'Контроль доступа','employment_type'=>'URGENT','post_id'=>Seeder::id('post-0-0'),
        'starts_at'=>$date(20,7),'ends_at'=>$date(20,19),'salary_from'=>3500,'salary_to'=>4000,'schedule'=>'Дневная смена','description'=>'Контроль доступа на объект'];
    deniesMarket(fn()=>$request('customer','POST','/v1/market/vacancies',$form),'EMPLOYER_ONLY');
    deniesMarket(fn()=>$request('second','POST','/v1/market/vacancies',$form),'NOT_FOUND');
    $v=$request('first','POST','/v1/market/vacancies',$form);
    $base='/v1/market/vacancies/'.$v['id'];
    verifyMarket($v['employment_type']==='URGENT' && $v['shift_id'] && $v['starts_at'] && $v['organization_name'] && $v['facility_name'],'Published object and first shift');
    verifyMarket($request('guard','GET',$base)['id']===$v['id'],'Cross-company listing detail');
    $filter=$request('guard','GET','/v1/market/vacancies',[],['q'=>$form['name'],'employment_type'=>'URGENT']);
    verifyMarket(in_array($v['id'],array_column($filter['items'],'id'),true),'Open urgent listing');
    $own=$request('second','GET','/v1/market/vacancies',[],['mine'=>1,'limit'=>200]);
    verifyMarket(!in_array($v['id'],array_column($own['items'],'id'),true),'Employer perimeter');
    $application=$request('guard','POST',$base.'/apply',['message'=>'Готов выйти']);
    verifyMarket($request('guard','POST',$base.'/apply')['id']===$application['id'],'Free response idempotency');
    $thread='/v1/market/applications/'.$application['id'];
    $competing=$request('legacy','POST',$base.'/apply',['share_phone'=>true]);
    $alternate=$request('first','POST','/v1/market/vacancies',[...$form,'name'=>'Другая вакансия на тот же пост','shift_id'=>$v['shift_id']]);
    $pending=$request('legacy','POST','/v1/market/vacancies/'.$alternate['id'].'/apply');
    $both=$request('first','GET','/v1/market/applications',[],['vacancy_id'=>$v['id']]);
    $byId=array_column($both['items'],null,'id');
    verifyMarket(count($byId)===2 && !$byId[$application['id']]['phone'] && $byId[$competing['id']]['phone'],'Phone consent respected');
    $request('first','POST',$thread.'/messages',['body'=>'Здравствуйте, ждём вас на объекте.']);
    $request('guard','POST',$thread.'/messages',['body'=>'Благодарю, подтверждаю.']);
    verifyMarket(count($request('guard','GET',$thread.'/messages')['items'])===2,'Private two-way conversation');
    deniesMarket(fn()=>$request('legacy','GET',$thread.'/messages'),'NOT_FOUND');
    deniesMarket(fn()=>$request('second','GET',$thread.'/messages'),'NOT_FOUND');
    deniesMarket(fn()=>$request('customer','GET',$thread.'/messages'),'EMPLOYER_ONLY');
    deniesMarket(fn()=>$request('first','POST',$thread.'/hire'),'GUARD_QUALIFICATION_REQUIRED');
    $hire=$request('first','POST',$thread.'/hire',['qualification'=>6]);
    $unavailable=$request('legacy','GET','/v1/market/applications/'.$pending['id']);
    verifyMarket($unavailable['availability_reason']==='Все места на этой смене заняты','Existing applicant sees why a shared post is full');
    verifyMarket(!$request('first','GET','/v1/market/applications/'.$pending['id'])['can_hire'],'Employer cannot select for a full shift');
    deniesMarket(fn()=>$request('second','GET','/v1/market/applications/'.$pending['id']),'NOT_FOUND');
    verifyMarket($hire['status']==='HIRED' && $hire['assignment_id'],'Employer selects named guard');
    verifyMarket($request('first','POST',$thread.'/hire')['assignment_id']===$hire['assignment_id'],'Selection retry uses same assignment');
    verifyMarket($request('guard','POST',$base.'/apply')['id']===$application['id'],'Response retry after selection');
    verifyMarket($request('legacy','GET',$base)['application_status']==='REJECTED','Other applicants receive final decision');
    deniesMarket(fn()=>$request('first','POST',$thread.'/reject'),'APPLICATION_DECIDED');
    $sameSlot=$request('second','POST','/v1/market/vacancies',[...$form,'post_id'=>Seeder::id('post-1-0')]);
    $other=$request('guard','POST','/v1/market/vacancies/'.$sameSlot['id'].'/apply');
    deniesMarket(fn()=>$request('second','POST','/v1/market/applications/'.$other['id'].'/hire',['qualification'=>6]),'ASSIGNMENT_CONFLICT');
    $legacy='/v1/market/vacancies/'.Seeder::id('vacancy-1-0');
    verifyMarket($request('guard','GET',$legacy)['shift_id']===null,'Old vacancies usable without a scheduled start');
    $second=$request('guard','POST',$legacy.'/apply');
    $secondThread='/v1/market/applications/'.$second['id'];
    deniesMarket(fn()=>$request('second','POST',$secondThread.'/hire',['qualification'=>6]),'SHIFT_REQUIRED');
    $secondHire=$request('second','POST',$secondThread.'/hire',['qualification'=>6,'post_id'=>Seeder::id('post-1-0'),'starts_at'=>$date(21,8),'ends_at'=>$date(21,20)]);
    $calendar=$request('guard','GET','/v1/market/calendar');
    verifyMarket(count($calendar['items'])===2 && $calendar['items'][0]['id']===$hire['assignment_id'] && $calendar['items'][1]['id']===$secondHire['assignment_id'],'One chronological calendar across companies');
    verifyMarket(count(array_unique(array_column($calendar['items'],'organization_name')))===2 && $calendar['items'][1]['routes'],'Employer and patrol routes in calendar');
    $combined=$request('guard','GET','/v1/mobile/snapshot');
    verifyMarket(count($combined['assignments'])===2 && count($combined['workplaces'])===2 && count($combined['routes'])>=2,'Operational assignments across employers');
    $org=Seeder::id('tenant-1');
    $work=$request('guard','GET','/v1/mobile/snapshot',[],['work_tenant'=>$org]);
    verifyMarket(count($work['assignments'])===1 && $work['tenant']['id']===$org && $work['policy'],'Per-employer snapshot');
    $event=static fn(string $type,array $data)=>['id'=>Support::uuid(),'type'=>$type,'device_id'=>'market-integration','client_time'=>gmdate('c'),'tenant_id'=>$org,'payload'=>$data];
    $request('guard','POST','/v1/mobile/events',$event('POLICY_ACK',['policy_id'=>$work['policy']['id']]));
    $result=$request('guard','POST','/v1/mobile/events',$event('ASSIGNMENT_CONFIRM',['assignment_id'=>$secondHire['assignment_id'],'accept'=>true]));
    verifyMarket($result['status']==='CONFIRMED','Operates on authorized external assignment');
    deniesMarket(fn()=>$request('guard','POST','/v1/mobile/events',$event('ASSIGNMENT_CONFIRM',['assignment_id'=>$hire['assignment_id']])),'NOT_FOUND');
    deniesMarket(fn()=>$request('guard','GET','/v1/mobile/snapshot',[],['work_tenant'=>Seeder::id('tenant-2')]),'WORKPLACE_UNAVAILABLE');
    $additional=$request('second','POST','/v1/market/vacancies',[...$form,'employment_type'=>'PERMANENT','post_id'=>Seeder::id('post-1-0'),'starts_at'=>$date(22,7),'ends_at'=>$date(22,19)]);
    $legacyApp=$request('legacy','POST','/v1/market/vacancies/'.$additional['id'].'/apply');
    verifyMarket($db->scalar("SELECT tenant_id FROM cp_audit WHERE entity_id=? AND action='market.applied'",[$legacyApp['id']])===$org,'External application audit belongs to the recipient organization');
    $legacyHire=$request('second','POST','/v1/market/applications/'.$legacyApp['id'].'/hire');
    $homeEmployee=Seeder::id('employee-0-0');
    $employee=$request('first','GET','/v1/employees/'.$homeEmployee)['item'];
    $request('first','PUT','/v1/employees/'.$homeEmployee,['version'=>$employee['version'],'status'=>'DISMISSED']);
    $account=$db->one('SELECT * FROM cp_users WHERE id=?',[Seeder::id('user-0-guard')]);
    verifyMarket($account['status']==='ACTIVE' && $account['tenant_id']===null && $account['employee_id']===null,'Ending a home contract leaves an independent identity');
    $tokens['legacy']=$auth->issue($account)['access_token'];
    $remaining=$request('legacy','GET','/v1/market/calendar');
    verifyMarket(array_column($remaining['items'],'id')===[$legacyHire['assignment_id']],'Post-dismissal access preserves other employer and excludes old sites');
    echo "Marketplace: $checks checks passed\n";
} finally {
    unset($_SERVER['HTTP_AUTHORIZATION']);
    if ($db->pdo->inTransaction()) $db->pdo->rollBack();
}
