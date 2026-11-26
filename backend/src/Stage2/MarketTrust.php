<?php
declare(strict_types=1);
namespace Choppro\Stage2;

final class MarketTrust
{
    public function __construct(private Db $db) {}

    public function readPublic(string $path, array $query): array
    {
        if ($path === '/v1/public/market/rankings') return $this->rankings($query);
        if (preg_match('~^/v1/public/market/profiles/(org|guard)/([a-f0-9-]{36})$~D', $path, $parts)) {
            return $this->db->transaction(fn() => $this->profile($parts[1], $parts[2], $query));
        }
        throw new Problem(404, 'NOT_FOUND', 'Раздел рейтинга не найден');
    }

    public function dispatch(Access $access, string $method, string $path, array $input, array $query): array
    {
        if ($path === '/v1/market/reviews/eligible' && $method === 'GET') {
            return (new MarketWorkContext($this->db))->eligible($access, $query);
        }
        if ($path === '/v1/market/reviews' && $method === 'POST') return $this->publish($access, $input);
        if ($path === '/v1/market/reviews/moderation' && $method === 'GET') return $this->moderation($access,$query);
        if ($method === 'POST' && preg_match('~^/v1/market/reviews/([a-f0-9-]{36})/moderate$~D',$path,$m)) {
            return $this->moderate($access, $m[1], $input);
        }
        throw new Problem(404, 'NOT_FOUND', 'Раздел отзывов не найден');
    }

    private function publish(Access $access, array $input): array
    {
        $assignment = MarketFields::text($input['assignment_id'] ?? null, 36, 36, 'Назначение');
        $score = MarketFields::integer($input['score'] ?? null, 1, 5);
        $text = MarketFields::text($input['text'] ?? null, 1, 2000, 'Текст отзыва');
        return $this->db->transaction(function () use ($access,$assignment,$score,$text) {
            $eligible = (new MarketWorkContext($this->db))->eligible($access, [], $assignment);
            $work = $eligible['items'][0] ?? null;
            if (!$work) throw new Problem(404, 'NOT_FOUND', 'Оценить можно свою смену после подтверждённого завершения');
            if ($work['review_id'] !== null) {
                $review = $this->db->one('SELECT id,author_id,score,body FROM cp_market_reviews WHERE id=? FOR UPDATE', [$work['review_id']]);
                if ($review['author_id'] === $access->user['id'] && (int)$review['score'] === $score && $review['body'] === $text) {
                    return ['id'=>$review['id']];
                }
                throw new Problem(409, 'REVIEW_EXISTS', 'Отзыв об этой смене уже отправлен');
            }
            $id = Support::uuid();
            $this->db->run('INSERT INTO cp_market_reviews
                (id,assignment_id,tenant_id,guard_user_id,kind,author_id,score,body,created_at)
                VALUES (?,?,?,?,?,?,?,?,UTC_TIMESTAMP())',
                [$id,$assignment,$work['tenant_id'],$work['guard_user_id'],$work['kind'],$access->user['id'],$score,$text]);
            (new Access($this->db,$access->user,$work['tenant_id']))->audit(
                'market.review.created','market_reviews',$id,['kind'=>$work['kind']]);
            return ['id'=>$id];
        });
    }

    private function rankings(array $query): array
    {
        $kind = MarketFields::choice($query['kind'] ?? 'org', ['org','guard']);
        $period = MarketFields::choice($query['period'] ?? 'month', ['month','quarter','year']);
        $months = ['month'=>1,'quarter'=>3,'year'=>12][$period];
        [$limit,$offset] = MarketFields::page($query);
        $table = $kind === 'org' ? 'cp_tenants' : 'cp_users';
        $subject = $kind === 'org' ? 'r.tenant_id' : 'r.guard_user_id';
        $extra = $kind === 'guard' ? " AND p.role='guard'" : '';
        $rows = $this->db->all("SELECT p.id,p.name,AVG(r.score) score,COUNT(*) total,MAX(r.is_demo) has_demo
            FROM cp_market_reviews r JOIN $table p ON p.id=$subject
            WHERE r.kind=? AND r.status='published' AND p.status='ACTIVE' AND p.deleted_at IS NULL $extra
              AND r.created_at BETWEEN DATE_SUB(UTC_TIMESTAMP(),INTERVAL $months MONTH) AND UTC_TIMESTAMP()
            GROUP BY p.id,p.name ORDER BY AVG(r.score) DESC,COUNT(*) DESC,p.id
            LIMIT ".($limit+1).' OFFSET '.$offset, [$kind]);
        foreach ($rows as $i => &$row) {
            $row = ['id'=>$row['id'],'name'=>$kind === 'org' ? $row['name'] : MarketFields::guardName($row['name']),
                'score'=>round((float)$row['score'],2),'count'=>(int)$row['total'],'rank'=>$offset+$i+1,'has_demo'=>(bool)$row['has_demo']];
        }
        return ['kind'=>$kind,'period'=>$period,'months'=>$months] + MarketFields::result($rows,$limit,$offset);
    }

    private function profile(string $kind, string $id, array $query): array
    {
        $months = MarketFields::integer($query['months'] ?? 3, 2, 3);
        [$limit,$offset] = MarketFields::page($query, 25);
        $isOrg = $kind === 'org';
        $subject = $isOrg ? 'r.tenant_id' : 'r.guard_user_id';
        $sql = $isOrg ? "SELECT name FROM cp_tenants WHERE id=?" : "SELECT name FROM cp_users WHERE role='guard' AND id=?";
        $person = $this->db->one($sql." AND status='ACTIVE' AND deleted_at IS NULL", [$id]);
        if (!$person) throw new Problem(404, 'NOT_FOUND', 'Профиль не найден');

        $base = ' FROM cp_market_reviews r WHERE r.kind=? AND '.$subject."=? AND r.status='published' AND r.created_at<=UTC_TIMESTAMP() ";
        $args = [$kind,$id];
        $summary = $this->db->one('SELECT AVG(r.score) score,COUNT(*) total'.$base, $args);
        $start = (new \DateTimeImmutable('first day of this month 00:00:00',new \DateTimeZone('UTC')))->modify('-'.($months-1).' months');
        $buckets = [];
        for ($i=0; $i<$months; $i++) {
            $month = $start->modify('+'.$i.' months')->format('Y-m');
            $buckets[$month] = ['month'=>$month,'score'=>null,'count'=>0,'positive'=>0,'negative'=>0];
        }
        $binned = $this->db->all("SELECT DATE_FORMAT(r.created_at,'%Y-%m') month,AVG(r.score) score,
            COUNT(*) total,SUM(r.score>=4) positive,SUM(r.score<=2) negative ".$base."
            AND r.created_at>=? GROUP BY DATE_FORMAT(r.created_at,'%Y-%m')", [...$args,$start->format('Y-m-d H:i:s')]);
        foreach ($binned as $row) {
            $buckets[$row['month']] = ['month'=>$row['month'],'score'=>round((float)$row['score'],2),
                'count'=>(int)$row['total'],'positive'=>(int)$row['positive'],'negative'=>(int)$row['negative']];
        }
        $authorJoin = $isOrg ? 'JOIN cp_users author ON author.id=r.guard_user_id' : 'JOIN cp_tenants author ON author.id=r.tenant_id';
        $rows = $this->db->all("SELECT r.id,r.score,r.body text,r.created_at,r.is_demo,author.name author_name
            FROM cp_market_reviews r $authorJoin WHERE r.kind=? AND $subject=? AND r.status='published' AND r.created_at<=UTC_TIMESTAMP()
            ORDER BY r.created_at DESC,r.id LIMIT ".($limit+1).' OFFSET '.$offset, $args);
        foreach ($rows as &$row) {
            $row['is_demo'] = (bool)$row['is_demo'];
            $row['score'] = (int)$row['score'];
            if ($isOrg) $row['author_name'] = MarketFields::guardName($row['author_name']);
        }
        $page = MarketFields::result($rows,$limit,$offset);
        return ['id'=>$id,'kind'=>$kind,'name'=>$isOrg ? $person['name'] : MarketFields::guardName($person['name']),
            'score'=>$summary['total'] ? round((float)$summary['score'],2) : null,'count'=>(int)$summary['total'],
            'reviews'=>$page['items'],'next_offset'=>$page['next_offset'],'series'=>array_values($buckets),'timezone'=>'UTC'];
    }

    private function moderation(Access $access, array $query): array
    {
        MarketFields::owner($access);
        [$limit,$offset] = MarketFields::page($query);
        $args = [];
        $where = '1=1';
        if (!empty($query['status'])) {
            $where .= ' AND r.status=?';
            $args[] = MarketFields::choice($query['status'], ['published','hidden']);
        }
        if (isset($query['q']) && $query['q'] !== '') {
            $term = '%'.MarketFields::text($query['q'],1,100,'Поиск').'%';
            $where .= ' AND (r.body LIKE ? OR t.name LIKE ? OR g.name LIKE ?)';
            array_push($args,$term,$term,$term);
        }
        $rows = $this->db->all("SELECT r.id,r.kind,r.status,r.body text,r.score,r.created_at,r.is_demo,
            r.moderation_reason reason,IF(r.kind='org',g.name,t.name) author_name,
            IF(r.kind='org',t.name,g.name) profile_name,IF(r.kind='org',t.id,g.id) profile_id
            FROM cp_market_reviews r JOIN cp_tenants t ON t.id=r.tenant_id JOIN cp_users g ON g.id=r.guard_user_id
            WHERE $where ORDER BY r.created_at DESC,r.id LIMIT ".($limit+1).' OFFSET '.$offset, $args);
        return MarketFields::result($rows,$limit,$offset);
    }

    private function moderate(Access $access, string $id, array $input): array
    {
        MarketFields::owner($access);
        $status = MarketFields::choice($input['status'] ?? null, ['published','hidden']);
        $reason = MarketFields::text($input['reason'] ?? null, 1, 500, 'Основание решения');
        return $this->db->transaction(function () use ($access,$id,$status,$reason) {
            $review = $this->db->one('SELECT status,moderation_reason FROM cp_market_reviews WHERE id=? FOR UPDATE', [$id]);
            if (!$review) throw new Problem(404, 'NOT_FOUND', 'Отзыв не найден');
            if ($review['status'] !== $status || $review['moderation_reason'] !== $reason) {
                $this->db->run('UPDATE cp_market_reviews SET status=?,moderation_reason=?,moderated_by=?,moderated_at=UTC_TIMESTAMP() WHERE id=?',
                    [$status,$reason,$access->user['id'],$id]);
                $actor = array_replace($access->user, ['tenant_id'=>null]);
                (new Access($this->db,$actor))->audit('market.review.moderated','market_reviews',$id,['before'=>$review['status'],'after'=>$status]);
            }
            return ['id'=>$id,'status'=>$status];
        });
    }
}
