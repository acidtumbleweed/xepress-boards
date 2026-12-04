<?php

namespace Xepress\Plugins\Boards;

use Xepress\Http\Request;
use Xepress\Plugin\Api;
use Xepress\Plugin\Plugin;

/**
 * Boards: a community forum in the style of phpBB. Categories hold forums, forums hold topics, topics hold posts.
 * Who may see, start topics, reply and moderate is a minimum role per category or forum (the site's own roles, so
 * an owner's custom roles fit in by rank); topic authors choose who may reply to their topic. Ranks (Member,
 * Regular, Veteran …) colour names and are earned by posts or given by hand. Posts and profiles can be reported
 * (Admin → Reports). Who's here sits at the bottom of every page, without people who chose to be private.
 *
 * Owners reach it at an address they choose (setting "address", /forum by default), embed it in articles, pages and
 * theme regions (components boards, latest, topic, whos-here), and link to forums and topics from the editor.
 */
final class Boards implements Plugin
{
    private ?Board $board = null;
    private ?Site $site = null;
    /** Why the chosen address didn't take ('' = it did), for the admin. */
    private string $problem = '';

    public function Register(Api $api): void
    {
        $api->Settings([
            ['key' => 'address', 'label' => 'Address', 'type' => 'text', 'default' => 'forum',
                'help' => 'Where the forums live on your site: /forum, /community, /boards … Lower-case letters, digits and dashes. Empty = only /p/boards.'],
            ['key' => 'title', 'label' => 'Title', 'type' => 'text', 'default' => 'Forums'],
            ['key' => 'description', 'label' => 'Description', 'type' => 'text', 'default' => 'Talk with the community.'],
            ['key' => 'images', 'label' => 'Pictures in posts', 'type' => 'select', 'default' => 'all', 'options' => [
                'all' => 'Uploaded pictures and pictures from other sites',
                'local' => 'Only pictures uploaded here (links to others stay links)',
                'none' => 'No pictures (they become links)',
            ]],
            ['key' => 'uploads', 'label' => 'Members can upload pictures', 'type' => 'toggle', 'default' => true,
                'help' => 'They count towards the site\'s storage limit and are made smaller (at most 1600 pixels wide, WebP).'],
            ['key' => 'upload_mb', 'label' => 'Largest picture (MB)', 'type' => 'number', 'default' => 5, 'min' => 1, 'max' => 20, 'step' => 1],
            ['key' => 'topics_per_page', 'label' => 'Topics per page', 'type' => 'number', 'default' => 25, 'min' => 5, 'max' => 100, 'step' => 5],
            ['key' => 'posts_per_page', 'label' => 'Posts per page', 'type' => 'number', 'default' => 20, 'min' => 5, 'max' => 100, 'step' => 5],
            ['key' => 'flood_seconds', 'label' => 'Seconds between posts', 'type' => 'number', 'default' => 15, 'min' => 0, 'max' => 600, 'step' => 5,
                'help' => 'How long people wait before posting again (moderators don\'t). 0 = no wait.'],
            ['key' => 'show_here', 'label' => 'Show who\'s here at the bottom', 'type' => 'toggle', 'default' => true,
                'help' => 'Members who set their forum profile to private are counted but not named.'],
            ['key' => 'here_minutes', 'label' => 'Who\'s here: the last … minutes', 'type' => 'number', 'default' => 15, 'min' => 1, 'max' => 120, 'step' => 1],
        ]);

        $address = trim((string)$api->Setting('address'));
        $this->problem = $address === '' ? '' : (string)$api->Address($address);

        $this->Routes($api);
        $this->Components($api);
        $this->Reports($api);
        $this->Admin($api);

        $api->On('user.deleted', function (int $userId) use ($api) {
            $db = $this->Board($api)->db;
            $db->Transaction(function ($db) use ($userId) {
                $db->Run('UPDATE posts SET user_id = NULL WHERE user_id = ?', [$userId]);
                $db->Run('UPDATE topics SET user_id = NULL WHERE user_id = ?', [$userId]);
                $db->Run('DELETE FROM members WHERE user_id = ?', [$userId]);
                $db->Run('DELETE FROM reads WHERE user_id = ?', [$userId]);
            });
        });

        $api->SiteAsset('boards.css')->SiteAsset('boards.js');
        $api->EditorAsset('editor.js');
    }

    /** One Board per request, made when first needed (opening the database only then). */
    public function Board(Api $api): Board
    {
        if ($this->board !== null)
            return $this->board;
        $db = $api->Database();
        Schema::Migrate($db);
        if ((int)$db->Value('SELECT COUNT(*) FROM nodes') === 0 && !$api->Get('seeded', false))
        {
            Schema::Seed($db);
            $api->Set('seeded', true);
        }
        $managers = array_values(array_filter((array)$api->Get('managers', []), 'is_string'));
        return $this->board = new Board($api, new Access($api, $managers));
    }

    private function Site(Api $api): Site
    {
        return $this->site ??= new Site($this->Board($api), $api);
    }

    private function Routes(Api $api): void
    {
        $site = fn(Api $api) => $this->Site($api);
        $api->Route('GET', '/', fn(Request $r, array $p, Api $api) => $site($api)->Index($r))
            ->Route('GET', '/f/{slug}', fn(Request $r, array $p, Api $api) => $site($api)->Forum($r, $p['slug']))
            ->Route('GET', '/f/{slug}/new', fn(Request $r, array $p, Api $api) => $site($api)->NewTopic($r, $p['slug']))
            ->Route('POST', '/f/{slug}/new', fn(Request $r, array $p, Api $api) => $site($api)->NewTopic($r, $p['slug']))
            ->Route('GET', '/t/{id}', fn(Request $r, array $p, Api $api) => self::Id($p['id']) ? $site($api)->Topic($r, $p['id']) : $api->NotFound())
            ->Route('POST', '/t/{id}/reply', fn(Request $r, array $p, Api $api) => self::Id($p['id']) ? $site($api)->Reply($r, $p['id']) : $api->NotFound())
            ->Route('POST', '/t/{id}/manage', fn(Request $r, array $p, Api $api) => self::Id($p['id']) ? $site($api)->Manage($r, $p['id']) : $api->NotFound())
            ->Route('GET', '/post/{id}', fn(Request $r, array $p, Api $api) => ctype_digit($p['id']) ? $site($api)->PostLink($r, $p['id']) : $api->NotFound())
            ->Route('GET', '/post/{id}/edit', fn(Request $r, array $p, Api $api) => ctype_digit($p['id']) ? $site($api)->EditPost($r, $p['id']) : $api->NotFound())
            ->Route('POST', '/post/{id}/edit', fn(Request $r, array $p, Api $api) => ctype_digit($p['id']) ? $site($api)->EditPost($r, $p['id']) : $api->NotFound())
            ->Route('POST', '/post/{id}/delete', fn(Request $r, array $p, Api $api) => ctype_digit($p['id']) ? $site($api)->DeletePost($r, $p['id']) : $api->NotFound())
            ->Route('POST', '/post/{id}/hide', fn(Request $r, array $p, Api $api) => ctype_digit($p['id']) ? $site($api)->HidePost($r, $p['id']) : $api->NotFound())
            ->Route('GET', '/u/{slug}', fn(Request $r, array $p, Api $api) => $site($api)->Profile($r, $p['slug']))
            ->Route('GET', '/me', fn(Request $r, array $p, Api $api) => $site($api)->Me($r))
            ->Route('POST', '/me', fn(Request $r, array $p, Api $api) => $site($api)->Me($r))
            ->Route('GET', '/search', fn(Request $r, array $p, Api $api) => $site($api)->Search($r))
            ->Route('POST', '/upload', fn(Request $r, array $p, Api $api) => $site($api)->Upload($r))
            ->Route('POST', '/read', fn(Request $r, array $p, Api $api) => $site($api)->MarkAllRead($r))
            ->Route('GET', '/find', fn(Request $r, array $p, Api $api) => $site($api)->Find($r));
    }

    /** "12" or "12-a-title": a topic's number first. */
    private static function Id(string $value): bool
    {
        return (bool)preg_match('/^[1-9][0-9]{0,9}(-[a-z0-9-]*)?$/', $value);
    }

    // region Components: the forums in articles, pages and theme regions

    private function Components(Api $api): void
    {
        $api->Component('boards', 'Forums', [
            ['key' => 'category', 'label' => 'Category', 'type' => 'text', 'placeholder' => 'All of them',
                'help' => 'The address name of one category (like official), or empty for every category.'],
            ['key' => 'stats', 'label' => 'Show the numbers', 'type' => 'toggle', 'default' => true],
        ], fn(array $v, Api $api) => $this->ListData($api, trim((string)$v['category']), (bool)$v['stats']),
            'The forums\' index (or one category), with their topics and posts.', '🗂️');

        $api->Component('latest', 'Latest topics', [
            ['key' => 'count', 'label' => 'How many', 'type' => 'number', 'default' => 5, 'min' => 1, 'max' => 20, 'step' => 1],
            ['key' => 'forum', 'label' => 'Only from a forum or category', 'type' => 'text', 'placeholder' => 'Anywhere',
                'help' => 'Its address name (like announcements), or empty for every forum.'],
            ['key' => 'title', 'label' => 'Heading', 'type' => 'text', 'default' => 'Latest from the forums'],
            ['key' => 'excerpt', 'label' => 'Show the start of each topic', 'type' => 'toggle', 'default' => false],
        ], fn(array $v, Api $api) => $this->LatestData($api, (int)$v['count'], trim((string)$v['forum']), (string)$v['title'], (bool)$v['excerpt']),
            'The most recently active topics, for a sidebar or a news page.', '🆕');

        $api->Component('topic', 'Forum topic', [
            ['key' => 'topic', 'label' => 'Topic', 'type' => 'text', 'placeholder' => '12 or https://…/forum/t/12-…',
                'help' => 'The topic\'s number or its address.'],
            ['key' => 'replies', 'label' => 'Show the latest replies', 'type' => 'number', 'default' => 0, 'min' => 0, 'max' => 10, 'step' => 1],
        ], fn(array $v, Api $api) => $this->TopicData($api, (string)$v['topic'], (int)$v['replies']),
            'A card for one topic: its title, first post and replies, with a link to join in.', '💬');

        $api->Component('whos-here', 'Who\'s here', [
            ['key' => 'title', 'label' => 'Heading', 'type' => 'text', 'default' => 'Who\'s here'],
        ], fn(array $v, Api $api) => $this->HereData($api, (string)$v['title']),
            'The members on the forums in the last few minutes (not those set to private).', '👥');
    }

    private function ListData(Api $api, string $category, bool $stats): array
    {
        $board = $this->Board($api);
        $only = null;
        if ($category !== '')
        {
            $node = $board->NodeBySlug($category);
            $only = $node === null ? -1 : (int)($node['parent_id'] ?? $node['id']);
        }
        $tree = $board->Tree($only);
        $ids = [];
        foreach ($tree as $c)
            $ids = [...$ids, ...array_keys($c['forums'])];
        $all = $board->ForumStats($ids);
        $people = $board->People(array_map(fn($s) => (int)$s['last']['user_id'], array_filter($all, fn($s) => $s['last'] !== null)));
        $site = $this->Site($api);
        $categories = [];
        foreach ($tree as $c)
            $categories[] = ['name' => $c['name'], 'icon' => $c['icon'], 'forums' => array_map(
                fn(array $f) => $site->ForumRow($f, $all[(int)$f['id']] ?? ['topics' => 0, 'posts' => 0, 'last' => null], $people, []), array_values($c['forums']))];
        return ['categories' => $categories, 'none' => $categories === [], 'stats' => $stats, 'home' => $api->Link('/'),
            'title' => (string)($api->Setting('title') ?: 'Forums')];
    }

    private function LatestData(Api $api, int $count, string $from, string $title, bool $excerpt): array
    {
        $board = $this->Board($api);
        $forums = $board->VisibleForums();
        if ($from !== '' && ($node = $board->NodeBySlug($from)) !== null)
            $forums = array_values(array_intersect($forums, $node['parent_id'] === null ? array_keys($board->Tree((int)$node['id'])[(int)$node['id']]['forums'] ?? []) : [(int)$node['id']]));
        elseif ($from !== '')
            $forums = [];
        $rows = $forums === [] ? [] : $board->db->All('SELECT * FROM topics WHERE hidden = 0 AND forum_id IN (' . implode(',', $forums) . ') ORDER BY last_post_at DESC LIMIT ?', [max(1, min(20, $count))]);
        $topics = $this->Site($api)->TopicRows($rows);
        if ($excerpt)
            foreach ($topics as $i => $topic)
                $topics[$i]['excerpt'] = Board::Excerpt((string)$board->db->Value('SELECT body FROM posts WHERE topic_id = ? ORDER BY id LIMIT 1', [$topic['id']]));
        return ['topics' => $topics, 'none' => $topics === [], 'title' => $title, 'excerpt' => $excerpt, 'home' => $api->Link('/')];
    }

    private function TopicData(Api $api, string $which, int $replies): array
    {
        $board = $this->Board($api);
        $id = preg_match('#(?:^|/t/)(\d+)#', trim($which), $m) ? (int)$m[1] : 0;
        $topic = $id > 0 ? $board->Topic($id) : null;
        if ($topic === null || !$board->Sees($topic) || (int)$topic['hidden'] === 1)
            return ['found' => false, 'topic' => null, 'first' => null, 'replies' => [], 'hasReplies' => false];
        $first = $board->db->One('SELECT * FROM posts WHERE topic_id = ? AND hidden = 0 ORDER BY id LIMIT 1', [$id]);
        $rest = $replies <= 0 ? [] : array_reverse($board->db->All('SELECT * FROM posts WHERE topic_id = ? AND hidden = 0 AND id > ? ORDER BY id DESC LIMIT ?', [$id, (int)($first['id'] ?? 0), min(10, $replies)]));
        $people = $board->People([...array_column($rest, 'user_id'), (int)($first['user_id'] ?? 0)]);
        $images = (string)($api->Setting('images') ?: 'all');
        $show = fn(array $p) => ['who' => $people[(int)$p['user_id']] ?? $board->Person(null), 'html' => $api->Markdown($p['body'], $images),
            'excerpt' => Board::Excerpt($p['body'], 200), 'date' => Board::Date($p['created_at']), 'iso' => Board::Iso($p['created_at']), 'url' => $board->PostUrl((int)$p['id'])];
        $forum = $board->Node((int)$topic['forum_id']);
        return [
            'found' => true,
            'topic' => ['title' => $topic['title'], 'url' => $board->TopicUrl($topic), 'replies' => number_format((int)$topic['replies']),
                'forum' => $forum['name'] ?? '', 'forumUrl' => $forum === null ? '' : $board->ForumUrl($forum)],
            'first' => $first === null ? null : $show($first),
            'replies' => array_map($show, $rest), 'hasReplies' => $rest !== [],
        ];
    }

    private function HereData(Api $api, string $title): array
    {
        $board = $this->Board($api);
        [$people, $hidden] = $board->Here(max(1, (int)($api->Setting('here_minutes') ?: 15)));
        return ['title' => $title, 'people' => $people, 'hasPeople' => $people !== [], 'hidden' => $hidden, 'count' => count($people) + $hidden,
            'minutes' => (int)($api->Setting('here_minutes') ?: 15), 'home' => $api->Link('/')];
    }

    // endregion

    // region Reports: posts and profiles

    private function Reports(Api $api): void
    {
        $api->Reportable('post', 'Forum post', function (string $id, Api $api): ?array {
            $board = $this->Board($api);
            $post = ctype_digit($id) ? $board->Post((int)$id) : null;
            $topic = $post === null ? null : $board->Topic((int)$post['topic_id']);
            if ($topic === null || !$board->Sees($topic) && !$board->Moderates($topic))
                return null;
            $who = $post['user_id'] === null ? 'A former member' : ($api->Users([(int)$post['user_id']])[(int)$post['user_id']]['name'] ?? 'A former member');
            return ['title' => "$who: “" . Board::Excerpt($post['body'], 80) . "” in {$topic['title']}", 'url' => $board->PostUrl((int)$post['id']),
                'owner' => $post['user_id'] === null ? null : (int)$post['user_id']];
        }, [
            'hide' => ['Hide the post', fn(string $id, Api $api) => $this->Site($api)->SetHidden((int)$id, true)],
            'delete' => ['Delete the post', function (string $id, Api $api) {
                $board = $this->Board($api);
                if (($post = $board->Post((int)$id)) !== null)
                    $board->DeletePost($post);
            }],
            'lock' => ['Lock the topic', function (string $id, Api $api) {
                $board = $this->Board($api);
                if (($post = $board->Post((int)$id)) !== null)
                    $board->db->Run('UPDATE topics SET locked = 1 WHERE id = ?', [(int)$post['topic_id']]);
            }],
        ]);

        $api->Reportable('profile', 'Forum profile', function (string $id, Api $api): ?array {
            if (!ctype_digit($id))
                return null;
            $profile = $api->Users([(int)$id])[(int)$id] ?? null;
            $member = $this->Board($api)->Member((int)$id);
            if ($profile === null || ($member['about'] === '' && $member['signature'] === ''))
                return null;
            return ['title' => "{$profile['name']}'s forum profile: “" . Board::Excerpt($member['about'] . ' ' . $member['signature'], 80) . '”',
                'url' => $this->Board($api)->Person($profile)['url'], 'owner' => (int)$id];
        }, [
            'clear' => ['Clear their about and signature', fn(string $id, Api $api) => $this->Board($api)->SaveMember((int)$id, ['about' => '', 'signature' => ''])],
        ]);
    }

    // endregion

    private function Admin(Api $api): void
    {
        $allow = fn(Api $api) => $this->Board($api)->access->Manages();
        $admin = fn(Api $api) => new Admin($this->Board($api), $api, $this->problem);
        $api->AdminPage('Boards', 'index', fn(Request $r, Api $api) => $admin($api)->Index($r), '', $allow)
            ->AdminPage('Boards: a category or forum', 'node', fn(Request $r, Api $api) => $admin($api)->Node($r), 'node', $allow)
            ->AdminPage('Boards: ranks', 'ranks', fn(Request $r, Api $api) => $admin($api)->Ranks($r), 'ranks', $allow)
            ->AdminPage('Boards: people', 'people', fn(Request $r, Api $api) => $admin($api)->People($r), 'people', $allow)
            ->AdminPage('Boards: who runs them', 'access', fn(Request $r, Api $api) => $admin($api)->Access($r), 'access')
            ->AdminMenu('Forums', 'Community');
    }
}
