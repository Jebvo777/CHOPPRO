<?php
declare(strict_types=1);
namespace Choppro\Stage2;

final class DemoLogin
{
    private const FIXTURES = [
        'owner' => ['platform_admin', 'platform@choppro.example', 'Владелец платформы'],
        'employer' => ['tenant_admin', 'admin@obereg.example', 'Работодатель'],
        'hr' => ['hr', 'hr@obereg.example', 'Кадровик'],
        'operations' => ['operations', 'operations@obereg.example', 'Операционный менеджер'],
        'manager' => ['object_manager', 'manager@obereg.example', 'Начальник объекта'],
        'guard' => ['guard', 'guard@obereg.example', 'Охранник'],
    ];
    private const SPACES = [
        'platform' => ['owner'], 'client' => ['employer'], 'mobile' => ['guard', 'employer'],
        'admin' => ['employer', 'hr', 'operations', 'manager'],
    ];

    public function __construct(private Db $db, private array $config) {}

    public static function roleOf(string $id): ?string
    {
        static $rolesById;
        if ($rolesById === null) {
            $rolesById = [];
            foreach (array_keys(self::FIXTURES) as $key) {
                if ($key !== 'guard') $rolesById[Seeder::id('showcase-login-'.$key)] = $key;
            }
        }
        return $rolesById[strtolower($id)] ?? null;
    }

    private function demoInstallation(): bool
    {
        if (!filter_var($this->config['demo'] ?? false, FILTER_VALIDATE_BOOLEAN)
            || !filter_var($this->config['demo_login_prefill'] ?? false, FILTER_VALIDATE_BOOLEAN)) return false;
        $tenants = [];
        for ($i=0; $i<5; $i++) $tenants[] = Seeder::id('tenant-'.$i);
        return (bool)$this->db->scalar('SELECT 1 FROM cp_installation WHERE id=1 AND seed_version>=1
            AND NOT EXISTS (SELECT 1 FROM cp_tenants WHERE id NOT IN (?,?,?,?,?))', $tenants);
    }

    private function showcaseEnabled(): bool
    {
        $key = $this->config['key'] ?? null;
        return is_string($key) && strlen($key) >= 32 && !$this->db->scalar('SELECT 1 FROM cp_users WHERE is_demo=0 LIMIT 1');
    }

    private function fixture(string $key): ?array
    {
        [$role, $email] = self::FIXTURES[$key];
        $owner = $key === 'owner';
        return $this->db->one("SELECT u.tenant_id, u.phone, u.scopes FROM cp_users u
            LEFT JOIN cp_tenants t ON t.id=u.tenant_id
            WHERE u.id=? AND BINARY u.role=? AND BINARY u.email=? AND u.tenant_id <=> ?
              AND u.is_demo=1 AND u.status='ACTIVE' AND u.deleted_at IS NULL
              AND (u.tenant_id IS NULL OR (t.status='ACTIVE' AND t.deleted_at IS NULL))",
            [Seeder::id($owner ? 'platform' : 'user-0-'.$role), $role, $email, $owner ? null : Seeder::id('tenant-0')]);
    }

    private function matches(array $user, string $key, array $fixture): bool
    {
        return $user['id'] === Seeder::id('showcase-login-'.$key) && $user['role'] === self::FIXTURES[$key][0]
            && $user['email'] === $key.'@showcase.choppro.example' && (int)$user['is_demo'] === 1
            && $user['status'] === 'ACTIVE' && $user['deleted_at'] === null && $user['tenant_id'] === $fixture['tenant_id']
            && $user['phone'] === null && $user['customer_id'] === null && $user['employee_id'] === null
            && Support::decode($user['scopes']) === Support::decode($fixture['scopes'])
            && (!in_array($key, ['owner', 'employer'], true) || ((int)$user['mfa_enabled'] === 1 && !empty($user['mfa_secret'])));
    }

    public function allowsUser(array $user): bool
    {
        $key = self::roleOf($user['id']);
        if ($key === null) return true;
        if (!$this->demoInstallation() || !$this->showcaseEnabled()) return false;
        $fixture = $this->fixture($key);
        return $fixture !== null && $this->matches($user, $key, $fixture);
    }

    public function accounts(string $space): array
    {
        $roles = self::SPACES[$space] ?? [];
        if (!$roles || !$this->demoInstallation()) return [];
        $accounts = [];
        $allowShowcase = $this->showcaseEnabled();
        foreach ($roles as $key) {
            if ($key !== 'guard' && !$allowShowcase) continue;
            $fixture = $this->fixture($key);
            if (!$fixture) continue;
            if ($key === 'guard') {
                if ($fixture['phone'] === '+79000000007') $accounts[$key] = ['phone' => $fixture['phone']];
            } else {
                $account = $this->showcaseAccount($key, $fixture);
                if ($account !== null) $accounts[$key] = $account;
            }
        }
        return $accounts;
    }

    private function showcaseAccount(string $key, array $fixture): ?array
    {
        $id = Seeder::id('showcase-login-'.$key);
        $email = $key.'@showcase.choppro.example';
        $password = hash_hmac('sha256', 'choppro:showcase-password:v1:'.$key, $this->config['key']);
        $user = $this->db->one('SELECT * FROM cp_users WHERE id=?', [$id]);
        if (!$user) {
            [$role, , $label] = self::FIXTURES[$key];
            $mfa = in_array($key, ['owner', 'employer'], true);
            try {
                $this->db->run("INSERT INTO cp_users
                    (id, tenant_id, email, name, role, scopes, is_demo, status, password_hash, mfa_enabled, mfa_secret, created_at, updated_at)
                    VALUES (?, ?, ?, ?, ?, ?, 1, 'ACTIVE', ?, ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP())",
                    [$id, $fixture['tenant_id'], $email, $label.' · демо', $role, $fixture['scopes'],
                     password_hash($password, PASSWORD_ARGON2ID), (int)$mfa, $mfa ? Support::encrypt(Totp::secret(), $this->config['key']) : null]);
            } catch (\PDOException $error) {
                // Concurrent creation or a previously occupied reserved email. Never update the conflicting row.
                if ((int)($error->errorInfo[1] ?? 0) !== 1062) throw $error;
            }
            $user = $this->db->one('SELECT * FROM cp_users WHERE id=?', [$id]);
        }
        if (!$user || !$this->matches($user, $key, $fixture) || !password_verify($password, (string)$user['password_hash'])) return null;
        return ['email' => $email, 'password' => $password];
    }
}
