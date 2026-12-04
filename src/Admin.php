<?php

namespace Xepress\Plugins\Boards;

use Xepress\Http\Request;
use Xepress\Http\Response;
use Xepress\Plugin\Api;

/**
 * Admin → Forums: the categories and forums (order, who may do what), ranks, people's ranks, and which roles run
 * the boards. Everyone who manages the boards reaches these pages except "who runs them", which stays with people
 * whose role has Plugins. POSTs are CSRF-checked by xepress before a handler runs; every change is logged.
 */
final class Admin
{
    public function __construct(private readonly Board $board, private readonly Api $api, private readonly string $problem = '') {}

    // region The structure

    public function Index(Request $request): array|Response
    {
        if ($request->IsPost())
        {
            $node = $this->board->Node((int)$request->Input('id'));
            if ($node !== null)
                switch ($request->Input('do'))
                {
                    case 'up':
                    case 'down':
                        $this->Move($node, $request->Input('do') === 'up' ? -1 : 1);
                        break;
                    case 'delete':
                        $this->Delete($node);
                        break;
                }
            return Response::Redirect($this->api->AdminUrl());
        }
        $stats = $this->board->ForumStats(array_keys(array_filter($this->board->Nodes(), fn(array $n) => $n['parent_id'] !== null)));
        $categories = [];
        foreach ($this->board->Nodes() as $id => $node)
            if ($node['parent_id'] === null)
                $categories[$id] = $this->NodeRow($node, $stats) + ['forums' => [], 'newForumUrl' => $this->api->AdminUrl('node') . '?parent=' . $id];
        foreach ($this->board->Nodes() as $node)
            if ($node['parent_id'] !== null && isset($categories[(int)$node['parent_id']]))
                $categories[(int)$node['parent_id']]['forums'][] = $this->NodeRow($node, $stats);
        foreach ($categories as $id => $category)
            $categories[$id]['hasForums'] = $category['forums'] !== [];
        $managers = (array)$this->api->Get('managers', []);
        $roles = $this->api->Roles();
        return [
            'categories' => array_values($categories),
            'action' => $this->api->AdminUrl(),
            'newCategoryUrl' => $this->api->AdminUrl('node'),
            'ranksUrl' => $this->api->AdminUrl('ranks'), 'peopleUrl' => $this->api->AdminUrl('people'),
            'accessUrl' => $this->api->Can('plugins') ? $this->api->AdminUrl('access') : '',
            'siteUrl' => $this->api->Link('/'),
            'problem' => $this->problem,
            'managers' => $managers === [] ? 'only the owner and people whose role has Plugins' : implode(', ', array_map(fn($r) => $roles[$r]['name'] ?? $r, $managers)) . ', the owner and people whose role has Plugins',
            'counts' => [
                'topics' => number_format((int)$this->board->db->Value('SELECT COUNT(*) FROM topics')),
                'posts' => number_format((int)$this->board->db->Value('SELECT COUNT(*) FROM posts')),
                'members' => number_format((int)$this->board->db->Value('SELECT COUNT(*) FROM members WHERE posts > 0')),
            ],
        ];
    }

    private function NodeRow(array $node, array $stats): array
    {
        $rules = $node['rules'];
        $labels = [];
        foreach (Access::ACTIONS as $action => $label)
            $labels[] = ['action' => $label, 'who' => $this->RuleLabel($rules[$action])];
        $s = $stats[(int)$node['id']] ?? ['topics' => 0, 'posts' => 0];
        return [
            'id' => (string)$node['id'], 'name' => $node['name'], 'icon' => $node['icon'], 'slug' => $node['slug'], 'description' => $node['description'],
            'editUrl' => $this->api->AdminUrl('node') . '?id=' . (int)$node['id'], 'url' => $node['parent_id'] === null ? $this->api->Link('/') . '#c-' . $node['slug'] : $this->board->ForumUrl($node),
            'rules' => $labels, 'inherits' => (bool)($node['inherits'] ?? false),
            'topics' => number_format($s['topics']), 'posts' => number_format($s['posts']),
            'confirm' => $node['parent_id'] === null ? 'Delete this category? (Only an empty one can be deleted.)' : 'Delete this forum and its ' . number_format($s['topics']) . ' topics? This can\'t be undone.',
        ];
    }

    private function RuleLabel(string $rule): string
    {
        return match ($rule)
        {
            Access::VISITOR => 'everyone',
            Access::NOBODY => 'nobody',
            'member' => 'members',
            default => ($this->api->Roles()[$rule]['name'] ?? $rule) . ($rule === 'owner' ? '' : 's +'),
        };
    }

    private function Move(array $node, int $by): void
    {
        $siblings = array_values(array_filter($this->board->Nodes(), fn(array $n) => $n['parent_id'] === $node['parent_id']));
        $ids = array_map(fn(array $n) => (int)$n['id'], $siblings);
        $at = array_search((int)$node['id'], $ids, true);
        if ($at === false || !isset($ids[$at + $by]))
            return;
        [$ids[$at], $ids[$at + $by]] = [$ids[$at + $by], $ids[$at]];
        foreach ($ids as $i => $id)
            $this->board->db->Run('UPDATE nodes SET sort = ? WHERE id = ?', [$i, $id]);
        $this->board->Forget();
    }

    private function Delete(array $node): void
    {
        if ($node['parent_id'] === null)
        {
            if ($this->board->db->Value('SELECT 1 FROM nodes WHERE parent_id = ?', [(int)$node['id']]) !== null)
                return;
            $this->board->db->Run('DELETE FROM nodes WHERE id = ?', [(int)$node['id']]);
            $this->api->AdminLog("Deleted the forum category “{$node['name']}”.");
        }
        else
        {
            $count = 0;
            foreach ($this->board->db->All('SELECT * FROM topics WHERE forum_id = ?', [(int)$node['id']]) as $topic)
            {
                $this->board->DeleteTopic($topic);
                $count++;
            }
            $this->board->db->Run('DELETE FROM nodes WHERE id = ?', [(int)$node['id']]);
            $this->api->AdminLog("Deleted the forum “{$node['name']}” and its $count topics.");
        }
        $this->board->Forget();
    }

    /** A category (no parent) or a forum: name, address, description, icon, its category, who may do what. */
    public function Node(Request $request): array|Response
    {
        $id = (int)($request->query['id'] ?? $request->Input('id'));
        $node = $id > 0 ? $this->board->Node($id) : null;
        if ($id > 0 && $node === null)
            return Response::Redirect($this->api->AdminUrl());
        $categories = array_filter($this->board->Nodes(), fn(array $n) => $n['parent_id'] === null && (int)$n['id'] !== $id);
        $parent = $node !== null ? $node['parent_id'] : (isset($categories[(int)($request->query['parent'] ?? 0)]) ? (int)$request->query['parent'] : null);
        $hasForums = $node !== null && $this->board->db->Value('SELECT 1 FROM nodes WHERE parent_id = ?', [$id]) !== null;
        $form = [
            'name' => $node['name'] ?? '', 'slug' => $node['slug'] ?? '', 'description' => $node['description'] ?? '', 'icon' => $node['icon'] ?? '',
            'parent' => $parent === null ? '' : (string)$parent,
            'rules' => $node === null || $node['perms'] === null ? ($parent === null ? Access::Defaults() : null) : Access::Clean($node['perms'], $this->api->Roles()),
        ];
        $errors = [];
        if ($request->IsPost())
        {
            $form = [
                'name' => trim(mb_substr(Site::Text($request->post['name'] ?? '', true), 0, 80)),
                'slug' => strtolower(trim((string)($request->post['slug'] ?? ''))),
                'description' => trim(mb_substr(Site::Text($request->post['description'] ?? '', true), 0, 300)),
                'icon' => trim(mb_substr(Site::Text($request->post['icon'] ?? '', true), 0, 4)),
                'parent' => (string)($request->post['parent'] ?? ''),
                'rules' => null,
            ];
            $parent = $form['parent'] !== '' && isset($categories[(int)$form['parent']]) ? (int)$form['parent'] : null;
            $form['parent'] = $parent === null ? '' : (string)$parent;
            $posted = (array)($request->post['rules'] ?? []);
            $inherit = $parent !== null && ($request->post['inherit'] ?? '') === '1';
            $form['rules'] = $inherit ? null : Access::Clean($posted, $this->api->Roles());
            if ($form['name'] === '')
                $errors[] = 'Give it a name.';
            if ($form['slug'] !== '' && !preg_match('/^[a-z0-9][a-z0-9-]{0,49}$/', $form['slug']))
                $errors[] = 'The address name is lower-case letters, digits and dashes.';
            elseif ($form['slug'] !== '' && ($this->board->db->Value('SELECT 1 FROM nodes WHERE slug = ? AND id <> ?', [$form['slug'], $id]) !== null || in_array($form['slug'], ['new', 'search', 'me'], true)))
                $errors[] = "Another category or forum has the address name “{$form['slug']}”.";
            if ($parent === null && $node !== null && $node['parent_id'] !== null && $this->board->db->Value('SELECT 1 FROM topics WHERE forum_id = ?', [$id]) !== null)
                $errors[] = 'A forum with topics can\'t become a category: move its topics first, or keep it in a category.';
            if ($parent !== null && $hasForums)
                $errors[] = 'This category has forums, so it can\'t go inside another one (one level of forums).';
            if ($errors === [])
            {
                $slug = $form['slug'] !== '' ? $form['slug'] : $this->board->UniqueSlug($form['name'], $id ?: null);
                $perms = $form['rules'] === null ? null : Access::Encode($form['rules']);
                if ($node === null)
                {
                    $sort = (int)$this->board->db->Value('SELECT COALESCE(MAX(sort), -1) + 1 FROM nodes WHERE parent_id ' . ($parent === null ? 'IS NULL' : '= ?'), $parent === null ? [] : [$parent]);
                    $id = $this->board->db->Insert('INSERT INTO nodes (parent_id, name, slug, description, icon, sort, perms, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
                        [$parent, $form['name'], $slug, $form['description'], $form['icon'], $sort, $perms, Board::Now()]);
                    $this->api->AdminLog(($parent === null ? 'Added the forum category' : 'Added the forum') . " “{$form['name']}”.");
                }
                else
                {
                    $this->board->db->Run('UPDATE nodes SET parent_id = ?, name = ?, slug = ?, description = ?, icon = ?, perms = ? WHERE id = ?',
                        [$parent, $form['name'], $slug, $form['description'], $form['icon'], $perms, $id]);
                    $this->api->AdminLog("Changed the forum " . ($parent === null ? 'category ' : '') . "“{$form['name']}”" . ($perms !== $node['perms'] ? ' (who may do what)' : '') . '.');
                }
                $this->board->Forget();
                return Response::Redirect($this->api->AdminUrl());
            }
        }
        $isForum = $form['parent'] !== '';
        $inherited = $isForum ? ($this->board->Node((int)$form['parent'])['rules'] ?? Access::Defaults()) : Access::Defaults();
        $rules = $form['rules'] ?? $inherited;
        $actions = [];
        foreach (Access::ACTIONS as $action => $label)
        {
            $choices = [];
            foreach (Access::Choices($this->api, $action) as $value => $text)
                $choices[] = ['value' => $value, 'label' => $text, 'selected' => $rules[$action] === $value];
            $actions[] = ['key' => $action, 'label' => $label, 'choices' => $choices, 'inherited' => $this->RuleLabel($inherited[$action]),
                'help' => match ($action) {
                    'view' => 'Who sees it and its topics. Everyone else doesn\'t know it\'s there.',
                    'topic' => 'Who starts topics. For an announcements forum: admins and up.',
                    'reply' => 'Who replies. A topic\'s author can narrow this for their topic.',
                    'moderate' => 'Who pins, locks, moves, hides and deletes here, edits anyone\'s posts and can always post.',
                }];
        }
        return [
            'form' => $form, 'errors' => $errors, 'hasErrors' => $errors !== [], 'isNew' => $node === null, 'isForum' => $isForum,
            'id' => (string)$id, 'action' => $this->api->AdminUrl('node'), 'back' => $this->api->AdminUrl(),
            'heading' => $node === null ? ($isForum ? 'New forum' : 'New category') : ($isForum ? 'Forum: ' : 'Category: ') . $node['name'],
            'parents' => array_values(array_map(fn(array $c) => ['value' => (string)$c['id'], 'label' => $c['name'], 'selected' => $form['parent'] === (string)$c['id']], $categories)),
            'canBeForum' => !$hasForums,
            'inherit' => $isForum && $form['rules'] === null,
            'actions' => $actions,
            'base' => preg_replace('#/$#', '', $this->api->Link('/')) . '/f/',
        ];
    }

    // endregion

    // region Ranks

    public function Ranks(Request $request): array|Response
    {
        $ranks = $this->board->ranks;
        $editing = (int)($request->query['id'] ?? 0);
        $errors = [];
        $form = ['name' => '', 'color' => '', 'badge' => '', 'min' => '', 'default' => false];
        if ($editing > 0 && isset($ranks->All()[$editing]))
        {
            $r = $ranks->All()[$editing];
            $form = ['name' => $r['name'], 'color' => $r['color'], 'badge' => $r['badge'], 'min' => $r['minPosts'] === null ? '' : (string)$r['minPosts'], 'default' => $r['default']];
        }
        if ($request->IsPost())
        {
            $id = (int)$request->Input('id');
            switch ($request->Input('do'))
            {
                case 'up':
                case 'down':
                    $ranks->Move($id, $request->Input('do') === 'up' ? -1 : 1);
                    return Response::Redirect($this->api->AdminUrl('ranks'));
                case 'delete':
                    if (isset($ranks->All()[$id]))
                    {
                        $this->api->AdminLog("Deleted the forum rank “{$ranks->All()[$id]['name']}”.");
                        $ranks->Delete($id);
                    }
                    return Response::Redirect($this->api->AdminUrl('ranks'));
                case 'save':
                    $form = [
                        'name' => trim(mb_substr(Site::Text($request->post['name'] ?? '', true), 0, 40)),
                        'color' => (string)($request->post['color_on'] ?? '') === '1' ? Ranks::Color((string)($request->post['color'] ?? '')) : '',
                        'badge' => trim(mb_substr(Site::Text($request->post['badge'] ?? '', true), 0, 4)),
                        'min' => trim((string)($request->post['min'] ?? '')),
                        'default' => ($request->post['default'] ?? '') === '1',
                    ];
                    if ($form['name'] === '')
                        $errors[] = 'Give the rank a name.';
                    if ($form['min'] !== '' && !ctype_digit($form['min']))
                        $errors[] = 'Posts to earn it is a whole number (or empty: only given by hand).';
                    if ($errors === [])
                    {
                        $exists = $id > 0 && isset($ranks->All()[$id]);
                        $ranks->Save($exists ? $id : null, $form['name'], $form['color'], $form['badge'], $form['min'] === '' ? null : (int)$form['min'], $form['default']);
                        $this->api->AdminLog(($exists ? 'Changed' : 'Added') . " the forum rank “{$form['name']}”.");
                        return Response::Redirect($this->api->AdminUrl('ranks'));
                    }
                    $editing = $id;
                    break;
            }
        }
        $given = [];
        foreach ($this->board->db->All('SELECT rank_id, COUNT(*) AS n FROM members WHERE rank_id IS NOT NULL GROUP BY rank_id') as $row)
            $given[(int)$row['rank_id']] = (int)$row['n'];
        $list = [];
        foreach ($ranks->All() as $id => $rank)
            $list[] = $rank + [
                'idText' => (string)$id, 'style' => $rank['color'] === '' ? '' : "color: {$rank['color']}",
                'earned' => $rank['minPosts'] === null ? 'Given by hand' : 'From ' . number_format($rank['minPosts']) . ' posts',
                'given' => $given[$id] ?? 0, 'editUrl' => $this->api->AdminUrl('ranks') . '?id=' . $id . '#rank-form', 'editing' => $id === $editing,
            ];
        return [
            'ranks' => $list, 'form' => $form + ['hasColor' => $form['color'] !== '', 'colorValue' => $form['color'] ?: '#2f7dd1'],
            'errors' => $errors, 'hasErrors' => $errors !== [], 'editing' => (string)($editing > 0 && isset($ranks->All()[$editing]) ? $editing : 0),
            'isEditing' => $editing > 0 && isset($ranks->All()[$editing]),
            'action' => $this->api->AdminUrl('ranks'), 'back' => $this->api->AdminUrl(), 'peopleUrl' => $this->api->AdminUrl('people'),
        ];
    }

    // endregion

    // region People: ranks given by hand

    public function People(Request $request): array|Response
    {
        $message = '';
        $ranks = $this->board->ranks->All();
        if ($request->IsPost())
        {
            $profile = $this->api->UserBySlug(trim((string)$request->Input('person'), " /@"));
            $rank = (string)$request->Input('rank');
            if ($profile === null)
                $message = 'Nobody has that address name. It\'s the end of their profile\'s address (…/u/ada-lark).';
            else
            {
                $rankId = $rank !== '' && isset($ranks[(int)$rank]) ? (int)$rank : null;
                $this->board->SaveMember($profile['id'], ['rank_id' => $rankId]);
                $this->api->AdminLog($rankId === null ? "Took the forum rank from {$profile['name']} (back to what their posts earn)." : "Gave {$profile['name']} the forum rank “{$ranks[$rankId]['name']}”.");
                return Response::Redirect($this->api->AdminUrl('people'));
            }
        }
        $rows = $this->board->db->All('SELECT * FROM members WHERE rank_id IS NOT NULL OR posts > 0 ORDER BY rank_id IS NULL, posts DESC LIMIT 200');
        $people = $this->board->People(array_column($rows, 'user_id'));
        $list = [];
        foreach ($rows as $row)
        {
            $person = $people[(int)$row['user_id']] ?? null;
            if ($person === null || $person['former'])
                continue;
            $list[] = $person + ['given' => $row['rank_id'] !== null, 'slugText' => $person['slug'], 'lastSeen' => $row['last_seen'] === null ? '—' : Board::Date($row['last_seen']),
                'postsText' => number_format((int)$row['posts']), 'private' => (int)$row['private'] === 1];
        }
        return [
            'people' => $list, 'message' => $message,
            'ranks' => array_values(array_map(fn(array $r) => ['value' => (string)$r['id'], 'label' => $r['name'] . ($r['minPosts'] === null ? '' : ' (earned at ' . number_format($r['minPosts']) . ')')], $ranks)),
            'action' => $this->api->AdminUrl('people'), 'back' => $this->api->AdminUrl(), 'ranksUrl' => $this->api->AdminUrl('ranks'),
        ];
    }

    // endregion

    // region Who runs the boards (Plugins only)

    public function Access(Request $request): array|Response
    {
        $roles = $this->api->Roles();
        if ($request->IsPost())
        {
            $chosen = array_values(array_filter((array)($request->post['managers'] ?? []), fn($r) => is_string($r) && isset($roles[$r]) && $r !== 'owner' && $r !== 'member'));
            $this->api->Set('managers', $chosen);
            $this->api->AdminLog('Forums are now run by: ' . ($chosen === [] ? 'the owner and Plugins only' : implode(', ', array_map(fn($r) => $roles[$r]['name'], $chosen))) . '.');
            return Response::Redirect($this->api->AdminUrl());
        }
        $managers = (array)$this->api->Get('managers', []);
        $list = [];
        foreach ($roles as $slug => $role)
            if ($slug !== 'owner' && $slug !== 'member')
                $list[] = ['value' => $slug, 'label' => $role['name'], 'checked' => in_array($slug, $managers, true)];
        return ['roles' => $list, 'action' => $this->api->AdminUrl('access'), 'back' => $this->api->AdminUrl()];
    }

    // endregion
}
