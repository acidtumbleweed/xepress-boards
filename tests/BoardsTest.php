<?php

namespace Xepress\Tests;

use Xepress\Repository\UserRepository;

/**
 * The boards plugin installed into an xepress test site as an owner would (its .zip uploaded, then switched on), then
 * used by an owner, a moderator and members. Runs inside an xepress checkout: php tests/run.php /path/to/xepress
 */
final class BoardsTest extends TestCase
{
    private const PASSWORD = 'a-long-enough-password';

    protected function setUp(): void
    {
        parent::setUp();
        $this->Install();
        $this->Boot();
    }

    protected function tearDown(): void
    {
        \Xepress\Theme\Themes::Remove(dirname(__DIR__) . '/build/plugins/boards');
        parent::tearDown();
        // Themes were rebuilt with the plugin's components: rebuild them as they were.
        (new \Xepress\Theme\Themes(new \Xepress\Config(dirname(__DIR__), [], sys_get_temp_dir())))->BuildAll();
    }

    /** This repository as a .zip (what GitHub's Download ZIP gives), uploaded in Admin → Plugins and switched on. */
    private function InstallThisPlugin(): void
    {
        $root = (string)getenv('XEPRESS_BOARDS');
        $files = [];
        $walk = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
        foreach ($walk as $file)
        {
            $path = substr($file->getPathname(), strlen($root) + 1);
            if (!str_starts_with($path, '.') && !str_starts_with($path, 'tests/'))
                $files["xepress-boards-main/$path"] = (string)file_get_contents($file->getPathname());
        }
        $this->PostFile('/admin/plugins/upload', 'xepress-boards-main.zip', $this->Zip($files));
        $flash = $this->session->TakeFlash();
        $this->assertSame('success', $flash['type'] ?? null, json_encode($flash));
        $this->Post('/admin/plugins/boards/enable');
        $flash = $this->session->TakeFlash();
        $this->assertSame('success', $flash['type'] ?? null, json_encode($flash));
        $this->Boot();
    }

    private function SignIn(string $email, string $password = self::PASSWORD): void
    {
        $this->Post('/signout');
        $this->Post('/signin', ['email' => $email, 'password' => $password]);
    }

    private function SignInOwner(): void
    {
        $this->SignIn('owner@example.com', 'correct-horse-battery');
    }

    /** Where a redirect goes, without the test site's /site prefix. */
    private static function Where(\Xepress\Http\Response $response): string
    {
        $location = (string)($response->headers['Location'] ?? '');
        return str_starts_with($location, '/site') ? substr($location, 5) : $location;
    }

    private function Board(): \Xepress\Plugin\Store
    {
        return new \Xepress\Plugin\Store("$this->storage/plugin-data/boards.sqlite", 'boards');
    }

    public function testTheForums(): void
    {
        $this->InstallThisPlugin();
        $this->Post('/admin/plugins/boards/settings', ['settings' => ['address' => 'forum', 'title' => 'Forums', 'images' => 'all', 'uploads' => '1',
            'upload_mb' => '5', 'topics_per_page' => '25', 'posts_per_page' => '20', 'flood_seconds' => '0', 'show_here' => '1', 'here_minutes' => '15']]);
        $users = new UserRepository($this->Database());
        $mo = $users->Create('Mo Member', 'mo@example.com', self::PASSWORD);
        $users->Create('Kim Kind', 'kim@example.com', self::PASSWORD);
        $users->Create('Mia Mod', 'mia@example.com', self::PASSWORD, 'moderator');

        // The index, at the owner's address, with the first categories and forums.
        $index = $this->Get('/forum');
        $this->assertSame(200, $index->status, self::Text($index));
        foreach (['Official', 'Announcements', 'Community', 'General', 'Who\'s here'] as $text)
            $this->assertStringContainsString($text, $index->body);
        $this->assertSame(200, $this->Get('/p/boards')->status);

        // Members can't post in Official (admins and up), but can in General.
        $this->SignIn('mo@example.com');
        $this->assertSame(403, $this->Get('/forum/f/announcements/new')->status);
        $this->assertSame(403, $this->Post('/forum/f/announcements/new', ['title' => 'Mine', 'body' => 'Sneaky'])->status);
        $started = $this->Post('/forum/f/general/new', ['title' => 'Hello there', 'body' => "**Hi** all\n<script>alert(1)</script>", 'mode' => 'forum']);
        $this->assertSame(303, $started->status, self::Text($started));
        $topicUrl = self::Where($started);
        $this->assertMatchesRegularExpression('#^/forum/t/1-hello-there$#', $topicUrl);
        $topic = $this->Get($topicUrl);
        $this->assertStringContainsString('<strong>Hi</strong> all', $topic->body);
        $this->assertStringNotContainsString('<script>alert(1)', $topic->body);
        $this->assertSame(422, $this->Post('/forum/t/1/reply', ['body' => '   '])->status, 'an empty reply');
        $this->assertSame(419, $this->Post('/forum/t/1/reply', ['body' => 'No token', '_token' => 'wrong'], false)->status);

        // A topic only its author answers.
        $own = self::Where($this->Post('/forum/f/general/new', ['title' => 'My diary', 'body' => 'Day one.', 'mode' => 'author']));
        $ownId = (int)substr($own, strlen('/forum/t/'));
        $this->assertSame(303, $this->Post("/forum/t/$ownId/reply", ['body' => 'Day two.'])->status);

        // Kim replies to the first topic, not to Mo's diary.
        $this->SignIn('kim@example.com');
        $reply = $this->Post('/forum/t/1/reply', ['body' => 'Welcome, Mo!']);
        $this->assertMatchesRegularExpression('#^/forum/post/\d+$#', self::Where($reply));
        $this->assertSame(303, $this->Get(self::Where($reply))->status, 'a post link goes to its page and anchor');
        $this->assertSame(403, $this->Post("/forum/t/$ownId/reply", ['body' => 'Hi!'])->status);
        $this->assertStringContainsString('Only the person who started it', $this->Get($own)->body);
        $this->assertSame(403, $this->Get('/forum/post/1/edit')->status, 'not someone else\'s post');

        // Kim reports Mo's first post; the moderator hides it from the report.
        $this->assertStringContainsString('kind=boards%2Fpost', $this->Get($topicUrl)->body);
        $sent = $this->Post('/report', ['kind' => 'boards/post', 'id' => '1', 'reason' => 'spam', 'note' => 'Just testing']);
        $this->assertLessThan(400, $sent->status, self::Text($sent));
        $this->assertSame(1, (int)$this->Database()->Value("SELECT COUNT(*) FROM reports WHERE kind = 'boards/post' AND status = 'open'"));
        $this->SignIn('mia@example.com');
        $reports = self::Text($this->Get('/admin/reports'));
        $this->assertStringContainsString('Mo Member', $reports);
        $this->assertStringContainsString('Hide the post', $reports);
        $this->Post('/admin/reports/close', ['kind' => 'boards/post', 'id' => '1', 'action' => 'hide', 'outcome' => 'Spam']);
        $this->assertSame(1, (int)$this->Board()->Value('SELECT hidden FROM topics WHERE id = 1'), 'the first post hides its topic');
        $this->assertStringContainsString('hidden', $this->Get($topicUrl)->body, 'moderators still see it');
        $this->SignIn('kim@example.com');
        $this->assertSame(404, $this->Get($topicUrl)->status);
        $this->SignIn('mia@example.com');
        $this->Post('/forum/t/1/manage', ['do' => 'show']);
        $this->Post('/forum/t/1/manage', ['do' => 'pin']);
        $this->assertSame(1, (int)$this->Board()->Value('SELECT pinned FROM topics WHERE id = 1'));

        // Mo goes private: counted in who's here, not named.
        $this->SignIn('mo@example.com');
        $this->Post('/forum/me', ['about' => 'I like **forums**.', 'signature' => 'Mo out.', 'private' => '1']);
        $this->SignIn('kim@example.com');
        $this->Get('/forum');
        $here = substr(self::Text($this->Get('/forum')), (int)strpos(self::Text($this->Get('/forum')), 'Who\'s here'));
        $this->assertStringContainsString('Kim Kind', $here);
        $this->assertStringNotContainsString('Mo Member,', $here);
        $this->assertMatchesRegularExpression('/\d private member/', $here);
        $profile = $this->Get('/forum/u/mo-member');
        $this->assertSame(200, $profile->status);
        $this->assertStringContainsString('<strong>forums</strong>', $profile->body);
        $this->assertStringContainsString('kind=boards%2Fprofile', $profile->body);

        // The owner makes a rank and gives it to Mo: their name turns red.
        $this->SignInOwner();
        $this->Post('/admin/plugins/boards/ranks', ['do' => 'save', 'id' => '0', 'name' => 'Legend', 'color_on' => '1', 'color' => '#ff0000', 'badge' => '★', 'min' => '']);
        $legend = (int)$this->Board()->Value("SELECT id FROM ranks WHERE name = 'Legend'");
        $this->assertGreaterThan(0, $legend);
        $this->Post('/admin/plugins/boards/people', ['person' => 'mo-member', 'rank' => (string)$legend]);
        $this->assertStringContainsString('style="color: #ff0000"', $this->Get($topicUrl)->body);

        // A staff forum only moderators and up see.
        $this->Post('/admin/plugins/boards/node', ['id' => '0', 'name' => 'Staff room', 'slug' => 'staff', 'parent' => '2', 'description' => '',
            'icon' => '🔒', 'rules' => ['view' => 'moderator', 'topic' => 'moderator', 'reply' => 'moderator', 'moderate' => 'admin']]);
        $this->assertSame('{"view":"moderator","topic":"moderator","reply":"moderator","moderate":"admin"}', $this->Board()->Value("SELECT perms FROM nodes WHERE slug = 'staff'"));
        $this->assertStringContainsString('Staff room', $this->Get('/forum')->body);

        // Moderators run the forums once the owner says so; settings and "who runs them" stay with Plugins.
        $this->SignIn('mia@example.com');
        $this->assertSame(403, $this->Get('/admin/plugins/boards')->status);
        $this->SignInOwner();
        $this->Post('/admin/plugins/boards/access', ['managers' => ['moderator']]);
        $this->SignIn('mia@example.com');
        $this->assertSame(200, $this->Get('/admin/plugins/boards')->status);
        $this->assertSame(200, $this->Get('/admin/plugins/boards/ranks')->status);
        $this->assertSame(403, $this->Get('/admin/plugins/boards/access')->status);
        $this->assertSame(403, $this->Get('/admin/plugins/boards/settings')->status);
        $this->assertStringContainsString('Staff room', $this->Get('/forum')->body);
        $this->SignIn('kim@example.com');
        $this->assertStringNotContainsString('Staff room', $this->Get('/forum')->body);
        $this->assertSame(404, $this->Get('/forum/f/staff')->status);
        $this->assertSame('/account', self::Where($this->Get('/admin/plugins/boards')), 'members don\'t see the admin');

        // Pictures: uploaded, made smaller, and linked into the post's Markdown.
        $upload = json_decode($this->PostFile('/forum/upload', 'cat.png', self::Png(2400, 1200))->body, true);
        $this->assertTrue($upload['ok'], json_encode($upload));
        $this->assertStringStartsWith('![cat](', $upload['markdown']);
        $this->Post('/forum/t/1/reply', ['body' => "Look:\n" . $upload['markdown']]);
        $this->assertSame(1, (int)$this->Board()->Value('SELECT COUNT(*) FROM images WHERE post_id IS NOT NULL'));
        $this->assertStringContainsString('<img src="' . $upload['url'] . '"', $this->Get($topicUrl)->body);

        // Searching, and the editor's link finder (staff only).
        $this->assertStringContainsString('Welcome, Mo', self::Text($this->Get('/forum/search', ['q' => 'welcome'])));
        $this->assertFalse(json_decode($this->Get('/forum/find', ['q' => 'hello'])->body, true)['ok']);
        $this->SignInOwner();
        $found = json_decode($this->Get('/forum/find', ['q' => 'hello'])->body, true);
        $this->assertSame('Hello there', $found['items'][0]['title'] ?? null);

        // Mo deletes their account: their posts stay, by "a former member".
        $this->SignIn('mo@example.com');
        $this->Post('/account/delete', ['password' => self::PASSWORD]);
        $this->assertNull($users->Find($mo));
        $this->assertStringContainsString('A former member', $this->Get($topicUrl)->body);
        $this->assertSame(0, (int)$this->Board()->Value('SELECT COUNT(*) FROM members WHERE user_id = ?', [$mo]));
    }

    /** The components owners put in articles and pages: drawn in every theme build. */
    public function testComponentsAreRegistered(): void
    {
        $this->InstallThisPlugin();
        $editor = $this->Get('/admin/articles/new')->body;
        foreach (['boards/boards', 'boards/latest', 'boards/topic', 'boards/whos-here', '/plugin/boards/'] as $text)
            $this->assertStringContainsString($text, $editor);
    }
}
