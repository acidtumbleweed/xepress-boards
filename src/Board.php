<?php

namespace Xepress\Plugins\Boards;

use Xepress\Plugin\Api;
use Xepress\Plugin\Store;

/**
 * The boards' data: categories and forums (nodes), topics, posts and members, and how they look to templates
 * (people with their rank and coloured name, dates, addresses). Everything it lists is already filtered by what the
 * signed-in person may see (Access).
 */
final class Board
{
    /** @var array<int, array>|null id => node */
    private ?array $nodes = null;
    /** @var array<int, array> user id => member row (with rank) */
    private array $members = [];

    public readonly Store $db;
    public readonly Ranks $ranks;

    public function __construct(public readonly Api $api, public readonly Access $access)
    {
        $this->db = $api->Database();
        $this->ranks = new Ranks($this->db);
    }

    public static function Now(): string
    {
        return gmdate('Y-m-d H:i:s');
    }

    // region Categories and forums

    /** @return array<int, array> every category and forum, in order (categories first by sort, then their forums) */
    public function Nodes(): array
    {
        if ($this->nodes !== null)
            return $this->nodes;
        $rows = $this->db->All('SELECT * FROM nodes ORDER BY sort, id');
        $nodes = [];
        foreach ($rows as $row)
            $nodes[(int)$row['id']] = $row + ['rules' => null];
        foreach ($nodes as $id => $node)
        {
            $own = $node['perms'] === null ? null : Access::Clean($node['perms'], null);
            $parent = $node['parent_id'] === null ? null : ($nodes[(int)$node['parent_id']] ?? null);
            $nodes[$id]['rules'] = $own ?? ($parent === null ? Access::Defaults() : Access::Clean($parent['perms'], null));
            $nodes[$id]['inherits'] = $node['parent_id'] !== null && $own === null;
        }
        return $this->nodes = $nodes;
    }

    public function Forget(): void
    {
        $this->nodes = null;
    }

    public function Node(int $id): ?array
    {
        return $this->Nodes()[$id] ?? null;
    }

    public function NodeBySlug(string $slug): ?array
    {
        foreach ($this->Nodes() as $node)
            if ($node['slug'] === $slug)
                return $node;
        return null;
    }

    /** @return array<int, array> categories (with their visible forums in 'forums'), for the index */
    public function Tree(?int $only = null): array
    {
        $tree = [];
        foreach ($this->Nodes() as $id => $node)
            if ($node['parent_id'] === null && ($only === null || $only === $id) && $this->access->Can($node['rules'], 'view'))
                $tree[$id] = $node + ['forums' => []];
        foreach ($this->Nodes() as $id => $node)
            if ($node['parent_id'] !== null && isset($tree[(int)$node['parent_id']]) && $this->access->Can($node['rules'], 'view'))
                $tree[(int)$node['parent_id']]['forums'][$id] = $node;
        return $tree;
    }

    /** @return int[] ids of every forum the signed-in person may see */
    public function VisibleForums(): array
    {
        $ids = [];
        foreach ($this->Tree() as $category)
            foreach ($category['forums'] as $id => $forum)
                $ids[] = $id;
        return $ids;
    }

    public function Category(array $forum): ?array
    {
        return $forum['parent_id'] === null ? null : $this->Node((int)$forum['parent_id']);
    }

    public function UniqueSlug(string $name, ?int $except = null): string
    {
        $base = trim((string)preg_replace('/[^a-z0-9]+/', '-', strtolower(self::Ascii($name))), '-') ?: 'forum';
        $base = substr($base, 0, 50);
        $slug = $base;
        for ($i = 2; $this->db->Value('SELECT 1 FROM nodes WHERE slug = ? AND id <> ?', [$slug, $except ?? 0]) !== null || in_array($slug, ['new', 'search', 'me'], true); $i++)
            $slug = "$base-$i";
        return $slug;
    }

    public static function Ascii(string $text): string
    {
        $ascii = function_exists('iconv') ? @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $text) : false;
        return $ascii === false ? $text : $ascii;
    }

    /** Numbers for a list of forums: topics, posts, and the latest post (visible ones only). */
    public function ForumStats(array $forumIds): array
    {
        if ($forumIds === [])
            return [];
        $in = implode(',', array_map('intval', $forumIds));
        $stats = [];
        foreach ($this->db->All("SELECT forum_id, COUNT(*) AS topics, SUM(replies) + COUNT(*) AS posts, MAX(last_post_at) AS last
            FROM topics WHERE hidden = 0 AND forum_id IN ($in) GROUP BY forum_id") as $row)
            $stats[(int)$row['forum_id']] = ['topics' => (int)$row['topics'], 'posts' => (int)$row['posts'], 'last' => null, 'lastAt' => (string)$row['last']];
        foreach ($stats as $forum => &$s)
        {
            $topic = $this->db->One('SELECT * FROM topics WHERE forum_id = ? AND hidden = 0 ORDER BY last_post_at DESC, id DESC LIMIT 1', [$forum]);
            if ($topic !== null)
                $s['last'] = $topic;
        }
        return $stats;
    }

    // endregion

    // region Topics and posts

    public function Topic(int $id): ?array
    {
        return $id > 0 ? $this->db->One('SELECT * FROM topics WHERE id = ?', [$id]) : null;
    }

    public function Post(int $id): ?array
    {
        return $id > 0 ? $this->db->One('SELECT * FROM posts WHERE id = ?', [$id]) : null;
    }

    /** Can the signed-in person see this topic (its forum, and hidden ones only for moderators)? */
    public function Sees(array $topic): bool
    {
        $forum = $this->Node((int)$topic['forum_id']);
        if ($forum === null || !$this->access->Can($forum['rules'], 'view'))
            return false;
        $category = $this->Category($forum);
        if ($category !== null && !$this->access->Can($category['rules'], 'view'))
            return false;
        return (int)$topic['hidden'] === 0 || $this->access->Can($forum['rules'], 'moderate');
    }

    public function Moderates(array $topicOrForum): bool
    {
        $forum = isset($topicOrForum['forum_id']) ? $this->Node((int)$topicOrForum['forum_id']) : $topicOrForum;
        return $forum !== null && $this->access->Can($forum['rules'], 'moderate');
    }

    /** Starts a topic with its first post; returns [topic id, post id]. */
    public function StartTopic(int $forumId, int $userId, string $title, string $body, string $replyMode, ?string $replyRoles): array
    {
        return $this->db->Transaction(function (Store $db) use ($forumId, $userId, $title, $body, $replyMode, $replyRoles) {
            $now = self::Now();
            $topic = $db->Insert('INSERT INTO topics (forum_id, user_id, title, slug, reply_mode, reply_roles, last_post_at, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
                [$forumId, $userId, $title, self::TitleSlug($title), $replyMode, $replyRoles, $now, $now]);
            $post = $db->Insert('INSERT INTO posts (topic_id, user_id, body, created_at) VALUES (?, ?, ?, ?)', [$topic, $userId, $body, $now]);
            $db->Run('UPDATE topics SET last_post_id = ? WHERE id = ?', [$post, $topic]);
            $this->Counted($db, $userId, 1, $now);
            $this->Attach($db, $userId, $post, $body);
            return [$topic, $post];
        });
    }

    public function Reply(array $topic, int $userId, string $body): int
    {
        return $this->db->Transaction(function (Store $db) use ($topic, $userId, $body) {
            $now = self::Now();
            $post = $db->Insert('INSERT INTO posts (topic_id, user_id, body, created_at) VALUES (?, ?, ?, ?)', [(int)$topic['id'], $userId, $body, $now]);
            $db->Run('UPDATE topics SET replies = replies + 1, last_post_id = ?, last_post_at = ? WHERE id = ?', [$post, $now, (int)$topic['id']]);
            $this->Counted($db, $userId, 1, $now);
            $this->Attach($db, $userId, $post, $body);
            return $post;
        });
    }

    public function Edit(array $post, string $body, int $by, ?string $title = null): void
    {
        $this->db->Transaction(function (Store $db) use ($post, $body, $by, $title) {
            $db->Run('UPDATE posts SET body = ?, edited_at = ?, edited_by = ? WHERE id = ?', [$body, self::Now(), $by, (int)$post['id']]);
            if ($title !== null)
                $db->Run('UPDATE topics SET title = ?, slug = ? WHERE id = ?', [$title, self::TitleSlug($title), (int)$post['topic_id']]);
            $this->Attach($db, (int)($post['user_id'] ?? $by), (int)$post['id'], $body);
        });
    }

    /** Removes a post (its pictures too); the first post takes its whole topic. Returns what's left: 'topic' or 'post'. */
    public function DeletePost(array $post): string
    {
        $topic = $this->Topic((int)$post['topic_id']);
        $first = $topic !== null && (int)$this->db->Value('SELECT MIN(id) FROM posts WHERE topic_id = ?', [(int)$topic['id']]) === (int)$post['id'];
        if ($first)
        {
            $this->DeleteTopic($topic);
            return 'topic';
        }
        $this->db->Transaction(function (Store $db) use ($post) {
            $db->Run('DELETE FROM posts WHERE id = ?', [(int)$post['id']]);
            $this->Recount($db, (int)$post['topic_id']);
            if ($post['user_id'] !== null)
                $db->Run('UPDATE members SET posts = MAX(0, posts - 1) WHERE user_id = ?', [(int)$post['user_id']]);
        });
        $this->RemoveImages('post_id = ?', [(int)$post['id']]);
        return 'post';
    }

    public function DeleteTopic(array $topic): void
    {
        $posts = $this->db->All('SELECT id, user_id FROM posts WHERE topic_id = ?', [(int)$topic['id']]);
        $this->db->Transaction(function (Store $db) use ($topic, $posts) {
            foreach ($posts as $post)
                if ($post['user_id'] !== null)
                    $db->Run('UPDATE members SET posts = MAX(0, posts - 1) WHERE user_id = ?', [(int)$post['user_id']]);
            $db->Run('DELETE FROM posts WHERE topic_id = ?', [(int)$topic['id']]);
            $db->Run('DELETE FROM topics WHERE id = ?', [(int)$topic['id']]);
            $db->Run('DELETE FROM reads WHERE topic_id = ?', [(int)$topic['id']]);
        });
        $ids = array_map(fn(array $p) => (int)$p['id'], $posts);
        if ($ids !== [])
            $this->RemoveImages('post_id IN (' . implode(',', $ids) . ')', []);
    }

    /** A topic's reply count and latest post, after a post went or came back. */
    public function Recount(Store $db, int $topicId): void
    {
        $last = $db->One('SELECT id, created_at FROM posts WHERE topic_id = ? AND hidden = 0 ORDER BY id DESC LIMIT 1', [$topicId])
            ?? $db->One('SELECT id, created_at FROM posts WHERE topic_id = ? ORDER BY id DESC LIMIT 1', [$topicId]);
        $count = (int)$db->Value('SELECT COUNT(*) FROM posts WHERE topic_id = ? AND hidden = 0', [$topicId]);
        $db->Run('UPDATE topics SET replies = ?, last_post_id = ?, last_post_at = COALESCE(?, last_post_at) WHERE id = ?',
            [max(0, $count - 1), $last['id'] ?? null, $last['created_at'] ?? null, $topicId]);
    }

    /** Which page of its topic a post is on. */
    public function PageOf(array $post, bool $moderator, int $perPage): int
    {
        $before = (int)$this->db->Value('SELECT COUNT(*) FROM posts WHERE topic_id = ? AND id < ?' . ($moderator ? '' : ' AND hidden = 0'), [(int)$post['topic_id'], (int)$post['id']]);
        return intdiv($before, max(1, $perPage)) + 1;
    }

    public static function TitleSlug(string $title): string
    {
        return substr(trim((string)preg_replace('/[^a-z0-9]+/', '-', strtolower(self::Ascii($title))), '-'), 0, 60);
    }

    // endregion

    // region Pictures in posts

    /** Pictures this person uploaded that a post now uses get tied to it (so they go with it). */
    private function Attach(Store $db, int $userId, int $postId, string $body): void
    {
        foreach ($db->All('SELECT name FROM images WHERE user_id = ? AND (post_id IS NULL OR post_id = ?)', [$userId, $postId]) as $image)
            if (str_contains($body, $this->api->ImageUrl($image['name'])) || str_contains($body, $image['name']))
                $db->Run('UPDATE images SET post_id = ? WHERE name = ?', [$postId, $image['name']]);
    }

    private function RemoveImages(string $where, array $params): void
    {
        foreach ($this->db->All("SELECT name FROM images WHERE $where", $params) as $image)
        {
            $this->api->RemoveImage($image['name']);
            $this->db->Run('DELETE FROM images WHERE name = ?', [$image['name']]);
        }
    }

    /** Pictures uploaded more than a day ago that no post uses: removed (now and then, on a post). */
    public function Tidy(): void
    {
        $this->RemoveImages('post_id IS NULL AND created_at < ?', [gmdate('Y-m-d H:i:s', time() - 86400)]);
        $this->db->Run('DELETE FROM reads WHERE read_at < ?', [gmdate('Y-m-d H:i:s', time() - 120 * 86400)]);
    }

    // endregion

    // region Members

    private function Counted(Store $db, int $userId, int $by, string $now): void
    {
        $db->Run('INSERT INTO members (user_id, posts, last_post_at) VALUES (?, 0, ?) ON CONFLICT(user_id) DO NOTHING', [$userId, $now]);
        $db->Run('UPDATE members SET posts = MAX(0, posts + ?), last_post_at = ? WHERE user_id = ?', [$by, $now, $userId]);
    }

    public function Member(int $userId): array
    {
        if (isset($this->members[$userId]))
            return $this->members[$userId];
        return $this->members[$userId] = $this->db->One('SELECT * FROM members WHERE user_id = ?', [$userId])
            ?? ['user_id' => $userId, 'posts' => 0, 'about' => '', 'signature' => '', 'private' => 0, 'rank_id' => null, 'last_seen' => null, 'read_all_at' => null, 'last_post_at' => null];
    }

    /** @param int[] $ids */
    public function LoadMembers(array $ids): void
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), fn(int $id) => $id > 0 && !isset($this->members[$id]))));
        if ($ids === [])
            return;
        foreach ($this->db->All('SELECT * FROM members WHERE user_id IN (' . implode(',', $ids) . ')') as $row)
            $this->members[(int)$row['user_id']] = $row;
    }

    public function SaveMember(int $userId, array $changes): void
    {
        $this->db->Run('INSERT INTO members (user_id) VALUES (?) ON CONFLICT(user_id) DO NOTHING', [$userId]);
        foreach ($changes as $column => $value)
            if (in_array($column, ['about', 'signature', 'private', 'rank_id', 'last_seen', 'read_all_at'], true))
                $this->db->Run("UPDATE members SET $column = ? WHERE user_id = ?", [$value, $userId]);
        unset($this->members[$userId]);
    }

    /** The signed-in person was here just now (for who's here). At most once a minute. */
    public function Seen(): void
    {
        $me = $this->api->User();
        if ($me === null)
            return;
        $member = $this->Member((int)$me['id']);
        if ($member['last_seen'] !== null && strtotime($member['last_seen'] . ' UTC') > time() - 60)
            return;
        $this->SaveMember((int)$me['id'], ['last_seen' => self::Now()]);
    }

    /** People here in the last $minutes: [visible people (shaped), how many chose to be private]. */
    public function Here(int $minutes): array
    {
        $rows = $this->db->All('SELECT user_id, private FROM members WHERE last_seen >= ? ORDER BY last_seen DESC LIMIT 200',
            [gmdate('Y-m-d H:i:s', time() - max(1, $minutes) * 60)]);
        $shown = array_map(fn(array $r) => (int)$r['user_id'], array_filter($rows, fn(array $r) => (int)$r['private'] === 0));
        $people = $this->People($shown);
        usort($people, fn(array $a, array $b) => strcasecmp($a['name'], $b['name']));
        return [array_values(array_filter($people, fn(array $p) => !$p['former'])), count($rows) - count($shown)];
    }

    /**
     * People as templates show them: name, url (their boards profile), avatar, initials, role, rank (name, colour,
     * badge), posts, joined; a deleted account is "A former member" (former = true).
     *
     * @param int[] $ids
     * @return array<int, array> id => person
     */
    public function People(array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
        $profiles = $this->api->Users($ids);
        $this->LoadMembers($ids);
        $people = [];
        foreach ($ids as $id)
            $people[$id] = $this->Person($profiles[$id] ?? null, $id);
        return $people;
    }

    public function Person(?array $profile, int $id = 0): array
    {
        if ($profile === null)
            return ['id' => 0, 'name' => 'A former member', 'slug' => '', 'url' => '', 'avatar' => '', 'initials' => '?', 'role' => '',
                'staff' => false, 'rank' => '', 'color' => '', 'badge' => '', 'style' => '', 'posts' => 0, 'joined' => '', 'former' => true];
        $member = $this->Member((int)$profile['id']);
        $rank = $this->ranks->For((int)$member['posts'], $member['rank_id'] === null ? null : (int)$member['rank_id']);
        return [
            'id' => (int)$profile['id'], 'name' => $profile['name'], 'slug' => $profile['slug'],
            'url' => $profile['slug'] === '' ? '' : $this->api->Link('/u/' . rawurlencode($profile['slug'])),
            'avatar' => (string)($profile['avatar'] ?? ''), 'initials' => $profile['initials'], 'role' => $profile['staff'] ? $profile['roleLabel'] : '',
            'staff' => $profile['staff'], 'rank' => $rank['name'] ?? '', 'color' => $rank['color'] ?? '', 'badge' => $rank['badge'] ?? '',
            'style' => ($rank['color'] ?? '') === '' ? '' : "color: {$rank['color']}",
            'posts' => (int)$member['posts'], 'joined' => self::Date((string)($profile['joined'] ?? '')), 'former' => false,
        ];
    }

    // endregion

    // region Reading: "new" markers

    /** When the signed-in person last read each of these topics (or marked everything read): topic id => time. */
    public function ReadTimes(array $topicIds): array
    {
        $me = $this->api->User();
        if ($me === null || $topicIds === [])
            return [];
        $all = (string)($this->Member((int)$me['id'])['read_all_at'] ?? '');
        $times = array_fill_keys(array_map('intval', $topicIds), $all);
        foreach ($this->db->All('SELECT topic_id, read_at FROM reads WHERE user_id = ? AND topic_id IN (' . implode(',', array_map('intval', $topicIds)) . ')', [(int)$me['id']]) as $row)
            $times[(int)$row['topic_id']] = max($all, (string)$row['read_at']);
        return $times;
    }

    public function MarkRead(int $topicId): void
    {
        $me = $this->api->User();
        if ($me !== null)
            $this->db->Run('INSERT INTO reads (user_id, topic_id, read_at) VALUES (?, ?, ?) ON CONFLICT(user_id, topic_id) DO UPDATE SET read_at = excluded.read_at',
                [(int)$me['id'], $topicId, self::Now()]);
    }

    // endregion

    // region Presenting

    /** "4 Dec 2026, 17:40" (UTC; the browser shows it in local time, see boards.js), with ISO for <time datetime>. */
    public static function Date(string $utc): string
    {
        $time = $utc === '' ? false : strtotime($utc . ' UTC');
        return $time === false ? '' : gmdate('j M Y, H:i', $time);
    }

    public static function Iso(string $utc): string
    {
        $time = $utc === '' ? false : strtotime($utc . ' UTC');
        return $time === false ? '' : gmdate('Y-m-d\TH:i:s\Z', $time);
    }

    public function TopicUrl(array $topic, int $page = 1): string
    {
        return $this->api->Link('/t/' . (int)$topic['id'] . ($topic['slug'] !== '' ? '-' . $topic['slug'] : '')) . ($page > 1 ? "?page=$page" : '');
    }

    public function PostUrl(int $postId): string
    {
        return $this->api->Link("/post/$postId");
    }

    public function ForumUrl(array $forum): string
    {
        return $this->api->Link('/f/' . rawurlencode($forum['slug']));
    }

    /** A short plain-text taste of a post (for lists, links and reports). */
    public static function Excerpt(string $body, int $length = 140): string
    {
        $text = trim((string)preg_replace('/\s+/', ' ', preg_replace(['/!\[[^\]]*\]\([^)]*\)/', '/\[([^\]]*)\]\([^)]*\)/', '/[*_`>#~|]+/'], ['', '$1', ''], $body)));
        return mb_strlen($text) > $length ? rtrim(mb_substr($text, 0, $length - 1)) . '…' : $text;
    }

    // endregion
}
