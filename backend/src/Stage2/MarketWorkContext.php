<?php
declare(strict_types=1);
namespace Choppro\Stage2;

/** Verified work is identified by one operational assignment, even across employers. */
final class MarketWorkContext
{
    public function __construct(private Db $db) {}

    private const FROM_WORK = "
        FROM cp_assignments a
        JOIN cp_shifts s ON s.id=a.shift_id AND s.tenant_id=a.tenant_id
        JOIN cp_posts p ON p.id=s.post_id AND p.tenant_id=a.tenant_id
        JOIN cp_facilities f ON f.id=p.facility_id AND f.tenant_id=a.tenant_id
        JOIN cp_tenants t ON t.id=a.tenant_id
        LEFT JOIN cp_market_workers w ON w.tenant_id=a.tenant_id AND w.employee_id=a.employee_id
        LEFT JOIN cp_users g ON g.id=COALESCE(w.guard_user_id,(
            SELECT h.id FROM cp_users h WHERE h.tenant_id=a.tenant_id AND h.employee_id=a.employee_id
                AND h.role='guard' AND h.deleted_at IS NULL ORDER BY h.created_at,h.id LIMIT 1
        )) AND g.role='guard' AND g.deleted_at IS NULL
        LEFT JOIN cp_presence x ON x.assignment_id=a.id AND x.tenant_id=a.tenant_id ";

    private function scope(Access $access, bool $review): array
    {
        if ($access->user['role'] === 'guard') {
            $user = $access->user;
            return ['g.id=? AND (a.employee_id=? OR a.employee_id IN
                (SELECT worker.employee_id FROM cp_market_workers worker WHERE worker.guard_user_id=?))',
                [$user['id'],$user['employee_id'] ?? null,$user['id']], 'org'];
        }
        if (!in_array($access->user['role'], ['tenant_admin','operations'], true) || !$access->tenant()) {
            throw new Problem(403, 'FORBIDDEN', 'Требуется кабинет исполнителя или работодателя');
        }
        $access->need($review ? 'applications.update' : 'assignments.read');
        $where = 'a.tenant_id=?';
        $args = [$access->tenant()];
        $sites = $access->facilities();
        if ($sites !== null) {
            if (!$sites) return ['1=0', [], 'guard'];
            $where .= ' AND f.id IN ('.implode(',', array_fill(0, count($sites), '?')).')';
            array_push($args, ...$sites);
        }
        return [$where, $args, 'guard'];
    }

    public function eligible(Access $access, array $query, ?string $id = null): array
    {
        [$scope, $args, $kind] = $this->scope($access, true);
        [$limit, $offset] = $id === null ? MarketFields::page($query) : [1, 0];
        $where = " WHERE a.deleted_at IS NULL AND a.status IN ('ASSIGNED','CONFIRMED')
            AND s.published=1 AND s.deleted_at IS NULL AND s.status<>'CANCELLED'
            AND t.status='ACTIVE' AND t.deleted_at IS NULL
            AND g.id IS NOT NULL AND g.status='ACTIVE'
            AND x.status='COMPLETED' AND x.finished_at<=UTC_TIMESTAMP() AND ".$scope;
        if ($id !== null) {
            $where .= ' AND a.id=?';
            $args[] = $id;
        }
        $sql = 'SELECT a.id assignment_id,t.id tenant_id,t.name tenant_name,g.id guard_user_id,g.name guard_name,
            f.name facility_name,x.finished_at,r.id review_id '.self::FROM_WORK.
            ' LEFT JOIN cp_market_reviews r ON r.assignment_id=a.id AND r.kind=? '.$where;
        // Locking a known assignment serializes reviews submitted by different employer accounts.
        $tail = $id === null
            ? ' ORDER BY (r.id IS NULL) DESC,x.finished_at DESC,a.id LIMIT '.($limit+1).' OFFSET '.$offset
            : ' FOR UPDATE';
        $rows = $this->db->all($sql.$tail, [$kind, ...$args]);
        foreach ($rows as &$row) {
            $row['kind'] = $kind;
            $row['profile_id'] = $kind === 'org' ? $row['tenant_id'] : $row['guard_user_id'];
            $row['name'] = $kind === 'org' ? $row['tenant_name'] : $row['guard_name'];
        }
        return MarketFields::result($rows, $limit, $offset);
    }

    public function ticketAssignment(Access $access, string $id, bool $owner = false): array
    {
        if ($owner) {
            MarketFields::owner($access);
            $scope = '1=1';
            $args = [];
        } else {
            [$scope,$args] = $this->scope($access, false);
        }
        $row = $this->db->one('SELECT a.id assignment_id,t.id tenant_id,t.name tenant_name,
            f.name facility_name,p.name post_name,s.starts_at,s.ends_at,a.status,x.status presence_status,
            g.id guard_user_id,g.name guard_name '.self::FROM_WORK.'
            WHERE a.id=? AND a.deleted_at IS NULL AND '.$scope, [$id, ...$args]);
        if (!$row) throw new Problem(404, 'NOT_FOUND', 'Назначение не найдено');
        return $row;
    }
}
