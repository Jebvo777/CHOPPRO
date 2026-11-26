<?php
declare(strict_types=1);
namespace Choppro\Stage2;

final class MarketTrustDemo
{
    public function __construct(private Db $db) {}

    /** The installer must gate this on demo mode. Fixtures reuse completed work from Seeder::fill. */
    public function install(): void
    {
        if ($this->db->scalar("SELECT 1 FROM cp_data_migrations WHERE name='market-trust-demo-1'")) return;
        $this->db->transaction(function () {
            $slugs = ['obereg','garant','rubezh','forpost','vector'];
            foreach ($slugs as $index => $slug) {
                $tenant = Seeder::id('tenant-'.$index);
                $guard = Seeder::id('user-'.$index.'-guard');
                $employer = Seeder::id('user-'.$index.'-tenant_admin');
                $employee = Seeder::id('employee-'.$index.'-0');
                $demo = $this->db->one("SELECT t.id FROM cp_tenants t
                    JOIN cp_users g ON g.id=? AND g.tenant_id=t.id AND g.employee_id=? AND g.role='guard'
                        AND g.is_demo=1 AND g.email=? AND g.deleted_at IS NULL
                    JOIN cp_users e ON e.id=? AND e.tenant_id=t.id AND e.role='tenant_admin'
                        AND e.is_demo=1 AND e.email=? AND e.deleted_at IS NULL
                    WHERE t.id=? AND t.slug=? AND t.domain=? AND t.deleted_at IS NULL",
                    [$guard,$employee,'guard@'.$slug.'.example',$employer,'admin@'.$slug.'.example',$tenant,$slug,$slug.'.choppro.example']);
                if (!$demo) continue;
                foreach ([-7,-5,-3] as $position => $day) {
                    $shiftKey = 'shift-'.$index.'-0-'.$day.'-0';
                    $assignment = Seeder::id('a-'.$shiftKey);
                    $complete = $this->db->scalar("SELECT x.finished_at FROM cp_presence x
                        JOIN cp_assignments a ON a.id=x.assignment_id AND a.tenant_id=x.tenant_id
                        JOIN cp_shifts s ON s.id=a.shift_id AND s.tenant_id=a.tenant_id
                        WHERE x.status='COMPLETED' AND x.finished_at<=UTC_TIMESTAMP() AND a.id=? AND a.employee_id=?
                          AND a.tenant_id=? AND a.shift_id=? AND a.deleted_at IS NULL AND a.status='CONFIRMED'
                          AND s.published=1 AND s.deleted_at IS NULL AND s.status<>'CANCELLED'",
                        [$assignment,$employee,$tenant,Seeder::id($shiftKey)]);
                    if (!$complete) continue;
                    // Never back-date a sample review to a time before the shift was actually finished.
                    $when = (new \DateTimeImmutable('now',new \DateTimeZone('UTC')))->modify('-'.(2-$position).' months');
                    $created = max($when->format('Y-m-d H:i:s'), $complete);
                    $employeeNotes = [
                        'Пришёл вовремя, проверил журнал и принял пост у напарника.',
                        'Соблюдал порядок обхода, в конце смены передал заполненный журнал.',
                        'Спокойно работал с посетителями, передал информацию следующей смене.',
                    ];
                    $employerNotes = [
                        'На проходной меня встретил начальник смены и показал пост.',
                        'График согласовали заранее. На объекте было всё необходимое для работы.',
                        'Маршрут и контакты дежурного прислали до выхода. Оплата по договорённости.',
                    ];
                    foreach (['org','guard'] as $side => $kind) {
                        $score = (($index+$position+$side)%4 === 0) ? 4 : 5;
                        $this->db->run('INSERT INTO cp_market_reviews
                            (id,assignment_id,tenant_id,guard_user_id,kind,author_id,score,body,is_demo,created_at)
                            VALUES (?,?,?,?,?,?,?,?,1,?) ON DUPLICATE KEY UPDATE id=id',
                            [Seeder::id('market-review-'.$assignment.'-'.$kind),$assignment,$tenant,$guard,$kind,
                                $kind === 'org' ? $guard : $employer,$score,$kind === 'org' ? $employerNotes[$position] : $employeeNotes[$position],$created]);
                    }
                }
                if ($index === 0) {
                    $this->ticket('technical',$guard,$tenant,'Не вижу отметку о смене',
                        'Вчера закончил смену и отправил отметку. Подскажите, где посмотреть результат проверки?');
                    $this->ticket('legal',$employer,$tenant,'Вопрос по условиям смены',
                        'Как зафиксировать согласованное с исполнителем изменение времени окончания смены?');
                }
            }
            $this->db->run("INSERT INTO cp_data_migrations(name,applied_at) VALUES('market-trust-demo-1',UTC_TIMESTAMP())");
        });
    }

    private function ticket(string $category, string $user, string $tenant, string $subject, string $body): void
    {
        $id = Seeder::id('market-ticket-'.$category);
        $this->db->run('INSERT INTO cp_market_tickets(id,requester_id,tenant_id,category,subject,is_demo,created_at,updated_at)
            VALUES(?,?,?,?,?,1,UTC_TIMESTAMP(),UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE id=id',
            [$id,$user,$tenant,$category,$subject]);
        $this->db->run('INSERT INTO cp_market_ticket_messages(id,ticket_id,author_id,is_staff,body,created_at)
            VALUES(?,?,?,0,?,UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE id=id',
            [Seeder::id('market-ticket-msg-'.$category),$id,$user,$body]);
    }
}
