<?php

namespace Xepress\Plugins\Boards;

use Xepress\Plugin\Store;

/**
 * The boards' tables, in the plugin's own SQLite file. Numbered steps, each run once (Store::Migrate): add a step,
 * never change one that's been released.
 *
 *  nodes    categories (parent_id NULL) and the forums inside them; perms = JSON {view, topic, reply, moderate:
 *           [role slugs, "visitor" = not signed in]}, NULL on a forum = the category's
 *  topics   reply_mode: forum (the forum's rule) | roles (reply_roles JSON) | author (the author and moderators) |
 *           closed (nobody); locked/pinned by moderators; hidden = taken down by a moderator
 *  posts    body = what was typed (Markdown); hidden by a moderator; user_id NULL = a former member
 *  members  per person: post count, about, signature, private (left out of who's here), rank given by hand,
 *           last seen, when they marked everything read
 *  ranks    name, colour, badge; min_posts NULL = given by hand, else earned at that many posts; one default
 *  reads    the last time someone read a topic (for "new" markers)
 *  images   pictures people uploaded (Api::StoreImage), and the post using them (NULL = not used yet)
 */
final class Schema
{
    public static function Migrate(Store $db): void
    {
        $db->Migrate([
            1 => 'CREATE TABLE nodes (id INTEGER PRIMARY KEY, parent_id INTEGER, name TEXT NOT NULL, slug TEXT NOT NULL UNIQUE,
                    description TEXT NOT NULL DEFAULT \'\', icon TEXT NOT NULL DEFAULT \'\', sort INTEGER NOT NULL DEFAULT 0, perms TEXT,
                    created_at TEXT NOT NULL);
                  CREATE TABLE topics (id INTEGER PRIMARY KEY, forum_id INTEGER NOT NULL, user_id INTEGER, title TEXT NOT NULL,
                    slug TEXT NOT NULL, reply_mode TEXT NOT NULL DEFAULT \'forum\', reply_roles TEXT, pinned INTEGER NOT NULL DEFAULT 0,
                    locked INTEGER NOT NULL DEFAULT 0, hidden INTEGER NOT NULL DEFAULT 0, views INTEGER NOT NULL DEFAULT 0,
                    replies INTEGER NOT NULL DEFAULT 0, last_post_id INTEGER, last_post_at TEXT NOT NULL, created_at TEXT NOT NULL);
                  CREATE INDEX topics_forum ON topics (forum_id, pinned, last_post_at);
                  CREATE TABLE posts (id INTEGER PRIMARY KEY, topic_id INTEGER NOT NULL, user_id INTEGER, body TEXT NOT NULL,
                    hidden INTEGER NOT NULL DEFAULT 0, edited_at TEXT, edited_by INTEGER, created_at TEXT NOT NULL);
                  CREATE INDEX posts_topic ON posts (topic_id, id);
                  CREATE INDEX posts_user ON posts (user_id, id);
                  CREATE TABLE members (user_id INTEGER PRIMARY KEY, posts INTEGER NOT NULL DEFAULT 0, about TEXT NOT NULL DEFAULT \'\',
                    signature TEXT NOT NULL DEFAULT \'\', private INTEGER NOT NULL DEFAULT 0, rank_id INTEGER, last_seen TEXT,
                    read_all_at TEXT, last_post_at TEXT);
                  CREATE INDEX members_seen ON members (last_seen);
                  CREATE TABLE ranks (id INTEGER PRIMARY KEY, name TEXT NOT NULL, color TEXT NOT NULL DEFAULT \'\', badge TEXT NOT NULL DEFAULT \'\',
                    min_posts INTEGER, is_default INTEGER NOT NULL DEFAULT 0, sort INTEGER NOT NULL DEFAULT 0);
                  CREATE TABLE reads (user_id INTEGER NOT NULL, topic_id INTEGER NOT NULL, read_at TEXT NOT NULL, PRIMARY KEY (user_id, topic_id));
                  CREATE TABLE images (name TEXT PRIMARY KEY, user_id INTEGER NOT NULL, post_id INTEGER, created_at TEXT NOT NULL);
                  CREATE INDEX images_post ON images (post_id)',
        ]);
    }

    /** A first board and ranks, the first time the plugin runs (an owner can change or delete all of it). */
    public static function Seed(Store $db): void
    {
        if ($db->Value('SELECT COUNT(*) FROM ranks') == 0)
        {
            $db->Run('INSERT INTO ranks (name, color, badge, min_posts, is_default, sort) VALUES (?, ?, ?, NULL, 1, 0)', ['Member', '', '']);
            $db->Run('INSERT INTO ranks (name, color, badge, min_posts, is_default, sort) VALUES (?, ?, ?, ?, 0, 1)', ['Regular', '#2f7dd1', '', 50]);
            $db->Run('INSERT INTO ranks (name, color, badge, min_posts, is_default, sort) VALUES (?, ?, ?, ?, 0, 2)', ['Veteran', '#c27c0e', '★', 500]);
        }
        if ($db->Value('SELECT COUNT(*) FROM nodes') == 0)
        {
            $now = gmdate('Y-m-d H:i:s');
            $official = Access::Encode(['view' => Access::VISITOR, 'topic' => 'admin', 'reply' => 'member', 'moderate' => 'moderator']);
            $open = Access::Encode(Access::Defaults());
            $category = $db->Insert('INSERT INTO nodes (parent_id, name, slug, description, icon, sort, perms, created_at) VALUES (NULL, ?, ?, ?, ?, 0, ?, ?)',
                ['Official', 'official', 'News from the people who run the site.', '📣', $official, $now]);
            $db->Run('INSERT INTO nodes (parent_id, name, slug, description, icon, sort, perms, created_at) VALUES (?, ?, ?, ?, ?, 0, NULL, ?)',
                [$category, 'Announcements', 'announcements', 'What\'s new, first.', '📢', $now]);
            $community = $db->Insert('INSERT INTO nodes (parent_id, name, slug, description, icon, sort, perms, created_at) VALUES (NULL, ?, ?, ?, ?, 1, ?, ?)',
                ['Community', 'community', 'Everyone\'s welcome.', '💬', $open, $now]);
            $db->Run('INSERT INTO nodes (parent_id, name, slug, description, icon, sort, perms, created_at) VALUES (?, ?, ?, ?, ?, 0, NULL, ?)',
                [$community, 'General', 'general', 'Anything goes (within the rules).', '☕', $now]);
        }
    }
}
