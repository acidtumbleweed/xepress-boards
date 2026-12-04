<?php

namespace Xepress\Plugins\Boards;

use Xepress\Plugin\Api;

/**
 * Who may do what on the boards. Each category says, for every action, the lowest role that may do it, using the
 * site's own roles and their ranks (People → Roles), so roles an owner adds later fit in where their rank puts them:
 *
 *   view      see the forum and its topics          'visitor' = everyone, even people who aren't signed in
 *   topic     start topics
 *   reply     reply (unless the topic says otherwise)
 *   moderate  pin, lock, move, hide and delete; edit anyone's posts
 *
 * A value is 'visitor', a role slug ("member and up", "moderator and up" …) or 'nobody'. A forum uses its category's
 * rules unless it has its own. The owner, people whose role has Plugins and the boards' managers (Admin → Boards)
 * moderate everywhere. Moderating includes everything else.
 */
final class Access
{
    public const ACTIONS = ['view' => 'See it', 'topic' => 'Start topics', 'reply' => 'Reply', 'moderate' => 'Moderate'];
    public const VISITOR = 'visitor';
    public const NOBODY = 'nobody';

    /** Every action's rule when nothing says otherwise. */
    public static function Defaults(): array
    {
        return ['view' => self::VISITOR, 'topic' => 'member', 'reply' => 'member', 'moderate' => 'moderator'];
    }

    public static function Encode(array $rules): string
    {
        return json_encode(self::Clean($rules, null), JSON_UNESCAPED_SLASHES);
    }

    /** Rules as stored (JSON or null) → every action with a valid value; $roles = the site's roles (null: trust slugs). */
    public static function Clean(mixed $rules, ?array $roles): array
    {
        if (is_string($rules))
            $rules = json_decode($rules, true);
        $clean = self::Defaults();
        foreach (array_keys(self::ACTIONS) as $action)
        {
            $value = is_array($rules) ? ($rules[$action] ?? null) : null;
            if (is_string($value) && ($value === self::VISITOR || $value === self::NOBODY || ($roles === null ? preg_match('/^[a-z0-9-]{1,20}$/', $value) : isset($roles[$value]))))
                $clean[$action] = $value;
        }
        return $clean;
    }

    /** Choices for one action's rule (for the admin's selects): value => label. */
    public static function Choices(Api $api, string $action): array
    {
        $choices = $action === 'view' ? [self::VISITOR => 'Everyone, even visitors'] : [];
        foreach (array_reverse($api->Roles(), true) as $slug => $role)
            if ($slug !== 'owner')
                $choices[$slug] = $slug === 'member' ? 'Members (anyone signed in) and up' : "{$role['name']} and up";
        $choices['owner'] = 'Only the owner';
        if ($action !== 'view' && $action !== 'moderate')
            $choices[self::NOBODY] = 'Nobody (only moderators)';
        return $choices;
    }

    public function __construct(private readonly Api $api, private readonly array $managers) {}

    /** The signed-in person runs the boards: the owner, Plugins, or a manager role. */
    public function Manages(): bool
    {
        $me = $this->api->User();
        return $me !== null && ($me['role'] === 'owner' || $this->api->Can('plugins') || in_array($me['role'], $this->managers, true));
    }

    /** May the signed-in person do $action where these rules apply (a forum's own, else its category's)? */
    public function Can(array $rules, string $action): bool
    {
        if ($this->Manages())
            return true;
        if ($action !== 'moderate' && $this->Meets($rules['moderate'] ?? 'moderator'))
            return true;
        return $this->Meets($rules[$action] ?? self::Defaults()[$action]);
    }

    /** Does the signed-in person reach this rule ('visitor', a role slug or 'nobody')? */
    public function Meets(string $rule): bool
    {
        if ($rule === self::VISITOR)
            return true;
        $me = $this->api->User();
        if ($me === null || $rule === self::NOBODY)
            return false;
        return $this->api->Rank($me['role']) >= $this->api->Rank($rule);
    }

    /**
     * May the signed-in person reply to this topic? The forum's reply rule, unless the topic's author chose: roles
     * (a lowest role), author (only them), closed (nobody). Moderators always may; nobody else in a locked topic.
     */
    public function CanReply(array $rules, array $topic): bool
    {
        $me = $this->api->User();
        if ($me === null)
            return false;
        if ($this->Can($rules, 'moderate'))
            return true;
        if ((int)$topic['locked'] === 1 || (int)$topic['hidden'] === 1 || !$this->Can($rules, 'view'))
            return false;
        return match ($topic['reply_mode'])
        {
            'closed' => false,
            'author' => (int)$topic['user_id'] === (int)$me['id'],
            'roles' => $this->Meets((string)($topic['reply_roles'] ?: 'member')) && $this->Can($rules, 'reply'),
            default => $this->Can($rules, 'reply'),
        };
    }

    /** What the topic's own setting says, in words ("Only Ada replies", "Moderators and up"…). */
    public static function ReplyLabel(Api $api, array $topic): string
    {
        return match ($topic['reply_mode'])
        {
            'closed' => 'Replies are closed.',
            'author' => 'Only the person who started it (and moderators) can reply.',
            'roles' => ($api->Roles()[$topic['reply_roles']]['name'] ?? 'Members') . 's and up can reply.',
            default => '',
        };
    }
}
