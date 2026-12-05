# xepress Boards

A community forum for [xepress](https://github.com/acidtumbleweed/xepress) sites, in the style of phpBB: categories
of forums, topics and replies, moderation, reports, ranks with coloured names, profiles and who's here.

Needs xepress 0.3.0 or newer and PHP 8.2 (plugin.json `requires`).

## Install

Admin → Plugins → **Find plugins** lists it in the official marketplace: **Install**, then **Switch on**. Or upload this
repository's .zip in Admin → Plugins (GitHub's *Code → Download ZIP* works as it is), then
**Switch on**. Installing and switching on need your password, like any plugin. The forums are at **/forum** (change it
in the plugin's Settings), with two categories to start from: *Official* (Announcements: only admins and up start
topics) and *Community* (General: any member).

## What's in it

- **Categories and forums** (Admin → Community → Forums): one level of forums in each category, in the order you set.
  Each says who may **see** it, **start topics**, **reply** and **moderate**, as the lowest role that may (People →
  Roles; higher roles may too, so roles you add yourself fit in by their rank). A forum does what its category says
  unless it has rules of its own. A forum nobody may see isn't listed, and its address answers "not found".
- **Topics**: whoever starts one chooses who may reply: whoever the forum allows, only some roles and up, only them,
  or nobody (an announcement). Moderators pin, lock, hide, move and delete topics, hide and edit posts, and always
  may post. What they do is in the admin log.
- **Posts** are Markdown (bold, italic, quotes, code, links, tables), made safe by xepress: no HTML, no scripts, links
  marked `nofollow ugc`. **Pictures**: uploaded (button, paste or drop; made smaller, counted in your storage limit)
  and/or linked from other sites; Settings chooses (uploads and links, uploads only, none).
- **Reports**: every post and every profile with an *about* or signature has ⚑ Report; reports arrive in Admin →
  Reports with actions (hide or delete the post, lock its topic; clear a profile). People themselves are reported
  with xepress's own *Report this person*.
- **Ranks** (Forums → Ranks): a name, a colour for the person's name, a badge, and either a number of posts that earns
  it or *given by hand* (Forums → People), which beats what posts earn. One rank is the default. Ranks never let
  anyone do more; roles do that.
- **Profiles** at /forum/u/&lt;name&gt;: rank, role, posts, about, signature, recent posts. People write their own at
  /forum/me, where they can also go **private**: then they're counted but not named in who's here, and their "last
  here" isn't shown.
- **Who's here** at the bottom of every forum page: members seen in the last 15 minutes (Settings), without the private ones.
- **New** marks on forums and topics with posts you haven't read; *Mark all read*.
- **Search** of the posts you may see.
- Deleting an account keeps its posts, by "A former member".

## On articles, pages and your theme

- The editor's **🗂️** button links to a forum or a topic by name.
- The editor's **Component** button (and Appearance → Layout, for theme regions) places **Forums** (the index or one
  category), **Latest topics**, **Forum topic** (a card for one topic, with its latest replies) and **Who's here**.
- Or link to /forum from your menu.

## Who runs it

The owner and people whose role has **Plugins**, plus the roles you choose in Forums → *Who runs them*: those manage
categories, forums, rules and ranks and moderate everywhere. Settings and *Who runs them* stay with Plugins.

## Data

Everything lives in the plugin's own SQLite file (storage/plugin-data/boards.sqlite) and its pictures in
uploads/plugins/boards; deleting the plugin removes both. The plugin never sees passwords or email addresses.

## Tests

They run inside an xepress checkout (with `composer install` done), using its test harness:

```bash
php tests/run.php /path/to/xepress
```
