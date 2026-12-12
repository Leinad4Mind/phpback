<?php

namespace Tests\Feature;

use App\Models\AttachmentModel;
use App\Models\CategoryModel;
use App\Models\CommentModel;
use App\Models\IdeaModel;
use App\Models\IdeaFollowerModel;
use App\Models\SettingModel;
use App\Models\TagModel;
use App\Models\UserModel;
use App\Models\VoteModel;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use CodeIgniter\Email\Email;
use Config\Services;

/**
 * @internal
 */
final class IdeaFlowTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use FeatureTestTrait;

    protected $refresh   = true;
    protected $namespace = 'App';

    private int $userId;
    private int $catId;

    protected function setUp(): void
    {
        parent::setUp();
        // The shared throttler keeps the first test's cache; start each test afresh.
        Services::resetSingle('throttler');
        cache()->clean();
        model(SettingModel::class)->insert(['name' => 'title', 'value' => 'PHPBack']);
        model(UserModel::class)->createUser('Founder', 'founder@example.com', 'secret123', 10, 3);
        $this->userId = (int) model(UserModel::class)->createUser('U', 'u@example.com', 'secret123', 10, 0);
        model(UserModel::class)->markEmailVerified($this->userId); // only confirmed members can publish
        $this->catId  = model(CategoryModel::class)->addCategory('General', 'd');
    }

    /**
     * @return array<string, mixed>
     */
    private function session(): array
    {
        return ['isLoggedIn' => true, 'userid' => $this->userId, 'username' => 'U', 'email' => 'u@example.com', 'isadmin' => 0, 'role_id' => 2];
    }

    public function testFollowingAnIdeaSendsStatusAndTeamReplyEmailsWithoutSpendingVotes(): void
    {
        $idea = model(IdeaModel::class)->addIdea('Follow this idea', 'A description long enough for an idea.', $this->userId, $this->catId);
        $route = 'action/follow-idea/' . $idea;
        $followers = model(IdeaFollowerModel::class);
        $mail = $this->createMock(Email::class);
        $recipients = [];
        $mail->expects($this->exactly(2))->method('setBCC')->willReturnCallback(static function (string $addresses) use (&$recipients, $mail) {
            $recipients[] = $addresses;
            return $mail;
        });
        $mail->expects($this->never())->method('setTo');
        $subjects = [];
        $mail->expects($this->exactly(2))->method('setSubject')->willReturnCallback(static function (string $subject) use (&$subjects, $mail) {
            $subjects[] = $subject;
            return $mail;
        });
        $mail->expects($this->exactly(2))->method('send')->willReturn(true);
        Services::injectMock('email', $mail);

        $this->post($route, ['follow' => '1'])->assertRedirectTo(site_url('login'));
        $this->withSession($this->session())->get('idea/' . $idea)->assertSee('Follow idea', 'button');
        foreach (['1', '1'] as $value) {
            $this->withSession($this->session())->post($route, ['follow' => $value])->assertRedirect();
        }
        $this->assertSame(1, $followers->where('idea_id', $idea)->countAllResults());
        $this->assertSame(10, (int) model(UserModel::class)->find($this->userId)->votes);
        $this->assertSame(0, (int) model(IdeaModel::class)->find($idea)->votes);
        $this->withSession($this->session())->get('idea/' . $idea)->assertSee('Unfollow idea', 'button');

        $admin = ['userid' => UserModel::FOUNDER_ID, 'username' => 'Founder'] + $this->session();
        $this->withSession($admin)->post('adminaction/approveidea', ['id' => $idea]);
        $this->withSession($admin)->post('adminaction/ideastatus', ['id' => $idea, 'status' => 'considered']);

        $member = model(UserModel::class)->createUser('Member', 'member@example.com', 'secret123', 10);
        model(UserModel::class)->markEmailVerified((int) $member);
        $this->withSession(['userid' => (int) $member] + $this->session())
            ->post('action/comment', ['idea_id' => $idea, 'content' => 'A response from a member']);
        $this->withSession($admin)->post('action/comment', ['idea_id' => $idea, 'content' => 'A response from the team']);
        $this->assertSame(['An idea changed status', 'The team replied to an idea'], $subjects);
        $this->assertSame(['u@example.com', 'member@example.com, u@example.com'], $recipients);

        $this->withSession($this->session())->post($route, ['follow' => '0'])->assertRedirect();
        $this->assertFalse($followers->isFollowing($idea, $this->userId));
        $this->withSession($admin)->post('adminaction/ideastatus', ['id' => $idea, 'status' => 'planned']);
    }

    public function testPreviewFormatsDescriptionWithoutPublishing(): void
    {
        $route = 'action/preview-idea';
        $this->post($route, ['description' => '<p>Draft</p>'])->assertRedirectTo(site_url('login'));
        $result = $this->withSession($this->session())->post($route, [
            'description' => '<p><strong>Draft</strong> <a href="https://example.com">link</a></p><script>void(0)</script>',
        ]);

        $result->assertOK();
        $payload = json_decode($result->getJSON(), true);
        $this->assertTrue($payload['success']);
        $this->assertArrayHasKey('csrfHash', $payload);
        $this->assertStringContainsString('<strong>Draft</strong>', $payload['description']);
        $this->assertStringContainsString('href="https://example.com"', $payload['description']);
        $this->assertStringNotContainsString('<script', $payload['description']);
        $this->assertNull(model(IdeaModel::class)->getLastIdea());
    }

    public function testNewIdeaSavesTags(): void
    {
        $this->withSession($this->session())->post('action/newidea', [
            'title'       => 'Add keyboard shortcuts',
            'category'    => $this->catId,
            'description' => 'Please add keyboard shortcuts for power users',
            'tags'        => 'ui, accessibility',
        ]);

        $idea = model(IdeaModel::class)->getLastIdea();
        $this->assertSame('Add keyboard shortcuts', $idea->title);
        $this->assertSame(2, $this->db->table('idea_tags')->where('idea_id', $idea->id)->countAllResults());
        $this->assertSame(2, model(TagModel::class)->countAllResults());
    }

    public function testNewIdeaRejectsShortTitle(): void
    {
        $result = $this->withSession($this->session())->post('action/newidea', [
            'title'       => 'short',
            'category'    => $this->catId,
            'description' => 'a long enough description here for sure',
        ]);

        $result->assertRedirectTo(site_url('postidea/errortitle'));
        $this->assertNull(model(IdeaModel::class)->getLastIdea());
    }

    public function testAuthorCanEditIdeaTextFromThePublicPage(): void
    {
        $ideas  = model(IdeaModel::class);
        $ideaId = $ideas->addIdea('Original idea title', '<p>Original description with <strong>formatting</strong>.</p>', $this->userId, $this->catId);
        $ideas->approve($ideaId);
        $ideas->adjustVotes($ideaId, 3);
        $original = $ideas->getIdea($ideaId);

        $this->withSession($this->session())->get('idea/' . $ideaId)->assertSeeLink('Edit idea');
        $form = $this->withSession($this->session())->get('editidea/' . $ideaId);
        $form->assertOK();
        $form->assertSeeInField('title', $original->title);

        $this->withSession($this->session())->post('action/editidea/' . $ideaId, [
            'version'     => IdeaModel::textVersion($original),
            'title'       => 'Revised idea title',
            'description' => '<p>A revised description with <strong>formatting</strong>.</p>',
            'status'      => 'completed',
            'votes'       => 99,
        ])->assertRedirectTo(site_url('idea/' . $ideaId));

        $updated = $ideas->getIdea($ideaId);
        $this->assertSame('Revised idea title', $updated->title);
        $this->assertSame('<p>A revised description with <strong>formatting</strong>.</p>', $updated->content);
        $this->assertSame('considered', $updated->status);
        $this->assertSame(3, (int) $updated->votes);
        $this->withSession($this->session())->get('idea/' . $ideaId . '/original-idea-title')->assertSee('Revised idea title');
    }

    public function testIdeaEditingUsesTheCurrentAccountPermissions(): void
    {
        $ideas = model(IdeaModel::class);
        $users = model(UserModel::class);
        $ideaId = $ideas->addIdea('An idea to moderate', 'A description long enough for an idea.', $this->userId, $this->catId);
        $idea = $ideas->getIdea($ideaId);
        $otherUser = (int) $users->createUser('Moderator', 'moderator@example.com', 'secret123', 10, 1);
        $session = $this->session();
        $session['userid'] = $otherUser;
        $session['isadmin'] = 1;
        $changes = [
            'version' => IdeaModel::textVersion($idea),
            'title' => 'Updated by a moderator',
            'description' => $idea->content,
        ];

        $this->post('action/editidea/' . $ideaId, $changes)->assertRedirectTo(site_url('login'));
        $this->withSession($session)->get('editidea/' . $ideaId)->assertOK();

        // A demoted moderator may still have the old privileges in their session.
        $users->setAdminLevel($otherUser, 0);
        $this->withSession($session)->get('idea/' . $ideaId)->assertDontSee('Edit idea');
        $this->withSession($session)->get('editidea/' . $ideaId)->assertStatus(403);
        $this->withSession($session)->post('action/editidea/' . $ideaId, $changes)->assertStatus(403);

        $users->setBan($this->userId, -1);
        $this->withSession($this->session())->post('action/editidea/' . $ideaId, $changes)->assertStatus(403);
        $this->assertSame($idea->title, $ideas->find($ideaId)->title);

        $users->setAdminLevel($otherUser, 1);
        $this->withSession($session)->post('action/editidea/' . $ideaId, $changes)
            ->assertRedirectTo(site_url('idea/' . $ideaId));
        $this->assertSame('Updated by a moderator', $ideas->find($ideaId)->title);
    }

    public function testIdeaEditRejectsInvalidAndStaleChanges(): void
    {
        $ideas = model(IdeaModel::class);
        $ideaId = $ideas->addIdea('Existing idea title', 'Older description.', $this->userId, $this->catId);
        $idea = $ideas->getIdea($ideaId);
        $changes = [
            'version' => IdeaModel::textVersion($idea),
            'title' => 'Revised idea title',
            'description' => $idea->content,
        ];

        $this->withSession($this->session())->post('action/editidea/' . $ideaId, ['title' => 'Short'] + $changes)
            ->assertRedirectTo(site_url('editidea/' . $ideaId));
        $this->withSession($this->session())->post('action/editidea/' . $ideaId, ['description' => '<p>Too short.</p>'] + $changes)
            ->assertRedirectTo(site_url('editidea/' . $ideaId));
        $this->assertSame($idea->title, $ideas->find($ideaId)->title);
        $this->assertSame($idea->content, $ideas->find($ideaId)->content);

        $this->withSession($this->session())->post('action/editidea/' . $ideaId, $changes)
            ->assertRedirectTo(site_url('idea/' . $ideaId));
        $this->assertSame($idea->content, $ideas->find($ideaId)->content);

        $this->withSession($this->session())->post('action/editidea/' . $ideaId, ['title' => 'A stale version of the title'] + $changes)
            ->assertRedirectTo(site_url('editidea/' . $ideaId));
        $this->assertSame('Revised idea title', $ideas->find($ideaId)->title);
    }

    public function testIdeaAwaitingApprovalIsVisibleOnlyToAuthorAndModerators(): void
    {
        $title = 'Pending secret roadmap idea';
        $this->withSession($this->session())->post('action/newidea', [
            'title'       => $title,
            'description' => 'A description long enough to be accepted.',
            'category'    => $this->catId,
        ]);
        $ideaId = (int) model(IdeaModel::class)->getLastIdea()->id;
        $otherId = (int) model(UserModel::class)->createUser('Other', 'other@example.com', 'secret123', 10, 0);
        $other = ['isLoggedIn' => true, 'userid' => $otherId, 'username' => 'Other', 'email' => 'other@example.com', 'isadmin' => 0, 'role_id' => 2];
        $founder = ['isLoggedIn' => true, 'userid' => 1, 'username' => 'Founder', 'email' => 'founder@example.com', 'isadmin' => 3, 'role_id' => 1];

        $this->withSession([])->get('idea/' . $ideaId)->assertRedirectTo(base_url('/'));
        $this->withSession($other)->get('idea/' . $ideaId)->assertRedirectTo(base_url('/'));
        $this->assertPage($this->withSession($this->session())->get('idea/' . $ideaId), $title, true);
        $this->assertPage($this->withSession($founder)->get('idea/' . $ideaId), $title, true);

        $this->assertPage($this->withSession($other)->get('profile/' . $this->userId), $title, false);
        $this->assertPage($this->withSession($this->session())->get('profile/' . $this->userId), $title, true);

        $this->assertNotFound(fn () => $this->withSession($other)->post('action/comment', ['idea_id' => $ideaId, 'content' => 'Sneaky']));
        $this->assertNotFound(fn () => $this->withSession($other)->post('action/follow-idea/' . $ideaId, ['follow' => '1']));
        $vote = $this->withSession($other)->post('action/vote', ['ideaid' => $ideaId, 'votes' => 1]);
        $vote->assertRedirectTo(base_url());
        $this->assertSame(0, (int) model(IdeaModel::class)->find($ideaId)->votes);
        $this->assertSame(0, model(CommentModel::class)->where('ideaid', $ideaId)->countAllResults());

        $attachmentId = model(AttachmentModel::class)->insert([
            'idea_id' => $ideaId, 'file_name' => 'plan.pdf', 'file_path' => 'missing.pdf',
            'file_type' => 'application/pdf', 'file_size' => 1, 'created_at' => date('Y-m-d H:i:s'),
        ]);
        $this->assertNotFound(fn () => $this->withSession($other)->get('download/attachment/' . $attachmentId));
    }

    private function assertNotFound(callable $request): void
    {
        try {
            $request();
        } catch (\CodeIgniter\Exceptions\PageNotFoundException) {
            $this->addToAssertionCount(1);

            return;
        }

        $this->fail('Expected a 404 Page Not Found');
    }

    private function assertPage(\CodeIgniter\Test\TestResponse $page, string $text, bool $visible): void
    {
        $page->assertOK();
        $visible ? $page->assertSee($text) : $page->assertDontSee($text);
    }

    public function testNewIdeaEnforcesLengthAndTagLimits(): void
    {
        $post = fn (array $fields) => $this->withSession($this->session())->post('action/newidea', $fields + [
            'title'       => 'A perfectly fine title',
            'description' => 'A description long enough to be accepted.',
            'category'    => $this->catId,
        ]);

        $post(['title' => str_repeat('t', 101)])->assertRedirectTo(site_url('postidea/errortitlelong'));
        $post(['description' => str_repeat('d', 65536)])->assertRedirectTo(site_url('postidea/errordesclong'));
        $this->assertNull(model(IdeaModel::class)->getLastIdea());

        $tags = array_map(static fn (int $i): string => 'tag' . $i, range(1, 12));
        $tags[] = str_repeat('x', 51);
        $post(['tags' => implode(', ', array_merge(['Tag1'], $tags))]);

        $saved = array_column(model(TagModel::class)->forIdea((int) model(IdeaModel::class)->getLastIdea()->id), 'name');
        sort($saved);
        $expected = array_map(static fn (int $i): string => 'tag' . $i, range(1, 10));
        sort($expected);
        $this->assertSame($expected, $saved);
    }

    public function testNewIdeasAndCommentsAreRateLimited(): void
    {
        for ($i = 1; $i <= 6; $i++) {
            $result = $this->withSession($this->session())->post('action/newidea', [
                'title'       => 'Rate limited idea number ' . $i,
                'description' => 'A description long enough to be accepted.',
                'category'    => $this->catId,
            ]);
        }
        $result->assertRedirectTo(site_url('postidea/toomany'));
        $this->assertSame(5, model(IdeaModel::class)->where('authorid', $this->userId)->countAllResults());

        $ideaId = (int) model(IdeaModel::class)->getLastIdea()->id;
        for ($i = 1; $i <= 6; $i++) {
            $comment = $this->withSession($this->session())
                ->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])
                ->post('action/comment', ['idea_id' => $ideaId, 'content' => 'Comment ' . $i]);
        }
        $comment->assertStatus(429);
        $comment->assertJSONFragment(['success' => false]);
        $this->assertSame(5, model(CommentModel::class)->where('ideaid', $ideaId)->countAllResults());
    }

    public function testCommentIncrementsCount(): void
    {
        $ideaId = model(IdeaModel::class)->addIdea('Commentable idea here', 'a long enough description', $this->userId, $this->catId);
        model(IdeaModel::class)->update($ideaId, ['status' => 'considered']);

        $this->withSession($this->session())->post('action/comment', [
            'idea_id' => $ideaId,
            'content' => 'Nice idea!',
        ]);

        $this->assertSame(1, model(CommentModel::class)->where('ideaid', $ideaId)->countAllResults());
        $this->assertSame(1, (int) model(IdeaModel::class)->find($ideaId)->comments);
    }

    public function testUserCanCastChangeAndWithdrawAVote(): void
    {
        $ideas  = model(IdeaModel::class);
        $users  = model(UserModel::class);
        $votes  = model(VoteModel::class);
        $ideaId = $ideas->addIdea('An idea worth voting for', 'A description long enough for an idea.', $this->userId, $this->catId);
        $ideas->approve($ideaId);

        $this->withSession($this->session())->withHeaders(['Accept' => 'application/json'])
            ->post('action/vote', ['ideaid' => $ideaId, 'votes' => 3])
            ->assertJSONFragment(['success' => true, 'totalVotes' => 3], true);
        $voteId = (int) $votes->forUserAndIdea($this->userId, $ideaId)->id;
        $this->assertSame(7, (int) $users->find($this->userId)->votes);

        $this->withSession($this->session())->withHeaders(['Accept' => 'application/json'])
            ->post('action/vote', ['ideaid' => $ideaId, 'votes' => 1])
            ->assertJSONFragment(['success' => true, 'totalVotes' => 1, 'userVoteId' => $voteId], true);
        $this->assertSame(9, (int) $users->find($this->userId)->votes);

        $this->withSession($this->session())->withHeaders(['Accept' => 'application/json'])
            ->post('action/unvote', ['id' => $voteId])
            ->assertJSONFragment(['success' => true, 'totalVotes' => 0], true);
        $this->assertNull($votes->find($voteId));
        $this->assertSame(0, (int) $ideas->find($ideaId)->votes);
        $this->assertSame(10, (int) $users->find($this->userId)->votes);
    }

    public function testUserCannotWithdrawAnotherUsersVote(): void
    {
        $ideas  = model(IdeaModel::class);
        $users  = model(UserModel::class);
        $votes  = model(VoteModel::class);
        $ideaId = $ideas->addIdea('An idea with another vote', 'A description long enough for an idea.', $this->userId, $this->catId);
        $ideas->approve($ideaId);

        $voterId = (int) $users->createUser('Voter', 'voter@example.com', 'secret123', 10);
        $this->assertTrue($votes->castVote($ideaId, $voterId, 2));
        $voteId = (int) $votes->forUserAndIdea($voterId, $ideaId)->id;

        $this->withSession($this->session())->withHeaders(['Accept' => 'application/json'])
            ->post('action/unvote', ['id' => $voteId])
            ->assertJSONFragment(['success' => false, 'totalVotes' => 2], true);
        $this->assertNotNull($votes->find($voteId));
        $this->assertSame(2, (int) $ideas->find($ideaId)->votes);
        $this->assertSame(8, (int) $users->find($voterId)->votes);
        $this->assertSame(10, (int) $users->find($this->userId)->votes);
    }

    public function testGuestCannotPostIdea(): void
    {
        // No session -> the 'login' route filter redirects to the login page.
        $this->post('action/newidea', [
            'title'       => 'Guest idea attempt',
            'category'    => $this->catId,
            'description' => 'a long enough description here for sure',
        ])->assertRedirectTo(site_url('login'));

        $this->assertNull(model(IdeaModel::class)->getLastIdea());
    }
}
