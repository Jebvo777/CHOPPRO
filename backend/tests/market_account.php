<?php
declare(strict_types=1);

require dirname(__DIR__).'/src/Core/Autoloader.php';
use Choppro\Stage2\{Auth, Config, Db, Kernel, Problem, Seeder, Support};

$config = Config::load();
$db = new Db($config);
$config['otp'] = ['url' => '', 'token' => ''];
$auth = new Auth($db, $config);
$kernel = new Kernel($db, $config);
$phone = '+7999'.random_int(1000000, 9999999);
$assert = static function (bool $ok, string $message): void {
    if (!$ok) throw new RuntimeException($message);
};
$demoConfig = array_replace($config, ['demo' => true, 'demo_login_prefill' => true]);
$demo = new Kernel($db, $demoConfig);
$defaults = static fn(Kernel $api, string $space): array => (array)$api->dispatch('GET', '/v1/auth/demo-accounts', [], ['space' => $space])['accounts'];
$db->pdo->beginTransaction();
try {
    $owner = $defaults($demo, 'platform');
    $assert(array_keys($owner) === ['owner'] && $owner['owner']['email'] === 'owner@showcase.choppro.example', 'Only the dedicated demo owner is offered');
    $mobile = $defaults($demo, 'mobile');
    $employer = $defaults($demo, 'client')['employer'];
    $assert($mobile['employer'] === $employer && $employer['password'] !== $owner['owner']['password'], 'Web and mobile share the employer account, with a distinct owner password');
    $ordinary = $db->scalar('SELECT password_hash FROM cp_users WHERE id=?', [Seeder::id('user-0-tenant_admin')]);
    $assert(!password_verify($employer['password'], $ordinary), 'The demo form cannot sign in as the existing employer');
    $demoId = Seeder::id('showcase-login-employer');
    $record = $db->one('SELECT * FROM cp_users WHERE id=?', [$demoId]);
    $assert($record && (int)$record['is_demo'] === 1 && password_verify($employer['password'], $record['password_hash']), 'The showcase account uses ordinary password verification');
    $start = static fn(array $account): array => $demo->auth->login(['login'=>$account['email'], 'password'=>$account['password']]);
    $confirm = static fn(array $challenge, ?string $code=null): array => $demo->auth->verifyMfa([
        'challenge_id'=>$challenge['challenge_id'], 'code'=>$code ?? $challenge['demo_code'],
    ]);
    $reject = static function (callable $call, string $expected) use ($assert): void {
        try {
            $out = $call();
            if (isset($out['_error'])) throw $out['_error'];
        } catch (Problem $error) {
            $assert($error->codeName === $expected, 'Expected '.$expected.' but got '.$error->codeName);
            return;
        }
        throw new RuntimeException('Expected '.$expected);
    };
    $reject(fn()=>$start(['email'=>$employer['email'], 'password'=>'']), 'INVALID_LOGIN');
    $first = $start($employer);
    $second = $start($employer);
    $assert($first['challenge_id'] !== $second['challenge_id'] && $first['demo_code'] !== $second['demo_code']
        && !$first['setup_required'] && !isset($first['secret']) && preg_match('/^[0-9]{6}$/D', $first['demo_code']),
        'Parallel demo logins receive separate confirmations');
    $reject(fn()=>$confirm($first, $second['demo_code']), 'INVALID_MFA');
    $session = $confirm($first);
    $parallel = $confirm($second);
    $assert($session['user']['id'] === $demoId && $parallel['user']['id'] === $demoId && $session['access_token'] !== $parallel['access_token'],
        'Two concurrent visitors can confirm independent sign-ins for the same public role');
    $reject(fn()=>$confirm($first), 'CHALLENGE_EXPIRED');
    $expired = $start($employer);
    $db->run('UPDATE cp_challenges SET expires_at=DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 SECOND) WHERE id=?', [$expired['challenge_id']]);
    $reject(fn()=>$confirm($expired), 'CHALLENGE_EXPIRED');
    $spent = $start($employer);
    $wrongCode = str_pad((string)(((int)$spent['demo_code'] + 1) % 1000000), 6, '0', STR_PAD_LEFT);
    for ($i=0; $i<5; $i++) $reject(fn()=>$confirm($spent, $wrongCode), 'INVALID_MFA');
    $reject(fn()=>$confirm($spent), 'CHALLENGE_EXPIRED');
    $foreign = $start($employer);
    $db->run('UPDATE cp_challenges SET user_id=? WHERE id=?', [Seeder::id('user-0-tenant_admin'), $foreign['challenge_id']]);
    $reject(fn()=>$confirm($foreign), 'INVALID_LOGIN');
    $beforeMixed = $start($owner['owner']);
    $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer '.$session['access_token'];
    foreach ([['GET', '/v1/backups'], ['POST', '/v1/users']] as [$method, $path]) {
        try {
            $demo->dispatch($method, $path);
            throw new RuntimeException('Infrastructure and credentials require a personal account');
        } catch (Problem $e) {
            $assert($e->codeName === 'SHOWCASE_RESTRICTED', 'The public demo cannot manage infrastructure or credentials');
        }
    }
    $assert($mobile['guard'] === ['phone' => '+79000000007'], 'The guard signs in by demo phone');
    $assert($defaults($demo, 'jobs') === [], 'Public vacancies do not receive login suggestions');
    foreach (['demo', 'demo_login_prefill'] as $flag) {
        $disabled = new Kernel($db, array_replace($demoConfig, [$flag => false]));
        $assert($defaults($disabled, 'platform') === [] && $defaults($disabled, 'mobile') === [], 'Autofill requires an explicitly enabled demo');
    }
    $db->run('UPDATE cp_users SET password_hash=? WHERE id=?', [password_hash(bin2hex(random_bytes(16)), PASSWORD_DEFAULT), $demoId]);
    $assert($defaults($demo, 'client') === [] && array_keys($defaults($demo, 'mobile')) === ['guard'], 'A manually changed showcase password is never replaced or suggested');
    $db->run('UPDATE cp_users SET is_demo=0 WHERE id=?', [Seeder::id('user-1-hr')]);
    $assert($defaults($demo, 'platform') === [] && $defaults($demo, 'client') === [], 'A mixed database cannot offer privileged showcase accounts');
    $reject(fn()=>$confirm($beforeMixed), 'INVALID_LOGIN');
    try {
        $demo->auth->login(['login' => $owner['owner']['email'], 'password' => $owner['owner']['password']]);
        throw new RuntimeException('A previously offered owner account must be disabled on a mixed deployment');
    } catch (Problem $e) {
        $assert(in_array($e->status, [401,403], true), 'The mixed deployment rejects the old showcase login');
    }
    try {
        $demo->auth->user();
        throw new RuntimeException('A previously issued session should be invalid on a mixed deployment');
    } catch (Problem $e) {
        $assert(in_array($e->status, [401,403], true), 'Showcase sessions honor a later change of deployment status');
    }
    $db->run("UPDATE cp_users SET phone='+79990000000' WHERE id=?", [Seeder::id('user-0-guard')]);
    $assert($defaults($demo, 'mobile') === [], 'Replacing the fixture phone does not publish a personal number');
} finally {
    unset($_SERVER['HTTP_AUTHORIZATION']);
    $db->pdo->rollBack();
}
$db->pdo->beginTransaction();
try {
    try {
        $auth->requestOtp(['register'=>true, 'name'=>'Проверка регистрации', 'phone'=>$phone]);
        throw new RuntimeException('Registration requires phone verification');
    } catch (Problem $e) {
        $assert($e->codeName === 'OTP_PROVIDER_UNAVAILABLE', 'Unavailable OTP provider is reported');
    }
    $assert(!$db->scalar('SELECT id FROM cp_users WHERE phone=?',[$phone]), 'No account before verification');
    $challenge = static function () use ($phone,$db,$config): string {
        $id = Support::uuid();
        $db->run("INSERT INTO cp_challenges(id,channel,code_hash,expires_at,payload) VALUES (?,'OTP',?,DATE_ADD(UTC_TIMESTAMP(), INTERVAL 5 MINUTE),?)", [
            $id, hash_hmac('sha256','317482',$config['key']), Support::json(['name'=>'Проверка регистрации','phone'=>$phone]),
        ]);
        return $id;
    };
    $first = $challenge();
    $second = $challenge();
    $bad = $auth->verifyOtp(['challenge_id'=>$first, 'code'=>'111111']);
    $assert(isset($bad['_error']) && !$db->scalar('SELECT id FROM cp_users WHERE phone=?',[$phone]), 'Incorrect OTP cannot create a guard');
    $login = $auth->verifyOtp(['challenge_id'=>$first, 'code'=>'317482']);
    $again = $auth->verifyOtp(['challenge_id'=>$second, 'code'=>'317482']);
    $assert($again['user']['id'] === $login['user']['id'] && !$login['user']['tenant_id'], 'One independent account per verified number');
    $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer '.$login['access_token'];
    $assert($kernel->dispatch('GET','/v1/me')['user']['role'] === 'guard', 'Independent guard can sign in');
    $assert(isset($kernel->dispatch('GET','/v1/market/vacancies',[],['limit'=>1])['items']), 'Vacancies are available before employment');
    $assert($kernel->dispatch('GET','/v1/mobile/snapshot')['assignments'] === [], 'Initial calendar is empty');
    try {
        $kernel->dispatch('GET','/v1/employees');
        throw new RuntimeException('An independent guard must not see tenant personnel');
    } catch (Problem $e) {
        $assert($e->status === 403,'Tenant resources require an active workplace');
    }
    $home = $db->one("SELECT * FROM cp_users WHERE email='guard@obereg.example'");
    $db->run("UPDATE cp_tenants SET status='SUSPENDED' WHERE id=?",[$home['tenant_id']]);
    $session = $auth->issue($home);
    $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer '.$session['access_token'];
    $user = $auth->user();
    $assert($user['tenant_id'] === null && $user['employee_id'] === null, 'Suspending one employer revokes access to its operating context');
    $assert(isset($kernel->dispatch('GET','/v1/market/vacancies',[],['limit'=>1])['items']), 'Guard identity survives a suspended employer');
} finally {
    unset($_SERVER['HTTP_AUTHORIZATION']);
    $db->pdo->rollBack();
}
echo "PASS independent guard registration, workplace isolation and marketplace access\n";
