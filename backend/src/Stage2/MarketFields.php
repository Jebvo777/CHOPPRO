<?php
declare(strict_types=1);
namespace Choppro\Stage2;

final class MarketFields
{
    public static function text(mixed $value, int $min, int $max, string $label): string
    {
        $value = is_string($value) ? trim($value) : '';
        $length = mb_strlen($value);
        if ($length < $min || $length > $max) {
            throw new Problem(422, 'MARKET_INPUT', $label.' — от '.$min.' до '.$max.' символов');
        }
        return $value;
    }

    public static function choice(mixed $value, array $values): string
    {
        if (!in_array($value, $values, true)) {
            throw new Problem(422, 'MARKET_INPUT', 'Выберите допустимое значение');
        }
        return $value;
    }

    public static function integer(mixed $value, int $min, int $max): int
    {
        if ((!is_int($value) && !is_string($value)) || !preg_match('/^\d{1,10}$/D', (string)$value)
            || (int)$value < $min || (int)$value > $max) {
            throw new Problem(422, 'MARKET_INPUT', 'Укажите целое число от '.$min.' до '.$max);
        }
        return (int)$value;
    }

    public static function page(array $query, int $default = 40): array
    {
        return [
            self::integer($query['limit'] ?? $default, 1, 100),
            self::integer($query['offset'] ?? 0, 0, 2147483647),
        ];
    }

    public static function result(array $rows, int $limit, int $offset): array
    {
        $next = count($rows) > $limit ? $offset + $limit : null;
        return ['items'=>array_slice($rows, 0, $limit), 'next_offset'=>$next];
    }

    public static function key(array $input): ?string
    {
        if (!isset($input['request_key'])) return null;
        $value = $input['request_key'];
        if (!is_string($value) || !preg_match('/^[a-zA-Z0-9_-]{1,64}$/D', $value)) {
            throw new Problem(422, 'MARKET_INPUT', 'Некорректный ключ запроса');
        }
        return $value;
    }

    public static function owner(Access $access): void
    {
        if ($access->user['role'] !== 'platform_admin') {
            throw new Problem(403, 'FORBIDDEN', 'Раздел доступен владельцу платформы');
        }
    }

    public static function guardName(string $name): string
    {
        // Only the given name and one initial appear on the public marketplace.
        $parts = preg_split('/\s+/u', trim($name));
        if (!preg_match('/^\p{L}[\p{L}\p{M}-]{0,39}$/uD', $parts[0] ?? '')) return 'Исполнитель';
        $initial = preg_match('/^\p{L}/u', $parts[1] ?? '', $match) ? ' '.$match[0].'.' : '';
        return $parts[0].$initial;
    }
}
