<?php
declare(strict_types=1);

require dirname(__DIR__).'/src/Core/Autoloader.php';
use Choppro\Stage2\{Auth, Config, Db, Kernel, Problem, Support};

$config = Config::load();
$db = new Db($config);
$config['otp'] = ['url' => '', 'token' => ''];
$auth = new Auth($db, $config);
$kernel = new Kernel($db, $config);
$phone = '+7999'.random_int(1000000, 9999999);
$assert = static function (bool $ok, string $message): void {
    if (!$ok) throw new RuntimeException($message);
};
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
