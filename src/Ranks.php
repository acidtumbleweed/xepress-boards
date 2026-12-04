<?php

namespace Xepress\Plugins\Boards;

use Xepress\Plugin\Store;

/**
 * Ranks: what people are called on the boards and the colour of their name. They give no permissions (roles do
 * that); they let people stand out. A rank is given by hand (min_posts NULL) or earned at a number of posts; one is
 * the default (everyone else). Someone's rank: the one given to them, else the highest they've earned, else the
 * default.
 */
final class Ranks
{
    /** @var array<int, array>|null */
    private ?array $all = null;

    public function __construct(private readonly Store $db) {}

    /** @return array<int, array> id => rank, in their order */
    public function All(): array
    {
        return $this->all ??= array_column(array_map(fn(array $r) => self::Shape($r),
            $this->db->All('SELECT * FROM ranks ORDER BY sort, id')), null, 'id');
    }

    public function Forget(): void
    {
        $this->all = null;
    }

    /** The rank of someone with these posts and (maybe) a rank given to them. */
    public function For(int $posts, ?int $given): ?array
    {
        $all = $this->All();
        if ($given !== null && isset($all[$given]))
            return $all[$given];
        $best = null;
        foreach ($all as $rank)
            if ($rank['minPosts'] !== null && $posts >= $rank['minPosts'] && ($best === null || $rank['minPosts'] > $best['minPosts']))
                $best = $rank;
        if ($best !== null)
            return $best;
        foreach ($all as $rank)
            if ($rank['default'])
                return $rank;
        return null;
    }

    public static function Shape(array $row): array
    {
        return [
            'id' => (int)$row['id'], 'name' => (string)$row['name'], 'color' => self::Color((string)$row['color']), 'badge' => (string)$row['badge'],
            'minPosts' => $row['min_posts'] === null ? null : (int)$row['min_posts'], 'default' => (bool)$row['is_default'], 'sort' => (int)$row['sort'],
        ];
    }

    /** A #rrggbb colour, or '' (the theme's own). */
    public static function Color(string $color): string
    {
        $color = strtolower(trim($color));
        return preg_match('/^#[0-9a-f]{6}$/', $color) ? $color : '';
    }

    /** Saves a rank (new when $id is null); returns its id. */
    public function Save(?int $id, string $name, string $color, string $badge, ?int $minPosts, bool $default): int
    {
        $values = [mb_substr(trim($name), 0, 40), self::Color($color), mb_substr(trim($badge), 0, 4), $minPosts === null ? null : max(0, $minPosts), $default ? 1 : 0];
        if ($default)
            $this->db->Run('UPDATE ranks SET is_default = 0');
        if ($id === null)
            $id = $this->db->Insert('INSERT INTO ranks (name, color, badge, min_posts, is_default, sort) VALUES (?, ?, ?, ?, ?, ?)',
                [...$values, (int)$this->db->Value('SELECT COALESCE(MAX(sort), 0) + 1 FROM ranks')]);
        else
            $this->db->Run('UPDATE ranks SET name = ?, color = ?, badge = ?, min_posts = ?, is_default = ? WHERE id = ?', [...$values, $id]);
        $this->Forget();
        return $id;
    }

    public function Delete(int $id): void
    {
        $this->db->Run('DELETE FROM ranks WHERE id = ?', [$id]);
        $this->db->Run('UPDATE members SET rank_id = NULL WHERE rank_id = ?', [$id]);
        $this->Forget();
    }

    public function Move(int $id, int $by): void
    {
        $ids = array_keys($this->All());
        $at = array_search($id, $ids, true);
        if ($at === false || !isset($ids[$at + $by]))
            return;
        [$ids[$at], $ids[$at + $by]] = [$ids[$at + $by], $ids[$at]];
        foreach ($ids as $i => $rank)
            $this->db->Run('UPDATE ranks SET sort = ? WHERE id = ?', [$i, $rank]);
        $this->Forget();
    }
}
