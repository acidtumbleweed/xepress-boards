<?php

namespace Xepress\Plugins\Boards;

use Xepress\Http\Request;
use Xepress\Http\Response;
use Xepress\Plugin\Api;
use Xepress\Plugin\PluginException;

/**
 * The boards' public pages, drawn inside the site's theme ($api->Page): the index, a forum's topics, a topic's
 * posts, writing and editing, profiles, search; and the forms behind them (each checks the CSRF token, the person,
 * and what Access lets them do).
 */
final class Site
{
    public const TITLE_MAX = 120;
    public const BODY_MAX = 20000;
    public const ABOUT_MAX = 2000;
    public const SIGNATURE_MAX = 300;

    public function __construct(private readonly Board $board, private readonly Api $api) {}

    private function Setting(string $key, int|string $default): int|string
    {
        $value = $this->api->Setting($key);
        return is_int($default) ? (int)($value ?? $default) : (string)($value ?? $default);
    }

    private function Images(): string
    {
        $mode = (string)$this->Setting('images', 'all');
        return in_array($mode, ['all', 'local', 'none'], true) ? $mode : 'all';
    }

    // region Pages

    public function Index(Request $request): Response
    {
        $tree = $this->board->Tree();
        $ids = [];
        foreach ($tree as $category)
            $ids = [...$ids, ...array_keys($category['forums'])];
        $stats = $this->board->ForumStats($ids);
        $lastIds = [];
        foreach ($stats as $s)
            if ($s['last'] !== null)
                $lastIds[] = (int)$s['last']['user_id'];
        $people = $this->board->People($lastIds);
        $readTimes = $this->board->ReadTimes(array_map(fn(array $s) => (int)$s['last']['id'], array_filter($stats, fn(array $s) => $s['last'] !== null)));

        $categories = [];
        $totals = ['topics' => 0, 'posts' => 0];
        foreach ($tree as $category)
        {
            $forums = [];
            foreach ($category['forums'] as $id => $forum)
            {
                $s = $stats[$id] ?? ['topics' => 0, 'posts' => 0, 'last' => null];
                $totals['topics'] += $s['topics'];
                $totals['posts'] += $s['posts'];
                $forums[] = $this->ForumRow($forum, $s, $people, $readTimes);
            }
            $categories[] = ['name' => $category['name'], 'icon' => $category['icon'], 'description' => $category['description'],
                'anchor' => 'c-' . $category['slug'], 'forums' => $forums, 'empty' => $forums === []];
        }
        return $this->Page((string)$this->Setting('title', 'Forums'), 'page-index', [
            'categories' => $categories, 'none' => $categories === [],
            'totals' => ['topics' => number_format($totals['topics']), 'posts' => number_format($totals['posts']),
                'members' => number_format((int)$this->board->db->Value('SELECT COUNT(*) FROM members WHERE posts > 0'))],
            'markReadUrl' => $this->api->Link('/read'),
        ], (string)$this->Setting('description', ''), null);
    }

    /** One forum's line in a list: name, link, numbers, the latest post. */
    public function ForumRow(array $forum, array $stats, array $people, array $readTimes): array
    {
        $last = $stats['last'] ?? null;
        $me = $this->api->User();
        return [
            'name' => $forum['name'], 'icon' => $forum['icon'] ?: '💬', 'description' => $forum['description'], 'url' => $this->board->ForumUrl($forum),
            'topics' => number_format($stats['topics'] ?? 0), 'posts' => number_format($stats['posts'] ?? 0),
            'hasLast' => $last !== null,
            'last' => $last === null ? null : [
                'title' => $last['title'], 'url' => $this->board->PostUrl((int)$last['last_post_id']),
                'who' => $people[(int)$last['user_id']] ?? $this->board->Person(null),
                'date' => Board::Date($last['last_post_at']), 'iso' => Board::Iso($last['last_post_at']),
            ],
            'new' => $me !== null && $last !== null && ($readTimes[(int)$last['id']] ?? '') < $last['last_post_at'],
        ];
    }

    public function Forum(Request $request, string $slug): Response
    {
        $forum = $this->board->NodeBySlug($slug);
        if ($forum === null || $forum['parent_id'] === null || !$this->board->access->Can($forum['rules'], 'view'))
            return $this->Missing();
        $category = $this->board->Category($forum);
        if ($category !== null && !$this->board->access->Can($category['rules'], 'view'))
            return $this->Missing();
        $moderator = $this->board->Moderates($forum);
        $perPage = max(5, (int)$this->Setting('topics_per_page', 25));
        $where = 'forum_id = ?' . ($moderator ? '' : ' AND hidden = 0');
        $total = (int)$this->board->db->Value("SELECT COUNT(*) FROM topics WHERE $where", [(int)$forum['id']]);
        $pages = max(1, (int)ceil($total / $perPage));
        $page = min($pages, max(1, (int)($request->query['page'] ?? 1)));
        $rows = $this->board->db->All("SELECT * FROM topics WHERE $where ORDER BY pinned DESC, last_post_at DESC, id DESC LIMIT ? OFFSET ?",
            [(int)$forum['id'], $perPage, ($page - 1) * $perPage]);
        $topics = $this->TopicRows($rows);
        $me = $this->api->User();
        return $this->Page($forum['name'], 'page-forum', [
            'forum' => ['name' => $forum['name'], 'icon' => $forum['icon'], 'description' => $forum['description'], 'url' => $this->board->ForumUrl($forum)],
            'topics' => $topics, 'none' => $topics === [],
            'canStart' => $me !== null && $this->board->access->Can($forum['rules'], 'topic'),
            'signIn' => $me === null ? $this->api->SignInUrl() : '',
            'newUrl' => $this->api->Link('/f/' . rawurlencode($forum['slug']) . '/new'),
            'pager' => $this->Pager($page, $pages, $this->board->ForumUrl($forum)),
        ], $forum['description'], $category === null ? null : [$category['name'], $this->api->Link('/') . '#c-' . $category['slug']]);
    }

    /** Topics as list rows: title, link, starter, replies, views, the latest post, pinned/locked/hidden, new. */
    public function TopicRows(array $rows): array
    {
        $people = $this->board->People([...array_column($rows, 'user_id'), ...array_map(fn($r) => $this->LastAuthor($r), $rows)]);
        $readTimes = $this->board->ReadTimes(array_column($rows, 'id'));
        $me = $this->api->User();
        $topics = [];
        foreach ($rows as $row)
            $topics[] = [
                'id' => (int)$row['id'], 'title' => $row['title'], 'url' => $this->board->TopicUrl($row),
                'starter' => $people[(int)$row['user_id']] ?? $this->board->Person(null),
                'replies' => number_format((int)$row['replies']), 'views' => number_format((int)$row['views']),
                'last' => ['who' => $people[$this->LastAuthor($row)] ?? $this->board->Person(null), 'url' => $this->board->PostUrl((int)$row['last_post_id']),
                    'date' => Board::Date($row['last_post_at']), 'iso' => Board::Iso($row['last_post_at'])],
                'pinned' => (int)$row['pinned'] === 1, 'locked' => (int)$row['locked'] === 1 || $row['reply_mode'] === 'closed', 'hidden' => (int)$row['hidden'] === 1,
                'new' => $me !== null && ($readTimes[(int)$row['id']] ?? '') < $row['last_post_at'],
            ];
        return $topics;
    }

    private function LastAuthor(array $topic): int
    {
        static $cache = [];
        $id = (int)$topic['last_post_id'];
        return $cache[$id] ??= (int)($this->board->db->Value('SELECT user_id FROM posts WHERE id = ?', [$id]) ?? 0);
    }

    public function Topic(Request $request, string $idSlug): Response
    {
        $topic = $this->board->Topic((int)$idSlug);
        if ($topic === null || !$this->board->Sees($topic))
            return $this->Missing();
        $forum = $this->board->Node((int)$topic['forum_id']);
        $moderator = $this->board->Moderates($forum);
        $perPage = max(5, (int)$this->Setting('posts_per_page', 20));
        $where = 'topic_id = ?' . ($moderator ? '' : ' AND hidden = 0');
        $total = (int)$this->board->db->Value("SELECT COUNT(*) FROM posts WHERE $where", [(int)$topic['id']]);
        $pages = max(1, (int)ceil($total / $perPage));
        $page = min($pages, max(1, (int)($request->query['page'] ?? 1)));
        $rows = $this->board->db->All("SELECT * FROM posts WHERE $where ORDER BY id LIMIT ? OFFSET ?", [(int)$topic['id'], $perPage, ($page - 1) * $perPage]);
        $firstId = (int)$this->board->db->Value('SELECT MIN(id) FROM posts WHERE topic_id = ?', [(int)$topic['id']]);

        if (!$this->api->Robot() && $request->method === 'GET')
            $this->board->db->Run('UPDATE topics SET views = views + 1 WHERE id = ?', [(int)$topic['id']]);
        $this->board->MarkRead((int)$topic['id']);

        $me = $this->api->User();
        $people = $this->board->People(array_column($rows, 'user_id'));
        $posts = [];
        foreach ($rows as $i => $row)
            $posts[] = $this->PostView($row, $people, $forum, $topic, ($page - 1) * $perPage + $i + 1, (int)$row['id'] === $firstId);
        $canReply = $this->board->access->CanReply($forum['rules'], $topic);
        $isAuthor = $me !== null && (int)$topic['user_id'] === (int)$me['id'];
        $category = $this->board->Category($forum);
        $roles = [];
        foreach ($this->api->Roles() as $slug => $role)
            if ($slug !== 'owner')
                $roles[] = ['value' => $slug, 'label' => $role['name'] . ($slug === 'member' ? 's (anyone signed in)' : ' and up'), 'selected' => $topic['reply_roles'] === $slug];
        return $this->Page($topic['title'], 'page-topic', [
            'topic' => [
                'id' => (int)$topic['id'], 'title' => $topic['title'], 'url' => $this->board->TopicUrl($topic, $page),
                'pinned' => (int)$topic['pinned'] === 1, 'locked' => (int)$topic['locked'] === 1, 'hidden' => (int)$topic['hidden'] === 1,
                'replyNote' => Access::ReplyLabel($this->api, $topic), 'mode' => $topic['reply_mode'],
            ],
            'forum' => ['name' => $forum['name'], 'url' => $this->board->ForumUrl($forum)],
            'posts' => $posts,
            'pager' => $this->Pager($page, $pages, $this->board->TopicUrl($topic)),
            'canReply' => $canReply,
            'replyUrl' => $this->api->Link('/t/' . (int)$topic['id'] . '/reply'),
            'why' => $canReply ? '' : ($me === null ? '' : ((int)$topic['locked'] === 1 ? 'This topic is locked.' : (Access::ReplyLabel($this->api, $topic) ?: 'Your role can\'t reply here.'))),
            'signIn' => $me === null ? $this->api->SignInUrl() : '',
            'moderator' => $moderator,
            'author' => $isAuthor || $moderator,
            'manageUrl' => $this->api->Link('/t/' . (int)$topic['id'] . '/manage'),
            'modes' => [
                ['value' => 'forum', 'label' => 'Whoever the forum lets reply', 'selected' => $topic['reply_mode'] === 'forum'],
                ['value' => 'roles', 'label' => 'Only…', 'selected' => $topic['reply_mode'] === 'roles'],
                ['value' => 'author', 'label' => 'Only me (and moderators)', 'selected' => $topic['reply_mode'] === 'author'],
                ['value' => 'closed', 'label' => 'Nobody: replies closed', 'selected' => $topic['reply_mode'] === 'closed'],
            ],
            'roles' => $roles,
            'forums' => $moderator ? $this->ForumChoices((int)$forum['id']) : [],
            'compose' => $this->Compose(),
        ], '', [$forum['name'], $this->board->ForumUrl($forum)], $category === null ? '' : $category['name']);
    }

    /** One post as the topic page shows it, with what the signed-in person may do to it. */
    private function PostView(array $row, array $people, array $forum, array $topic, int $number, bool $first): array
    {
        $me = $this->api->User();
        $mine = $me !== null && $row['user_id'] !== null && (int)$row['user_id'] === (int)$me['id'];
        $moderator = $this->board->Moderates($forum);
        $author = $people[(int)$row['user_id']] ?? $this->board->Person(null);
        $member = $row['user_id'] === null ? null : $this->board->Member((int)$row['user_id']);
        $open = (int)$topic['locked'] === 0;
        return [
            'id' => (int)$row['id'], 'anchor' => 'p' . (int)$row['id'], 'number' => $number, 'first' => $first,
            'author' => $author, 'html' => $this->api->Markdown($row['body'], $this->Images()),
            'signature' => $member === null || trim($member['signature']) === '' ? '' : $this->api->Markdown($member['signature'], 'none'),
            'hasSignature' => $member !== null && trim($member['signature']) !== '',
            'date' => Board::Date($row['created_at']), 'iso' => Board::Iso($row['created_at']),
            'edited' => $row['edited_at'] === null ? '' : 'Edited ' . Board::Date($row['edited_at']) . ((int)$row['edited_by'] !== (int)$row['user_id'] ? ' by a moderator' : ''),
            'hidden' => (int)$row['hidden'] === 1,
            'url' => $this->board->PostUrl((int)$row['id']),
            'quote' => $row['body'], 'quoteName' => $author['name'],
            'canEdit' => $moderator || ($mine && $open),
            'canDelete' => $moderator || ($mine && $open && !$first),
            'canHide' => $moderator,
            'confirm' => $first ? 'Delete the whole topic, with every reply?' : 'Delete this post?',
            'editUrl' => $this->api->Link('/post/' . (int)$row['id'] . '/edit'),
            'deleteUrl' => $this->api->Link('/post/' . (int)$row['id'] . '/delete'),
            'hideUrl' => $this->api->Link('/post/' . (int)$row['id'] . '/hide'),
            'reportUrl' => $me !== null && !$mine ? $this->api->ReportUrl('post', (string)$row['id']) : '',
        ];
    }

    private function ForumChoices(int $current): array
    {
        $choices = [];
        foreach ($this->board->Tree() as $category)
            foreach ($category['forums'] as $id => $forum)
                $choices[] = ['value' => (string)$id, 'label' => $category['name'] . ' › ' . $forum['name'], 'selected' => $id === $current];
        return $choices;
    }

    public function PostLink(Request $request, string $id): Response
    {
        $post = $this->board->Post((int)$id);
        $topic = $post === null ? null : $this->board->Topic((int)$post['topic_id']);
        if ($topic === null || !$this->board->Sees($topic) || ((int)$post['hidden'] === 1 && !$this->board->Moderates($topic)))
            return $this->Missing();
        $page = $this->board->PageOf($post, $this->board->Moderates($topic), max(5, (int)$this->Setting('posts_per_page', 20)));
        return Response::Redirect($this->board->TopicUrl($topic, $page) . '#p' . (int)$post['id']);
    }

    public function Profile(Request $request, string $slug): Response
    {
        $profile = $this->api->UserBySlug($slug);
        if ($profile === null || $profile['banned'])
            return $this->Missing();
        $person = $this->board->Person($profile);
        $member = $this->board->Member($profile['id']);
        $visible = $this->board->VisibleForums();
        $recent = $visible === [] ? [] : $this->board->db->All('SELECT p.id, p.body, p.created_at, t.title, t.id AS topic_id, t.slug FROM posts p JOIN topics t ON t.id = p.topic_id
            WHERE p.user_id = ? AND p.hidden = 0 AND t.hidden = 0 AND t.forum_id IN (' . implode(',', $visible) . ') ORDER BY p.id DESC LIMIT 10', [$profile['id']]);
        $me = $this->api->User();
        $mine = $me !== null && (int)$me['id'] === (int)$profile['id'];
        return $this->Page($profile['name'], 'page-profile', [
            'person' => $person,
            'about' => $member['about'] === '' ? '' : $this->api->Markdown($member['about'], $this->Images()),
            'hasAbout' => $member['about'] !== '',
            'signature' => $member['signature'] === '' ? '' : $this->api->Markdown($member['signature'], 'none'),
            'hasSignature' => $member['signature'] !== '',
            'website' => preg_match('#^https?://#i', (string)$profile['website']) ? (string)$profile['website'] : '',
            'authorPage' => (string)($profile['authorPage'] ?? ''),
            'recent' => array_map(fn(array $r) => ['title' => $r['title'], 'url' => $this->board->PostUrl((int)$r['id']), 'excerpt' => Board::Excerpt($r['body']),
                'date' => Board::Date($r['created_at']), 'iso' => Board::Iso($r['created_at'])], $recent),
            'hasRecent' => $recent !== [],
            'lastSeen' => $member['private'] || $member['last_seen'] === null ? '' : Board::Date($member['last_seen']),
            'lastSeenIso' => $member['private'] || $member['last_seen'] === null ? '' : Board::Iso($member['last_seen']),
            'mine' => $mine, 'editUrl' => $this->api->Link('/me'),
            'reportUrl' => $me !== null && !$mine && ($member['about'] !== '' || $member['signature'] !== '') ? $this->api->ReportUrl('profile', (string)$profile['id']) : '',
            'reportPersonUrl' => $me !== null && !$mine ? $this->api->Url('/report') . '?kind=user&id=' . (int)$profile['id'] : '',
        ], $person['rank'], [(string)$this->Setting('title', 'Forums'), $this->api->Link('/')]);
    }

    public function Me(Request $request): Response
    {
        $me = $this->api->User();
        if ($me === null)
            return Response::Redirect($this->api->SignInUrl());
        $member = $this->board->Member((int)$me['id']);
        $errors = [];
        $form = ['about' => (string)$member['about'], 'signature' => (string)$member['signature'], 'private' => (int)$member['private'] === 1];
        if ($request->IsPost())
        {
            if (!$this->api->CsrfValid($request))
                return $this->Expired();
            $form = ['about' => self::Text($request->post['about'] ?? ''), 'signature' => self::Text($request->post['signature'] ?? ''), 'private' => ($request->post['private'] ?? '') === '1'];
            if (mb_strlen($form['about']) > self::ABOUT_MAX)
                $errors[] = 'About you is up to ' . number_format(self::ABOUT_MAX) . ' characters.';
            if (mb_strlen($form['signature']) > self::SIGNATURE_MAX)
                $errors[] = 'A signature is up to ' . self::SIGNATURE_MAX . ' characters.';
            if ($errors === [])
            {
                $this->board->SaveMember((int)$me['id'], ['about' => $form['about'], 'signature' => $form['signature'], 'private' => $form['private'] ? 1 : 0]);
                return Response::Redirect($this->board->Person($me)['url'] ?: $this->api->Link('/'));
            }
        }
        return $this->Page('Your forum profile', 'page-me', [
            'form' => $form, 'errors' => $errors, 'hasErrors' => $errors !== [], 'action' => $this->api->Link('/me'),
            'person' => $this->board->Person($me), 'accountUrl' => $this->api->Url('/account'),
            'compose' => $this->Compose(), 'aboutMax' => self::ABOUT_MAX, 'signatureMax' => self::SIGNATURE_MAX,
        ], 'What people see about you on the forums. Your name and picture come from your account.', [(string)$this->Setting('title', 'Forums'), $this->api->Link('/')]);
    }

    public function Search(Request $request): Response
    {
        $q = trim(mb_substr((string)($request->query['q'] ?? ''), 0, 100));
        $results = [];
        $visible = $this->board->VisibleForums();
        $words = array_slice(array_filter(preg_split('/\s+/', $q) ?: [], fn($w) => mb_strlen($w) >= 2), 0, 6);
        if ($words !== [] && $visible !== [])
        {
            $where = [];
            $params = [];
            foreach ($words as $word)
            {
                $like = '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $word) . '%';
                $where[] = "(p.body LIKE ? ESCAPE '!' OR t.title LIKE ? ESCAPE '!')";
                array_push($params, $like, $like);
            }
            $rows = $this->board->db->All('SELECT p.id, p.body, p.user_id, p.created_at, t.title FROM posts p JOIN topics t ON t.id = p.topic_id
                WHERE p.hidden = 0 AND t.hidden = 0 AND t.forum_id IN (' . implode(',', $visible) . ') AND ' . implode(' AND ', $where) . ' ORDER BY p.id DESC LIMIT 50', $params);
            $people = $this->board->People(array_column($rows, 'user_id'));
            foreach ($rows as $row)
                $results[] = ['title' => $row['title'], 'url' => $this->board->PostUrl((int)$row['id']), 'excerpt' => Board::Excerpt($row['body'], 220),
                    'who' => $people[(int)$row['user_id']] ?? $this->board->Person(null), 'date' => Board::Date($row['created_at']), 'iso' => Board::Iso($row['created_at'])];
        }
        return $this->Page($q === '' ? 'Search the forums' : "Search: $q", 'page-search', [
            'q' => $q, 'results' => $results, 'searched' => $q !== '', 'none' => $q !== '' && $results === [], 'action' => $this->api->Link('/search'),
            'count' => count($results) === 50 ? 'The 50 newest posts that match.' : count($results) . (count($results) === 1 ? ' post matches.' : ' posts match.'),
        ], '', [(string)$this->Setting('title', 'Forums'), $this->api->Link('/')]);
    }

    // endregion

    // region Writing

    /** New topic: the form (GET) and starting it (POST). */
    public function NewTopic(Request $request, string $slug): Response
    {
        $forum = $this->board->NodeBySlug($slug);
        if ($forum === null || $forum['parent_id'] === null || !$this->board->access->Can($forum['rules'], 'view'))
            return $this->Missing();
        $me = $this->api->User();
        if ($me === null)
            return Response::Redirect($this->api->SignInUrl());
        if (!$this->board->access->Can($forum['rules'], 'topic'))
            return $this->Refused('Your role can\'t start topics in ' . $forum['name'] . '.', $this->board->ForumUrl($forum));
        $form = ['title' => '', 'body' => '', 'mode' => 'forum', 'roles' => 'member'];
        $errors = [];
        if ($request->IsPost())
        {
            if (!$this->api->CsrfValid($request))
                return $this->Expired();
            $form = ['title' => trim(self::Text($request->post['title'] ?? '', true)), 'body' => self::Text($request->post['body'] ?? ''),
                'mode' => (string)($request->post['mode'] ?? 'forum'), 'roles' => (string)($request->post['roles'] ?? 'member')];
            if (!in_array($form['mode'], ['forum', 'roles', 'author', 'closed'], true))
                $form['mode'] = 'forum';
            if (!isset($this->api->Roles()[$form['roles']]))
                $form['roles'] = 'member';
            $errors = [...$this->CheckTitle($form['title']), ...$this->CheckBody($form['body']), ...$this->Flood($forum)];
            if ($errors === [])
            {
                [$topic] = $this->board->StartTopic((int)$forum['id'], (int)$me['id'], $form['title'], $form['body'], $form['mode'], $form['mode'] === 'roles' ? $form['roles'] : null);
                $this->board->MarkRead($topic);
                if (random_int(1, 20) === 1)
                    $this->board->Tidy();
                return Response::Redirect($this->board->TopicUrl($this->board->Topic($topic)));
            }
        }
        $roles = [];
        foreach ($this->api->Roles() as $slug => $role)
            if ($slug !== 'owner')
                $roles[] = ['value' => $slug, 'label' => $role['name'] . ($slug === 'member' ? 's (anyone signed in)' : ' and up'), 'selected' => $form['roles'] === $slug];
        return $this->Page('New topic', 'page-compose', [
            'form' => $form, 'errors' => $errors, 'hasErrors' => $errors !== [], 'action' => $this->api->Link('/f/' . rawurlencode($forum['slug']) . '/new'),
            'newTopic' => true, 'withTitle' => true, 'button' => 'Post the topic', 'cancelUrl' => $this->board->ForumUrl($forum),
            'modes' => [
                ['value' => 'forum', 'label' => 'Whoever the forum lets reply', 'selected' => $form['mode'] === 'forum'],
                ['value' => 'roles', 'label' => 'Only…', 'selected' => $form['mode'] === 'roles'],
                ['value' => 'author', 'label' => 'Only me (and moderators)', 'selected' => $form['mode'] === 'author'],
                ['value' => 'closed', 'label' => 'Nobody: an announcement', 'selected' => $form['mode'] === 'closed'],
            ],
            'roles' => $roles, 'compose' => $this->Compose(),
        ], 'In ' . $forum['name'], [$forum['name'], $this->board->ForumUrl($forum)]);
    }

    public function Reply(Request $request, string $id): Response
    {
        $topic = $this->board->Topic((int)$id);
        if ($topic === null || !$this->board->Sees($topic))
            return $this->Missing();
        $me = $this->api->User();
        if ($me === null)
            return Response::Redirect($this->api->SignInUrl($this->board->TopicUrl($topic)));
        if (!$this->api->CsrfValid($request))
            return $this->Expired();
        $forum = $this->board->Node((int)$topic['forum_id']);
        if (!$this->board->access->CanReply($forum['rules'], $topic))
            return $this->Refused('You can\'t reply to this topic.', $this->board->TopicUrl($topic));
        $body = self::Text($request->post['body'] ?? '');
        $errors = [...$this->CheckBody($body), ...$this->Flood($forum)];
        if ($errors !== [])
            return $this->Page('Reply', 'page-compose', [
                'form' => ['title' => '', 'body' => $body, 'mode' => 'forum', 'roles' => 'member'], 'errors' => $errors, 'hasErrors' => true,
                'action' => $this->api->Link('/t/' . (int)$topic['id'] . '/reply'), 'newTopic' => false, 'withTitle' => false, 'button' => 'Post the reply',
                'cancelUrl' => $this->board->TopicUrl($topic), 'modes' => [], 'roles' => [], 'compose' => $this->Compose(),
            ], 'To “' . $topic['title'] . '”', [$topic['title'], $this->board->TopicUrl($topic)], '', 422);
        $post = $this->board->Reply($topic, (int)$me['id'], $body);
        $this->board->MarkRead((int)$topic['id']);
        return Response::Redirect($this->board->PostUrl($post));
    }

    public function EditPost(Request $request, string $id): Response
    {
        $post = $this->board->Post((int)$id);
        $topic = $post === null ? null : $this->board->Topic((int)$post['topic_id']);
        if ($topic === null || !$this->board->Sees($topic))
            return $this->Missing();
        $me = $this->api->User();
        if ($me === null)
            return Response::Redirect($this->api->SignInUrl());
        $moderator = $this->board->Moderates($topic);
        $mine = $post['user_id'] !== null && (int)$post['user_id'] === (int)$me['id'];
        if (!$moderator && !($mine && (int)$topic['locked'] === 0))
            return $this->Refused('You can\'t change this post.', $this->board->PostUrl((int)$post['id']));
        $first = (int)$this->board->db->Value('SELECT MIN(id) FROM posts WHERE topic_id = ?', [(int)$topic['id']]) === (int)$post['id'];
        $form = ['title' => $topic['title'], 'body' => $post['body'], 'mode' => 'forum', 'roles' => 'member'];
        $errors = [];
        if ($request->IsPost())
        {
            if (!$this->api->CsrfValid($request))
                return $this->Expired();
            $form['body'] = self::Text($request->post['body'] ?? '');
            if ($first)
                $form['title'] = trim(self::Text($request->post['title'] ?? '', true));
            $errors = [...($first ? $this->CheckTitle($form['title']) : []), ...$this->CheckBody($form['body'])];
            if ($errors === [])
            {
                $this->board->Edit($post, $form['body'], (int)$me['id'], $first ? $form['title'] : null);
                return Response::Redirect($this->board->PostUrl((int)$post['id']));
            }
        }
        return $this->Page('Edit the post', 'page-compose', [
            'form' => $form, 'errors' => $errors, 'hasErrors' => $errors !== [], 'action' => $this->api->Link('/post/' . (int)$post['id'] . '/edit'),
            'newTopic' => false, 'withTitle' => $first, 'button' => 'Save', 'cancelUrl' => $this->board->PostUrl((int)$post['id']),
            'modes' => [], 'roles' => [], 'compose' => $this->Compose(),
        ], 'In “' . $topic['title'] . '”', [$topic['title'], $this->board->TopicUrl($topic)]);
    }

    public function DeletePost(Request $request, string $id): Response
    {
        $post = $this->board->Post((int)$id);
        $topic = $post === null ? null : $this->board->Topic((int)$post['topic_id']);
        if ($topic === null || !$this->board->Sees($topic))
            return $this->Missing();
        $me = $this->api->User();
        if ($me === null || !$this->api->CsrfValid($request))
            return $this->Expired();
        $moderator = $this->board->Moderates($topic);
        $first = (int)$this->board->db->Value('SELECT MIN(id) FROM posts WHERE topic_id = ?', [(int)$topic['id']]) === (int)$post['id'];
        $mine = $post['user_id'] !== null && (int)$post['user_id'] === (int)$me['id'];
        if (!$moderator && !($mine && !$first && (int)$topic['locked'] === 0))
            return $this->Refused('You can\'t delete this post.', $this->board->PostUrl((int)$post['id']));
        $forum = $this->board->Node((int)$topic['forum_id']);
        $left = $this->board->DeletePost($post);
        if ($moderator && !$mine)
            $this->api->AdminLog(($left === 'topic' ? 'Deleted the topic' : 'Deleted a post in') . " “{$topic['title']}”.");
        return Response::Redirect($left === 'topic' ? $this->board->ForumUrl($forum) : $this->board->TopicUrl($topic));
    }

    public function HidePost(Request $request, string $id): Response
    {
        $post = $this->board->Post((int)$id);
        $topic = $post === null ? null : $this->board->Topic((int)$post['topic_id']);
        if ($topic === null || !$this->board->Sees($topic))
            return $this->Missing();
        if ($this->api->User() === null || !$this->api->CsrfValid($request))
            return $this->Expired();
        if (!$this->board->Moderates($topic))
            return $this->Refused('Only moderators hide posts.', $this->board->PostUrl((int)$post['id']));
        $hide = (int)$post['hidden'] === 0;
        $this->SetHidden((int)$post['id'], $hide);
        $this->api->AdminLog(($hide ? 'Hid' : 'Showed again') . " a post in “{$topic['title']}”.");
        return Response::Redirect($this->board->PostUrl((int)$post['id']));
    }

    /** Hides a post (or shows it again). A topic's first post hides the whole topic. */
    public function SetHidden(int $postId, bool $hide): void
    {
        $post = $this->board->Post($postId);
        if ($post === null)
            return;
        $first = (int)$this->board->db->Value('SELECT MIN(id) FROM posts WHERE topic_id = ?', [(int)$post['topic_id']]) === $postId;
        $this->board->db->Transaction(function ($db) use ($post, $hide, $first) {
            if ($first)
                $db->Run('UPDATE topics SET hidden = ? WHERE id = ?', [$hide ? 1 : 0, (int)$post['topic_id']]);
            else
            {
                $db->Run('UPDATE posts SET hidden = ? WHERE id = ?', [$hide ? 1 : 0, (int)$post['id']]);
                $this->board->Recount($db, (int)$post['topic_id']);
            }
        });
    }

    /** What the topic's author and moderators change: who may reply; moderators: pin, lock, hide, move, delete. */
    public function Manage(Request $request, string $id): Response
    {
        $topic = $this->board->Topic((int)$id);
        if ($topic === null || !$this->board->Sees($topic))
            return $this->Missing();
        $me = $this->api->User();
        if ($me === null || !$this->api->CsrfValid($request))
            return $this->Expired();
        $moderator = $this->board->Moderates($topic);
        $author = $topic['user_id'] !== null && (int)$topic['user_id'] === (int)$me['id'];
        $do = (string)($request->post['do'] ?? '');
        $back = $this->board->TopicUrl($topic);
        if ($do === 'replies' && ($author || $moderator))
        {
            $mode = (string)($request->post['mode'] ?? 'forum');
            $roles = (string)($request->post['roles'] ?? 'member');
            if (!in_array($mode, ['forum', 'roles', 'author', 'closed'], true))
                $mode = 'forum';
            $this->board->db->Run('UPDATE topics SET reply_mode = ?, reply_roles = ? WHERE id = ?', [$mode, $mode === 'roles' && isset($this->api->Roles()[$roles]) ? $roles : null, (int)$topic['id']]);
            return Response::Redirect($back);
        }
        if (!$moderator)
            return $this->Refused('Only moderators can do that.', $back);
        $forum = $this->board->Node((int)$topic['forum_id']);
        switch ($do)
        {
            case 'pin':
            case 'unpin':
                $this->board->db->Run('UPDATE topics SET pinned = ? WHERE id = ?', [$do === 'pin' ? 1 : 0, (int)$topic['id']]);
                break;
            case 'lock':
            case 'unlock':
                $this->board->db->Run('UPDATE topics SET locked = ? WHERE id = ?', [$do === 'lock' ? 1 : 0, (int)$topic['id']]);
                break;
            case 'hide':
            case 'show':
                $this->board->db->Run('UPDATE topics SET hidden = ? WHERE id = ?', [$do === 'hide' ? 1 : 0, (int)$topic['id']]);
                break;
            case 'move':
                $to = $this->board->Node((int)($request->post['forum'] ?? 0));
                if ($to === null || $to['parent_id'] === null || !$this->board->Moderates($to))
                    return $this->Refused('Choose a forum you moderate.', $back);
                $this->board->db->Run('UPDATE topics SET forum_id = ? WHERE id = ?', [(int)$to['id'], (int)$topic['id']]);
                $this->api->AdminLog("Moved “{$topic['title']}” from {$forum['name']} to {$to['name']}.");
                return Response::Redirect($back);
            case 'delete':
                $this->board->DeleteTopic($topic);
                $this->api->AdminLog("Deleted the topic “{$topic['title']}” in {$forum['name']}.");
                return Response::Redirect($this->board->ForumUrl($forum));
            default:
                return $this->Refused('That isn\'t something a topic does.', $back);
        }
        $this->api->AdminLog(ucfirst($do === 'show' ? 'showed again' : ($do === 'hide' ? 'hid' : ($do === 'pin' ? 'pinned' : ($do === 'unpin' ? 'unpinned' : $do . 'ed')))) . " the topic “{$topic['title']}”.");
        return Response::Redirect($back);
    }

    /** A picture for a post (the editor's 🖼 button): stored, and its Markdown returned. */
    public function Upload(Request $request): array
    {
        $me = $this->api->User();
        if ($me === null || !$this->api->CsrfValid($request))
            return ['ok' => false, 'error' => 'Please sign in again.'];
        if (!(bool)$this->api->Setting('uploads') || $this->Images() !== 'all' && $this->Images() !== 'local')
            return ['ok' => false, 'error' => 'Pictures can\'t be uploaded here.'];
        $recent = (int)$this->board->db->Value('SELECT COUNT(*) FROM images WHERE user_id = ? AND created_at > ?', [(int)$me['id'], gmdate('Y-m-d H:i:s', time() - 3600)]);
        if ($recent >= 30 && !$this->board->access->Manages())
            return ['ok' => false, 'error' => 'That\'s a lot of pictures for one hour. Try again a little later.'];
        try
        {
            $stored = $this->api->StoreImage($request->files[0] ?? [], max(1, (int)$this->Setting('upload_mb', 5)) * 1024 * 1024, 1600);
        }
        catch (PluginException $e)
        {
            return ['ok' => false, 'error' => $e->getMessage()];
        }
        $this->board->db->Run('INSERT INTO images (name, user_id, post_id, created_at) VALUES (?, ?, NULL, ?)', [$stored['name'], (int)$me['id'], Board::Now()]);
        $alt = trim((string)preg_replace('/[\[\]()]+/', ' ', pathinfo((string)($request->files[0]['name'] ?? 'picture'), PATHINFO_FILENAME)));
        return ['ok' => true, 'url' => $stored['url'], 'markdown' => '![' . ($alt !== '' ? $alt : 'picture') . '](' . $stored['url'] . ')'];
    }

    public function MarkAllRead(Request $request): Response
    {
        $me = $this->api->User();
        if ($me !== null && $this->api->CsrfValid($request))
        {
            $this->board->SaveMember((int)$me['id'], ['read_all_at' => Board::Now()]);
            $this->board->db->Run('DELETE FROM reads WHERE user_id = ?', [(int)$me['id']]);
        }
        return Response::Redirect($this->api->Link('/'));
    }

    /** Topics and forums by name, for the article editor's "Link to the forums" button (staff only). */
    public function Find(Request $request): array
    {
        if (!$this->api->Can('articles.update') && !$this->api->Can('pages.update') && !$this->board->access->Manages())
            return ['ok' => false, 'items' => []];
        $q = trim(mb_substr((string)($request->query['q'] ?? ''), 0, 60));
        $items = [];
        foreach ($this->board->Tree() as $category)
            foreach ($category['forums'] as $forum)
                if ($q === '' || mb_stripos($forum['name'], $q) !== false)
                    $items[] = ['kind' => 'Forum', 'title' => $forum['name'], 'url' => $this->board->ForumUrl($forum)];
        $visible = $this->board->VisibleForums();
        if ($visible !== [])
        {
            $like = '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $q) . '%';
            foreach ($this->board->db->All("SELECT * FROM topics WHERE hidden = 0 AND title LIKE ? ESCAPE '!' AND forum_id IN (" . implode(',', $visible) . ') ORDER BY last_post_at DESC LIMIT 15', [$like]) as $topic)
                $items[] = ['kind' => 'Topic', 'title' => $topic['title'], 'url' => $this->board->TopicUrl($topic)];
        }
        return ['ok' => true, 'items' => array_slice($items, 0, 25)];
    }

    // endregion

    // region Helpers

    private function CheckTitle(string $title): array
    {
        return $title === '' ? ['Give the topic a title.'] : (mb_strlen($title) > self::TITLE_MAX ? ['A title is up to ' . self::TITLE_MAX . ' characters.'] : []);
    }

    private function CheckBody(string $body): array
    {
        return trim($body) === '' ? ['Write something first.'] : (mb_strlen($body) > self::BODY_MAX ? ['A post is up to ' . number_format(self::BODY_MAX) . ' characters.'] : []);
    }

    /** Not too fast: a few seconds between posts (moderators don't wait). */
    private function Flood(array $forum): array
    {
        $me = $this->api->User();
        $wait = (int)$this->Setting('flood_seconds', 15);
        if ($me === null || $wait <= 0 || $this->board->Moderates($forum))
            return [];
        $last = $this->board->Member((int)$me['id'])['last_post_at'] ?? null;
        $left = $last === null ? 0 : strtotime($last . ' UTC') + $wait - time();
        return $left > 0 ? ["Please wait $left more second" . ($left === 1 ? '' : 's') . ' before posting again.'] : [];
    }

    /** What people typed: Unix line breaks, no control characters (one line for a title). */
    public static function Text(mixed $value, bool $oneLine = false): string
    {
        $text = str_replace(["\r\n", "\r"], "\n", is_string($value) ? $value : '');
        $text = (string)preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $text);
        return $oneLine ? str_replace("\n", ' ', $text) : rtrim($text);
    }

    /** What the writing box needs: where pictures go, whether they can, the token. */
    private function Compose(): array
    {
        $uploads = (bool)$this->api->Setting('uploads') && in_array($this->Images(), ['all', 'local'], true);
        return ['token' => $this->api->CsrfToken(), 'uploadUrl' => $uploads ? $this->api->Link('/upload') : '', 'images' => $this->Images() !== 'none',
            'help' => 'Markdown: **bold**, *italic*, > quote, [link](https://…), `code`.' . ($this->Images() === 'all' ? ' Pictures: ![description](https://…)' : '')];
    }

    private function Pager(int $page, int $pages, string $url): array
    {
        $link = fn(int $n) => $url . ($n > 1 ? (str_contains($url, '?') ? '&' : '?') . "page=$n" : '');
        $numbers = [];
        foreach (array_unique([1, $page - 2, $page - 1, $page, $page + 1, $page + 2, $pages]) as $n)
            if ($n >= 1 && $n <= $pages)
                $numbers[] = ['n' => $n, 'url' => $link($n), 'current' => $n === $page];
        return ['show' => $pages > 1, 'numbers' => $numbers, 'prev' => $page > 1 ? $link($page - 1) : '', 'next' => $page < $pages ? $link($page + 1) : ''];
    }

    /**
     * A boards page in the theme: the body (components/<view>.html) gets the bar (where you are, search, your
     * profile) and who's here along with its own variables.
     */
    public function Page(string $title, string $view, array $variables, string $description = '', ?array $parent = null, string $category = '', int $status = 200): Response
    {
        $this->board->Seen();
        $me = $this->api->User();
        [$here, $hidden] = (bool)$this->api->Setting('show_here') ? $this->board->Here(max(1, (int)$this->Setting('here_minutes', 15))) : [[], 0];
        $variables += [
            'bar' => [
                'home' => $this->api->Link('/'), 'title' => (string)$this->Setting('title', 'Forums'), 'search' => $this->api->Link('/search'),
                'me' => $me === null ? null : $this->board->Person($me), 'signedIn' => $me !== null, 'meUrl' => $this->api->Link('/me'),
                'signIn' => $me === null ? $this->api->SignInUrl() : '', 'token' => $this->api->CsrfToken(), 'markRead' => $this->api->Link('/read'),
                'manage' => $this->board->access->Manages() ? $this->api->AdminUrl() : '', 'q' => '',
            ],
            'here' => ['show' => (bool)$this->api->Setting('show_here'), 'people' => $here, 'hidden' => $hidden, 'count' => count($here) + $hidden,
                'minutes' => (int)$this->Setting('here_minutes', 15), 'hasPeople' => $here !== []],
        ];
        return $this->api->Page($title, $view, $variables, ['description' => $description, 'parent' => $parent ?? ['', ''], 'status' => $status,
            'manage' => $this->board->access->Manages() ? $this->api->AdminUrl() : '']);
    }

    private function Missing(): Response
    {
        return $this->api->NotFound();
    }

    private function Refused(string $why, string $back): Response
    {
        return $this->Page('Not allowed', 'page-message', ['message' => $why, 'back' => $back], '', null, '', 403);
    }

    private function Expired(): Response
    {
        return $this->Page('Please try again', 'page-message', ['message' => 'Your session expired (or you signed out). Go back, reload the page and try again.',
            'back' => $this->api->Link('/')], '', null, '', 419);
    }

    // endregion
}
