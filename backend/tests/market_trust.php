<?php
declare(strict_types=1);
require dirname(__DIR__).'/src/Core/Autoloader.php';
use Choppro\Stage2\{Access,Config,Db,Kernel,MarketTickets,MarketTrust,Problem,Seeder,Support};

$config = Config::load();
$db = new Db($config);
$trust = new MarketTrust($db);
$tickets = new MarketTickets($db);
$checks = 0;
function verifyTrust(bool $ok, string $msg): void {
    if (!$ok) throw new RuntimeException($msg);
    ++$GLOBALS['checks'];
}
function deniedTrust(callable $fn, string $code): void {
    try { $fn(); } catch (Problem $e) {
        verifyTrust($e->codeName === $code, "$code expected, got ".$e->codeName);
        return;
    }
    throw new RuntimeException("Missing $code");
}

$db->pdo->beginTransaction();
try {
    $actor = fn(string $id) => new Access($db,$db->one('SELECT * FROM cp_users WHERE id=?',[$id]));
    $admin = $actor(Seeder::id('user-0-tenant_admin'));
    $other = $actor(Seeder::id('user-1-tenant_admin'));
    $elsewhere = $actor(Seeder::id('user-2-tenant_admin'));
    $owner = $actor(Seeder::id('platform'));
    $homeGuard = $actor(Seeder::id('user-0-guard'));
    $guardId = Support::uuid();
    $db->run("INSERT INTO cp_users(id,name,role,scopes,status,created_at,updated_at)
        VALUES(?,'Сергей Плотников','guard','[]','ACTIVE',UTC_TIMESTAMP(),UTC_TIMESTAMP())",[$guardId]);
    $guard = $actor($guardId);
    $ticket = fn($who,$method,$suffix='',$body=[],$query=[]) => $tickets->dispatch($who,$method,'/v1/support/tickets'.$suffix,$body,$query);
    $review = fn($who,$assignment,$score=5,$text='Инструктаж провели вовремя.') =>
        $trust->dispatch($who,'POST','/v1/market/reviews',['assignment_id'=>$assignment,'score'=>$score,'text'=>$text],[]);
    $eligible = fn($who) => $trust->dispatch($who,'GET','/v1/market/reviews/eligible',[],[]);
    $profile = fn($months=3) => (new Kernel($db,$config))->dispatch('GET','/v1/public/market/profiles/guard/'.$guardId,[],['months'=>$months]);
    $rank = function ($period) use($db,$config,$guardId) {
        $page = (new Kernel($db,$config))->dispatch('GET','/v1/public/market/rankings',[],['kind'=>'guard','period'=>$period,'limit'=>100]);
        return array_column($page['items'],null,'id')[$guardId] ?? null;
    };

    verifyTrust($eligible($guard)['items'] === [], 'Independent worker starts without work');
    $empty = $profile(2);
    verifyTrust($empty['score'] === null && $empty['count'] === 0 && count($empty['series']) === 2, 'Empty analytics');
    verifyTrust($empty['name'] === 'Сергей П.' && !isset($empty['phone'],$empty['email']), 'Public guard presentation');

    $initial = ['category'=>'technical','subject'=>'Не открывается график','text'=>'Помогите разобраться с графиком.','request_key'=>'ci-first-ticket'];
    $tid = $ticket($guard,'POST','',$initial)['id'];
    verifyTrust($ticket($guard,'POST','',$initial)['id'] === $tid, 'Idempotent ticket');
    deniedTrust(fn()=>$ticket($guard,'POST','',array_replace($initial,['text'=>'Иное'])),'REQUEST_KEY_CONFLICT');
    verifyTrust($ticket($guard,'GET','/'.$tid)['ticket']['tenant_id'] === null, 'Independent may ask for support');
    deniedTrust(fn()=>$ticket($admin,'GET','/'.$tid),'NOT_FOUND');
    deniedTrust(fn()=>$ticket($homeGuard,'POST','/'.$tid.'/messages',['text'=>'Чужое сообщение']),'NOT_FOUND');
    $detail = $ticket($owner,'GET','/'.$tid);
    verifyTrust($detail['context']['requester']['id'] === $guardId && $detail['context']['stats']['applications'] === 0, 'Owner ticket context');
    verifyTrust(!isset($ticket($guard,'GET','/'.$tid)['context']['stats']), 'Requester cannot see platform case notes');
    verifyTrust(in_array($tid,array_column($ticket($owner,'GET','',[],['q'=>$tid,'category'=>'technical'])['items'],'id'),true), 'Owner finds ticket');
    verifyTrust(!$ticket($admin,'GET','',[],['q'=>$tid])['items'], 'Employer cannot search private ticket');
    $answer = ['text'=>'Уточните дату смены.','request_key'=>'ci-first-reply'];
    $message = $ticket($owner,'POST','/'.$tid.'/messages',$answer)['id'];
    verifyTrust($ticket($owner,'POST','/'.$tid.'/messages',$answer)['id'] === $message, 'Idempotent staff reply');
    $detail = $ticket($guard,'GET','/'.$tid);
    verifyTrust($detail['ticket']['status'] === 'in_progress' && count($detail['messages']) === 2 && $detail['messages'][1]['is_staff'] === true, 'Private chronological replies');
    deniedTrust(fn()=>$ticket($guard,'POST','/'.$tid.'/status',['status'=>'closed']),'FORBIDDEN');
    $ticket($owner,'POST','/'.$tid.'/status',['status'=>'closed']);
    deniedTrust(fn()=>$ticket($guard,'POST','/'.$tid.'/messages',['text'=>'Ещё вопрос']),'TICKET_CLOSED');
    $ticket($owner,'POST','/'.$tid.'/status',['status'=>'open']);
    verifyTrust(isset($ticket($guard,'POST','/'.$tid.'/messages',['text'=>'Проверил, спасибо.'])['id']), 'Reopened thread');

    $newAssignment = function (int $index, string $employee, bool $completed=true) use($db) {
        $shift = Support::uuid(); $assignment = Support::uuid(); $tenant = Seeder::id('tenant-'.$index);
        $db->run("INSERT INTO cp_shifts(id,tenant_id,name,post_id,starts_at,ends_at,status,published,created_at,updated_at)
            VALUES(?,?,'Смена проверки',?,UTC_TIMESTAMP()-INTERVAL 2 DAY,UTC_TIMESTAMP()-INTERVAL 1 DAY,'COMPLETED',1,UTC_TIMESTAMP(),UTC_TIMESTAMP())",
            [$shift,$tenant,Seeder::id('post-'.$index.'-0')]);
        $db->run("INSERT INTO cp_assignments(id,tenant_id,shift_id,employee_id,status,created_at,updated_at)
            VALUES(?,?,?,?,'CONFIRMED',UTC_TIMESTAMP(),UTC_TIMESTAMP())",[$assignment,$tenant,$shift,$employee]);
        if ($completed) {
            $db->run("INSERT INTO cp_presence(assignment_id,tenant_id,started_at,finished_at,status,updated_at)
                VALUES(?,?,UTC_TIMESTAMP()-INTERVAL 2 DAY,UTC_TIMESTAMP()-INTERVAL 1 DAY,'COMPLETED',UTC_TIMESTAMP())",[$assignment,$tenant]);
        }
        return $assignment;
    };
    $work = [];
    foreach ([0,1] as $index) {
        $tenant = Seeder::id('tenant-'.$index);
        $employee = Support::uuid();
        $db->run("INSERT INTO cp_employees(id,tenant_id,name,status,created_at,updated_at) VALUES(?,?,'Проверка','ACTIVE',UTC_TIMESTAMP(),UTC_TIMESTAMP())",[$employee,$tenant]);
        $db->run('INSERT INTO cp_market_workers(guard_user_id,tenant_id,employee_id,created_at) VALUES(?,?,?,UTC_TIMESTAMP())',[$guardId,$tenant,$employee]);
        $work[] = $newAssignment($index,$employee);
    }
    // A pre-marketplace account can have an unrelated home tenant in addition to current employers.
    $db->run('UPDATE cp_users SET tenant_id=? WHERE id=?', [$elsewhere->tenant(),$guardId]);
    $guard = $actor($guardId);
    $unfinished = $newAssignment(1,$employee,false);
    deniedTrust(fn()=>$review($guard,$unfinished),'NOT_FOUND');
    $allowed = array_column($eligible($guard)['items'], 'assignment_id');
    verifyTrust(count($allowed) === 2 && !array_diff($work,$allowed), 'One identity across employers');
    $legacy = $newAssignment(0,$homeGuard->user['employee_id']);
    verifyTrust(isset($review($homeGuard,$legacy)['id']), 'Existing assignments remain reviewable without marketplace map');
    deniedTrust(fn()=>$review($homeGuard,$work[0]),'NOT_FOUND');
    deniedTrust(fn()=>$review($elsewhere,$work[0]),'NOT_FOUND');
    $limited = new Access($db,array_replace($admin->user,['scopes'=>Support::json([Seeder::id('facility-0-1')])]));
    deniedTrust(fn()=>$review($limited,$work[0]),'NOT_FOUND');
    deniedTrust(fn()=>$review($guard,$work[0],6),'MARKET_INPUT');
    deniedTrust(fn()=>$review($guard,$work[0],4.6),'MARKET_INPUT');
    $reviews = [$review($admin,$work[0],5)['id'], $review($other,$work[1],3)['id']];
    verifyTrust($review($admin,$work[0],5)['id'] === $reviews[0], 'Idempotent verified review');
    deniedTrust(fn()=>$review($admin,$work[0],1),'REVIEW_EXISTS');
    $reverse = $review($guard,$work[0],4)['id'];
    verifyTrust($reverse !== $reviews[0], 'Both sides review the same shift');
    verifyTrust($db->scalar("SELECT tenant_id FROM cp_audit WHERE action='market.review.created' AND entity_id=?",[$reverse]) === $admin->tenant(), 'Review audit belongs to actual employer');
    $jobTicket = ['category'=>'legal','subject'=>'Условия смены','text'=>'Нужна помощь по условиям.','assignment_id'=>$work[1]];
    $case = $ticket($guard,'POST','',$jobTicket)['id'];
    $context = $ticket($owner,'GET','/'.$case)['context'];
    verifyTrust($context['assignment']['tenant_id'] === $other->tenant() && $context['stats']['assignments'] === 3, 'Queue links dispute to correct second employer and guard history');
    deniedTrust(fn()=>$ticket($admin,'POST','',$jobTicket),'NOT_FOUND');
    verifyTrust((int)$db->scalar('SELECT COUNT(*) FROM cp_audit WHERE entity_id=? AND tenant_id IS NOT NULL',[$case]) === 0, 'Ticket audit stays platform-private');
    $general = $ticket($guard,'POST','',['category'=>'legal','subject'=>'Личный вопрос','text'=>'Уточнение без работодателя.'])['id'];
    verifyTrust($ticket($guard,'GET','/'.$general)['ticket']['tenant_id'] === null, 'Private questions do not inherit an unrelated home tenant');

    $db->run('UPDATE cp_market_reviews SET created_at=UTC_TIMESTAMP()-INTERVAL 2 MONTH WHERE id=?',[$reviews[0]]);
    $db->run('UPDATE cp_market_reviews SET created_at=UTC_TIMESTAMP()-INTERVAL 8 MONTH WHERE id=?',[$reviews[1]]);
    verifyTrust(!$rank('month') && $rank('quarter')['count'] === 1 && $rank('year')['count'] === 2, 'Rolling public periods use approved review dates');
    $db->run('UPDATE cp_market_reviews SET created_at=UTC_TIMESTAMP() WHERE id=?',[$reviews[1]]);
    $view = $profile(3);
    verifyTrust($view['count'] === 2 && $view['score'] === 4.0 && count($view['reviews']) === 2 && count($view['series']) === 3, 'Review average, list and chart');
    verifyTrust($view['series'][0]['count'] === 1 && $view['series'][1]['score'] === null && $view['series'][2]['count'] === 1, 'Analytics keeps empty months distinct from zero rating');
    $moderate = fn($who,$status) => $trust->dispatch($who,'POST','/v1/market/reviews/'.$reviews[1].'/moderate',['status'=>$status,'reason'=>'Проверено по обращению'],[]);
    deniedTrust(fn()=>$moderate($admin,'hidden'),'FORBIDDEN');
    $moderate($owner,'hidden');
    verifyTrust($profile()['count'] === 1 && !$rank('month') && $profile()['series'][2]['count'] === 0, 'Moderation removes from profile, rankings and analytics together');
    $queue = $trust->dispatch($owner,'GET','/v1/market/reviews/moderation',[],['status'=>'hidden']);
    verifyTrust(in_array($reviews[1],array_column($queue['items'],'id'),true), 'Owner finds hidden review');
    $moderate($owner,'published');
    verifyTrust($rank('month')['count'] === 1 && $profile()['count'] === 2, 'Restored public figures');
    echo "PASS $checks review, ranking and support checks\n";
} finally {
    if ($db->pdo->inTransaction()) $db->pdo->rollBack();
}
